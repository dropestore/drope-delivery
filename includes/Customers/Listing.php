<?php
/**
 * Lista de clientes: filtros, busca, etiquetas e ordenação (a mesma para a
 * tela e para o CSV). Lê a tabela de clientes (os números já vêm prontos).
 *
 * Etiquetas (iguais às da tela, customer-utils.ts):
 *   vip      10 pedidos ou mais
 *   frequent 4 a 9 pedidos
 *   new      1 pedido, feito nos últimos 30 dias
 *   away     sem pedir há mais de 30 dias ("Sumidos": clientes inativos)
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers;

use DropeDelivery\Database\DB;
use DropeDelivery\Database\Query;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\Str;

defined( 'ABSPATH' ) || exit;

final class Listing {

	public const PER_PAGE = 25;

	/** Dias sem pedir para virar "Sumido" (AWAY_AFTER_DAYS na tela). */
	public const AWAY_AFTER_DAYS = 30;

	public const SEGMENTS = array( 'vip', 'frequent', 'new', 'away' );

	/** Ordenação da tela → coluna. */
	private const SORTS = array(
		'total_orders'   => 'c.orders_count',
		'total_spent'    => 'c.total_spent',
		'last_order_at'  => 'c.last_order_at',
		'first_order_at' => 'c.first_order_at',
		'customer_name'  => 'c.name',
	);

	/**
	 * Filtros da URL, limpos.
	 *
	 * @param array $input query string
	 * @return array{search:?string, date_from:?string, date_to:?string, min_orders:?int, sort_by:string, sort_dir:string, segment:?string}
	 */
	public static function filters( array $input ): array {
		$scalar = static fn ( string $key ): string => isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';

		$search = Str::clean( $scalar( 'search' ), 100 );
		$from   = self::date( $scalar( 'date_from' ) );
		$to     = self::date( $scalar( 'date_to' ) );
		if ( null !== $from && null !== $to && $from > $to ) {
			[ $from, $to ] = array( $to, $from );
		}
		$min     = max( 0, min( 100000, (int) $scalar( 'min_orders' ) ) );
		$sortBy  = array_key_exists( $scalar( 'sort_by' ), self::SORTS ) ? $scalar( 'sort_by' ) : 'total_orders';
		$sortDir = 'asc' === strtolower( $scalar( 'sort_dir' ) ) ? 'asc' : 'desc';
		$segment = in_array( $scalar( 'segment' ), self::SEGMENTS, true ) ? $scalar( 'segment' ) : null;

		return array(
			'search'     => '' !== $search ? $search : null,
			'date_from'  => $from,
			'date_to'    => $to,
			'min_orders' => $min > 0 ? $min : null,
			'sort_by'    => $sortBy,
			'sort_dir'   => $sortDir,
			'segment'    => $segment,
		);
	}

	/** Consulta com os filtros (sem ordenação). Só quem já tem pedido válido. */
	public static function query( array $filters, bool $withSegment = true ): Query {
		$q = DB::query( 'customers', 'c' )->where( 'c.orders_count', '>', 0 );

		$search = (string) ( $filters['search'] ?? '' );
		if ( '' !== $search ) {
			$digits = Str::digits( $search );
			$q->where(
				static function ( Query $w ) use ( $search, $digits ): void {
					$w->whereLike( 'c.name', $search );
					$w->whereLike( 'c.email', $search, true );
					if ( strlen( $digits ) >= 3 ) {
						$w->whereLike( 'c.phone', $digits, true );
						// Número com DDD escrito sem o 9 ou sem o 55 também acha o cliente.
						if ( strlen( $digits ) >= 10 ) {
							$key = Phone::key( $digits );
							if ( '' !== $key && $key !== $digits ) {
								$w->whereLike( 'c.phone_key', $key, true );
							}
						}
					}
				}
			);
		}

		// Pediu no período (pedido válido): o resto dos números continua sendo de sempre.
		if ( ! empty( $filters['date_from'] ) || ! empty( $filters['date_to'] ) ) {
			[ $start, $end ] = Date::rangeUtc(
				(string) ( $filters['date_from'] ?? '2000-01-01' ),
				(string) ( $filters['date_to'] ?? Date::now()->format( 'Y-m-d' ) )
			);
			$orders = DB::table( 'orders' );
			$q->whereRaw(
				"EXISTS (SELECT 1 FROM `{$orders}` o WHERE o.customer_phone_key = c.phone_key AND o.created_at BETWEEN ? AND ? AND o.deleted_at IS NULL AND o.merged_into_id IS NULL AND o.cancelled_at IS NULL AND NOT (o.payment_status = ? AND o.payment_expires_at IS NOT NULL))",
				array( $start, $end, 'pending' )
			);
		}

		if ( ! empty( $filters['min_orders'] ) ) {
			$q->where( 'c.orders_count', '>=', (int) $filters['min_orders'] );
		}

		if ( $withSegment && ! empty( $filters['segment'] ) ) {
			self::applySegment( $q, (string) $filters['segment'] );
		}

		return $q;
	}

	/** Ordenação da tela (com desempate estável pelo id). */
	public static function sorted( Query $q, array $filters ): Query {
		$column = self::SORTS[ $filters['sort_by'] ?? 'total_orders' ] ?? 'c.orders_count';
		$dir    = 'asc' === ( $filters['sort_dir'] ?? 'desc' ) ? 'asc' : 'desc';
		return $q->orderBy( $column, $dir )->orderBy( 'c.id', $dir );
	}

	/** Quantos clientes em cada etiqueta (com os outros filtros aplicados). */
	public static function segmentCounts( array $filters ): array {
		$cutoff = self::cutoff();
		$row    = self::query( $filters, false )
			->selectRaw( 'COUNT(*) AS total' )
			->selectRaw( 'COALESCE(SUM(c.orders_count >= 10), 0) AS vip' )
			->selectRaw( 'COALESCE(SUM(c.orders_count BETWEEN 4 AND 9), 0) AS frequent' )
			->selectRaw( 'COALESCE(SUM(c.orders_count = 1 AND c.first_order_at >= ?), 0) AS fresh', array( $cutoff ) )
			->selectRaw( 'COALESCE(SUM(c.last_order_at < ?), 0) AS away', array( $cutoff ) )
			->first();

		return array(
			'all'      => (int) ( $row['total'] ?? 0 ),
			'vip'      => (int) ( $row['vip'] ?? 0 ),
			'frequent' => (int) ( $row['frequent'] ?? 0 ),
			'new'      => (int) ( $row['fresh'] ?? 0 ),
			'away'     => (int) ( $row['away'] ?? 0 ),
		);
	}

	/** Linha da tabela (o formato do SaaS, com o id do cadastro). */
	public static function row( array $c ): array {
		$orders = (int) $c['orders_count'];
		$spent  = (int) $c['total_spent'];
		return array(
			'id'               => (int) $c['id'],
			'customer_name'    => '' !== (string) $c['name'] ? (string) $c['name'] : null,
			'customer_phone'   => (string) $c['phone'],
			'total_orders'     => $orders,
			'paid_orders'      => $orders,
			'total_spent'      => $spent,
			'avg_ticket'       => $orders > 0 ? (int) round( $spent / $orders ) : 0,
			'cashback_balance' => 0,
			'first_order_at'   => Date::iso( $c['first_order_at'] ?? null ),
			'last_order_at'    => Date::iso( $c['last_order_at'] ?? null ),
		);
	}

	/**
	 * Começo do dia de 30 dias atrás (fuso da loja), em UTC: "daysSince > 30"
	 * da tela é "pedido antes deste instante".
	 */
	public static function cutoff(): string {
		return (string) Date::toDb( Date::now()->setTime( 0, 0, 0 )->modify( '-' . self::AWAY_AFTER_DAYS . ' days' ) );
	}

	private static function applySegment( Query $q, string $segment ): void {
		$cutoff = self::cutoff();
		switch ( $segment ) {
			case 'vip':
				$q->where( 'c.orders_count', '>=', 10 );
				break;
			case 'frequent':
				$q->where( 'c.orders_count', '>=', 4 )->where( 'c.orders_count', '<=', 9 );
				break;
			case 'new':
				$q->where( 'c.orders_count', 1 )->where( 'c.first_order_at', '>=', $cutoff );
				break;
			case 'away':
				$q->where( 'c.last_order_at', '<', $cutoff );
				break;
		}
	}

	private static function date( string $value ): ?string {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return ( $d && $d->format( 'Y-m-d' ) === $value ) ? $value : null;
	}
}
