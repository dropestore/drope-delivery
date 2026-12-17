<?php
/**
 * Importador do 2.x › andamento: importa (ou desfaz) em etapas e lotes,
 * guardando onde parou. Pode parar a qualquer hora (fim do tempo do PHP,
 * servidor reiniciado, aba fechada) e retomar: cada registro entra junto
 * com a sua linha no mapa, e quem já está no mapa é pulado.
 *
 * Quem faz andar:
 *  - a fila do núcleo (Jobs\Queue, gancho drope_delivery_job_import_2x):
 *    cada tarefa trabalha ~8 s e agenda a próxima;
 *  - a tela de importação, enquanto aberta (POST /dashboard/importar/continuar,
 *    ~6 s por chamada), para o lojista ver o andamento na hora.
 *
 * Uma trava do MySQL (GET_LOCK) garante um lote por vez. O estado fica na
 * opção drope_delivery_import_2x (sem autoload) e só é gravado com a trava.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Database\DB;
use DropeDelivery\Jobs\Queue;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class Runner {

	public const OPTION = 'drope_delivery_import_2x';
	public const JOB    = 'import_2x';

	/** O que dá para escolher na tela, na ordem em que entra. */
	public const TYPES = array( 'settings', 'menu', 'coupons', 'customers', 'orders' );

	/** Etapas de cada escolha. */
	private const STAGES = array(
		'settings'  => array( 'settings' ),
		'menu'      => array( 'categories', 'products', 'globals' ),
		'coupons'   => array( 'coupons' ),
		'customers' => array( 'customers', 'customers_table' ),
		'orders'    => array( 'orders', 'stats' ),
	);

	/** Desfazer: do mais dependente para o menos. */
	private const UNDO_STAGES = array( 'undo_orders', 'undo_customers', 'undo_coupons', 'undo_globals', 'undo_products', 'undo_groups', 'undo_categories', 'undo_zones', 'undo_settings' );

	/** Etapa → [classe, método] (fn(array &$run, float $deadline): bool terminou?). */
	private const HANDLERS = array(
		'settings'        => array( SettingsStep::class, 'run' ),
		'categories'      => array( MenuStep::class, 'categories' ),
		'products'        => array( MenuStep::class, 'products' ),
		'globals'         => array( MenuStep::class, 'globals' ),
		'coupons'         => array( CouponStep::class, 'run' ),
		'customers'       => array( CustomerStep::class, 'fromOrders' ),
		'customers_table' => array( CustomerStep::class, 'fromTable' ),
		'orders'          => array( OrderStep::class, 'run' ),
		'stats'           => array( OrderStep::class, 'stats' ),
		'undo_orders'     => array( OrderStep::class, 'undo' ),
		'undo_customers'  => array( CustomerStep::class, 'undo' ),
		'undo_coupons'    => array( CouponStep::class, 'undo' ),
		'undo_globals'    => array( MenuStep::class, 'undoGlobals' ),
		'undo_products'   => array( MenuStep::class, 'undoProducts' ),
		'undo_groups'     => array( MenuStep::class, 'undoGroups' ),
		'undo_categories' => array( MenuStep::class, 'undoCategories' ),
		'undo_zones'      => array( SettingsStep::class, 'undoZones' ),
		'undo_settings'   => array( SettingsStep::class, 'undo' ),
	);

	/** Nome de cada etapa na tela. */
	public const STAGE_LABELS = array(
		'settings'        => 'Configurações',
		'categories'      => 'Categorias',
		'products'        => 'Produtos e adicionais',
		'globals'         => 'Adicionais globais',
		'coupons'         => 'Cupons',
		'customers'       => 'Clientes',
		'customers_table' => 'Clientes',
		'orders'          => 'Pedidos antigos',
		'stats'           => 'Números dos clientes',
		'undo_orders'     => 'Apagando pedidos importados',
		'undo_customers'  => 'Apagando clientes importados',
		'undo_coupons'    => 'Apagando cupons importados',
		'undo_globals'    => 'Apagando adicionais globais',
		'undo_products'   => 'Apagando produtos importados',
		'undo_groups'     => 'Apagando adicionais',
		'undo_categories' => 'Apagando categorias importadas',
		'undo_zones'      => 'Apagando zonas de entrega',
		'undo_settings'   => 'Voltando as configurações',
	);

	/** Mapa → registro do 3.0 (para dar nome nas mensagens). */
	private const NAMES = array(
		'category'     => array( 'categories', 'name' ),
		'product'      => array( 'products', 'name' ),
		'group'        => array( 'extra_groups', 'title' ),
		'global_group' => array( 'extra_groups', 'title' ),
		'coupon'       => array( 'coupons', 'code' ),
		'customer'     => array( 'customers', 'name' ),
		'zone'         => array( 'delivery_zones', 'name' ),
	);

	/** Segundos de trabalho por tarefa da fila (curto: a fila também leva os avisos dos pedidos). */
	private const JOB_SECONDS = 8.0;

	// ── Estado ──────────────────────────────────────────────────────────────

	/** Importação atual (ou a última), ou null. */
	public static function get(): ?array {
		wp_cache_delete( self::OPTION, 'options' );
		$run = get_option( self::OPTION, null );
		return is_array( $run ) && ! empty( $run['id'] ) ? $run : null;
	}

	/** Grava o andamento (só com a trava, ou ao começar). */
	public static function save( array &$run ): void {
		$run['updated_at'] = DB::now();
		update_option( self::OPTION, $run, false );
	}

	/** Mais um registro passou pela etapa atual. */
	public static function tick( array &$run, int $count = 1 ): void {
		$stage                      = (string) ( $run['stages'][ $run['stage'] ] ?? '' );
		$run['processed'][ $stage ] = (int) ( $run['processed'][ $stage ] ?? 0 ) + $count;
	}

	/** Algo que o "Desfazer" deixou (com o motivo). */
	public static function kept( array &$run, string $note ): void {
		$run['kept'] = array_slice( array_merge( (array) ( $run['kept'] ?? array() ), array( $note ) ), 0, 200 );
	}

	/** Há dados do 2.x esperando importação? (os avisos usam) */
	public static function pending(): bool {
		if ( ! Source::found() ) {
			return false;
		}
		$run = self::get();
		return null === $run || ( 'undo' === $run['mode'] && 'done' === $run['status'] );
	}

	// ── Começar ─────────────────────────────────────────────────────────────

	/**
	 * Começa a importar o que foi escolhido.
	 *
	 * @param string[] $types settings, menu, coupons, customers, orders
	 * @throws Problem
	 */
	public static function start( array $types, int $userId ): array {
		Map::ensure();
		self::guard();

		$types = array_values( array_intersect( self::TYPES, $types ) );
		if ( in_array( 'orders', $types, true ) && ! in_array( 'customers', $types, true ) ) {
			// Pedido sem cliente não existe no 3.0: os clientes vêm junto.
			$types = array_values( array_intersect( self::TYPES, array_merge( $types, array( 'customers' ) ) ) );
		}
		if ( empty( $types ) ) {
			throw new Problem( 'Escolha pelo menos uma coisa para importar.' );
		}

		Map::forgetSkipped();
		Source::flush();
		$summary = Source::summary( true );

		$stages = array();
		foreach ( $types as $type ) {
			$stages = array_merge( $stages, self::STAGES[ $type ] );
		}

		$totals = array(
			'settings'        => count( SettingsStep::values() ),
			'categories'      => $summary['categories'],
			'products'        => $summary['products'],
			'globals'         => Source::count( Source::GLOBALS ),
			'coupons'         => $summary['coupons'],
			'customers'       => Source::count( Source::ORDER, Source::PLACED ),
			'customers_table' => self::legacyCustomerCount(),
			'orders'          => Source::count( Source::ORDER, Source::PLACED ),
			'stats'           => $summary['customers'],
		);

		return self::begin( 'import', $types, $stages, array_intersect_key( $totals, array_flip( $stages ) ), $userId );
	}

	/**
	 * Desfaz a importação: apaga só o que o importador criou.
	 *
	 * @throws Problem
	 */
	public static function startUndo( int $userId ): array {
		Map::ensure();
		self::guard();

		if ( ! Map::hasImported() ) {
			throw new Problem( 'Não há nada importado para desfazer.' );
		}

		$kinds  = array(
			'undo_orders'     => 'order',
			'undo_customers'  => 'customer',
			'undo_coupons'    => 'coupon',
			'undo_globals'    => 'global_group',
			'undo_products'   => 'product',
			'undo_groups'     => 'group',
			'undo_categories' => 'category',
			'undo_zones'      => 'zone',
			'undo_settings'   => 'setting',
		);
		$totals = array();
		foreach ( $kinds as $stage => $kind ) {
			$totals[ $stage ] = DB::query( 'import_map' )->where( 'source', Map::SOURCE )->where( 'kind', $kind )->count();
		}

		$previous = self::get();
		return self::begin( 'undo', (array) ( $previous['types'] ?? array() ), self::UNDO_STAGES, $totals, $userId );
	}

	/** Tenta de novo de onde parou (depois de um erro). */
	public static function resume( int $userId ): array {
		$run = self::get();
		if ( null === $run || 'failed' !== $run['status'] ) {
			throw new Problem( 'Não há importação parada para continuar.' );
		}
		$run['status']  = 'running';
		$run['error']   = null;
		$run['user_id'] = $userId;
		self::save( $run );
		self::queue( (string) $run['id'], time(), 0 );
		return $run;
	}

	/** Só uma por vez. */
	private static function guard(): void {
		$current = self::get();
		if ( null !== $current && 'running' === $current['status'] ) {
			throw new Problem( 'Já há uma importação em andamento. Espere terminar.' );
		}
	}

	private static function begin( string $mode, array $types, array $stages, array $totals, int $userId ): array {
		$run = array(
			'id'          => 'r' . gmdate( 'YmdHis' ) . substr( md5( uniqid( '', true ) ), 0, 6 ),
			'mode'        => $mode,
			'status'      => 'running',
			'types'       => $types,
			'stages'      => array_values( $stages ),
			'stage'       => 0,
			'cursor'      => 0,
			'processed'   => array(),
			'totals'      => array_map( 'intval', $totals ),
			'user_id'     => $userId,
			'started_at'  => DB::now(),
			'finished_at' => null,
			'error'       => null,
			'kept'        => array(),
		);
		self::save( $run );
		self::queue( (string) $run['id'], 0, 0 );
		return $run;
	}

	private static function legacyCustomerCount(): int {
		global $wpdb;
		$table = Source::customersTable();
		return null !== $table ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// ── Andar ───────────────────────────────────────────────────────────────

	/**
	 * Trabalha até $seconds e devolve o estado. Sem a trava (outro lote
	 * rodando), só devolve o estado.
	 */
	public static function step( float $seconds = 6.0 ): ?array {
		Map::ensure();
		$run = self::get();
		if ( null === $run || 'running' !== $run['status'] || ! self::lock() ) {
			return $run;
		}

		$previousUser = get_current_user_id();
		try {
			$run = self::get(); // pode ter mudado enquanto esperava a trava.
			if ( null === $run || 'running' !== $run['status'] ) {
				return $run;
			}
			self::actAs( $run );
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( (int) ceil( $seconds ) + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged
			}

			$deadline = microtime( true ) + $seconds;
			while ( 'running' === $run['status'] && microtime( true ) < $deadline ) {
				$stage = $run['stages'][ $run['stage'] ] ?? null;
				if ( null === $stage ) {
					self::finish( $run );
					break;
				}

				[ $class, $method ] = self::HANDLERS[ $stage ];
				try {
					$finished = $class::$method( $run, $deadline );
				} catch ( Problem $e ) {
					$run['status'] = 'failed';
					$run['error']  = $e->getMessage();
					break;
				}

				if ( $finished ) {
					++$run['stage'];
					$run['cursor'] = 0;
					if ( ! isset( $run['stages'][ $run['stage'] ] ) ) {
						self::finish( $run );
					}
				}
				self::save( $run );
			}
			self::save( $run );
		} catch ( Problem $e ) {
			// Motivo que o lojista entende (ex.: quem começou perdeu o acesso).
			$run['status'] = 'failed';
			$run['error']  = $e->getMessage();
			self::save( $run );
		} catch ( \Throwable $e ) {
			error_log( '[DROPE Delivery] importador 2.x: ' . $e->getMessage() . ' em ' . basename( $e->getFile() ) . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$run['status'] = 'failed';
			$run['error']  = 'Algo deu errado nesta etapa. Toque em “Tentar de novo”: o que já entrou não se repete.';
			self::save( $run );
		} finally {
			self::unlock();
			if ( get_current_user_id() !== $previousUser ) {
				wp_set_current_user( $previousUser );
			}
		}

		return $run;
	}

	/** Tarefa da fila: um lote e, se não acabou, agenda o próximo. */
	public static function job( $payload, $job = null ): void {
		unset( $job );
		$payload = is_array( $payload ) ? $payload : array();
		$run     = self::get();
		if ( null === $run || ( $payload['run'] ?? '' ) !== $run['id'] || 'running' !== $run['status'] ) {
			return;
		}

		$before = (string) ( $run['updated_at'] ?? '' );
		$run    = self::step( self::JOB_SECONDS );

		if ( null !== $run && 'running' === $run['status'] ) {
			// Sem andar (a tela estava com a trava): tenta de novo daqui a pouco.
			$moved = (string) ( $run['updated_at'] ?? '' ) !== $before;
			self::queue( (string) $run['id'], (int) ( $payload['n'] ?? 0 ) + 1, $moved ? 0 : 30 );
		}
	}

	private static function queue( string $runId, int $n, int $delay ): void {
		Queue::push(
			self::JOB,
			array(
				'run' => $runId,
				'n'   => $n,
			),
			array(
				'unique' => 'import-2x:' . $runId . ':' . $n,
				'delay'  => $delay,
			)
		);
	}

	private static function finish( array &$run ): void {
		$run['status']      = 'done';
		$run['finished_at'] = DB::now();
		Source::flush();
		/**
		 * Importação do 2.x (ou o desfazer) terminou.
		 *
		 * @param array $run estado final (mode: import|undo)
		 */
		do_action( 'drope_delivery_import_2x_finished', $run );
	}

	/** O lote roda como quem começou (a fila roda sem usuário). */
	private static function actAs( array $run ): void {
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}
		$user = get_userdata( (int) $run['user_id'] );
		if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
			throw new Problem( 'Quem começou a importação não tem mais acesso. Abra Importar e toque em “Tentar de novo”.' );
		}
		wp_set_current_user( (int) $user->ID );
	}

	// ── Trava ───────────────────────────────────────────────────────────────

	private static function lockName(): string {
		return 'drope_import_' . substr( md5( DB::wpdb()->prefix . '|' . get_current_blog_id() ), 0, 16 );
	}

	private static function lock(): bool {
		$wpdb = DB::wpdb();
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lockName() ) );
	}

	private static function unlock(): void {
		$wpdb = DB::wpdb();
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lockName() ) );
	}

	// ── Desfazer (genérico) ─────────────────────────────────────────────────

	/**
	 * Desfaz um tipo do mapa: apaga (pela ação do painel) o que foi criado
	 * e solta o que só foi ligado. O que a ação recusar fica, com o motivo.
	 *
	 * @param callable|null $delete fn(int $newId): void (lança Problem para recusar)
	 */
	public static function undoKind( array &$run, float $deadline, string $kind, ?callable $delete, string $label ): bool {
		while ( microtime( true ) < $deadline ) {
			$rows = Map::forUndo( $kind, 25 );
			if ( empty( $rows ) ) {
				return true;
			}
			foreach ( $rows as $row ) {
				if ( null !== $delete && Map::DONE === $row['status'] && (int) $row['created'] && null !== $row['new_id'] ) {
					$id   = (int) $row['new_id'];
					$name = self::recordName( $kind, $id );
					try {
						DB::transaction(
							static function () use ( $delete, $id ): void {
								$delete( $id );
							}
						);
					} catch ( Problem $e ) {
						self::kept( $run, sprintf( '%s%s: %s', $label, '' !== $name ? ' “' . $name . '”' : '', $e->getMessage() ) );
					}
				}
				Map::delete( (int) $row['id'] );
				self::tick( $run );
			}
			self::save( $run );
		}
		return false;
	}

	private static function recordName( string $kind, int $id ): string {
		return self::names( $kind, array( $id ) )[ $id ] ?? '';
	}

	/**
	 * Nomes dos registros do 3.0 de um tipo do mapa (uma consulta).
	 *
	 * @param int[] $ids
	 * @return array<int, string>
	 */
	public static function names( string $kind, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		if ( 'order' === $kind ) {
			$rows = DB::query( 'orders' )->select( 'id', 'order_number' )->whereIn( 'id', $ids )->get();
			$out  = array();
			foreach ( $rows as $row ) {
				$out[ (int) $row['id'] ] = 'nº ' . $row['order_number'];
			}
			return $out;
		}
		if ( ! isset( self::NAMES[ $kind ] ) ) {
			return array();
		}
		[ $table, $column ] = self::NAMES[ $kind ];
		$out                = array();
		foreach ( DB::query( $table )->select( 'id', $column )->whereIn( 'id', $ids )->get() as $row ) {
			$out[ (int) $row['id'] ] = (string) $row[ $column ];
		}
		return $out;
	}

	// ── Para a tela ─────────────────────────────────────────────────────────

	/** Estado para a tela (sem nada de dentro do banco). */
	public static function status(): ?array {
		$run = self::get();
		if ( null === $run ) {
			return null;
		}

		$total = 0;
		$done  = 0;
		foreach ( (array) $run['totals'] as $stage => $count ) {
			$total += (int) $count;
			$done  += min( (int) $count, (int) ( $run['processed'][ $stage ] ?? 0 ) );
		}
		$finished = 'done' === $run['status'];
		$stage    = (string) ( $run['stages'][ $run['stage'] ] ?? '' );

		return array(
			'id'          => (string) $run['id'],
			'mode'        => (string) $run['mode'],
			'status'      => (string) $run['status'],
			'types'       => array_values( (array) $run['types'] ),
			'stage'       => $stage,
			'stage_label' => $finished ? '' : ( self::STAGE_LABELS[ $stage ] ?? '' ),
			'percent'     => $finished ? 100 : ( $total > 0 ? min( 99, (int) floor( $done * 100 / $total ) ) : 0 ),
			'started_at'  => Date::iso( $run['started_at'] ?? null ),
			'finished_at' => Date::iso( $run['finished_at'] ?? null ),
			'updated_at'  => Date::iso( $run['updated_at'] ?? null ),
			'error'       => $run['error'] ?? null,
			'kept'        => array_values( (array) ( $run['kept'] ?? array() ) ),
		);
	}
}
