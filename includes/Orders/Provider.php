<?php
/**
 * Pedidos: rotas públicas da loja, telas do painel e tarefas periódicas.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Http\Panel\Router;
use DropeDelivery\Orders\Http\StoreController;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_rest_init', array( StoreController::class, 'routes' ) );
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );
		add_action( 'drope_delivery_every_minute', array( self::class, 'everyMinute' ) );

		// Configurações de pagamento mudaram: a cotação desta requisição relê os gateways.
		add_action( 'drope_delivery_settings_updated', array( Placement::class, 'flush' ) );
	}

	/** Telas de pedidos do painel (gestor, histórico, detalhes, PDV). */
	public static function routes( Router $r ): void {
		if ( class_exists( Controllers\Routes::class ) ) {
			Controllers\Routes::register( $r );
		}
	}

	/** A cada minuto: cobranças online vencidas e agendados que chegaram na hora de preparar. */
	public static function everyMinute(): void {
		try {
			OrderService::expireUnpaid();
		} finally {
			ScheduledRelease::tick();
		}
	}
}
