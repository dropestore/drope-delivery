<?php
/**
 * Pedidos no painel do lojista (leitura): gestor de pedidos, histórico e
 * detalhes, no formato que as telas do SaaS esperam (Owner/Orders/*).
 *
 * Usa só a API pública do motor (Orders::formatMany, Statuses, Orders::events)
 * e acrescenta o que é do painel: quem lançou o pedido, quem mudou cada etapa,
 * histórico de alterações, posição do pedido entre os do cliente ("12º pedido"),
 * mesa e entregador (PRO). Tudo em lote: nenhuma consulta por pedido.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Catalog\Menu;
use DropeDelivery\Core\Capabilities;
use DropeDelivery\Core\Modules;
use DropeDelivery\Database\DB;
use DropeDelivery\Database\Query;
use DropeDelivery\Delivery\Fees;
use DropeDelivery\Delivery\Zones;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Str;

defined( 'ABSPATH' ) || exit;

final class PanelOrders {

	/** Gestor: pedidos em aberto destes últimos dias (o esquecido continua no histórico). */
	public const OPEN_DAYS  = 7;
	public const OPEN_LIMIT = 300;

	/** Gestor: encerrados recentes (entregues e cancelados), para os filtros por etapa. */
	public const CLOSED_HOURS = 24;
	public const CLOSED_LIMIT = 100;

	/** Agendados esperando a hora (aba "Agendados"): o mesmo prazo do SaaS. */
	public const SCHEDULE_LOOKBACK_DAYS = 2;
	public const SCHEDULED_LIMIT        = 100;

	public const HISTORY_PER_PAGE = 25;

	/** Situações de pagamento que não contam no histórico do cliente. */
	private const INVALID_PAYMENTS = array( 'failed', 'expired' );

	/** @var array<int, array|null> mesas já lidas nesta requisição */
	private static array $tables = array();

	// ── Consultas ───────────────────────────────────────────────────────────

	/** Pedidos que aparecem no painel: nem excluídos nem juntados a outro. */
	public static function visible(): Query {
		return DB::query( 'orders' )->whereNull( 'deleted_at' )->whereNull( 'merged_into_id' );
	}

	/** Sem os que esperam o pagamento online (entram no gestor depois de pagos). */
	private static function withoutAwaitingPayment( Query $q ): Query {
		return $q->whereRaw( 'NOT (payment_status = ? AND payment_expires_at IS NOT NULL)', array( OrderService::PAYMENT_PENDING ) );
	}

	/**
	 * Linhas do gestor: os pedidos em aberto (etapas fora de Statuses::closedIds())
	 * mais os encerrados recentes, do mais novo para o mais antigo.
	 */
	public static function managerRows(): array {
		$closed = Statuses::closedIds();
		$now    = time();

		$rows = self::openQuery( $now )->orderBy( 'created_at', 'desc' )->orderBy( 'id', 'desc' )->limit( self::OPEN_LIMIT )->get();

		if ( ! empty( $closed ) ) {
			$recent = self::withoutAwaitingPayment( self::visible() )
				->where( 'created_at', '>=', gmdate( 'Y-m-d H:i:s', $now - self::CLOSED_HOURS * HOUR_IN_SECONDS ) )
				->whereIn( 'status_id', $closed )
				->orderBy( 'created_at', 'desc' )
				->orderBy( 'id', 'desc' )
				->limit( self::CLOSED_LIMIT )
				->get();
			$rows = array_merge( $rows, $recent );
			usort(
				$rows,
				static fn ( array $a, array $b ): int => strcmp( (string) $b['created_at'], (string) $a['created_at'] ) ?: ( (int) $b['id'] <=> (int) $a['id'] )
			);
		}

		return $rows;
	}

	/** Em aberto na janela do gestor (OPEN_DAYS), sem os que esperam o pagamento online. */
	private static function openQuery( int $now ): Query {
		$closed = Statuses::closedIds();
		$open   = self::withoutAwaitingPayment( self::visible() )
			->where( 'created_at', '>=', gmdate( 'Y-m-d H:i:s', $now - self::OPEN_DAYS * DAY_IN_SECONDS ) );
		if ( ! empty( $closed ) ) {
			$open->whereNotIn( 'status_id', $closed );
		}
		return $open;
	}

	/**
	 * Quantos pedidos estão em aberto de verdade. A lista do gestor leva só os
	 * OPEN_LIMIT mais novos: numa rajada maior que isso, a tela avisa quantos
	 * ficaram de fora (os mais antigos). Conta no banco só quando a lista encheu.
	 *
	 * @param list<array> $rows o que managerRows() devolveu
	 */
	public static function openTotal( array $rows ): int {
		$closed = array_map( 'intval', Statuses::closedIds() );
		$shown  = 0;
		foreach ( $rows as $row ) {
			if ( ! in_array( (int) $row['status_id'], $closed, true ) ) {
				++$shown;
			}
		}
		return $shown < self::OPEN_LIMIT ? $shown : max( $shown, self::openQuery( time() )->count() );
	}

	/**
	 * Agendados que ainda esperam a hora de ir para a cozinha (PRO). O esquecido
	 * (horário passou há mais de 2 dias) volta para a lista normal.
	 */
	public static function scheduledRows(): array {
		if ( ! Modules::active( 'scheduling' ) ) {
			return array();
		}
		$q = self::withoutAwaitingPayment( self::visible() )
			->whereNotNull( 'scheduled_for' )
			->whereNull( 'released_at' )
			->where( 'scheduled_for', '>=', gmdate( 'Y-m-d H:i:s', time() - self::SCHEDULE_LOOKBACK_DAYS * DAY_IN_SECONDS ) );
		$closed = Statuses::closedIds();
		if ( ! empty( $closed ) ) {
			$q->whereNotIn( 'status_id', $closed );
		}
		return $q->orderBy( 'scheduled_for' )->limit( self::SCHEDULED_LIMIT )->get();
	}

	/**
	 * Histórico com filtros, 25 por página (formato de paginação do Laravel).
	 *
	 * @param array $filters {status_id, order_type, payment_method, payment_status, date_from, date_to, search}
	 */
	public static function history( array $filters, int $page ): array {
		$q = self::visible();

		if ( ! empty( $filters['status_id'] ) ) {
			$q->where( 'status_id', (int) $filters['status_id'] );
		}
		if ( ! empty( $filters['order_type'] ) ) {
			$q->where( 'order_type', (string) $filters['order_type'] );
		}
		if ( ! empty( $filters['payment_method'] ) ) {
			$q->where( 'payment_method', (string) $filters['payment_method'] );
		}
		if ( ! empty( $filters['payment_status'] ) ) {
			$q->where( 'payment_status', (string) $filters['payment_status'] );
		}

		// Período no fuso da loja (um lado só também vale).
		$from = (string) ( $filters['date_from'] ?? '' );
		$to   = (string) ( $filters['date_to'] ?? '' );
		if ( '' !== $from || '' !== $to ) {
			[ $start, $end ] = Date::rangeUtc( '' !== $from ? $from : $to, '' !== $to ? $to : $from );
			if ( '' !== $from ) {
				$q->where( 'created_at', '>=', $start );
			}
			if ( '' !== $to ) {
				$q->where( 'created_at', '<=', $end );
			}
		}

		$search = trim( (string) ( $filters['search'] ?? '' ) );
		if ( '' !== $search ) {
			self::applySearch( $q, $search );
		}

		$q->orderBy( 'created_at', 'desc' )->orderBy( 'id', 'desc' );

		$paginator          = $q->paginate( self::HISTORY_PER_PAGE, $page );
		$paginator['data']  = self::forList( $paginator['data'] );
		$paginator['links'] = array();

		return $paginator;
	}

	/** Busca por número do pedido, nome ou telefone do cliente. */
	private static function applySearch( Query $q, string $search ): void {
		$term   = mb_substr( $search, 0, 80 );
		$digits = Str::digits( $term );
		$number = ltrim( $term, '#' );

		$q->where(
			static function ( Query $w ) use ( $term, $digits, $number ): void {
				if ( '' !== $number && ctype_digit( $number ) && strlen( $number ) <= 9 ) {
					$w->where( 'order_number', (int) $number );
				}
				$w->whereLike( 'customer_name', $term, true );
				if ( strlen( $digits ) >= 4 ) {
					$w->whereLike( 'customer_phone', $digits, true );
				}
			}
		);
	}

	// ── Formatos ────────────────────────────────────────────────────────────

	/**
	 * Pedidos para listas (cartões do gestor, histórico): pedido formatado do
	 * motor + quem lançou, nº do pedido do cliente, mesa e itens separados das taxas.
	 *
	 * @param list<array> $rows linhas da tabela orders
	 */
	public static function forList( array $rows ): array {
		if ( empty( $rows ) ) {
			return array();
		}
		$orders  = Orders::formatMany( $rows, true, false );
		$users   = self::users( array_map( static fn ( array $r ) => $r['created_by'] ?? null, $rows ) );
		$numbers = self::customerOrderNumbers( $rows );

		return array_map(
			static fn ( array $order ): array => self::decorate( $order, $users, $numbers ),
			$orders
		);
	}

	/**
	 * Um pedido com tudo para o painel de detalhes: histórico de etapas com o
	 * nome de quem mudou, histórico de alterações, cliente e entregador.
	 */
	public static function detail( array $row ): array {
		$order  = Orders::format( $row, true, true );
		$events = Orders::events( (int) $row['id'] );

		$userIds = array( $row['created_by'] ?? null );
		foreach ( $order['status_history'] ?? array() as $h ) {
			$userIds[] = $h['changed_by'] ?? null;
		}
		foreach ( $events as $e ) {
			$userIds[] = $e['user_id'] ?? null;
		}
		$users = self::users( $userIds );

		$order = self::decorate( $order, $users, self::customerOrderNumbers( array( $row ) ) );

		$order['status_history'] = array_map(
			static function ( array $h ) use ( $users ): array {
				$uid             = $h['changed_by'] ?? null;
				$h['changed_by'] = null !== $uid && isset( $users[ (int) $uid ] ) ? array( 'name' => $users[ (int) $uid ]['name'] ) : null;
				return $h;
			},
			$order['status_history'] ?? array()
		);

		$order['edit_history'] = array_map(
			static function ( array $e ) use ( $users ): array {
				$uid = $e['user_id'] ?? null;
				return array(
					'id'          => (int) $e['id'],
					'action'      => (string) $e['action'],
					'description' => (string) $e['description'],
					'created_at'  => $e['created_at'],
					'user'        => null !== $uid && isset( $users[ (int) $uid ] ) ? array( 'name' => $users[ (int) $uid ]['name'] ) : null,
				);
			},
			$events
		);

		$order['customer_history'] = self::customerHistory( $row );
		$order['driver']           = self::driver( $order['driver_id'] ?? null );

		return $order;
	}

	/** Uma linha do retrato de itens (impressão, cozinha, cartões), com o total da linha. */
	public static function snapshotLine( array $item ): array {
		return array(
			'order_item_id'   => (int) $item['id'],
			'product_id'      => $item['product_id'],
			'product_name'    => $item['product_name'],
			'price'           => (int) $item['price'],
			'unit_price'      => (int) $item['unit_price'],
			'quantity'        => (int) $item['quantity'],
			'pricing_kind'    => $item['pricing_kind'],
			'pack_units'      => $item['pack_units'],
			'kind_label'      => $item['kind_label'],
			'extras_snapshot' => $item['extras_snapshot'],
			'observations'    => $item['observations'],
			'subtotal'        => (int) $item['total'],
			'is_extra_fee'    => ! empty( $item['is_extra_fee'] ),
		);
	}

	/** Retrato atual dos itens de um pedido (depois de uma edição). */
	public static function snapshotFor( int $orderId ): array {
		$rows = Orders::itemsFor( array( $orderId ) )[ $orderId ] ?? array();
		return array_map(
			static fn ( array $row ): array => self::snapshotLine( Orders::formatItem( $row ) ),
			$rows
		);
	}

	/** Item no formato da lista de itens do painel (relação items do SaaS). */
	public static function panelItem( array $item ): array {
		$item['subtotal'] = (int) $item['total'];
		$item['product']  = null !== $item['product_id'] ? array(
			'id'    => (int) $item['product_id'],
			'name'  => (string) $item['product_name'],
			'image' => null,
		) : null;
		$item['extras']   = array();
		return $item;
	}

	/**
	 * @param array<int, array{id:int, name:string, role:string}> $users
	 * @param array<int, int>                                     $numbers
	 */
	private static function decorate( array $order, array $users, array $numbers ): array {
		if ( isset( $order['items'] ) && is_array( $order['items'] ) ) {
			$products = array();
			$snapshot = array();
			foreach ( $order['items'] as $item ) {
				$snapshot[] = self::snapshotLine( $item );
				if ( empty( $item['is_extra_fee'] ) ) {
					$products[] = self::panelItem( $item );
				}
			}
			// Taxas extras ficam só no retrato (a tela mostra as duas listas).
			$order['items']          = $products;
			$order['items_snapshot'] = $snapshot;
		}

		$by                             = $order['created_by_user_id'] ?? null;
		$order['created_by']            = null !== $by && isset( $users[ (int) $by ] ) ? $users[ (int) $by ] : null;
		$order['customer_order_number'] = $numbers[ (int) $order['id'] ] ?? null;
		$order['customer']              = null !== $order['customer_name'] || null !== $order['customer_phone']
			? array(
				'name'  => (string) ( $order['customer_name'] ?? '' ),
				'phone' => (string) ( $order['customer_phone'] ?? '' ),
			)
			: null;
		$order['table']                 = self::table( $order['table_id'] ?? null );

		return $order;
	}

	// ── Dados de apoio (em lote) ────────────────────────────────────────────

	/**
	 * Usuários do painel por id: {id, name, role}. O papel segue o SaaS
	 * (owner, manager, employee): a tela mostra "(funcionário)" para a equipe.
	 *
	 * @param array<int|string|null> $ids
	 * @return array<int, array{id:int, name:string, role:string}>
	 */
	public static function users( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', array_filter( $ids, 'is_numeric' ) ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$out = array();
		foreach ( get_users(
			array(
				'include' => $ids,
				'blog_id' => 0,
				'number'  => count( $ids ),
			)
		) as $user ) {
			$role = Capabilities::panelRole( $user );
			$out[ (int) $user->ID ] = array(
				'id'   => (int) $user->ID,
				'name' => '' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_login,
				'role' => in_array( $role, array( 'owner', 'manager' ), true ) ? $role : 'employee',
			);
		}
		return $out;
	}

	/**
	 * Posição de cada pedido entre os pedidos válidos do mesmo cliente
	 * (1 = primeiro pedido), numa consulta só. Sem telefone: sem número.
	 *
	 * @param list<array> $rows
	 * @return array<int, int> id do pedido => posição
	 */
	public static function customerOrderNumbers( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( '' !== (string) ( $row['customer_phone_key'] ?? '' ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		if ( empty( $ids ) ) {
			return array();
		}

		$table   = DB::table( 'orders' );
		$invalid = implode( ', ', array_map( array( DB::class, 'literal' ), self::INVALID_PAYMENTS ) );
		$sql     = "SELECT o.id, (SELECT COUNT(*) FROM `{$table}` p WHERE p.customer_phone_key = o.customer_phone_key AND p.id < o.id"
			. ' AND p.deleted_at IS NULL AND p.merged_into_id IS NULL AND p.cancelled_at IS NULL'
			. " AND p.payment_status NOT IN ({$invalid})) + 1 AS position"
			. " FROM `{$table}` o WHERE o.id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')';

		$out = array();
		foreach ( DB::select( $sql ) as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['position'];
		}
		return $out;
	}

	/**
	 * "Cliente novo" ou "12º pedido · cliente desde...": pedidos válidos do
	 * mesmo telefone antes deste.
	 *
	 * @return array{number:int, first_at:?string}|null
	 */
	public static function customerHistory( array $row ): ?array {
		$key = (string) ( $row['customer_phone_key'] ?? '' );
		if ( '' === $key ) {
			return null;
		}
		$prior = DB::query( 'orders' )
			->selectRaw( 'COUNT(*) AS total, MIN(created_at) AS first_at' )
			->where( 'customer_phone_key', $key )
			->where( 'id', '<', (int) $row['id'] )
			->whereNull( 'deleted_at' )
			->whereNull( 'merged_into_id' )
			->whereNull( 'cancelled_at' )
			->whereNotIn( 'payment_status', self::INVALID_PAYMENTS )
			->first();

		$first = ! empty( $prior['first_at'] ) ? (string) $prior['first_at'] : (string) $row['created_at'];

		return array(
			'number'   => (int) ( $prior['total'] ?? 0 ) + 1,
			'first_at' => Date::iso( $first ),
		);
	}

	/**
	 * Mesa do pedido (PRO, módulo "tables"), pelo filtro do contrato
	 * drope_delivery_table. Sem o módulo: null.
	 *
	 * @param int|string|null $tableId
	 */
	public static function table( $tableId ): ?array {
		$id = (int) $tableId;
		if ( $id <= 0 || ! Modules::active( 'tables' ) ) {
			return null;
		}
		if ( ! array_key_exists( $id, self::$tables ) ) {
			$table               = apply_filters( 'drope_delivery_table', null, $id );
			self::$tables[ $id ] = is_array( $table ) ? array(
				'id'                   => (int) ( $table['id'] ?? $id ),
				'number'               => (string) ( $table['number'] ?? $id ),
				'name'                 => isset( $table['name'] ) && '' !== (string) $table['name'] ? (string) $table['name'] : null,
				'merged_into_table_id' => ! empty( $table['merged_into_table_id'] ) ? (int) $table['merged_into_table_id'] : null,
			) : null;
		}
		return self::$tables[ $id ];
	}

	/**
	 * Entregador do pedido (PRO, módulo "drivers").
	 *
	 * @param int|string|null $driverId
	 * @return array{id:int, name:string, phone:string, status:string}|null
	 */
	public static function driver( $driverId ): ?array {
		$id = (int) $driverId;
		if ( $id <= 0 || ! Modules::active( 'drivers' ) ) {
			return null;
		}
		/**
		 * Entregador de um pedido, para o painel de detalhes (PRO).
		 *
		 * @param array|null $driver {id, name, phone, status}
		 * @param int        $driverId
		 */
		$driver = apply_filters( 'drope_delivery_panel_driver', null, $id );
		return is_array( $driver ) ? self::driverRow( $driver ) : null;
	}

	/** Entregadores para escolher no gestor (PRO). Sem o módulo: lista vazia. */
	public static function drivers(): array {
		if ( ! Modules::active( 'drivers' ) ) {
			return array();
		}
		/**
		 * Entregadores da loja para o gestor de pedidos (PRO).
		 *
		 * @param list<array{id:int, name:string, phone:string, status:string}> $drivers
		 */
		$list = apply_filters( 'drope_delivery_panel_drivers', array() );
		return array_values( array_map( array( self::class, 'driverRow' ), array_filter( (array) $list, 'is_array' ) ) );
	}

	private static function driverRow( array $d ): array {
		return array(
			'id'     => (int) ( $d['id'] ?? 0 ),
			'name'   => (string) ( $d['name'] ?? '' ),
			'phone'  => (string) ( $d['phone'] ?? '' ),
			'status' => (string) ( $d['status'] ?? 'active' ),
		);
	}

	/**
	 * Bairros/faixas com taxa para escolher no painel (mudar o tipo do pedido,
	 * PDV). Só as zonas do modo de entrega atual: no modo de taxa fixa a lista
	 * fica vazia e a taxa fixa vale para qualquer endereço.
	 *
	 * @return list<array{id:int, name:string, mode:string, bairro:?string, fee:int}>
	 */
	public static function deliveryZones(): array {
		if ( ! class_exists( Fees::class ) || ! class_exists( Zones::class ) ) {
			return array();
		}
		$mode = Fees::mode();
		if ( 'fixed' === $mode ) {
			return array();
		}
		$out = array();
		foreach ( Zones::active( $mode ) as $zone ) {
			$bairro = isset( $zone['bairro'] ) && '' !== (string) $zone['bairro'] ? (string) $zone['bairro'] : null;
			$out[]  = array(
				'id'     => (int) $zone['id'],
				'name'   => $bairro ?? (string) $zone['name'],
				'mode'   => (string) $zone['mode'],
				'bairro' => $bairro,
				'fee'    => (int) $zone['fee'],
			);
		}
		return $out;
	}

	/**
	 * Produtos à venda com os adicionais, para "Adicionar item" num pedido
	 * aberto (o preço que vale é o do servidor, Placement::priceLine).
	 */
	public static function productsForEditing(): array {
		if ( ! class_exists( Menu::class ) ) {
			return array();
		}
		$menu = Menu::get();
		$out  = array();
		foreach ( (array) ( $menu['categories'] ?? array() ) as $category ) {
			foreach ( (array) ( $category['products'] ?? array() ) as $p ) {
				if ( empty( $p['id'] ) || isset( $out[ (int) $p['id'] ] ) ) {
					continue;
				}
				$out[ (int) $p['id'] ] = array(
					'id'           => (int) $p['id'],
					'name'         => (string) $p['name'],
					'price'        => (int) $p['price'],
					'extra_groups' => self::extraGroups( (array) ( $p['extra_groups'] ?? array() ) ),
				);
			}
		}
		$out = array_values( $out );
		usort( $out, static fn ( array $a, array $b ): int => strnatcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/** Grupos de adicionais no formato das telas do painel. */
	public static function extraGroups( array $groups ): array {
		return array_values(
			array_map(
				static fn ( array $g ): array => array(
					'id'             => (int) $g['id'],
					'title'          => (string) $g['title'],
					'description'    => $g['description'] ?? null,
					'type'           => (string) ( $g['type'] ?? 'addon' ),
					'pricing_mode'   => (string) ( $g['pricing_mode'] ?? 'sum' ),
					'min_selections' => (int) ( $g['min_selections'] ?? 0 ),
					'max_selections' => (int) ( $g['max_selections'] ?? 1 ),
					'is_required'    => ! empty( $g['is_required'] ),
					'options'        => array_values(
						array_map(
							static fn ( array $o ): array => array(
								'id'           => (int) $o['id'],
								'name'         => (string) $o['name'],
								'price'        => (int) $o['price'],
								'availability' => (string) ( $o['availability'] ?? 'available' ),
							),
							array_filter( (array) ( $g['options'] ?? array() ), 'is_array' )
						)
					),
				),
				array_filter( $groups, 'is_array' )
			)
		);
	}
}
