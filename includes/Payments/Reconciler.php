<?php
/**
 * Conciliação: o que um pagamento do gateway muda no pedido.
 *
 * Toda notícia de pagamento passa por aqui DEPOIS de consultada na API do
 * gateway com as credenciais da loja: resposta do cartão, webhook, consulta
 * periódica, a tela "aguardando pagamento" e a conferência antes de expirar.
 * Nunca confia só no corpo de um webhook.
 *
 *   aprovado        → OrderService::markPaid (o motor confere o valor; pago
 *                     depois do prazo reabre o pedido; pago com o pedido
 *                     cancelado fica avisado para a loja devolver)
 *   recusado        → OrderService::paymentFailed (só a cobrança atual)
 *   pago em dobro   → aviso no histórico (a loja devolve um deles)
 *   estorno (total ou parcial), contestação ou disputa feitos fora daqui (no
 *   painel do gateway) → OrderService::paymentReversed: o pedido fica como no
 *   estorno pela loja (situação, histórico, painel e ganchos) + gancho
 *   drope_delivery_payment_reversed
 *
 * Cada efeito vale uma vez por cobrança (payments.applied_status): webhook
 * repetido, consulta periódica e tela do cliente podem chegar juntos. O que
 * desfaz um pagamento (estorno, contestação, disputa) roda com a trava do
 * pedido, a mesma do estorno pela loja: o aviso do gateway sobre um estorno que
 * a própria loja acabou de fazer não vira um segundo estorno no pedido.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

use DropeDelivery\Database\DB;
use DropeDelivery\Http\Rest\RestApi;
use DropeDelivery\Jobs\Queue;
use DropeDelivery\Realtime\Pulse;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class Reconciler {

	/** Segundos de consultas ao gateway que cabem numa requisição (fora da fila). */
	private const INLINE_BUDGET = 20;

	/** Cobranças abertas são consultadas por até 3 dias (cartão em análise). */
	private const POLL_WINDOW = 3 * DAY_IN_SECONDS;

	/** Depois disso, uma vez por dia até 30 dias (gateway que ficou fora do ar). */
	private const LATE_WINDOW = 30 * DAY_IN_SECONDS;

	/** Último webhook válido por gateway (para espaçar as consultas). */
	private const WEBHOOK_OPTION = 'drope_delivery_payment_webhooks';

	private static float $spent = 0.0;

	// ── Consulta e aplicação ────────────────────────────────────────────────

	/**
	 * Consulta o pagamento no gateway e aplica no pedido.
	 *
	 * @return array{result:string, order_id:?int, charge_id:?int, error:?string}
	 * @throws PaymentException erro de comunicação (tente de novo depois)
	 */
	public static function check( string $gatewayId, string $reference, string $source = 'check', int $timeout = 15 ): array {
		$gateway = Gateways::get( $gatewayId );
		if ( null === $gateway ) {
			return self::result( 'no_gateway', null, null, 'Gateway "' . $gatewayId . '" não está instalado.' );
		}

		$payment = $gateway->fetch( $reference, $timeout );
		if ( null === $payment ) {
			// Não existe nesta conta (outra conta no gateway, id inválido).
			$charge = Charges::find( $gateway->id(), $reference );
			if ( null !== $charge ) {
				Charges::touchChecked( (int) $charge['id'] );
			}
			return self::result(
				'not_found',
				null !== $charge ? (int) $charge['order_id'] : null,
				null !== $charge ? (int) $charge['id'] : null,
				'Pagamento não encontrado no ' . $gateway->label() . '.'
			);
		}

		return self::apply( $gateway, $payment, $source );
	}

	/**
	 * O que este pagamento (já consultado no gateway) muda no pedido.
	 *
	 * Resultados: paid | paid_after_cancel | already_paid | duplicate | after_cancel | mismatch |
	 *             failed | pending | in_process | expired | refunded | charged_back | disputed |
	 *             foreign | unknown_order | ignored
	 *
	 * @param array      $payment pagamento normalizado (ver Gateway)
	 * @param array|null $charge  linha da cobrança, se acabou de ser gravada
	 * @return array{result:string, order_id:?int, charge_id:?int, error:?string}
	 */
	public static function apply( Gateway $gateway, array $payment, string $source = 'check', ?array $charge = null ): array {
		$reference = (string) ( $payment['reference'] ?? '' );
		if ( '' === $reference ) {
			return self::result( 'ignored', null, null, 'Pagamento sem identificador.' );
		}

		// Recebido por outra conta (quando a conta da loja é conhecida): não é desta loja.
		$account = $gateway->accountId();
		if ( null !== $account && ! empty( $payment['collector_id'] ) && (string) $payment['collector_id'] !== $account ) {
			return self::result( 'foreign', null, null, 'Pagamento recebido por outra conta.' );
		}

		$order = self::orderFor( $gateway, $payment, $charge );
		if ( null === $order ) {
			$ours = OrderBridge::isOurReference( (string) ( $payment['external_reference'] ?? '' ) );
			return self::result(
				$ours ? 'unknown_order' : 'foreign',
				null,
				null,
				$ours ? 'Pedido do pagamento não encontrado.' : 'Pagamento sem pedido desta loja.'
			);
		}

		$orderId = (int) $order['id'];
		$locked  = self::reversalLock( $gateway, $payment, $orderId );
		try {
			if ( $locked ) {
				// Esperou a trava: lê o pedido de novo (um estorno pela loja pode ter acabado agora).
				$order = OrderBridge::find( $orderId ) ?? $order;
			}
			$charge = Charges::record( $orderId, $payment );

			switch ( (string) $payment['status'] ) {
				case 'approved':
					return self::approved( $gateway, $payment, $order, $charge );
				case 'rejected':
				case 'cancelled':
					return self::failed( $gateway, $payment, $order, $charge );
				case 'refunded':
				case 'charged_back':
				case 'disputed':
					return self::reversed( $gateway, $payment, $order, $charge );
				default: // pending, in_process, expired: nada muda no pedido (o motor cuida do prazo).
					return self::result( (string) $payment['status'], $orderId, (int) $charge['id'] );
			}
		} finally {
			if ( $locked ) {
				OrderBridge::unlock( $orderId );
			}
		}
	}

	/**
	 * Pagamento que desfaz (ou desfez) o recebimento: estornado, contestado, em
	 * disputa, com algo estornado ou saindo de uma disputa. Pega a trava do pedido
	 * (a mesma do Gateways::refund), para comparar com o registro sem corrida.
	 *
	 * @return bool pegou a trava (solte depois)
	 * @throws PaymentException o pedido está ocupado há mais de 10 s (a fila tenta de novo)
	 */
	private static function reversalLock( Gateway $gateway, array $payment, int $orderId ): bool {
		$status = (string) $payment['status'];
		$needs  = in_array( $status, array( 'refunded', 'charged_back', 'disputed' ), true )
			|| (int) ( $payment['refunded_amount'] ?? 0 ) > 0;
		if ( ! $needs && 'approved' === $status ) {
			$known = Charges::find( $gateway->id(), (string) $payment['reference'] );
			$needs = null !== $known && in_array( (string) $known['status'], array( 'disputed', 'charged_back' ), true );
		}
		if ( ! $needs ) {
			return false;
		}
		if ( ! OrderBridge::lock( $orderId, 10 ) ) {
			throw new PaymentException( 'Outra operação de pagamento está em andamento neste pedido. A conferência tenta de novo em instantes.', 'order_busy', 409 );
		}
		return true;
	}

	/**
	 * Pedido do pagamento: pela cobrança registrada, pela referência externa
	 * assinada ou pela cobrança atual do pedido (pedidos do 2.2.1). Uma
	 * referência externa no nosso formato precisa ser DESTE pedido.
	 */
	private static function orderFor( Gateway $gateway, array $payment, ?array $charge ): ?array {
		$reference = (string) $payment['reference'];
		$external  = (string) ( $payment['external_reference'] ?? '' );
		$ours      = OrderBridge::isOurReference( $external );
		$signed    = $ours ? OrderBridge::fromExternalReference( $external ) : null;

		if ( $ours && null === $signed ) {
			return null; // assinatura errada ou pedido apagado de vez.
		}

		$charge = $charge ?? Charges::find( $gateway->id(), $reference );
		if ( null !== $charge ) {
			$order = OrderBridge::find( (int) $charge['order_id'] );
		} else {
			$order = $signed ?? OrderBridge::findByPaymentReference( $gateway->id(), $reference );
		}

		if ( null === $order || ( null !== $signed && (int) $signed['id'] !== (int) $order['id'] ) ) {
			return null;
		}
		return $order;
	}

	private static function approved( Gateway $gateway, array $payment, array $order, array $charge ): array {
		$orderId   = (int) $order['id'];
		$chargeId  = (int) $charge['id'];
		$reference = (string) $payment['reference'];
		$applied   = (string) ( $charge['applied_status'] ?? '' );
		$amount    = (int) $payment['amount'];

		// Pedido excluído ou juntado a outro: não volta, mas o dinheiro entrou.
		if ( ! empty( $order['deleted_at'] ) || ! empty( $order['merged_into_id'] ) ) {
			if ( 'approved' !== $applied ) {
				Charges::markApplied( $chargeId, 'approved' );
				OrderBridge::event(
					$orderId,
					'payment_after_cancel',
					sprintf(
						'Pagamento de %s recebido no %s para um pedido %s. Devolva o valor ao cliente pelo %s.',
						Money::format( $amount ),
						$gateway->label(),
						! empty( $order['deleted_at'] ) ? 'excluído' : 'juntado a outro',
						$gateway->label()
					),
					self::meta( $payment )
				);
				/**
				 * Pagamento aprovado para um pedido que não volta mais (excluído ou juntado).
				 *
				 * @param int   $orderId
				 * @param array $payment pagamento normalizado
				 */
				do_action( 'drope_delivery_payment_after_cancel', $orderId, $payment );
				Pulse::touch();
			}
			return self::result( 'after_cancel', $orderId, $chargeId );
		}

		// Outra moeda: não confirma (o motor só confere o valor).
		$currency = strtoupper( (string) ( $payment['currency'] ?? '' ) );
		if ( '' !== $currency && 'BRL' !== $currency ) {
			if ( 'mismatch' !== $applied ) {
				Charges::markApplied( $chargeId, 'mismatch' );
				OrderBridge::event(
					$orderId,
					'payment_amount_mismatch',
					sprintf( 'Pagamento em outra moeda (%s) no %s. O pedido não foi confirmado.', $currency, $gateway->label() ),
					self::meta( $payment )
				);
			}
			return self::result( 'mismatch', $orderId, $chargeId );
		}

		// Já pago: por esta cobrança, à mão pela loja, ou por outra cobrança (em dobro).
		if ( OrderBridge::isPaid( $order ) ) {
			$current = (string) ( $order['payment_reference'] ?? '' );
			if ( '' === $current || $current === $reference ) {
				if ( '' === $current ) {
					OrderBridge::markPaid( $orderId, self::paidData( $gateway, $payment ) ); // só grava a referência.
				}
				Charges::markApplied( $chargeId, 'approved' );
				// A disputa acabou a favor da loja (o pagamento voltou a valer).
				if ( 'disputed' === $applied ) {
					self::reverse( $gateway, $payment, $orderId, 'dispute_closed', (int) $payment['amount'], true );
				}
				self::partialRefund( $gateway, $payment, $orderId, $charge, true );
				return self::result( 'already_paid', $orderId, $chargeId );
			}
			if ( 'approved' === $applied ) {
				// O pagamento em dobro (já avisado) teve parte devolvida no painel do gateway.
				self::partialRefund( $gateway, $payment, $orderId, $charge, false );
			} else {
				Charges::markApplied( $chargeId, 'approved' );
				OrderBridge::event(
					$orderId,
					'payment_duplicate',
					// Não diz "de novo": o valor pode ser outro que o do pedido.
					sprintf(
						'Outro pagamento de %s chegou %s (pagamento %s), com o pedido já pago. Confira e devolva este valor %s.',
						Money::format( $amount ),
						Gateways::named( $gateway->id(), $gateway->label(), 'pelo' ),
						$reference,
						Gateways::named( $gateway->id(), $gateway->label(), 'pelo' )
					),
					self::meta( $payment )
				);
				/**
				 * Segundo pagamento aprovado para um pedido já pago.
				 *
				 * @param int   $orderId
				 * @param array $payment pagamento normalizado
				 */
				do_action( 'drope_delivery_payment_duplicate', $orderId, $payment );
				Pulse::touch();
			}
			return self::result( 'duplicate', $orderId, $chargeId );
		}

		// Valor já recusado pelo motor (ele registrou no histórico uma vez).
		if ( 'mismatch' === $applied ) {
			return self::result( 'mismatch', $orderId, $chargeId );
		}

		if ( ! OrderBridge::markPaid( $orderId, self::paidData( $gateway, $payment ) ) ) {
			Charges::markApplied( $chargeId, 'mismatch' );
			return self::result( 'mismatch', $orderId, $chargeId, 'O valor pago não confere com o total do pedido.' );
		}
		Charges::markApplied( $chargeId, 'approved' );
		// Aprovado e já com parte estornada no gateway (o aviso da aprovação se perdeu).
		self::partialRefund( $gateway, $payment, $orderId, $charge, true );

		// Outras cobranças abertas deste pedido não podem mais ser pagas (evita pagamento em dobro).
		if ( count( Charges::openForOrder( $orderId ) ) > 0 ) {
			self::queueCancel( $orderId, 'paid' );
		}

		$after = OrderBridge::find( $orderId );
		return self::result( null !== $after && ! empty( $after['cancelled_at'] ) ? 'paid_after_cancel' : 'paid', $orderId, $chargeId );
	}

	private static function failed( Gateway $gateway, array $payment, array $order, array $charge ): array {
		$orderId  = (int) $order['id'];
		$chargeId = (int) $charge['id'];
		$status   = (string) $payment['status'];

		if ( $status === (string) ( $charge['applied_status'] ?? '' ) ) {
			return self::result( 'failed', $orderId, $chargeId );
		}
		Charges::markApplied( $chargeId, $status );

		// Só a cobrança atual de um pedido ainda esperando importa: uma cobrança
		// antiga cancelada ao gerar outra não é falha do pedido.
		if ( ! OrderBridge::isPaid( $order )
			&& ! OrderBridge::isClosedForPayment( $order )
			&& (string) ( $order['payment_reference'] ?? '' ) === (string) $payment['reference'] ) {
			OrderBridge::paymentFailed(
				$orderId,
				array(
					'gateway'   => $gateway->id(),
					'reference' => (string) $payment['reference'],
					'reason'    => $gateway->failureReason( $payment ),
					'status'    => $status,
				)
			);
		}
		return self::result( 'failed', $orderId, $chargeId );
	}

	private static function reversed( Gateway $gateway, array $payment, array $order, array $charge ): array {
		$orderId  = (int) $order['id'];
		$chargeId = (int) $charge['id'];
		$status   = (string) $payment['status'];
		$applied  = (string) ( $charge['applied_status'] ?? '' );

		if ( $status === $applied ) {
			return self::result( $status, $orderId, $chargeId );
		}
		Charges::markApplied( $chargeId, $status );

		// Só mexe no pedido se esta cobrança pagou o pedido ou já foi aplicada como paga (em dobro).
		$paying = (string) ( $order['payment_reference'] ?? '' ) === (string) $payment['reference']
			&& in_array( (string) $order['payment_status'], array( 'paid', 'refunded' ), true );
		if ( ! $paying && ! in_array( $applied, array( 'approved', 'disputed', 'refunded', 'charged_back' ), true ) ) {
			return self::result( $status, $orderId, $chargeId );
		}

		// Estornado agora: o que passou do que já estava registrado (um parcial antes não conta de novo).
		$amount = (int) $payment['amount'];
		if ( 'refunded' === $status ) {
			$total  = (int) ( $payment['refunded_amount'] ?? 0 ) > 0 ? (int) $payment['refunded_amount'] : $amount;
			$amount = max( 0, $total - (int) ( $charge['previous_refunded_amount'] ?? 0 ) );
			$amount = $amount > 0 ? $amount : $total;
		}
		$info = self::reverse( $gateway, $payment, $orderId, $status, $amount, $paying );

		/**
		 * Pagamento de um pedido estornado, contestado ou em disputa no gateway
		 * (fora do DROPE Delivery). Quando o gancho roda, o motor de pedidos já
		 * deixou o pedido como no estorno pela loja (OrderService::paymentReversed).
		 *
		 * @param int   $orderId
		 * @param array $payment pagamento normalizado (status refunded|charged_back|disputed)
		 * @param array $info    {kind, amount (centavos deste estorno ou da contestação), paying (a cobrança pagou o pedido), gateway, reference}
		 */
		do_action( 'drope_delivery_payment_reversed', $orderId, $payment, $info );

		return self::result( $status, $orderId, $chargeId );
	}

	/**
	 * Estorno parcial feito fora daqui: o gateway diz que a cobrança aprovada tem
	 * mais estornado do que estava registrado. Vale uma vez por valor (o registro
	 * já guarda o novo total quando o motor é chamado).
	 */
	private static function partialRefund( Gateway $gateway, array $payment, int $orderId, array $charge, bool $paying ): void {
		$total  = (int) ( $payment['refunded_amount'] ?? 0 );
		$before = (int) ( $charge['previous_refunded_amount'] ?? 0 );
		if ( $total <= $before || $total >= (int) $payment['amount'] ) {
			return;
		}
		self::reverse( $gateway, $payment, $orderId, 'partially_refunded', $total - $before, $paying );
	}

	/**
	 * Leva ao motor de pedidos um pagamento desfeito no gateway (ou de volta, no fim
	 * de uma disputa), com o texto do histórico.
	 *
	 * @param string $kind   refunded | partially_refunded | charged_back | disputed | dispute_closed
	 * @param int    $amount centavos deste acontecimento (o estornado agora; o contestado)
	 * @param bool   $paying a cobrança é a que pagou o pedido
	 * @return array o que foi passado ao motor
	 */
	private static function reverse( Gateway $gateway, array $payment, int $orderId, string $kind, int $amount, bool $paying ): array {
		$label = $gateway->label();
		$id    = $gateway->id();
		$total = Money::format( (int) $payment['amount'] );
		switch ( $kind ) {
			case 'refunded':
				$text = sprintf( 'Pagamento de %s estornado %s (fora do DROPE Delivery).', $total, Gateways::named( $id, $label, 'no' ) );
				break;
			case 'partially_refunded':
				$text = sprintf(
					'Estorno parcial de %s feito %s (fora do DROPE Delivery). Já devolvido: %s de %s.',
					Money::format( $amount ),
					Gateways::named( $id, $label, 'no' ),
					Money::format( (int) ( $payment['refunded_amount'] ?? 0 ) ),
					$total
				);
				break;
			case 'charged_back':
				$text = sprintf( 'Contestação no cartão (chargeback): o pagamento de %s foi devolvido ao cliente %s.', $total, Gateways::named( $id, $label, 'pelo' ) );
				break;
			case 'disputed':
				$text = sprintf( 'O cliente abriu uma disputa do pagamento de %s %s. Responda pelo painel %s.', $total, Gateways::named( $id, $label, 'no' ), Gateways::named( $id, $label, 'do' ) );
				break;
			default: // dispute_closed
				$text = sprintf( 'A disputa do pagamento de %s %s terminou a favor da loja: o pagamento continua valendo.', $total, Gateways::named( $id, $label, 'no' ) );
		}

		$info = array(
			'kind'        => $kind,
			'gateway'     => $id,
			'reference'   => (string) $payment['reference'],
			'amount'      => $amount,
			'paying'      => $paying,
			'description' => $text,
			'meta'        => self::meta( $payment ),
		);
		OrderBridge::paymentReversed( $orderId, $info );
		return $info;
	}

	private static function paidData( Gateway $gateway, array $payment ): array {
		return array(
			'gateway'   => $gateway->id(),
			'reference' => (string) $payment['reference'],
			'amount'    => (int) $payment['amount'],
			'paid_at'   => $payment['paid_at'] ?? null,
			'method'    => (string) ( $payment['method'] ?? '' ),
		);
	}

	/** Dados do pagamento no histórico do pedido (sem nada sensível). */
	public static function meta( array $payment ): array {
		return array_filter(
			array(
				'gateway'         => $payment['gateway'] ?? null,
				'reference'       => $payment['reference'] ?? null,
				'status'          => $payment['status'] ?? null,
				'status_detail'   => $payment['status_detail'] ?? null,
				'method'          => $payment['method'] ?? null,
				'amount'          => $payment['amount'] ?? null,
				'refunded_amount' => ! empty( $payment['refunded_amount'] ) ? $payment['refunded_amount'] : null,
				'card_brand'      => $payment['card_brand'] ?? null,
				'card_last4'      => $payment['card_last4'] ?? null,
				'installments'    => $payment['installments'] ?? null,
				'live_mode'       => isset( $payment['live_mode'] ) && ! $payment['live_mode'] ? false : null,
			),
			static fn ( $v ) => null !== $v && '' !== $v
		);
	}

	/** @return array{result:string, order_id:?int, charge_id:?int, error:?string} */
	private static function result( string $result, ?int $orderId, ?int $chargeId, ?string $error = null ): array {
		return array(
			'result'    => $result,
			'order_id'  => $orderId,
			'charge_id' => $chargeId,
			'error'     => $error,
		);
	}

	// ── Fila ────────────────────────────────────────────────────────────────

	/** Conferência na fila (webhook, cartão aprovado sem confirmação, consulta periódica). */
	public static function queueCheck( string $gatewayId, string $reference, string $source, int $delay = 0, int $eventId = 0, ?string $unique = null ): int {
		$payload = array(
			'gateway'   => $gatewayId,
			'reference' => $reference,
			'source'    => $source,
		);
		if ( $eventId > 0 ) {
			$payload['event'] = $eventId;
		}
		return Queue::push(
			'payment_check',
			$payload,
			array(
				'delay'    => max( 0, $delay ),
				// Chave por minuto: uma tarefa que esgotou as tentativas não bloqueia as próximas.
				'unique'   => $unique ?? substr( 'pay:chk:' . $gatewayId . ':' . $reference . ':' . gmdate( 'YmdHi', time() + max( 0, $delay ) ), 0, 120 ),
				'attempts' => 8,
			)
		);
	}

	/**
	 * Tarefa payment_check: {gateway, reference, source, event?}.
	 *
	 * @param mixed $payload
	 * @throws PaymentException o gateway não respondeu (a fila tenta de novo: 30 s, 2 min, 8 min...)
	 */
	public static function job( $payload ): void {
		$payload   = is_array( $payload ) ? $payload : array();
		$gatewayId = sanitize_key( (string) ( $payload['gateway'] ?? '' ) );
		$reference = (string) ( $payload['reference'] ?? '' );
		$eventId   = (int) ( $payload['event'] ?? 0 );
		$source    = sanitize_key( (string) ( $payload['source'] ?? 'queue' ) );

		if ( '' === $gatewayId || ! preg_match( '/^[A-Za-z0-9_.:-]{1,120}$/', $reference ) ) {
			self::closeEvent( $eventId, null, 'Notificação sem pagamento válido.' );
			return;
		}

		try {
			$result = self::check( $gatewayId, $reference, $source );
		} catch ( PaymentException $e ) {
			if ( $e->isRetryable() ) {
				self::noteEvent( $eventId, $e->getMessage() );
				throw $e;
			}
			self::closeEvent( $eventId, null, $e->getMessage() );
			return;
		}

		// Aviso que trouxe um pagamento de verdade desta loja: os webhooks funcionam.
		if ( 'webhook' === $source && null !== $result['order_id'] ) {
			self::noteWebhook( $gatewayId );
		}
		self::closeEvent( $eventId, $result['order_id'], $result['error'] );
	}

	/** Cancelamento das cobranças abertas na fila (pedido cancelado ou já pago). */
	public static function queueCancel( int $orderId, string $reason ): int {
		return Queue::push(
			'payment_cancel',
			array(
				'order'  => $orderId,
				'reason' => $reason,
			),
			array(
				'unique'   => 'pay:cancel:' . $orderId . ':' . gmdate( 'YmdHi' ),
				'attempts' => 6,
			)
		);
	}

	/**
	 * Tarefa payment_cancel: {order, reason}.
	 *
	 * @param mixed $payload
	 * @throws PaymentException o gateway não respondeu (a fila tenta de novo)
	 */
	public static function cancelJob( $payload ): void {
		$orderId = is_array( $payload ) ? (int) ( $payload['order'] ?? 0 ) : 0;
		if ( $orderId > 0 ) {
			self::cancelOpenCharges( $orderId );
		}
	}

	/**
	 * Cancela no gateway as cobranças ainda abertas de um pedido que não pode
	 * mais recebê-las (cancelado ou já pago). Confere cada uma antes: pode ter
	 * sido paga agora (aí vale o pagamento).
	 *
	 * @return int cobranças canceladas
	 * @throws PaymentException o gateway não respondeu
	 */
	public static function cancelOpenCharges( int $orderId ): int {
		$cancelled = array();
		$label     = '';

		foreach ( Charges::openForOrder( $orderId ) as $charge ) {
			$gateway = Gateways::get( (string) $charge['gateway'] );
			if ( null === $gateway ) {
				continue;
			}

			$check = self::check( $gateway->id(), (string) $charge['reference'], 'cancel' );
			if ( ! in_array( $check['result'], array( 'pending', 'in_process' ), true ) ) {
				continue;
			}

			// O pedido voltou a esperar esta cobrança (reaberto)? Não cancela.
			$order = OrderBridge::find( $orderId );
			if ( null !== $order && ! OrderBridge::isPaid( $order ) && ! OrderBridge::isClosedForPayment( $order ) ) {
				continue;
			}

			try {
				Charges::record( $orderId, $gateway->cancel( (string) $charge['reference'] ) );
				$cancelled[] = (string) $charge['reference'];
				$label       = $gateway->label();
			} catch ( PaymentException $e ) {
				if ( $e->isRetryable() ) {
					throw $e;
				}
				// Não deu para cancelar (cartão em análise, status mudou): a próxima conferência acerta.
				OrderBridge::log( 'Cobrança ' . $charge['reference'] . ' do pedido ' . $orderId . ' não foi cancelada: ' . $e->getMessage() );
			}
		}

		if ( ! empty( $cancelled ) ) {
			OrderBridge::event(
				$orderId,
				'payment_charge_cancelled',
				1 === count( $cancelled )
					? sprintf( 'Cobrança em aberto cancelada no %s: o cliente não consegue mais pagá-la.', $label )
					: sprintf( '%d cobranças em aberto canceladas no %s: o cliente não consegue mais pagá-las.', count( $cancelled ), $label ),
				array( 'references' => $cancelled )
			);
		}
		return count( $cancelled );
	}

	// ── Ganchos ─────────────────────────────────────────────────────────────

	/**
	 * drope_delivery_order_cancelled: a loja cancelou. Cobranças abertas
	 * (Pix ainda válido) são canceladas no gateway, senão o cliente ainda
	 * poderia pagar um pedido cancelado.
	 *
	 * @param mixed $orderId
	 */
	public static function onOrderCancelled( $orderId ): void {
		$orderId = (int) $orderId;
		if ( $orderId > 0 && count( Charges::openForOrder( $orderId ) ) > 0 ) {
			self::queueCancel( $orderId, 'cancelled' );
		}
	}

	/**
	 * drope_delivery_payment_reconcile: o motor vai cancelar um pedido com a
	 * cobrança online vencida. Última conferência no gateway (webhook perdido).
	 * Nunca segura o motor: sem resposta do gateway, a conferência vai para a
	 * fila (e um pagamento que chegar depois reabre o pedido, regra do motor).
	 *
	 * @param mixed $row linha do pedido
	 */
	public static function beforeExpire( $row ): void {
		if ( ! is_array( $row ) || empty( $row['id'] ) ) {
			return;
		}

		foreach ( self::chargesToCheck( $row ) as $charge ) {
			if ( ! self::hasBudget() ) {
				self::queueCheck( (string) $charge['gateway'], (string) $charge['reference'], 'expiry' );
				continue;
			}
			try {
				$result = self::timed( static fn () => self::check( (string) $charge['gateway'], (string) $charge['reference'], 'expiry', 8 ) );
				if ( in_array( $result['result'], array( 'paid', 'paid_after_cancel', 'already_paid' ), true ) ) {
					return;
				}
			} catch ( \Throwable $e ) {
				OrderBridge::log( 'Conferência antes de expirar o pedido ' . $row['id'] . ' falhou: ' . $e->getMessage() );
				self::queueCheck( (string) $charge['gateway'], (string) $charge['reference'], 'expiry', 60 );
			}
		}
	}

	/**
	 * Cobranças a conferir de um pedido: as abertas do registro ou, num pedido
	 * do 2.2.1 sem registro, a cobrança atual.
	 *
	 * @return list<array{gateway:string, reference:string}>
	 */
	private static function chargesToCheck( array $row ): array {
		$list = array();
		foreach ( array_slice( Charges::openForOrder( (int) $row['id'] ), 0, 3 ) as $charge ) {
			$list[] = array(
				'gateway'   => (string) $charge['gateway'],
				'reference' => (string) $charge['reference'],
			);
		}
		$reference = (string) ( $row['payment_reference'] ?? '' );
		if ( empty( $list ) && '' !== $reference ) {
			$gatewayId = '' !== (string) ( $row['payment_gateway'] ?? '' ) ? (string) $row['payment_gateway'] : Gateways::legacyId();
			if ( '' !== $gatewayId && null === Charges::find( $gatewayId, $reference ) ) {
				$list[] = array(
					'gateway'   => $gatewayId,
					'reference' => $reference,
				);
			}
		}
		return $list;
	}

	/**
	 * drope_delivery_every_minute: consulta as cobranças abertas (webhook
	 * perdido ou site sem HTTPS, onde o gateway não avisa). Pix ainda
	 * válido: a cada 90 s (5 min quando os webhooks estão chegando);
	 * o resto (cartão em análise, Pix vencido ainda sem baixa): a cada 15 min
	 * nos 3 primeiros dias e uma vez por dia até 30 dias (gateway que ficou
	 * fora, ex.: licença do PRO vencida: o que foi pago nesse meio tempo
	 * ainda reabre o pedido quando ele volta).
	 *
	 * Só as cobranças de gateways registrados: as de um gateway que saiu
	 * esperam paradas (sem tarefa inútil na fila) até ele voltar.
	 */
	public static function poll(): void {
		$gateways = array_keys( Gateways::all() );
		if ( empty( $gateways ) ) {
			return;
		}
		$now    = time();
		$since  = gmdate( 'Y-m-d H:i:s', $now - self::POLL_WINDOW );
		$queued = 0;

		$livePix = DB::query( 'payments' )
			->where( 'method', 'pix' )
			->whereIn( 'status', Charges::OPEN )
			->whereIn( 'gateway', $gateways )
			->where( 'expires_at', '>', gmdate( 'Y-m-d H:i:s', $now - 10 * MINUTE_IN_SECONDS ) )
			->where( 'checked_at', '<', gmdate( 'Y-m-d H:i:s', $now - 80 ) )
			->orderBy( 'checked_at' )
			->limit( 20 )
			->get();

		foreach ( $livePix as $charge ) {
			$interval = self::webhooksWorking( (string) $charge['gateway'] ) ? 5 * MINUTE_IN_SECONDS : 90;
			if ( $now - (int) strtotime( $charge['checked_at'] . ' UTC' ) >= $interval - 10 ) {
				$queued += self::queuePoll( $charge, $now );
			}
		}

		$others = DB::query( 'payments' )
			->whereIn( 'status', Charges::OPEN )
			->whereIn( 'gateway', $gateways )
			->where( 'created_at', '>', $since )
			->where( 'checked_at', '<', gmdate( 'Y-m-d H:i:s', $now - 15 * MINUTE_IN_SECONDS ) )
			->orderBy( 'checked_at' )
			->limit( max( 0, 20 - $queued ) )
			->get();

		foreach ( $others as $charge ) {
			$queued += self::queuePoll( $charge, $now );
		}

		// Mais de 3 dias ainda abertas: uma vez por dia, até 30 dias.
		$late = DB::query( 'payments' )
			->whereIn( 'status', Charges::OPEN )
			->whereIn( 'gateway', $gateways )
			->where( 'created_at', '<=', $since )
			->where( 'created_at', '>', gmdate( 'Y-m-d H:i:s', $now - self::LATE_WINDOW ) )
			->where( 'checked_at', '<', gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) )
			->orderBy( 'checked_at' )
			->limit( max( 0, min( 5, 20 - $queued ) ) )
			->get();

		foreach ( $late as $charge ) {
			$queued += self::queuePoll( $charge, $now );
		}
	}

	/**
	 * Cobranças abertas de gateways que não estão registrados agora (PRO
	 * desativado ou licença vencida): ninguém confere enquanto isso. Para o
	 * aviso do painel (Configurações › Pagamento online).
	 *
	 * @return array{count:int, orders:list<int>} count: pedidos; orders: os números dos mais novos (até 10)
	 */
	public static function orphans(): array {
		$charges = DB::query( 'payments' )
			->whereIn( 'status', Charges::OPEN )
			->whereNotIn( 'gateway', array_keys( Gateways::all() ) )
			->where( 'created_at', '>', gmdate( 'Y-m-d H:i:s', time() - self::LATE_WINDOW ) )
			->orderBy( 'id', 'desc' )
			->limit( 200 )
			->get();

		$ids = array();
		foreach ( $charges as $charge ) {
			$ids[ (int) $charge['order_id'] ] = true;
		}
		$numbers = array();
		foreach ( array_slice( array_keys( $ids ), 0, 10 ) as $orderId ) {
			$order = OrderBridge::find( $orderId );
			if ( null !== $order ) {
				$numbers[] = (int) $order['order_number'];
			}
		}
		return array(
			'count'  => count( $ids ),
			'orders' => $numbers,
		);
	}

	private static function queuePoll( array $charge, int $now ): int {
		Charges::touchChecked( (int) $charge['id'] );
		self::queueCheck(
			(string) $charge['gateway'],
			(string) $charge['reference'],
			'poll',
			0,
			0,
			'pay:poll:' . (int) $charge['id'] . ':' . (int) floor( $now / 60 )
		);
		return 1;
	}

	/**
	 * rest_request_before_callbacks: o cliente está na tela "aguardando
	 * pagamento" (GET /store/orders/{token}/payment a cada poucos segundos).
	 * De vez em quando confere a cobrança no gateway, para confirmar na hora
	 * mesmo quando o webhook não chega (site sem HTTPS, aviso bloqueado).
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed
	 */
	public static function onRestRequest( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request || 'GET' !== $request->get_method() ) {
			return $response;
		}
		$route = (string) $request->get_route();
		if ( ! str_starts_with( $route, '/' . RestApi::NS . '/store/orders/' )
			|| ! preg_match( '#/store/orders/([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})/payment$#', $route, $m ) ) {
			return $response;
		}

		try {
			self::refreshAwaiting( $m[1] );
		} catch ( \Throwable $e ) {
			OrderBridge::log( 'Conferência da tela de pagamento falhou: ' . $e->getMessage() );
		}
		return $response;
	}

	private static function refreshAwaiting( string $token ): void {
		$order = OrderBridge::findByToken( $token );
		if ( null === $order || 'pending' !== (string) $order['payment_status'] || empty( $order['payment_expires_at'] ) ) {
			return;
		}
		$charges = array_slice( Charges::openForOrder( (int) $order['id'] ), 0, 2 );
		if ( empty( $charges ) ) {
			return;
		}

		$gap = self::webhooksWorking( (string) $charges[0]['gateway'] ) ? 60 : 15;
		$now = time();
		$due = array_filter( $charges, static fn ( array $c ): bool => $now - (int) strtotime( $c['checked_at'] . ' UTC' ) >= $gap );
		if ( empty( $due ) || ! RateLimiter::hit( 'pay-refresh:' . (int) $order['id'], 1, $gap ) ) {
			return;
		}

		foreach ( $due as $charge ) {
			$result = self::check( (string) $charge['gateway'], (string) $charge['reference'], 'refresh', 5 );
			if ( in_array( $result['result'], array( 'paid', 'paid_after_cancel', 'already_paid' ), true ) ) {
				return;
			}
		}
	}

	// ── Webhooks ────────────────────────────────────────────────────────────

	/** Um webhook válido chegou (as consultas periódicas podem ser mais espaçadas). */
	public static function noteWebhook( string $gatewayId ): void {
		$seen = get_option( self::WEBHOOK_OPTION );
		$seen = is_array( $seen ) ? $seen : array();
		if ( (int) ( $seen[ $gatewayId ] ?? 0 ) < time() - 10 * MINUTE_IN_SECONDS ) {
			$seen[ $gatewayId ] = time();
			update_option( self::WEBHOOK_OPTION, $seen, false );
		}
	}

	/** Os webhooks deste gateway chegaram nos últimos 2 dias? */
	public static function webhooksWorking( string $gatewayId ): bool {
		$seen = get_option( self::WEBHOOK_OPTION );
		return is_array( $seen ) && (int) ( $seen[ $gatewayId ] ?? 0 ) > time() - 2 * DAY_IN_SECONDS;
	}

	/** Quando chegou o último webhook válido (timestamp) ou null. */
	public static function lastWebhookAt( string $gatewayId ): ?int {
		$seen = get_option( self::WEBHOOK_OPTION );
		$at   = is_array( $seen ) ? (int) ( $seen[ $gatewayId ] ?? 0 ) : 0;
		return $at > 0 ? $at : null;
	}

	/** Notificação processada (payment_events). */
	private static function closeEvent( int $eventId, ?int $orderId, ?string $error ): void {
		if ( $eventId <= 0 ) {
			return;
		}
		$data = array(
			'processed_at' => DB::now(),
			'error'        => null !== $error ? mb_substr( $error, 0, 500 ) : null,
		);
		if ( null !== $orderId ) {
			$data['order_id'] = $orderId;
		}
		DB::query( 'payment_events' )->where( 'id', $eventId )->update( $data );
	}

	/** Notificação ainda pendente, com o último erro (a fila tenta de novo). */
	private static function noteEvent( int $eventId, string $error ): void {
		if ( $eventId > 0 ) {
			DB::query( 'payment_events' )->where( 'id', $eventId )->update( array( 'error' => mb_substr( $error, 0, 500 ) ) );
		}
	}

	// ── Tempo gasto em consultas fora da fila ───────────────────────────────

	private static function hasBudget(): bool {
		return self::$spent < self::INLINE_BUDGET;
	}

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	private static function timed( callable $callback ) {
		$start = microtime( true );
		try {
			return $callback();
		} finally {
			self::$spent += microtime( true ) - $start;
		}
	}
}
