<?php
/**
 * Fila de tarefas em segundo plano (avisos no WhatsApp, CRM, webhooks...).
 *
 * O pedido em si NUNCA depende da fila: ele é gravado na hora, numa
 * transação. A fila cuida do que vem depois, com novas tentativas:
 *
 *   Queue::push( 'crm_sync_contact', array( 'order_id' => 12 ) );
 *   add_action( 'drope_delivery_job_crm_sync_contact', function ( array $payload ) { ... } );
 *
 * Erro (exceção) no handler = nova tentativa com espera crescente (30 s,
 * 2 min, 8 min...). Esgotadas as tentativas, a tarefa fica marcada como
 * falha (visível no painel) em vez de sumir.
 *
 * Quem processa: logo depois da requisição que criou a tarefa, uma chamada
 * de fundo ao próprio site (sem esperar resposta); e o WP-Cron a cada minuto
 * como rede de segurança. Vários processadores ao mesmo tempo não pegam a
 * mesma tarefa (reserva atômica no banco).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Jobs;

use DropeDelivery\Database\DB;
use DropeDelivery\Support\Crypto;
use DropeDelivery\Support\Str;

defined( 'ABSPATH' ) || exit;

final class Queue {

	public const CRON_MINUTE = 'drope_delivery_cron_minute';
	public const CRON_DAILY  = 'drope_delivery_cron_daily';
	private const AJAX       = 'drope_delivery_queue';
	private const KICK_LOCK  = 'drope_delivery_queue_kick';

	/** Quanto tempo uma tarefa fica reservada para um processador. */
	private const LEASE_SECONDS = 300;

	private static bool $kick = false;

	public static function hooks(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		add_action( self::CRON_MINUTE, array( self::class, 'onMinute' ) );
		add_action( self::CRON_DAILY, array( self::class, 'onDaily' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX, array( self::class, 'onLoopback' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( self::class, 'onLoopback' ) );
		add_action( 'shutdown', array( self::class, 'maybeKick' ), 100 );

		// Sites que já tinham o plugin ativo antes de a agenda existir.
		if ( ! wp_next_scheduled( self::CRON_MINUTE ) && ! wp_installing() ) {
			add_action( 'init', array( self::class, 'schedule' ) );
		}
	}

	/** @param array $schedules */
	public static function schedules( $schedules ) {
		$schedules['drope_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => 'DROPE Delivery: a cada minuto',
		);
		return $schedules;
	}

	public static function schedule(): void {
		// Na ativação o plugin ainda não subiu (hooks() não rodou): sem o intervalo, o WordPress
		// recusa a tarefa de minuto. Na rede isso deixava cada site sem ela até a primeira visita.
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		if ( ! wp_next_scheduled( self::CRON_MINUTE ) ) {
			wp_schedule_event( time() + 30, 'drope_minute', self::CRON_MINUTE );
		}
		if ( ! wp_next_scheduled( self::CRON_DAILY ) ) {
			// 04:10 no horário da loja.
			$next = new \DateTimeImmutable( 'tomorrow 04:10', wp_timezone() );
			wp_schedule_event( $next->getTimestamp(), 'daily', self::CRON_DAILY );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_MINUTE );
		wp_clear_scheduled_hook( self::CRON_DAILY );
	}

	// ── Enfileirar ──────────────────────────────────────────────────────────

	/**
	 * Põe uma tarefa na fila.
	 *
	 * @param string $hook    Nome curto (a ação disparada é drope_delivery_job_{hook}).
	 * @param array  $payload Dados (JSON).
	 * @param array{delay?:int, unique?:string, attempts?:int, now?:bool} $options
	 *        unique: não duplica enquanto houver uma pendente com a mesma chave.
	 *        now:    processa ainda nesta requisição, depois da resposta (padrão: true).
	 * @return int id da tarefa (0 se já havia uma igual pendente)
	 */
	public static function push( string $hook, array $payload = array(), array $options = array() ): int {
		$hook = sanitize_key( $hook );
		if ( '' === $hook ) {
			return 0;
		}

		$delay    = max( 0, (int) ( $options['delay'] ?? 0 ) );
		$attempts = max( 1, min( 20, (int) ( $options['attempts'] ?? 5 ) ) );
		$unique   = isset( $options['unique'] ) ? substr( (string) $options['unique'], 0, 120 ) : null;

		DB::statement(
			sprintf(
				'INSERT IGNORE INTO `%s` (`hook`, `payload`, `unique_key`, `attempts`, `max_attempts`, `run_after`, `created_at`) VALUES (%s, %s, %s, 0, %d, %s, %s)',
				DB::table( 'jobs' ),
				DB::literal( $hook ),
				DB::literal( (string) wp_json_encode( $payload ) ),
				DB::literal( $unique ),
				$attempts,
				DB::literal( gmdate( 'Y-m-d H:i:s', time() + $delay ) ),
				DB::literal( DB::now() )
			)
		);

		$id = (int) DB::wpdb()->insert_id;
		if ( $id && 0 === $delay && ( $options['now'] ?? true ) ) {
			self::$kick = true;
		}
		return $id;
	}

	// ── Processar ───────────────────────────────────────────────────────────

	/**
	 * Processa tarefas prontas até $max ou $seconds (o que vier primeiro).
	 *
	 * @return int quantas foram processadas
	 */
	public static function work( int $max = 25, int $seconds = 20 ): int {
		$started = microtime( true );
		$done    = 0;

		while ( $done < $max && ( microtime( true ) - $started ) < $seconds ) {
			$job = self::reserve();
			if ( null === $job ) {
				break;
			}
			self::process( $job );
			++$done;
		}

		return $done;
	}

	/**
	 * Reserva a próxima tarefa pronta (atômico: dois processadores nunca pegam a mesma).
	 *
	 * Em dois passos, sem travar mais que uma linha: lê sem trava as mais antigas prontas
	 * (índice next_job, sem ordenar) e marca uma pelo id, conferindo de novo que está livre;
	 * quem chega depois tenta a seguinte. O UPDATE único com ORDER BY travava e ordenava
	 * TODAS as prontas: com a fila acumulada eram ~150 ms por reserva e deadlocks com quem
	 * apagava a tarefa feita (o processador parava, ou a tarefa feita voltava para a fila e
	 * rodava de novo). Ver docs/carga.md.
	 */
	private static function reserve(): ?array {
		$wpdb  = DB::wpdb();
		$table = DB::table( 'jobs' );
		$token = Str::random( 24 );

		for ( $round = 0; $round < 3; $round++ ) {
			$now = DB::now();
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT `id` FROM %i
					WHERE `failed_at` IS NULL AND `run_after` <= %s AND (`locked_until` IS NULL OR `locked_until` < %s)
					ORDER BY `run_after` ASC, `id` ASC LIMIT 10',
					$table,
					$now,
					$now
				)
			);
			if ( empty( $ids ) ) {
				return null;
			}

			foreach ( $ids as $id ) {
				$updated = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET `locked_until` = %s, `locked_by` = %s, `attempts` = `attempts` + 1
						WHERE `id` = %d AND `failed_at` IS NULL AND `run_after` <= %s AND (`locked_until` IS NULL OR `locked_until` < %s)',
						$table,
						gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS ),
						$token,
						(int) $id,
						$now,
						$now
					)
				);
				if ( $updated ) {
					$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE `id` = %d AND `locked_by` = %s', $table, (int) $id, $token ), ARRAY_A );
					return is_array( $row ) ? $row : null;
				}
			}
		}

		return null;
	}

	private static function process( array $job ): void {
		$payload = DB::json( $job['payload'] ?? '', array() );
		$hook    = (string) $job['hook'];

		if ( ! has_action( 'drope_delivery_job_' . $hook ) ) {
			// Ninguém atende (extensão desativada?): espera, sem gastar tentativa.
			// Depois de 7 dias assim, vira falha.
			$old = strtotime( (string) $job['created_at'] . ' UTC' ) < time() - 7 * DAY_IN_SECONDS;
			DB::query( 'jobs' )->where( 'id', (int) $job['id'] )->update(
				array(
					'attempts'     => max( 0, (int) $job['attempts'] - 1 ),
					'run_after'    => gmdate( 'Y-m-d H:i:s', time() + 15 * MINUTE_IN_SECONDS ),
					'locked_until' => null,
					'locked_by'    => null,
					'last_error'   => 'Nenhum processador para "' . $hook . '" (extensão desativada?).',
					'failed_at'    => $old ? DB::now() : null,
				)
			);
			return;
		}

		try {

			/**
			 * Executa uma tarefa da fila. Lance uma exceção para tentar de novo depois.
			 *
			 * @param array $payload
			 * @param array $job     linha da tabela (id, attempts...)
			 */
			do_action( 'drope_delivery_job_' . $hook, $payload, $job );

			DB::query( 'jobs' )->where( 'id', (int) $job['id'] )->delete();
		} catch ( \Throwable $e ) {
			$attempts = (int) $job['attempts'];
			$max      = (int) $job['max_attempts'];
			$data     = array(
				'locked_until' => null,
				'locked_by'    => null,
				'last_error'   => Str::limit( $e->getMessage(), 490 ),
			);

			if ( $attempts >= $max ) {
				$data['failed_at']  = DB::now();
				$data['unique_key'] = null;
				/**
				 * Uma tarefa esgotou as tentativas.
				 *
				 * @param array      $job
				 * @param \Throwable $e
				 */
				do_action( 'drope_delivery_job_failed', $job, $e );
			} else {
				// 30 s, 2 min, 8 min, 32 min... (máx. 6 h)
				$wait              = (int) min( 6 * HOUR_IN_SECONDS, 30 * ( 4 ** max( 0, $attempts - 1 ) ) );
				$data['run_after'] = gmdate( 'Y-m-d H:i:s', time() + $wait );
			}

			DB::query( 'jobs' )->where( 'id', (int) $job['id'] )->update( $data );
		}
	}

	// ── Disparos ────────────────────────────────────────────────────────────

	/** Fim da requisição: se enfileirou algo, acorda um processador em segundo plano. */
	public static function maybeKick(): void {
		if ( ! self::$kick ) {
			return;
		}
		self::$kick = false;

		// Já há um processador recente? Não precisa de outro.
		if ( get_transient( self::KICK_LOCK ) ) {
			return;
		}
		set_transient( self::KICK_LOCK, 1, 5 );

		$ts  = (string) time();
		$url = add_query_arg(
			array(
				'action' => self::AJAX,
				'ts'     => $ts,
				'sig'    => Crypto::sign( $ts, 'queue' ),
			),
			admin_url( 'admin-ajax.php' )
		);

		/**
		 * Desligue (false) para processar só pelo cron (ex.: servidor sem chamadas para si mesmo).
		 *
		 * @param bool $enabled
		 */
		if ( apply_filters( 'drope_delivery_queue_loopback', true ) ) {
			\DropeDelivery\Support\Http::fireAndForget( $url );
		}
	}

	/** Chamada de fundo (sem login): confere a assinatura e processa. */
	public static function onLoopback(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- assinatura HMAC no lugar do nonce.
		$ts   = isset( $_GET['ts'] ) ? sanitize_text_field( wp_unslash( $_GET['ts'] ) ) : '';
		$sig  = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
		$tick = isset( $_GET['tick'] ) ? sanitize_key( wp_unslash( $_GET['tick'] ) ) : '';
		// phpcs:enable

		$signed = '' === $tick ? $ts : $ts . '|' . $tick;
		if ( '' === $ts || abs( time() - (int) $ts ) > 120 || ! Crypto::verify( $signed, $sig, 'queue' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( '' === $tick ? 60 : 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
		}

		// A tarefa de minuto ou a diária deste site, que o cron da rede mandou para cá (handOff).
		// Uma por vez: o cron pode chamar de novo antes de esta acabar.
		if ( 'minute' === $tick || 'daily' === $tick ) {
			$lock = 'drope_delivery_tick_' . $tick;
			if ( ! get_transient( $lock ) ) {
				set_transient( $lock, 1, 'daily' === $tick ? HOUR_IN_SECONDS : 50 );
				if ( 'daily' === $tick ) {
					self::onDaily();
				} else {
					self::onMinute();
				}
			}
			wp_die( '', '', array( 'response' => 200 ) );
		}

		self::work( 50, 25 );
		delete_transient( self::KICK_LOCK );

		// Sobrou trabalho pronto? Acorda outro processador.
		if ( self::hasReady() ) {
			self::$kick = true;
		}
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/** WP-Cron, a cada minuto: tarefas recorrentes e a fila. */
	public static function onMinute(): void {
		if ( self::handOff( 'minute' ) ) {
			return;
		}

		/**
		 * A cada minuto (liberar agendados, limpar Pix vencido...).
		 */
		do_action( 'drope_delivery_every_minute' );

		self::work( 50, 40 );
	}

	/** WP-Cron, uma vez por dia: limpeza. */
	public static function onDaily(): void {
		if ( self::handOff( 'daily' ) ) {
			return;
		}

		\DropeDelivery\Support\RateLimiter::prune();

		// Tarefas que falharam há mais de 30 dias saem.
		DB::query( 'jobs' )->whereNotNull( 'failed_at' )->where( 'failed_at', '<', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) )->delete();
		// Eventos de pagamento já processados há mais de 90 dias.
		DB::query( 'payment_events' )->whereNotNull( 'processed_at' )->where( 'created_at', '<', gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) )->delete();

		/**
		 * Uma vez por dia (madrugada no horário da loja).
		 */
		do_action( 'drope_delivery_daily' );
	}

	/**
	 * Rede (multisite): o processo está num site que não é o seu? O cron que roda todos os sites num processo só
	 * ("wp cron event run --due-now --network" do WP-CLI troca de site com switch_to_blog) tem os plugins e as
	 * licenças do site em que subiu. As tarefas do PRO e das extensões rodariam no site trocado com a licença de
	 * outro, ou faltariam nele.
	 */
	public static function foreignSite(): bool {
		return is_multisite() && ms_is_switched()
			&& isset( $GLOBALS['current_blog']->blog_id )
			&& (int) $GLOBALS['current_blog']->blog_id !== get_current_blog_id();
	}

	/**
	 * Num site trocado (foreignSite), a tarefa de minuto e a diária não rodam aqui: acordam o processo do próprio
	 * site (a chamada de fundo da fila, assinada), que sobe com os plugins e as licenças dele. Sem a chamada de
	 * fundo (filtro drope_delivery_queue_loopback), rodam aqui mesmo; o PRO confere o site em cada tarefa.
	 *
	 * @param string $tick minute | daily
	 * @return bool true = entregue ao processo do site
	 */
	private static function handOff( string $tick ): bool {
		if ( ! self::foreignSite() || ! apply_filters( 'drope_delivery_queue_loopback', true ) ) {
			return false;
		}
		$ts = (string) time();
		\DropeDelivery\Support\Http::fireAndForget(
			add_query_arg(
				array(
					'action' => self::AJAX,
					'ts'     => $ts,
					'tick'   => $tick,
					'sig'    => Crypto::sign( $ts . '|' . $tick, 'queue' ),
				),
				admin_url( 'admin-ajax.php' )
			)
		);
		return true;
	}

	public static function hasReady(): bool {
		$now = DB::now();
		return DB::query( 'jobs' )
			->whereNull( 'failed_at' )
			->where( 'run_after', '<=', $now )
			->whereRaw( '(`locked_until` IS NULL OR `locked_until` < ?)', array( $now ) )
			->exists();
	}

	/** Resumo para o painel: pendentes e falhas. */
	public static function stats(): array {
		return array(
			'pending' => DB::query( 'jobs' )->whereNull( 'failed_at' )->count(),
			'failed'  => DB::query( 'jobs' )->whereNotNull( 'failed_at' )->count(),
		);
	}

	/** Tenta de novo as tarefas que falharam. */
	public static function retryFailed(): int {
		return DB::query( 'jobs' )->whereNotNull( 'failed_at' )->update(
			array(
				'failed_at'    => null,
				'attempts'     => 0,
				'run_after'    => DB::now(),
				'locked_until' => null,
				'locked_by'    => null,
			)
		);
	}
}
