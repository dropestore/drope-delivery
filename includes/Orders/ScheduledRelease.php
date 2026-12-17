<?php
/**
 * Pedido agendado vai para a cozinha na hora de preparar (horário − preparo),
 * pela tarefa de todo minuto (drope_delivery_every_minute).
 *
 * Fica no núcleo de propósito: um pedido já aceito com horário não pode ficar
 * parado se o PRO for desativado ou a licença vencer. O PRO (agendamento) só
 * diz o preparo, pelo filtro drope_delivery_scheduled_kitchen_lead, e cuida
 * do que é dele: aceitar horário novo, vagas e lembretes. Sem ele, o preparo
 * é o tempo estimado da loja (entrega ou retirada).
 *
 * Nenhum pedido se perde:
 *  - a busca pega TODOS os agendados ainda não soltos cujo horário está entre
 *    2 dias atrás (o prazo da aba "Agendados" do gestor) e agora + o maior
 *    preparo, em lotes de 500 por id, até acabar (ou 20 s; o resto fica para
 *    o minuto seguinte);
 *  - cada pedido sai por OrderEditor::releaseDue(): UPDATE condicional
 *    (released_at IS NULL), então duas tarefas ao mesmo tempo, ou a tarefa
 *    junto com o "Preparar agora", soltam uma vez só, e só quem soltou avisa
 *    (drope_delivery_order_released com $manual = false);
 *  - erro num pedido não para os outros: ele fica para o minuto seguinte.
 *
 * O que espera o pagamento online fica de fora até pagar; cancelado,
 * excluído, juntado e encerrado nunca saem.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class ScheduledRelease {

	public const BATCH         = 500;
	public const LOOKBACK_DAYS = 2;

	/** Tipos de pedido que podem ter horário. */
	private const TYPES = array( 'delivery', 'pickup', 'dine_in' );

	/** Maior preparo aceito, em minutos (um dia). */
	private const LEAD_MAX = 1440;

	/** Tempo máximo de uma rodada (segundos). */
	private const MAX_SECONDS = 20;

	/**
	 * Solta os agendados que chegaram na hora de preparar.
	 *
	 * @param int|null $now horário (timestamp) da conferência (testes)
	 * @return int quantos foram para a cozinha agora
	 */
	public static function run( ?int $now = null ): int {
		$now   = $now ?? time();
		$leads = array();
		foreach ( self::TYPES as $type ) {
			$leads[ $type ] = self::lead( $type );
		}
		$maxLead = max( $leads );
		$from    = gmdate( 'Y-m-d H:i:s', $now - self::LOOKBACK_DAYS * DAY_IN_SECONDS );
		$to      = gmdate( 'Y-m-d H:i:s', $now + $maxLead * MINUTE_IN_SECONDS );
		$closed  = Statuses::closedIds();
		$started = microtime( true );
		$lastId  = 0;
		$done    = 0;

		do {
			$q = DB::query( 'orders' )
				->select( 'id', 'scheduled_for', 'order_type' )
				->whereNotNull( 'scheduled_for' )
				->whereNull( 'released_at' )
				->whereBetween( 'scheduled_for', $from, $to )
				->whereNull( 'deleted_at' )
				->whereNull( 'merged_into_id' )
				->whereNull( 'cancelled_at' )
				->whereRaw( 'NOT (payment_status = ? AND payment_expires_at IS NOT NULL)', array( OrderService::PAYMENT_PENDING ) )
				->where( 'id', '>', $lastId )
				->orderBy( 'id' )
				->limit( self::BATCH );
			if ( ! empty( $closed ) ) {
				$q->whereNotIn( 'status_id', $closed );
			}
			$rows = $q->get();

			foreach ( $rows as $row ) {
				$lastId = (int) $row['id'];
				$at     = strtotime( (string) $row['scheduled_for'] . ' UTC' );
				$lead   = $leads[ (string) $row['order_type'] ] ?? $maxLead;
				if ( false === $at || $at - $lead * MINUTE_IN_SECONDS > $now ) {
					continue; // Ainda não é hora.
				}
				try {
					if ( OrderEditor::releaseDue( $lastId ) ) {
						++$done;
					}
				} catch ( \Throwable $e ) {
					self::log( 'pedido ' . $lastId, $e );
				}
			}
		} while ( count( $rows ) === self::BATCH && microtime( true ) - $started < self::MAX_SECONDS );

		return $done;
	}

	/** A tarefa de todo minuto: um erro aqui não derruba as outras. */
	public static function tick(): void {
		try {
			self::run();
		} catch ( \Throwable $e ) {
			self::log( 'rodada', $e );
		}
	}

	/** Minutos de preparo antes do horário agendado, por tipo de pedido. */
	public static function lead( string $type ): int {
		$default = 'delivery' === $type
			? Settings::int( 'estimated_delivery_minutes', 45 )
			: Settings::int( 'estimated_pickup_minutes', 20 );
		/**
		 * Preparo antes do horário agendado (minutos): o pedido vai para a
		 * cozinha em "horário − preparo". O PRO (agendamento) responde com a
		 * configuração dele; sem ele, vale o tempo estimado da loja.
		 *
		 * @param int    $minutes
		 * @param string $type    delivery | pickup | dine_in
		 */
		$minutes = (int) apply_filters( 'drope_delivery_scheduled_kitchen_lead', $default, $type );
		return max( 0, min( self::LEAD_MAX, $minutes ) );
	}

	private static function log( string $where, \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DROPE Delivery] Agendados (' . $where . '): ' . $e->getMessage() );
		}
	}
}
