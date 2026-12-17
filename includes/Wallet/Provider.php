<?php
/**
 * Saldo dos clientes (carteira): liga o razão ao pedido, à loja, ao painel e
 * à fila. As extensões dão saldo pela fachada Wallet\Wallet (docs/contratos.md, "Saldo").
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		// Pedido: saldo no contexto, na cotação e na criação.
		add_filter( 'drope_delivery_place_context', array( Checkout::class, 'context' ), 20 );
		add_action( 'drope_delivery_quote', array( Checkout::class, 'quote' ), 99, 3 );
		add_filter( 'drope_delivery_payment_methods', array( Checkout::class, 'methods' ), 20, 2 );
		add_filter( 'drope_delivery_is_online_payment', array( Checkout::class, 'online' ), 99, 3 );
		add_action( 'drope_delivery_order_placing', array( Checkout::class, 'placing' ), 5, 2 );
		add_filter( 'drope_delivery_order_public_view', array( Checkout::class, 'publicView' ), 10, 2 );

		// Vida do pedido (antes dos outros ouvintes: o saldo volta primeiro).
		add_action( 'drope_delivery_order_cancelled', array( Lifecycle::class, 'cancelled' ), 5 );
		add_action( 'drope_delivery_order_expired', array( Lifecycle::class, 'expired' ), 5 );
		add_action( 'drope_delivery_order_restored', array( Lifecycle::class, 'restored' ), 5 );
		add_action( 'drope_delivery_order_event', array( Lifecycle::class, 'event' ), 10, 4 );
		add_action( 'drope_delivery_orders_merged', array( Lifecycle::class, 'merged' ), 5, 2 );
		add_action( 'drope_delivery_order_deleted', array( Lifecycle::class, 'deleted' ), 5 );
		add_action( 'drope_delivery_customer_phone_changed', array( Lifecycle::class, 'phoneChanged' ), 10, 3 );

		// Fila: vencidos e acerto, uma vez por dia.
		add_action( 'drope_delivery_daily', array( Lifecycle::class, 'daily' ) );
		add_action( 'drope_delivery_job_' . Lifecycle::JOB, array( Lifecycle::class, 'job' ) );

		// Loja: saldo de quem provou ser o dono do telefone.
		add_action( 'drope_delivery_rest_init', array( StoreRoutes::class, 'routes' ) );

		// Painel: só leitura (dar crédito é das extensões).
		add_filter( 'drope_delivery_customer_profile', array( Panel::class, 'profile' ), 5, 2 );
		add_filter( 'drope_delivery_customer_credits', array( Panel::class, 'credits' ), 5, 2 );
		add_filter( 'drope_delivery_customer_credit_balance', array( Panel::class, 'creditBalance' ), 5, 2 );
		add_action( 'drope_delivery_panel_routes', array( Panel::class, 'routes' ) );
	}
}
