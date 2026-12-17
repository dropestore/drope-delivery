<?php
/**
 * Tarefas em segundo plano atrasadas: o aviso do Início do painel.
 *
 * A fila (Jobs\Queue) anda pelo WP-Cron, que só roda quando alguém visita o
 * site (ou pelo cron do servidor). Loja com pouca visita, WP-Cron desligado
 * sem cron no servidor ou a chamada de fundo bloqueada: avisos ao cliente,
 * conferência de pagamentos e mensagens param, e ninguém vê.
 *
 * Só lê a tabela jobs (a fila é de outra área): a tarefa vencida mais antiga
 * que ninguém pegou (sem falha, prazo vencido há mais de LATE_MINUTES, sem
 * reserva em vigor). A fila pega sempre a mais antiga primeiro, então a mesma
 * tarefa ainda parada CONFIRM_SECONDS depois de vista pela primeira vez quer
 * dizer fila parada. Visto uma vez só não avisa: num site com pouca visita, a
 * própria visita ao painel dispara o WP-Cron, que põe a fila em dia.
 *
 *   Health::late()    {id, hook, run_after, late_minutes} da tarefa parada, ou null (cache de 60 s)
 *   Health::notice()  o aviso (confirmado), ou null; filtro drope_delivery_jobs_health_notice desliga
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Jobs;

use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class Health {

	/** Prazo vencido há mais que isto, e ninguém pegou: atrasada. */
	public const LATE_MINUTES = 15;

	/** A mesma tarefa ainda parada este tempo depois de vista: fila parada (avisa). */
	public const CONFIRM_SECONDS = 300;

	/** Primeira vez que a tarefa parada foi vista: {id, seen} (opção do site, sem autoload). */
	public const MARK_OPTION = 'drope_delivery_jobs_late';

	private const CACHE_KEY   = 'jobs_late';
	private const CACHE_GROUP = 'drope_delivery';

	/**
	 * A tarefa vencida mais antiga que ninguém pegou, ou null. Em cache por 60 s
	 * (com cache de objetos persistente; sem ele, uma consulta pelo índice next_job).
	 *
	 * @return array{id:int, hook:string, run_after:string, late_minutes:int}|null
	 */
	public static function late(): ?array {
		$cached = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached['job'];
		}

		$now = DB::now();
		$row = DB::query( 'jobs' )
			->select( 'id', 'hook', 'run_after' )
			->whereNull( 'failed_at' )
			->where( 'run_after', '<=', gmdate( 'Y-m-d H:i:s', time() - self::LATE_MINUTES * MINUTE_IN_SECONDS ) )
			->whereRaw( '(`locked_until` IS NULL OR `locked_until` < ?)', array( $now ) )
			->orderBy( 'run_after' )
			->orderBy( 'id' )
			->first();

		$job = null;
		if ( is_array( $row ) ) {
			$job = array(
				'id'           => (int) $row['id'],
				'hook'         => (string) $row['hook'],
				'run_after'    => (string) $row['run_after'],
				'late_minutes' => max( self::LATE_MINUTES, (int) floor( ( time() - (int) strtotime( $row['run_after'] . ' UTC' ) ) / 60 ) ),
			);
		}
		wp_cache_set( self::CACHE_KEY, array( 'job' => $job ), self::CACHE_GROUP, MINUTE_IN_SECONDS );
		return $job;
	}

	/**
	 * O aviso do Início: a fila está parada (a mesma tarefa atrasada vista de novo
	 * depois de CONFIRM_SECONDS). Cada chamada também anota a observação.
	 *
	 * @return array{late_minutes:int, since:string, multisite:bool, command:string}|null
	 */
	public static function notice(): ?array {
		/**
		 * Mostra no Início do painel o aviso de tarefas em segundo plano atrasadas
		 * (fila parada: WP-Cron sem visitas ou sem o cron do servidor). False desliga.
		 *
		 * @param bool $show
		 */
		if ( ! apply_filters( 'drope_delivery_jobs_health_notice', true ) ) {
			return null;
		}

		$job  = self::late();
		$mark = get_option( self::MARK_OPTION, null );
		$mark = is_array( $mark ) && isset( $mark['id'], $mark['seen'] ) ? $mark : null;

		if ( null === $job ) {
			if ( null !== $mark ) {
				delete_option( self::MARK_OPTION );
			}
			return null;
		}
		if ( null === $mark || (int) $mark['id'] !== $job['id'] ) {
			update_option(
				self::MARK_OPTION,
				array(
					'id'   => $job['id'],
					'seen' => time(),
				),
				false
			);
			return null;
		}
		if ( time() - (int) $mark['seen'] < self::CONFIRM_SECONDS ) {
			return null;
		}

		return array(
			'late_minutes' => $job['late_minutes'],
			'since'        => (string) \DropeDelivery\Support\Date::iso( $job['run_after'] ),
			'multisite'    => is_multisite(),
			'command'      => self::command(),
		);
	}

	/** A linha do cron do servidor (docs/multisite.md §6; um site só também). */
	public static function command(): string {
		if ( is_multisite() ) {
			return '* * * * * cd /caminho/do/wordpress && for url in $(wp site list --field=url); do wp cron event run --due-now --url="$url" --quiet; done';
		}
		return '* * * * * cd /caminho/do/wordpress && wp cron event run --due-now --quiet';
	}

	/** Esquece o que foi visto (testes). */
	public static function flush(): void {
		wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
	}
}
