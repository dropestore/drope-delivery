<?php
/**
 * Números do cliente (orders_count, total_spent, primeiro e último pedido).
 *
 * Ouve os ganchos de pedido (criado, cancelado, vencido, reaberto, pago,
 * devolvido, editado, excluído ou juntado a outro) e RECALCULA a partir dos
 * pedidos válidos do cliente, numa consulta só. Recalcular (em vez de somar
 * e subtrair) deixa tudo idempotente: gancho repetido, fora de ordem ou
 * perdido não estraga nada.
 *
 * Venda válida: a mesma regra de Analytics\StoreAnalytics::sales() (não
 * cancelado, não excluído, não juntado, sem pagamento online pendente).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers;

use DropeDelivery\Analytics\StoreAnalytics;
use DropeDelivery\Database\DB;
use DropeDelivery\Jobs\Queue;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\Str;

defined( 'ABSPATH' ) || exit;

final class Stats {

	/** Ganchos de pedido que mudam os números do cliente. */
	private const ORDER_HOOKS = array(
		'drope_delivery_order_created',
		'drope_delivery_order_cancelled',
		'drope_delivery_order_expired',
		'drope_delivery_order_restored',
		'drope_delivery_order_paid',
		'drope_delivery_order_refunded',
		'drope_delivery_order_updated',
		// Excluído no painel ou juntado a outro (o que recebeu dispara _updated).
		'drope_delivery_order_deleted',
	);

	public static function hooks(): void {
		foreach ( self::ORDER_HOOKS as $hook ) {
			add_action( $hook, array( self::class, 'onOrderEvent' ), 20, 2 );
		}
		add_action( 'drope_delivery_job_customers_refresh', array( self::class, 'onRefreshJob' ) );
	}

	/**
	 * Gancho de pedido: recalcula o cliente do pedido (e o cadastro antigo,
	 * se o pedido trocou de telefone).
	 *
	 * @param int|string $orderId
	 * @param mixed      $order formato do painel (só para o telefone, se o pedido sumiu)
	 */
	public static function onOrderEvent( $orderId, $order = null ): void {
		foreach ( self::keysForOrder( (int) $orderId, is_array( $order ) ? $order : array() ) as $key ) {
			try {
				self::refresh( $key );
			} catch ( \Throwable $e ) {
				// Banco ocupado (trava, deadlock): tenta de novo pela fila, sem atrasar o pedido.
				Queue::push(
					'customers_refresh',
					array( 'phone_key' => $key ),
					array(
						'unique' => 'customer-stats:' . $key,
						'delay'  => 30,
					)
				);
			}
		}
	}

	/** @param array $payload {phone_key} */
	public static function onRefreshJob( $payload ): void {
		$key = is_array( $payload ) ? (string) ( $payload['phone_key'] ?? '' ) : '';
		if ( '' !== $key ) {
			self::refresh( $key );
		}
	}

	/**
	 * Recalcula os números do cliente a partir dos pedidos. Cliente que só
	 * existe nos pedidos (pedido antigo ou importado) ganha cadastro.
	 *
	 * @return array{id:int, orders_count:int, total_spent:int, first_order_at:?string, last_order_at:?string}|null
	 */
	public static function refresh( string $phoneKey ): ?array {
		$phoneKey = Str::digits( $phoneKey );
		if ( strlen( $phoneKey ) > 11 ) {
			$phoneKey = substr( $phoneKey, -11 );
		}
		if ( '' === $phoneKey ) {
			return null;
		}

		return DB::transaction(
			static function () use ( $phoneKey ): ?array {
				// Trava o cliente primeiro: pedido novo do mesmo cliente espera (e vice-versa).
				$id    = (int) DB::query( 'customers' )->where( 'phone_key', $phoneKey )->lockForUpdate()->value( 'id' );
				$stats = self::compute( $phoneKey );

				if ( $id <= 0 ) {
					if ( 0 === $stats['orders_count'] ) {
						return null;
					}
					$last = DB::query( 'orders' )
						->select( 'customer_name', 'customer_phone' )
						->where( 'customer_phone_key', $phoneKey )
						->whereNull( 'deleted_at' )
						->orderBy( 'created_at', 'desc' )
						->orderBy( 'id', 'desc' )
						->first();
					$id = Customers::upsertFromOrder(
						array(
							'name'      => (string) ( $last['customer_name'] ?? '' ),
							'phone'     => (string) ( $last['customer_phone'] ?? $phoneKey ),
							'phone_key' => $phoneKey,
						)
					);
					if ( $id <= 0 ) {
						return null;
					}
				}

				DB::query( 'customers' )->where( 'id', $id )->update( $stats );

				return array( 'id' => $id ) + $stats;
			}
		);
	}

	/**
	 * Números do cliente pelos pedidos válidos (uma consulta, índice phone_created).
	 *
	 * @return array{orders_count:int, total_spent:int, first_order_at:?string, last_order_at:?string}
	 */
	public static function compute( string $phoneKey ): array {
		$row = ( new StoreAnalytics() )->sales()
			->where( 'o.customer_phone_key', $phoneKey )
			->selectRaw( 'COUNT(*) AS orders_count' )
			->selectRaw( 'COALESCE(SUM(o.total), 0) AS total_spent' )
			->selectRaw( 'MIN(o.created_at) AS first_order_at' )
			->selectRaw( 'MAX(o.created_at) AS last_order_at' )
			->first();

		return array(
			'orders_count'   => (int) ( $row['orders_count'] ?? 0 ),
			'total_spent'    => (int) ( $row['total_spent'] ?? 0 ),
			'first_order_at' => ! empty( $row['first_order_at'] ) ? (string) $row['first_order_at'] : null,
			'last_order_at'  => ! empty( $row['last_order_at'] ) ? (string) $row['last_order_at'] : null,
		);
	}

	/**
	 * Recalcula todos os clientes (ex.: depois de importar pedidos). Cria o
	 * cadastro de quem só existe nos pedidos e zera quem ficou sem pedido.
	 *
	 * @return int clientes recalculados
	 */
	public static function rebuildAll( int $chunk = 200 ): int {
		$chunk = max( 10, min( 1000, $chunk ) );
		$wpdb  = DB::wpdb();
		$count = 0;

		// 1) Todos os telefones que aparecem nos pedidos.
		$orders = DB::table( 'orders' );
		$last   = '';
		do {
			$keys = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT customer_phone_key FROM %i WHERE customer_phone_key > %s ORDER BY customer_phone_key LIMIT %d',
					$orders,
					$last,
					$chunk
				)
			);
			foreach ( (array) $keys as $key ) {
				$last = (string) $key;
				self::refresh( $last );
				++$count;
			}
		} while ( is_array( $keys ) && count( $keys ) === $chunk );

		// 2) Cadastros com números, mas sem nenhum pedido (pedidos apagados).
		DB::query( 'customers', 'c' )
			->select( 'c.id', 'c.phone_key' )
			->where( 'c.orders_count', '>', 0 )
			->whereRaw( "NOT EXISTS (SELECT 1 FROM `{$orders}` o WHERE o.customer_phone_key = c.phone_key)" )
			->chunkById(
				$chunk,
				static function ( array $rows ) use ( &$count ): void {
					foreach ( $rows as $row ) {
						self::refresh( (string) $row['phone_key'] );
						++$count;
					}
				},
				'c.id'
			);

		return $count;
	}

	/** Telefones (phone_key) afetados por um pedido. */
	private static function keysForOrder( int $orderId, array $order ): array {
		$keys = array();
		$row  = $orderId > 0 ? DB::query( 'orders' )->select( 'customer_phone_key', 'customer_phone', 'customer_id' )->find( $orderId ) : null;

		if ( null !== $row ) {
			$keys[] = (string) $row['customer_phone_key'];
			if ( '' === $keys[0] && '' !== (string) $row['customer_phone'] ) {
				$keys[0] = Phone::key( (string) $row['customer_phone'] );
			}
			// Pedido que trocou de telefone: o cadastro antigo também muda.
			if ( ! empty( $row['customer_id'] ) ) {
				$keys[] = (string) DB::query( 'customers' )->where( 'id', (int) $row['customer_id'] )->value( 'phone_key' );
			}
		} elseif ( ! empty( $order['customer_phone'] ) && is_scalar( $order['customer_phone'] ) ) {
			$keys[] = Phone::key( (string) $order['customer_phone'] );
		}

		return array_values( array_unique( array_filter( $keys ) ) );
	}
}
