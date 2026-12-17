<?php
/**
 * Cupom recusado na hora de usar (CouponService::redeem). A mensagem é
 * segura para mostrar ao cliente (pt-BR, a mesma do SaaS).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Coupons;

defined( 'ABSPATH' ) || exit;

class CouponException extends \RuntimeException {

	/**
	 * Motivo: invalid, expired, not_started, exhausted, audience, first_order,
	 * customer_limit, min_order, not_applicable.
	 */
	private string $reason;

	public function __construct( string $message, string $reason = 'invalid' ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Código de erro do pedido (Placement): 'coupon_exhausted' quando acabou
	 * a vaga (limite total ou por cliente), 'coupon_invalid' no resto.
	 */
	public function errorCode(): string {
		return in_array( $this->reason, array( 'exhausted', 'customer_limit' ), true ) ? 'coupon_exhausted' : 'coupon_invalid';
	}
}
