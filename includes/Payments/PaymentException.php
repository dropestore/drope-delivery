<?php
/**
 * Erro de pagamento com mensagem pronta para o cliente ou o lojista
 * (pt-BR), código curto para o navegador e status HTTP sugerido.
 *
 *   throw new PaymentException( 'O gateway não respondeu. Tente de novo.', 'gateway_unavailable', 502 );
 *
 * O detalhe técnico (resposta do gateway) fica em context() e nunca vai para
 * o navegador.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

defined( 'ABSPATH' ) || exit;

class PaymentException extends \RuntimeException {

	private string $errorCode;
	private int $status;
	private array $context;

	public function __construct( string $message, string $errorCode = 'payment_error', int $status = 422, array $context = array(), ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->errorCode = $errorCode;
		$this->status    = $status;
		$this->context   = $context;
	}

	/** Código curto (order_cancelled, card_rejected, gateway_unavailable...). */
	public function errorCode(): string {
		return $this->errorCode;
	}

	/** Status HTTP sugerido para a resposta. */
	public function status(): int {
		return $this->status;
	}

	/** Detalhes técnicos (status do gateway, mensagem original). Não mostrar ao cliente. */
	public function context(): array {
		return $this->context;
	}

	/** Vale a pena tentar de novo mais tarde (rede, gateway fora do ar, limite, pedido ocupado por outra operação)? */
	public function isRetryable(): bool {
		if ( in_array( $this->errorCode, array( 'gateway_unavailable', 'orders_unavailable', 'order_busy' ), true ) ) {
			return true;
		}
		if ( ! array_key_exists( 'http_status', $this->context ) ) {
			return false;
		}
		$http = (int) $this->context['http_status'];
		return 0 === $http || 429 === $http || $http >= 500;
	}

	/** Corpo de resposta para o navegador. */
	public function toArray(): array {
		return array(
			'code'    => $this->errorCode,
			'message' => $this->getMessage(),
		);
	}
}
