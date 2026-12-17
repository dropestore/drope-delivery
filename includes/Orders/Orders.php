<?php
/**
 * Leitura de pedidos e o formato enviado ao painel e à loja.
 *
 * format() devolve o MESMO formato do Order do SaaS (as telas portadas usam
 * esses nomes): order_token, address_snapshot, items[].extras_snapshot,
 * status{...}, status_history[...], created_by_user_id, tracking_data...
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Realtime\Pulse;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Orders {

	// ── Leitura ─────────────────────────────────────────────────────────────

	public static function find( int $id ): ?array {
		return $id > 0 ? DB::query( 'orders' )->find( $id ) : null;
	}

	public static function findByToken( string $token ): ?array {
		$token = strtolower( trim( $token ) );
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $token ) ) {
			return null;
		}
		return DB::query( 'orders' )->where( 'token', $token )->whereNull( 'deleted_at' )->first();
	}

	public static function findByIdempotencyKey( string $key ): ?array {
		return '' === $key ? null : DB::query( 'orders' )->where( 'idempotency_key', $key )->first();
	}

	public static function findByNumber( int $number ): ?array {
		return DB::query( 'orders' )->where( 'order_number', $number )->first();
	}

	/** Itens de vários pedidos de uma vez: [order_id => linhas]. */
	public static function itemsFor( array $orderIds ): array {
		$orderIds = array_values( array_unique( array_filter( array_map( 'intval', $orderIds ) ) ) );
		if ( empty( $orderIds ) ) {
			return array();
		}
		$out = array();
		foreach ( DB::query( 'order_items' )->whereIn( 'order_id', $orderIds )->orderBy( 'id' )->get() as $row ) {
			$out[ (int) $row['order_id'] ][] = $row;
		}
		return $out;
	}

	/** Histórico de etapas de vários pedidos: [order_id => linhas]. */
	public static function historyFor( array $orderIds ): array {
		$orderIds = array_values( array_unique( array_filter( array_map( 'intval', $orderIds ) ) ) );
		if ( empty( $orderIds ) ) {
			return array();
		}
		$out = array();
		foreach ( DB::query( 'order_status_history' )->whereIn( 'order_id', $orderIds )->orderBy( 'id' )->get() as $row ) {
			$out[ (int) $row['order_id'] ][] = $row;
		}
		return $out;
	}

	/** Eventos do pedido (pagamento, edições, avisos), mais novos por último. */
	public static function events( int $orderId, int $limit = 100 ): array {
		$rows = array_reverse( DB::query( 'order_events' )->where( 'order_id', $orderId )->orderBy( 'id', 'desc' )->limit( $limit )->get() );
		return array_map(
			static fn ( array $row ): array => array(
				'id'          => (int) $row['id'],
				'action'      => (string) $row['action'],
				'description' => (string) $row['description'],
				'meta'        => DB::json( $row['meta'] ?? null, null ),
				'user_id'     => ! empty( $row['user_id'] ) ? (int) $row['user_id'] : null,
				'created_at'  => Date::iso( $row['created_at'] ),
			),
			$rows
		);
	}

	// ── Regras de leitura ───────────────────────────────────────────────────

	/**
	 * Esperando pagamento online (ainda fora do gestor de pedidos). Quem já
	 * entrou na loja (entered_flow_at) nunca volta para cá.
	 */
	public static function isAwaitingOnlinePayment( array $row ): bool {
		return ! empty( $row['payment_expires_at'] ) && 'pending' === ( $row['payment_status'] ?? '' ) && empty( $row['entered_flow_at'] );
	}

	public static function isCancelled( array $row ): bool {
		if ( ! empty( $row['cancelled_at'] ) ) {
			return true;
		}
		$status = Statuses::find( (int) ( $row['status_id'] ?? 0 ) );
		return null !== $status && $status['is_cancellation'];
	}

	public static function isClosed( array $row ): bool {
		$status = Statuses::find( (int) ( $row['status_id'] ?? 0 ) );
		return null !== $status && ( $status['is_terminal'] || $status['is_cancellation'] );
	}

	// ── Formatos ────────────────────────────────────────────────────────────

	/**
	 * Pedido no formato do painel (o do SaaS).
	 *
	 * @param bool $withItems inclui itens (e items_snapshot)
	 * @param bool $withHistory inclui status_history
	 */
	public static function format( array $row, bool $withItems = true, bool $withHistory = false ): array {
		$items   = $withItems ? self::itemsFor( array( (int) $row['id'] ) )[ (int) $row['id'] ] ?? array() : null;
		$history = $withHistory ? self::historyFor( array( (int) $row['id'] ) )[ (int) $row['id'] ] ?? array() : null;
		return self::build( $row, $items, $history );
	}

	/**
	 * Vários pedidos com 2 consultas extras no total (sem N+1).
	 *
	 * @param list<array> $rows
	 */
	public static function formatMany( array $rows, bool $withItems = true, bool $withHistory = false ): array {
		$ids     = array_map( static fn ( array $r ): int => (int) $r['id'], $rows );
		$items   = $withItems ? self::itemsFor( $ids ) : array();
		$history = $withHistory ? self::historyFor( $ids ) : array();

		return array_map(
			static fn ( array $row ): array => self::build(
				$row,
				$withItems ? ( $items[ (int) $row['id'] ] ?? array() ) : null,
				$withHistory ? ( $history[ (int) $row['id'] ] ?? array() ) : null
			),
			$rows
		);
	}

	private static function build( array $row, ?array $items, ?array $history ): array {
		$status  = Statuses::find( (int) $row['status_id'] );
		$address = DB::json( $row['address'] ?? null, null );
		$meta    = DB::json( $row['meta'] ?? null, array() );

		$order = array(
			'id'                         => (int) $row['id'],
			'order_number'               => (int) $row['order_number'],
			'order_token'                => (string) $row['token'],
			'customer_id'                => self::intOrNull( $row['customer_id'] ?? null ),
			'customer_name'              => '' !== (string) $row['customer_name'] ? (string) $row['customer_name'] : null,
			'customer_phone'             => '' !== (string) $row['customer_phone'] ? '+' . ltrim( (string) $row['customer_phone'], '+' ) : null,
			'status_id'                  => (int) $row['status_id'],
			'status'                     => $status,
			// Etapa do botão "Avançar" pelo tipo do pedido (Statuses::next); null: não avança.
			'next_status_id'             => Statuses::next( (int) $row['status_id'], (string) $row['order_type'] )['id'] ?? null,
			'order_type'                 => (string) $row['order_type'],
			'source'                     => (string) $row['source'],
			'subtotal'                   => (int) $row['subtotal'],
			'delivery_fee'               => (int) $row['delivery_fee'],
			'discount'                   => (int) $row['discount'],
			'coupon_discount'            => (int) $row['coupon_discount'],
			'wallet_discount'            => (int) $row['wallet_discount'],
			'card_surcharge'             => (int) $row['card_surcharge'],
			'total'                      => (int) $row['total'],
			'troco_amount'               => self::intOrNull( $row['troco_amount'] ?? null ),
			'payment_method'             => (string) $row['payment_method'],
			// Nome para pessoas, com o das extensões (PaymentMethods::label).
			'payment_method_label'       => PaymentMethods::label( (string) $row['payment_method'] ),
			'payment_status'             => (string) $row['payment_status'],
			'payment_gateway'            => $row['payment_gateway'] ?? null,
			'mp_payment_id'              => $row['payment_reference'] ?? null,
			'payment_reference'          => $row['payment_reference'] ?? null,
			'payment_expires_at'         => Date::iso( $row['payment_expires_at'] ?? null ),
			'paid_at'                    => Date::iso( $row['paid_at'] ?? null ),
			'entered_flow_at'            => Date::iso( $row['entered_flow_at'] ?? null ),
			'wants_disposables'          => (bool) $row['wants_disposables'],
			'observations'               => isset( $row['observations'] ) && '' !== $row['observations'] ? (string) $row['observations'] : null,
			'address_snapshot'           => is_array( $address ) ? $address : null,
			'delivery_zone_id'           => self::intOrNull( $row['delivery_zone_id'] ?? null ),
			'estimated_delivery_minutes' => self::intOrNull( $row['estimated_delivery_minutes'] ?? null ),
			'kds_done'                   => (bool) $row['kds_done'],
			'driver_id'                  => self::intOrNull( $row['driver_id'] ?? null ),
			'coupon_id'                  => self::intOrNull( $row['coupon_id'] ?? null ),
			'coupon_code'                => $row['coupon_code'] ?? null,
			'table_id'                   => self::intOrNull( $row['table_id'] ?? null ),
			'created_by_user_id'         => self::intOrNull( $row['created_by'] ?? null ),
			'cashback_credited'          => (bool) $row['cashback_credited'],
			'tracking_data'              => DB::json( $row['tracking'] ?? null, null ),
			'meta'                       => is_array( $meta ) ? $meta : array(),
			'scheduled_for'              => Date::iso( $row['scheduled_for'] ?? null ),
			'released_at'                => Date::iso( $row['released_at'] ?? null ),
			'merged_into_id'             => self::intOrNull( $row['merged_into_id'] ?? null ),
			'cancelled_at'               => Date::iso( $row['cancelled_at'] ?? null ),
			'cancel_reason'              => $row['cancel_reason'] ?? null,
			'created_at'                 => Date::iso( $row['created_at'] ),
			'updated_at'                 => Date::iso( $row['updated_at'] ),
			'awaiting_payment'           => self::isAwaitingOnlinePayment( $row ),
			'created_by_ai'              => str_starts_with( (string) ( $row['idempotency_key'] ?? '' ), 'wa-bot:' ),
			'created_via_mcp'            => null,
		);

		if ( null !== $items ) {
			$order['items']          = array_map( array( self::class, 'formatItem' ), $items );
			$order['items_snapshot'] = array_map(
				static fn ( array $item ): array => array(
					'order_item_id'   => $item['id'],
					'product_id'      => $item['product_id'],
					'product_name'    => $item['product_name'],
					'price'           => $item['price'],
					'unit_price'      => $item['unit_price'],
					'quantity'        => $item['quantity'],
					'subtotal'        => $item['total'],
					'is_extra_fee'    => $item['is_extra_fee'], // taxa extra (embalagem, serviço...): as telas mostram à parte
					'pricing_kind'    => $item['pricing_kind'],
					'pack_units'      => $item['pack_units'],
					'kind_label'      => $item['kind_label'],
					'extras_snapshot' => $item['extras_snapshot'],
					'observations'    => $item['observations'],
				),
				$order['items']
			);
		}

		if ( null !== $history ) {
			$order['status_history'] = array_map(
				static fn ( array $h ): array => array(
					'id'          => (int) $h['id'],
					'order_id'    => (int) $h['order_id'],
					'status_id'   => (int) $h['status_id'],
					'status_name' => (string) $h['status_name'],
					'changed_by'  => self::intOrNull( $h['user_id'] ?? null ),
					'notes'       => $h['notes'] ?? null,
					'created_at'  => Date::iso( $h['created_at'] ),
				),
				$history
			);
		}

		/**
		 * Pedido formatado para o painel (o PRO e os addons acrescentam campos aqui).
		 *
		 * @param array $order
		 * @param array $row linha do banco
		 */
		return apply_filters( 'drope_delivery_order_format', $order, $row );
	}

	public static function formatItem( array $row ): array {
		$extras = DB::json( $row['extras'] ?? null, array() );
		$extras = is_array( $extras ) ? array_values( $extras ) : array();

		$extrasPerUnit = 0;
		foreach ( $extras as $extra ) {
			$extrasPerUnit += (int) ( $extra['price'] ?? 0 ) * max( 1, (int) ( $extra['quantity'] ?? 1 ) );
		}

		$kind      = (string) ( $row['pricing_kind'] ?? 'unit' );
		$packUnits = self::intOrNull( $row['pack_units'] ?? null );
		$quantity  = (int) $row['quantity'];

		return array(
			'id'              => (int) $row['id'],
			'order_id'        => (int) $row['order_id'],
			'product_id'      => self::intOrNull( $row['product_id'] ?? null ),
			'product_name'    => (string) $row['product_name'],
			'price'           => (int) $row['price'],
			'unit_price'      => (int) $row['price'] + $extrasPerUnit,
			'quantity'        => $quantity,
			'total'           => (int) $row['total'],
			'subtotal'        => (int) $row['total'], // o mesmo total da linha, com o nome que as telas do painel usam
			'pricing_kind'    => $kind,
			'pack_units'      => $packUnits,
			'real_units'      => 'pack' === $kind ? $quantity * max( 1, (int) $packUnits ) : $quantity,
			'kind_label'      => Pricing::kindLabel( $kind, $packUnits ),
			'extras_snapshot' => $extras,
			'observations'    => isset( $row['observations'] ) && '' !== $row['observations'] ? (string) $row['observations'] : null,
			'is_extra_fee'    => (bool) ( $row['is_extra_fee'] ?? false ),
			'is_bump'         => (bool) ( $row['is_bump'] ?? false ),
		);
	}

	/**
	 * O que o cliente vê no acompanhamento (quem tem o token do pedido).
	 * Sem dados internos (ids de usuário, observações da equipe, rastreio).
	 */
	public static function publicView( array $row ): array {
		$order   = self::format( $row, true, true );
		$status  = $order['status'] ?? null;
		$address = $order['address_snapshot'];

		$view = array(
			'token'                => $order['order_token'],
			'order_number'         => $order['order_number'],
			'created_at'           => $order['created_at'],
			'status'               => $status ? array(
				'name'            => $status['name'],
				'slug'            => $status['slug'],
				'color'           => $status['color'],
				'is_terminal'     => $status['is_terminal'],
				'is_cancellation' => $status['is_cancellation'],
				'is_in_delivery'  => $status['is_in_delivery'],
			) : null,
			'history'              => array_map(
				static fn ( array $h ): array => array(
					'status_name' => $h['status_name'],
					'created_at'  => $h['created_at'],
				),
				$order['status_history'] ?? array()
			),
			'order_type'           => $order['order_type'],
			'items'                => array_map(
				static fn ( array $item ): array => array(
					'product_name' => $item['product_name'],
					'quantity'     => $item['quantity'],
					'kind_label'   => $item['kind_label'],
					'pricing_kind' => $item['pricing_kind'],
					'unit_price'   => $item['unit_price'],
					'total'        => $item['total'],
					'extras'       => array_map(
						static fn ( array $e ): array => array(
							'name'        => (string) ( $e['name'] ?? '' ),
							'group_title' => (string) ( $e['group_title'] ?? '' ),
							'price'       => (int) ( $e['price'] ?? 0 ),
							'quantity'    => (int) ( $e['quantity'] ?? 1 ),
						),
						$item['extras_snapshot']
					),
					'observations' => $item['observations'],
					'is_extra_fee' => $item['is_extra_fee'], // taxa extra (embalagem, serviço...): linha à parte, fora dos itens
				),
				$order['items']
			),
			'subtotal'             => $order['subtotal'],
			'delivery_fee'         => $order['delivery_fee'],
			'discount'             => $order['discount'],
			'coupon_discount'      => $order['coupon_discount'],
			'coupon_code'          => $order['coupon_code'],
			'card_surcharge'       => $order['card_surcharge'],
			'total'                => $order['total'],
			'payment_method'       => $order['payment_method'],
			'payment_method_label' => $order['payment_method_label'],
			'payment_status'       => $order['payment_status'],
			'paid'                 => 'paid' === $order['payment_status'],
			'awaiting_payment'     => $order['awaiting_payment'],
			'payment_expires_at'   => $order['payment_expires_at'],
			'troco_amount'         => $order['troco_amount'],
			'wants_disposables'    => $order['wants_disposables'],
			'observations'         => $order['observations'],
			'address'              => is_array( $address ) ? array_intersect_key(
				$address,
				array_flip( array( 'street', 'number', 'complement', 'bairro', 'city', 'state', 'cep', 'reference' ) )
			) : null,
			'estimated_minutes'    => $order['estimated_delivery_minutes'],
			'scheduled_for'        => $order['scheduled_for'],
			'cancelled'            => self::isCancelled( $row ),
			'cancel_reason'        => $order['cancel_reason'],
			'customer_name'        => $order['customer_name'],
			'customer_phone'       => '' !== (string) $row['customer_phone'] ? Phone::mask( (string) $row['customer_phone'] ) : null,
			'pulse_url'            => Pulse::orderUrl( $order['order_token'] ),
			'store'                => array(
				'name'     => Settings::storeName(),
				'whatsapp' => Settings::string( 'whatsapp' ),
				'phone'    => Settings::string( 'phone' ),
				'url'      => Settings::storeUrl(),
			),
		);

		/**
		 * Acompanhamento do pedido visto pelo cliente.
		 *
		 * @param array $view
		 * @param array $row linha do banco
		 */
		return apply_filters( 'drope_delivery_order_public_view', $view, $row );
	}

	/** Dados do acompanhamento ao vivo (arquivo de pulso do pedido). */
	public static function pulseData( array $row ): array {
		$status = Statuses::find( (int) $row['status_id'] );
		return array(
			'status'         => $status['slug'] ?? null,
			'status_name'    => $status['name'] ?? null,
			'color'          => $status['color'] ?? null,
			'payment_status' => (string) $row['payment_status'],
			'cancelled'      => self::isCancelled( $row ),
		);
	}

	private static function intOrNull( $value ): ?int {
		return null === $value || '' === $value ? null : (int) $value;
	}
}
