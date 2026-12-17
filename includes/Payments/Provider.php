<?php
/**
 * Pagamentos: Pix com a chave da loja e a infraestrutura do pagamento
 * online (registro de gateways, cobranças, conciliação, estorno, rotas da
 * loja e o Pix no acompanhamento).
 *
 * Os gateways (Mercado Pago; Stripe e Efí) são do PRO: ele os registra pelo
 * filtro drope_delivery_payment_gateways, com os webhooks e as telas deles.
 * Sem gateway, a loja oferece o Pix com a chave da loja e o pagamento na
 * entrega.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

use DropeDelivery\Payments\Http\StoreController;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		// Rotas da loja online: cobrar o cartão e gerar outro Pix.
		add_action( 'drope_delivery_rest_init', array( StoreController::class, 'routes' ) );

		// Fila.
		add_action( 'drope_delivery_job_payment_check', array( Reconciler::class, 'job' ) );
		add_action( 'drope_delivery_job_payment_cancel', array( Reconciler::class, 'cancelJob' ) );

		// Motor de pedidos.
		add_action( 'drope_delivery_payment_reconcile', array( Reconciler::class, 'beforeExpire' ) );
		add_action( 'drope_delivery_order_cancelled', array( Reconciler::class, 'onOrderCancelled' ) );
		add_filter( 'drope_delivery_order_public_view', array( self::class, 'publicView' ), 10, 2 );

		// Conferência das cobranças abertas (webhook perdido, site sem HTTPS).
		add_action( 'drope_delivery_every_minute', array( Reconciler::class, 'poll' ) );
		add_filter( 'rest_request_before_callbacks', array( Reconciler::class, 'onRestRequest' ), 10, 3 );

		// Painel: o dono libera o cartão online pausado por muitas recusas (aviso do Início).
		add_action( 'drope_delivery_panel_routes', array( self::class, 'panelRoutes' ) );
	}

	/** POST /dashboard/payments/card-pause/resume: libera o cartão online antes do fim da pausa (CardBreaker). */
	public static function panelRoutes( \DropeDelivery\Http\Panel\Router $r ): void {
		$r->post(
			'/dashboard/payments/card-pause/resume',
			static function (): \DropeDelivery\Http\Panel\Response {
				if ( ! CardBreaker::resume( get_current_user_id() ) ) {
					return \DropeDelivery\Http\Panel\Response::back()->with( 'success', 'O cartão online já estava liberado.' );
				}
				return \DropeDelivery\Http\Panel\Response::back()->with( 'success', 'Cartão online liberado. A contagem de cartões recusados recomeçou do zero.' );
			}
		)->can( \DropeDelivery\Core\Capabilities::MANAGE );
	}

	/**
	 * Acompanhamento do pedido: o Pix para pagar (online ainda válido ou o da
	 * chave da loja, como no "Pix na entrega"). Null quando não há o que pagar.
	 *
	 * @param mixed $view
	 * @param mixed $row
	 * @return mixed
	 */
	public static function publicView( $view, $row ) {
		if ( ! is_array( $view ) || ! is_array( $row ) ) {
			return $view;
		}
		try {
			$view['pix'] = Gateways::pixFor( $row );
		} catch ( \Throwable $e ) {
			$view['pix'] = null;
		}
		return $view;
	}
}
