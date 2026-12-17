<?php
/**
 * O saldo acompanha a vida do pedido:
 *
 * - cancelado ou vencido (_cancelled, _expired): o que o pedido usou volta ao
 *   cliente, para o mesmo crédito e com a mesma validade;
 * - reaberto (_restored): usa de novo o saldo. Sem saldo bastante, usa o que
 *   houver e o total do pedido NÃO muda (a diferença fica com a loja e o
 *   histórico do pedido avisa: "o cliente não tinha mais R$ X de saldo");
 * - juntado a outro (evento orders_merged, dentro da transação da junção): o
 *   saldo usado passa a ser do pedido que ficou;
 * - excluído (_deleted): como se não existisse, o saldo volta;
 * - telefone do cliente trocado: os créditos vão para o número novo;
 * - todo dia (fila do núcleo): os créditos vencidos são zerados (sem apagar) e
 *   os pedidos cujo gancho falhou são acertados (Ledger::reconcile).
 *
 * Nenhum ouvinte lança exceção: um erro aqui não pode desfazer o cancelamento
 * nem a junção (o acerto diário conserta). Erros saem na ação
 * drope_delivery_wallet_error.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

use DropeDelivery\Database\DB;
use DropeDelivery\Jobs\Queue;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {

	/** Tarefa diária da fila: vencidos e acerto. */
	public const JOB = 'wallet_expire';

	/** Créditos vencidos por rodada da tarefa. */
	private const BATCH = 200;

	/** @param mixed $orderId */
	public static function cancelled( $orderId ): void {
		self::refund( (int) $orderId, '' );
	}

	/** @param mixed $orderId */
	public static function expired( $orderId ): void {
		self::refund( (int) $orderId, '' );
	}

	/** @param mixed $orderId */
	public static function restored( $orderId ): void {
		try {
			Ledger::restoreOrder( (int) $orderId );
		} catch ( \Throwable $e ) {
			self::report( $e, 'restore' );
		}
	}

	/**
	 * Ação drope_delivery_order_event: na junção (dentro da transação dela) o
	 * saldo do pedido que saiu passa para o que ficou.
	 *
	 * @param mixed $orderId
	 * @param mixed $action
	 * @param mixed $description
	 * @param mixed $meta
	 */
	public static function event( $orderId, $action = '', $description = '', $meta = array() ): void {
		if ( 'orders_merged' !== $action || ! is_array( $meta ) ) {
			return;
		}
		$from = (int) ( $meta['merged_order_id'] ?? 0 );
		if ( $from <= 0 ) {
			return;
		}
		try {
			Ledger::transferOrder( $from, (int) $orderId );
		} catch ( \Throwable $e ) {
			self::report( $e, 'merge' );
		}
	}

	/**
	 * Ação drope_delivery_orders_merged (depois do commit): confere de novo (sem
	 * efeito se a transferência já aconteceu na junção).
	 *
	 * @param mixed $targetId
	 * @param mixed $sourceId
	 */
	public static function merged( $targetId, $sourceId = 0 ): void {
		try {
			Ledger::transferOrder( (int) $sourceId, (int) $targetId );
		} catch ( \Throwable $e ) {
			self::report( $e, 'merged' );
		}
	}

	/**
	 * Ação drope_delivery_order_deleted: juntado → o saldo fica com o destino;
	 * excluído → volta ao cliente.
	 *
	 * @param mixed $orderId
	 */
	public static function deleted( $orderId ): void {
		$orderId = (int) $orderId;
		if ( $orderId <= 0 ) {
			return;
		}
		try {
			$row = DB::query( 'orders' )->select( 'id', 'merged_into_id', 'deleted_at' )->find( $orderId );
			if ( null === $row ) {
				return;
			}
			if ( ! empty( $row['merged_into_id'] ) ) {
				Ledger::transferOrder( $orderId, (int) $row['merged_into_id'] );
			} elseif ( ! empty( $row['deleted_at'] ) ) {
				Ledger::refundOrder( $orderId, 'Pedido excluído' );
			}
		} catch ( \Throwable $e ) {
			self::report( $e, 'delete' );
		}
	}

	/**
	 * Ação drope_delivery_customer_phone_changed: o saldo vai junto para o número novo.
	 *
	 * @param mixed $customerId
	 * @param mixed $oldKey
	 * @param mixed $newKey
	 */
	public static function phoneChanged( $customerId, $oldKey = '', $newKey = '' ): void {
		try {
			$phone = (string) DB::query( 'customers' )->where( 'id', (int) $customerId )->value( 'phone' );
			Ledger::movePhone( (string) $oldKey, (string) $newKey, $phone );
		} catch ( \Throwable $e ) {
			self::report( $e, 'phone' );
		}
	}

	/** drope_delivery_daily: põe a tarefa na fila (fora do cron, sem atrasar ninguém). */
	public static function daily(): void {
		Queue::push(
			self::JOB,
			array( 'reconcile' => true ),
			array(
				'unique'   => 'wallet:expire:' . gmdate( 'Ymd' ),
				'attempts' => 3,
			)
		);
	}

	/**
	 * Tarefa wallet_expire: zera os vencidos em lotes (até ~20 s; sobrando, volta
	 * para a fila) e acerta os pedidos dos últimos 15 dias.
	 *
	 * @param mixed $payload
	 */
	public static function job( $payload = array() ): void {
		$payload = is_array( $payload ) ? $payload : array();
		$started = microtime( true );
		do {
			$count = Ledger::expireDue( self::BATCH );
		} while ( $count >= self::BATCH && microtime( true ) - $started < 20 );

		if ( $count >= self::BATCH ) {
			Queue::push(
				self::JOB,
				array(),
				array(
					'unique'   => 'wallet:expire:' . time(),
					'delay'    => 30,
					'attempts' => 3,
				)
			);
		}
		if ( ! empty( $payload['reconcile'] ) ) {
			Ledger::reconcile();
		}
	}

	private static function refund( int $orderId, string $note ): void {
		if ( $orderId <= 0 ) {
			return;
		}
		try {
			Ledger::refundOrder( $orderId, $note );
		} catch ( \Throwable $e ) {
			self::report( $e, 'refund' );
		}
	}

	private static function report( \Throwable $e, string $where ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DROPE Delivery] Saldo (' . $where . '): ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() );
		}
		/**
		 * Erro num ouvinte do saldo (o pedido seguiu; o acerto diário conserta).
		 *
		 * @param \Throwable $e
		 * @param string     $where refund|restore|merge|merged|delete|phone
		 */
		do_action( 'drope_delivery_wallet_error', $e, $where );
	}
}
