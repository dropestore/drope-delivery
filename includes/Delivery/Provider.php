<?php
/**
 * Entrega: zonas (bairros e faixas de CEP), taxa de entrega e CEP.
 *
 * Painel (Configurações › Entrega): /dashboard/delivery-zones*.
 * Loja online (REST pública): /store/cep/{cep} e /store/delivery/quote.
 * Contratos em docs/contratos.md §4.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Delivery;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Delivery\Controllers\DeliveryZoneController;
use DropeDelivery\Http\Panel\Router;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );
		add_action( 'drope_delivery_rest_init', array( PublicRoutes::class, 'register' ) );
	}

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::MANAGE,
			),
			static function ( Router $r ): void {
				$r->get( '/delivery-zones', array( DeliveryZoneController::class, 'index' ) );
				$r->post( '/delivery-zones', array( DeliveryZoneController::class, 'store' ) );
				// Antes de /delivery-zones/{zone}, para "reorder" não virar id.
				$r->patch( '/delivery-zones/reorder', array( DeliveryZoneController::class, 'reorder' ) );
				$r->patch( '/delivery-zones/{zone}/toggle', array( DeliveryZoneController::class, 'toggle' ) )->whereNumber( 'zone' );
				$r->patch( '/delivery-zones/{zone}', array( DeliveryZoneController::class, 'update' ) )->whereNumber( 'zone' );
				$r->put( '/delivery-zones/{zone}', array( DeliveryZoneController::class, 'update' ) )->whereNumber( 'zone' );
				$r->delete( '/delivery-zones/{zone}', array( DeliveryZoneController::class, 'destroy' ) )->whereNumber( 'zone' );
			}
		);
	}
}
