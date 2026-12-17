<?php
/**
 * Métricas de vendas da loja (Início e, no PRO, Relatórios).
 *
 * "Venda válida" (base de todo faturamento):
 *  - pedido não excluído e não juntado a outro;
 *  - etapa que não é de cancelamento;
 *  - pagamento que não falhou nem foi estornado;
 *  - não é pagamento online ainda aguardando (Pix/cartão com prazo).
 * Pagamento na entrega conta mesmo sem ninguém marcar "pago".
 *
 * Datas: intervalos [início, fim) no fuso da loja, convertidos para UTC (o
 * banco guarda em UTC). Agrupamentos por hora/dia usam o deslocamento atual
 * da loja. Valores em centavos.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Analytics;

use DropeDelivery\Database\DB;
use DropeDelivery\Database\Query;
use DropeDelivery\Orders\PaymentMethods;

defined( 'ABSPATH' ) || exit;

class StoreAnalytics {

	// ── Base ────────────────────────────────────────────────────────────────

	public static function utc( ?\DateTimeInterface $date ): ?string {
		if ( null === $date ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $date->getTimestamp() );
	}

	/** Deslocamento do fuso da loja para o MySQL: "-03:00". */
	public static function offset(): string {
		$seconds = wp_timezone()->getOffset( new \DateTimeImmutable( 'now' ) );
		$sign    = $seconds < 0 ? '-' : '+';
		$seconds = abs( $seconds );
		return sprintf( '%s%02d:%02d', $sign, intdiv( $seconds, 3600 ), intdiv( $seconds % 3600, 60 ) );
	}

	/** Expressão SQL da data/hora local de o.created_at. */
	protected function local( string $column = 'o.created_at' ): string {
		return "CONVERT_TZ({$column}, '+00:00', '" . self::offset() . "')";
	}

	/** Pedidos (não excluídos, não juntados) no intervalo. */
	public function orders( ?\DateTimeInterface $from = null, ?\DateTimeInterface $to = null ): Query {
		$q = DB::query( 'orders', 'o' )->whereNull( 'o.deleted_at' )->whereNull( 'o.merged_into_id' );
		if ( $from ) {
			$q->where( 'o.created_at', '>=', self::utc( $from ) );
		}
		if ( $to ) {
			$q->where( 'o.created_at', '<', self::utc( $to ) );
		}
		return $q;
	}

	/** Vendas válidas no intervalo. */
	public function sales( ?\DateTimeInterface $from = null, ?\DateTimeInterface $to = null ): Query {
		return $this->orders( $from, $to )
			->leftJoin( 'order_statuses', 'st', 'st.id', '=', 'o.status_id' )
			->whereRaw( '(st.is_cancellation IS NULL OR st.is_cancellation = 0)' )
			// Pagamento online que venceu nunca foi venda (o cliente desistiu de pagar).
			->whereNotIn( 'o.payment_status', array( 'failed', 'refunded', 'expired' ) )
			->whereRaw( 'NOT (o.payment_status = ? AND o.payment_expires_at IS NOT NULL)', array( 'pending' ) );
	}

	public static function growth( $current, $previous ): ?float {
		$current  = (float) $current;
		$previous = (float) $previous;
		if ( $previous <= 0 ) {
			return $current > 0 ? null : 0.0;
		}
		return round( ( $current - $previous ) / $previous * 100, 1 );
	}

	// ── Totais ──────────────────────────────────────────────────────────────

	/** @return array{revenue:int, orders:int, avg_ticket:int, customers:int, delivery_fees:int, discounts:int} */
	public function totals( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		$row = $this->sales( $from, $to )
			->selectRaw( 'COUNT(*) AS orders' )
			->selectRaw( 'COALESCE(SUM(o.total), 0) AS revenue' )
			->selectRaw( 'COALESCE(SUM(o.delivery_fee), 0) AS delivery_fees' )
			// discount = cupom + desconto do caixa + saldo usado (o cupom já está dentro: não somar coupon_discount de novo).
			->selectRaw( 'COALESCE(SUM(o.discount), 0) AS discounts' )
			->selectRaw( "COUNT(DISTINCT NULLIF(o.customer_phone_key, '')) AS customers" )
			->first();

		$orders  = (int) ( $row['orders'] ?? 0 );
		$revenue = (int) ( $row['revenue'] ?? 0 );

		return array(
			'revenue'       => $revenue,
			'orders'        => $orders,
			'avg_ticket'    => $orders > 0 ? (int) round( $revenue / $orders ) : 0,
			'customers'     => (int) ( $row['customers'] ?? 0 ),
			'delivery_fees' => (int) ( $row['delivery_fees'] ?? 0 ),
			'discounts'     => (int) ( $row['discounts'] ?? 0 ),
		);
	}

	public function cancellations( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		$row = $this->orders( $from, $to )
			->leftJoin( 'order_statuses', 'st', 'st.id', '=', 'o.status_id' )
			// Pix online que venceu não é cancelamento da loja.
			->whereRaw( '(o.payment_expires_at IS NULL OR o.payment_status NOT IN (?, ?, ?))', array( 'pending', 'failed', 'expired' ) )
			->selectRaw( 'COUNT(*) AS total' )
			->selectRaw( 'SUM(CASE WHEN st.is_cancellation = 1 THEN 1 ELSE 0 END) AS cancelled' )
			->selectRaw( 'COALESCE(SUM(CASE WHEN st.is_cancellation = 1 THEN o.total ELSE 0 END), 0) AS lost' )
			->first();

		$total     = (int) ( $row['total'] ?? 0 );
		$cancelled = (int) ( $row['cancelled'] ?? 0 );

		return array(
			'count' => $cancelled,
			'lost'  => (int) ( $row['lost'] ?? 0 ),
			'rate'  => $total > 0 ? round( $cancelled / $total * 100, 1 ) : 0.0,
		);
	}

	// ── Séries ──────────────────────────────────────────────────────────────

	/** @return list<array{date:string, revenue:int, orders:int}> */
	public function daily( \DateTimeImmutable $from, \DateTimeImmutable $to ): array {
		$rows = $this->sales( $from, $to )
			->selectRaw( 'DATE(' . $this->local() . ') AS d, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue' )
			->groupByRaw( 'd' )
			->get();

		$byDay = array();
		foreach ( $rows as $r ) {
			$byDay[ (string) $r['d'] ] = $r;
		}

		$out = array();
		for ( $day = $from->setTime( 0, 0 ); $day < $to; $day = $day->modify( '+1 day' ) ) {
			$key   = $day->format( 'Y-m-d' );
			$out[] = array(
				'date'    => $key,
				'revenue' => (int) ( $byDay[ $key ]['revenue'] ?? 0 ),
				'orders'  => (int) ( $byDay[ $key ]['orders'] ?? 0 ),
			);
		}
		return $out;
	}

	/** @return array<int, array{revenue:int, orders:int}> */
	public function hourly( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		$rows = $this->sales( $from, $to )
			->selectRaw( 'HOUR(' . $this->local() . ') AS h, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue' )
			->groupByRaw( 'h' )
			->get();

		$out = array_fill( 0, 24, array( 'revenue' => 0, 'orders' => 0 ) );
		foreach ( $rows as $r ) {
			$out[ (int) $r['h'] ] = array(
				'revenue' => (int) $r['revenue'],
				'orders'  => (int) $r['orders'],
			);
		}
		return $out;
	}

	/** Dia da semana (0 = segunda) × hora: quantidade de pedidos. */
	public function heatmap( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		$rows = $this->sales( $from, $to )
			->selectRaw( 'WEEKDAY(' . $this->local() . ') AS wd, HOUR(' . $this->local() . ') AS h, COUNT(*) AS c' )
			->groupByRaw( 'wd, h' )
			->get();

		$matrix = array_fill( 0, 7, array_fill( 0, 24, 0 ) );
		foreach ( $rows as $r ) {
			$matrix[ (int) $r['wd'] ][ (int) $r['h'] ] = (int) $r['c'];
		}
		return $matrix;
	}

	/**
	 * "Dia típico": média acumulada por hora dos últimos N dias iguais ao de hoje.
	 *
	 * @return array{cumulative:list<int>, total:int, samples:int}
	 */
	public function typicalDay( \DateTimeImmutable $date, int $weeks = 4 ): array {
		$sums  = array_fill( 0, 24, 0 );
		$dates = array();
		for ( $w = 1; $w <= $weeks; $w++ ) {
			$dates[] = $date->modify( "-{$w} weeks" )->format( 'Y-m-d' );
		}

		$local = $this->local();
		$rows  = $this->sales( $date->modify( "-{$weeks} weeks" )->setTime( 0, 0 ), $date->setTime( 0, 0 ) )
			->whereRaw( "DATE({$local}) IN (" . implode( ',', array_fill( 0, count( $dates ), '?' ) ) . ')', $dates )
			->selectRaw( "DATE({$local}) AS d, HOUR({$local}) AS h, COALESCE(SUM(o.total), 0) AS revenue" )
			->groupByRaw( 'd, h' )
			->get();

		$days = array();
		foreach ( $rows as $r ) {
			$sums[ (int) $r['h'] ] += (int) $r['revenue'];
			$days[ (string) $r['d'] ] = true;
		}
		$samples = count( $days );

		$cumulative = array();
		$acc        = 0;
		for ( $h = 0; $h < 24; $h++ ) {
			$acc         += $samples > 0 ? $sums[ $h ] / $samples : 0;
			$cumulative[] = (int) round( $acc );
		}

		return array(
			'cumulative' => $cumulative,
			'total'      => (int) round( $acc ),
			'samples'    => $samples,
		);
	}

	// ── Produtos ────────────────────────────────────────────────────────────

	public function topProducts( \DateTimeInterface $from, \DateTimeInterface $to, int $limit = 10 ): array {
		$rows = $this->sales( $from, $to )
			->join( 'order_items', 'oi', 'oi.order_id', '=', 'o.id' )
			->leftJoin( 'products', 'p', 'p.id', '=', 'oi.product_id' )
			->where( 'oi.is_extra_fee', 0 )
			->selectRaw( 'MAX(oi.product_id) AS product_id, oi.product_name AS name, MAX(p.image_url) AS image' )
			->selectRaw( 'SUM(oi.quantity) AS qty, SUM(oi.total) AS revenue' )
			->groupBy( 'oi.product_name' )
			->orderByRaw( 'revenue DESC' )
			->limit( $limit )
			->get();

		$total = (int) $this->sales( $from, $to )
			->join( 'order_items', 'oi', 'oi.order_id', '=', 'o.id' )
			->where( 'oi.is_extra_fee', 0 )
			->selectRaw( 'COALESCE(SUM(oi.total), 0) AS t' )
			->first()['t'];

		return array_map(
			static fn ( $r ) => array(
				'product_id' => $r['product_id'] ? (int) $r['product_id'] : null,
				'name'       => (string) $r['name'],
				'qty'        => (int) $r['qty'],
				'revenue'    => (int) $r['revenue'],
				'share'      => $total > 0 ? round( (int) $r['revenue'] / $total * 100, 1 ) : 0.0,
				'image'      => $r['image'] ?: null,
			),
			$rows
		);
	}

	public function itemsPerOrder( \DateTimeInterface $from, \DateTimeInterface $to ): ?float {
		$row = $this->sales( $from, $to )
			->join( 'order_items', 'oi', 'oi.order_id', '=', 'o.id' )
			->where( 'oi.is_extra_fee', 0 )
			->selectRaw( 'SUM(oi.quantity) AS qty, COUNT(DISTINCT o.id) AS orders' )
			->first();
		return ( $row && (int) $row['orders'] > 0 ) ? round( (int) $row['qty'] / (int) $row['orders'], 1 ) : null;
	}

	public function categories( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		$rows = $this->sales( $from, $to )
			->join( 'order_items', 'oi', 'oi.order_id', '=', 'o.id' )
			->leftJoin( 'products', 'p', 'p.id', '=', 'oi.product_id' )
			->leftJoin( 'categories', 'c', 'c.id', '=', 'p.category_id' )
			->where( 'oi.is_extra_fee', 0 )
			->selectRaw( "COALESCE(c.name, 'Sem categoria') AS category, SUM(oi.quantity) AS qty, SUM(oi.total) AS revenue" )
			->groupByRaw( 'category' )
			->orderByRaw( 'revenue DESC' )
			->get();

		return array_map(
			static fn ( $r ) => array(
				'category' => (string) $r['category'],
				'qty'      => (int) $r['qty'],
				'revenue'  => (int) $r['revenue'],
			),
			$rows
		);
	}

	/** Produtos disponíveis que não venderam nada nos últimos $days dias. */
	public function stagnantProducts( int $days = 30, int $limit = 6 ): array {
		$since = new \DateTimeImmutable( "-{$days} days" );
		$sold  = $this->sales( $since, null )
			->join( 'order_items', 'oi', 'oi.order_id', '=', 'o.id' )
			->whereNotNull( 'oi.product_id' )
			->selectRaw( 'DISTINCT oi.product_id AS pid' )
			->get();
		$sold = array_column( $sold, 'pid' );

		$base = DB::query( 'products' )
			->whereNull( 'deleted_at' )
			->where( 'is_available', 1 )
			->where( 'created_at', '<', self::utc( $since ) );
		if ( ! empty( $sold ) ) {
			$base->whereNotIn( 'id', array_map( 'intval', $sold ) );
		}

		return array(
			'count' => ( clone $base )->count(),
			'items' => array_map(
				static fn ( $p ) => array(
					'id'    => (int) $p['id'],
					'name'  => (string) $p['name'],
					'image' => $p['image_url'] ?: null,
				),
				( clone $base )->select( 'id', 'name', 'image_url' )->orderBy( 'name' )->limit( $limit )->get()
			),
		);
	}

	public function catalogHealth(): array {
		$row = DB::query( 'products' )
			->whereNull( 'deleted_at' )
			->selectRaw( 'COUNT(*) AS total' )
			->selectRaw( 'SUM(CASE WHEN is_available = 1 THEN 1 ELSE 0 END) AS available' )
			->selectRaw( "SUM(CASE WHEN is_available = 1 AND (image_url IS NULL OR image_url = '') THEN 1 ELSE 0 END) AS no_image" )
			->selectRaw( "SUM(CASE WHEN is_available = 1 AND (description IS NULL OR description = '') THEN 1 ELSE 0 END) AS no_description" )
			->first();

		return array(
			'total'          => (int) ( $row['total'] ?? 0 ),
			'available'      => (int) ( $row['available'] ?? 0 ),
			'no_image'       => (int) ( $row['no_image'] ?? 0 ),
			'no_description' => (int) ( $row['no_description'] ?? 0 ),
		);
	}

	// ── Canais e pagamentos ─────────────────────────────────────────────────

	public function byType( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		return $this->groupedTotals( $from, $to, "COALESCE(NULLIF(o.order_type, ''), 'delivery')" );
	}

	/** Vendas por forma de pagamento; cada linha leva o nome (PaymentMethods::label, com as formas de extensões). */
	public function byPayment( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		return array_map(
			static fn ( array $row ): array => $row + array( 'label' => 'other' === $row['key'] ? 'Não informado' : PaymentMethods::label( $row['key'] ) ),
			$this->groupedTotals( $from, $to, "COALESCE(NULLIF(o.payment_method, ''), 'other')" )
		);
	}

	public function bySource( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		return $this->groupedTotals( $from, $to, "COALESCE(NULLIF(o.source, ''), 'online')" );
	}

	private function groupedTotals( \DateTimeInterface $from, \DateTimeInterface $to, string $expr ): array {
		$rows = $this->sales( $from, $to )
			->selectRaw( "{$expr} AS k, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue" )
			->groupByRaw( 'k' )
			->orderByRaw( 'revenue DESC' )
			->get();

		return array_map(
			static fn ( $r ) => array(
				'key'     => (string) $r['k'],
				'orders'  => (int) $r['orders'],
				'revenue' => (int) $r['revenue'],
			),
			$rows
		);
	}

	// ── Clientes ────────────────────────────────────────────────────────────

	/** Clientes do período: total, novos, recorrentes e os que mais gastaram. */
	public function customers( \DateTimeInterface $from, \DateTimeInterface $to, int $top = 8 ): array {
		$rows = $this->sales( $from, $to )
			->where( 'o.customer_phone_key', '!=', '' )
			->selectRaw( 'o.customer_phone_key AS phone, COUNT(*) AS period_orders, COALESCE(SUM(o.total), 0) AS period_spent, MAX(o.customer_name) AS name, MAX(o.customer_phone) AS phone_full' )
			->groupBy( 'o.customer_phone_key' )
			->orderByRaw( 'period_spent DESC' )
			->get();

		$phones = array_map( static fn ( $r ) => (string) $r['phone'], $rows );
		$before = array();
		if ( ! empty( $phones ) ) {
			$before = array_flip(
				array_map(
					static fn ( $r ) => (string) $r['phone'],
					$this->sales( null, $from )
						->whereIn( 'o.customer_phone_key', $phones )
						->selectRaw( 'DISTINCT o.customer_phone_key AS phone' )
						->get()
				)
			);
		}

		$new       = 0;
		$returning = 0;
		foreach ( $phones as $phone ) {
			if ( isset( $before[ $phone ] ) ) {
				++$returning;
			} else {
				++$new;
			}
		}

		$repeat = 0;
		foreach ( $rows as $r ) {
			if ( (int) $r['period_orders'] >= 2 || isset( $before[ (string) $r['phone'] ] ) ) {
				++$repeat;
			}
		}

		return array(
			'total'       => count( $rows ),
			'new'         => $new,
			'returning'   => $returning,
			'repeat_rate' => count( $rows ) > 0 ? round( $repeat / count( $rows ) * 100, 1 ) : 0.0,
			'top'         => array_map(
				static fn ( $r ) => array(
					'name'   => (string) ( $r['name'] ?: 'Cliente' ),
					'phone'  => (string) $r['phone_full'],
					'orders' => (int) $r['period_orders'],
					'spent'  => (int) $r['period_spent'],
				),
				array_slice( $rows, 0, $top )
			),
		);
	}

	/** Clientes com 2+ pedidos que sumiram há mais de $days dias. */
	public function inactiveCustomers( int $days = 30 ): array {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$table  = DB::table( 'customers' );
		$row    = DB::wpdb()->get_row(
			DB::wpdb()->prepare(
				"SELECT COUNT(*) AS customers, COALESCE(AVG(total_spent / NULLIF(orders_count, 0)), 0) AS avg_ticket FROM `{$table}` WHERE orders_count >= 2 AND last_order_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			),
			ARRAY_A
		);
		return array(
			'count'      => (int) ( $row['customers'] ?? 0 ),
			'avg_ticket' => (int) round( (float) ( $row['avg_ticket'] ?? 0 ) ),
		);
	}

	// ── Operação ────────────────────────────────────────────────────────────

	/**
	 * Minutos médios entre o pedido entrar na loja (pago, se online) e a etapa final (entregue/retirado).
	 * Fora de 1 a 360 minutos é descartado (pedido esquecido aberto), como nos Relatórios do PRO.
	 */
	public function prepMinutes( \DateTimeInterface $from, \DateTimeInterface $to ): ?int {
		$h       = DB::table( 'order_status_history' );
		$minutes = "TIMESTAMPDIFF(MINUTE, COALESCE(o.released_at, o.created_at), (SELECT MIN(h.created_at) FROM `{$h}` h WHERE h.order_id = o.id AND h.status_id = o.status_id))";
		$row     = $this->orders( $from, $to )
			->join( 'order_statuses', 's', 's.id', '=', 'o.status_id' )
			->where( 's.is_terminal', 1 )
			->where( 's.is_cancellation', 0 )
			->selectRaw( "AVG(CASE WHEN {$minutes} BETWEEN 1 AND 360 THEN {$minutes} END) AS m" )
			->first();
		$minutes = $row['m'] ?? null;
		return null === $minutes ? null : (int) round( (float) $minutes );
	}

	/** Quadro ao vivo: pedidos em andamento por etapa e o mais antigo. */
	public function liveBoard(): array {
		$since = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
		// status_id IN (etapas abertas): com só a junção, num dia de muitos pedidos o MariaDB
		// lia a tabela inteira (ver LiveStatus::activeOrders).
		$open = \DropeDelivery\Store\LiveStatus::openStatusIds() ?: array( 0 );

		$base = fn () => DB::query( 'orders', 'o' )
			->join( 'order_statuses', 'st', 'st.id', '=', 'o.status_id' )
			->whereIn( 'o.status_id', $open )
			->whereNull( 'o.deleted_at' )
			->whereNull( 'o.merged_into_id' )
			->where( 'o.created_at', '>=', $since )
			->where( 'st.is_terminal', 0 )
			->where( 'st.is_cancellation', 0 )
			->whereRaw( 'NOT (o.payment_status = ? AND o.payment_expires_at IS NOT NULL)', array( 'pending' ) );

		$rows = $base()
			->selectRaw( 'st.name AS name, st.color AS color, st.sort_order AS sort, COUNT(*) AS total' )
			->groupBy( 'st.id' )
			->orderByRaw( 'sort ASC' )
			->get();

		$oldest = $base()
			->whereRaw( '(o.scheduled_for IS NULL OR o.released_at IS NOT NULL)' )
			->select( 'o.id', 'o.order_number', 'o.customer_name', 'o.created_at' )
			->orderBy( 'o.created_at', 'asc' )
			->first();

		$total = 0;
		$by    = array();
		foreach ( $rows as $r ) {
			$total += (int) $r['total'];
			$by[]   = array(
				'name'  => (string) $r['name'],
				'color' => (string) $r['color'],
				'count' => (int) $r['total'],
			);
		}

		return array(
			'total'     => $total,
			'by_status' => $by,
			'oldest'    => $oldest ? array(
				'id'           => (int) $oldest['id'],
				'order_number' => (int) $oldest['order_number'],
				'customer'     => $oldest['customer_name'] ?: null,
				'minutes'      => max( 0, (int) floor( ( time() - strtotime( $oldest['created_at'] . ' UTC' ) ) / 60 ) ),
			) : null,
		);
	}

	public function recentOrders( int $limit = 6 ): array {
		$rows = DB::query( 'orders', 'o' )
			->leftJoin( 'order_statuses', 'st', 'st.id', '=', 'o.status_id' )
			->whereNull( 'o.deleted_at' )
			->whereNull( 'o.merged_into_id' )
			->whereRaw( 'NOT (o.payment_status = ? AND o.payment_expires_at IS NOT NULL)', array( 'pending' ) )
			->select( 'o.id', 'o.order_number', 'o.customer_name', 'o.total', 'o.order_type', 'o.payment_method', 'o.created_at', 'st.name AS status_name', 'st.color AS status_color' )
			->orderBy( 'o.created_at', 'desc' )
			->limit( $limit )
			->get();

		return array_map(
			static fn ( $r ) => array(
				'id'             => (int) $r['id'],
				'order_number'   => (int) $r['order_number'],
				'customer_name'  => $r['customer_name'] ?: null,
				'total'          => (int) $r['total'],
				'order_type'     => $r['order_type'] ?: null,
				'payment_method' => $r['payment_method'] ?: null,
				'created_at'     => gmdate( 'c', (int) strtotime( $r['created_at'] . ' UTC' ) ),
				'status'         => array(
					'name'  => (string) ( $r['status_name'] ?? 'Novo' ),
					'color' => (string) ( $r['status_color'] ?? '#6B7280' ),
				),
			),
			$rows
		);
	}

	/** Avaliações (addon). Sem o addon: tudo zerado. */
	public function reviews(): array {
		/**
		 * Resumo das avaliações (o addon de Avaliações preenche).
		 *
		 * @param array $summary { total, avg, distribution }
		 */
		return (array) apply_filters(
			'drope_delivery_reviews_summary',
			array(
				'total'        => 0,
				'avg'          => null,
				'distribution' => array(
					'5' => 0,
					'4' => 0,
					'3' => 0,
					'2' => 0,
					'1' => 0,
				),
			)
		);
	}

	// ── Histórico do Início ─────────────────────────────────────────────────

	public function history(): array {
		$tz    = wp_timezone();
		$now   = new \DateTimeImmutable( 'now', $tz );
		$today = $now->setTime( 0, 0 );
		$tom   = $today->modify( '+1 day' );

		$from30 = $today->modify( '-29 days' );
		$from60 = $today->modify( '-59 days' );

		$daily     = $this->daily( $from30, $tom );
		$prevDaily = $this->daily( $from60, $from30 );

		$monthStart     = $today->modify( 'first day of this month' );
		$prevMonthStart = $monthStart->modify( '-1 month' );
		$monthDaily     = $monthStart < $today ? $this->daily( $monthStart, $today ) : array();
		$prevSameEnd    = $prevMonthStart->modify( '+' . ( min( (int) $now->format( 'j' ), (int) $prevMonthStart->format( 't' ) ) - 1 ) . ' days' )->setTime( (int) $now->format( 'G' ), (int) $now->format( 'i' ) );

		$avg28   = (int) round( $this->totals( $today->modify( '-28 days' ), $today )['revenue'] / 28 );
		$todayT  = $this->totals( $today, $tom );
		$revBef  = array_sum( array_column( $monthDaily, 'revenue' ) );
		$ordBef  = array_sum( array_column( $monthDaily, 'orders' ) );
		$dim     = (int) $now->format( 't' );
		$day     = (int) $now->format( 'j' );
		$daysLft = $dim - $day;
		$prevSm  = $this->totals( $prevMonthStart, $prevSameEnd )['revenue'];

		$top     = $this->topProducts( $from30, $tom, 8 );
		$prevTop = array();
		foreach ( $this->topProducts( $from60, $from30, 40 ) as $p ) {
			$prevTop[ $p['name'] ] = $p;
		}
		foreach ( $top as $k => $p ) {
			$prev                    = $prevTop[ $p['name'] ] ?? null;
			$top[ $k ]['prev_qty']   = $prev['qty'] ?? 0;
			$top[ $k ]['qty_growth'] = $prev ? self::growth( $p['qty'], $prev['qty'] ) : null;
		}

		$months = array( 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro' );

		return array(
			'generated_at'    => $now->format( DATE_ATOM ),
			'daily'           => $daily,
			'prev_daily'      => array_column( $prevDaily, 'revenue' ),
			'last30'          => $this->totals( $from30, $tom ),
			'prev30'          => $this->totals( $from60, $from30 ),
			'month'           => array(
				'start'              => $monthStart->format( 'Y-m-d' ),
				'revenue'            => $revBef + $todayT['revenue'],
				'orders'             => $ordBef + $todayT['orders'],
				'revenue_before'     => $revBef,
				'best_previous_day'  => $monthDaily ? max( array_column( $monthDaily, 'revenue' ) ) : 0,
				'days_with_sales'    => count( array_filter( $monthDaily, static fn ( $d ) => $d['revenue'] > 0 ) ),
				'prev_total'         => $this->totals( $prevMonthStart, $monthStart )['revenue'],
				'prev_same'          => $prevSm,
				'prev_name'          => $months[ (int) $prevMonthStart->format( 'n' ) - 1 ],
				'avg_daily_28'       => $avg28,
				'days_in_month'      => $dim,
				'day'                => $day,
				'days_left'          => $daysLft,
				'projection'         => $revBef + $todayT['revenue'] + $avg28 * $daysLft,
				'growth_same_period' => self::growth( $revBef + $todayT['revenue'], $prevSm ),
			),
			'heatmap'         => $this->heatmap( $today->modify( '-8 weeks' ), $tom ),
			'heatmap_weeks'   => 8,
			'top'             => $top,
			'stagnant'        => $this->stagnantProducts( 30, 6 ),
			'categories'      => array_slice( $this->categories( $from30, $tom ), 0, 8 ),
			'customers'       => $this->customers( $monthStart, $tom, 5 ),
			'inactive'        => $this->inactiveCustomers( 30 ),
			'by_type'         => $this->byType( $from30, $tom ),
			'by_payment'      => $this->byPayment( $from30, $tom ),
			'reviews'         => $this->reviews(),
			'cancel30'        => $this->cancellations( $from30, $tom ),
			'prep30'          => $this->prepMinutes( $from30, $tom ),
			'items_per_order' => $this->itemsPerOrder( $from30, $tom ),
		);
	}
}
