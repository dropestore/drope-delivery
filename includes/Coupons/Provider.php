<?php
/**
 * Cupons de desconto: telas do painel e a devolução do uso quando o pedido
 * é cancelado. As regras ficam em CouponService (contrato §2).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Coupons;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Coupons\Controllers\CouponController;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\Router;
use DropeDelivery\Orders\Statuses;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );

		// O motor de pedidos já devolve o uso dentro da transação do cancelamento;
		// aqui é a rede de segurança para cancelamentos por outros caminhos
		// (release() é idempotente: não desconta duas vezes).
		add_action( 'drope_delivery_order_cancelled', array( self::class, 'onOrderCancelled' ), 5, 1 );
	}

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::MANAGE,
				'module' => 'coupons',
			),
			static function ( Router $r ): void {
				$r->get( '/coupons', array( CouponController::class, 'index' ) );
				$r->get( '/coupons/create', array( CouponController::class, 'create' ) );
				$r->post( '/coupons', array( CouponController::class, 'store' ) );
				$r->get( '/coupons/{coupon}/edit', array( CouponController::class, 'edit' ) )->whereNumber( 'coupon' );
				$r->patch( '/coupons/{coupon}/toggle-active', array( CouponController::class, 'toggleActive' ) )->whereNumber( 'coupon' );
				$r->patch( '/coupons/{coupon}', array( CouponController::class, 'update' ) )->whereNumber( 'coupon' );
				$r->put( '/coupons/{coupon}', array( CouponController::class, 'update' ) )->whereNumber( 'coupon' );
				$r->delete( '/coupons/{coupon}', array( CouponController::class, 'destroy' ) )->whereNumber( 'coupon' );
			}
		);
	}

	/** @param int|string $orderId */
	public static function onOrderCancelled( $orderId ): void {
		$orderId = (int) $orderId;
		if ( $orderId <= 0 ) {
			return;
		}
		try {
			DB::transaction(
				static function () use ( $orderId ): void {
					// Trava o pedido (na mesma ordem do motor: pedido e depois cupom) e só
					// devolve se ele continua cancelado. Se alguém reabriu o pedido entre o
					// commit do cancelamento e este gancho, o uso refeito na reabertura vale.
					$row = DB::query( 'orders' )->where( 'id', $orderId )->lockForUpdate()->first();
					if ( null === $row || ! self::isCancelled( $row ) ) {
						return;
					}
					CouponService::release( $orderId );
				}
			);
		} catch ( \Throwable $e ) {
			// Não derruba os outros avisos do cancelamento; o motor já devolveu o uso na transação.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[DROPE Delivery] Cupom não devolvido no pedido ' . $orderId . ': ' . $e->getMessage() );
			}
		}
	}

	private static function isCancelled( array $order ): bool {
		if ( ! class_exists( Statuses::class ) ) {
			return false;
		}
		$status = Statuses::find( (int) $order['status_id'] );
		return null !== $status && ! empty( $status['is_cancellation'] );
	}
}
