<?php
/**
 * Clientes: telas do painel, números de cada cliente (ouvindo os pedidos)
 * e exportação em CSV. O contrato com o motor de pedidos fica em Customers.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Customers\Controllers\CustomerController;
use DropeDelivery\Customers\Controllers\PrivacyController;
use DropeDelivery\Http\Panel\Router;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );
		Stats::hooks();
		CustomerExport::hooks();
		// Ferramentas de privacidade do WordPress (texto da política, exportar e apagar dados pessoais).
		Privacy::hooks();
	}

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::MANAGE,
				'module' => 'customers',
			),
			static function ( Router $r ): void {
				$r->get( '/customers', array( CustomerController::class, 'index' ) );
				// Endereços antigos do SaaS (por telefone).
				$r->get( '/customers/detail', array( CustomerController::class, 'detail' ) );
				// Ficha rápida do gestor de pedidos: atendentes também abrem.
				$r->get( '/customers/summary', array( CustomerController::class, 'summary' ) )->can( Capabilities::ORDERS );
				$r->delete( '/customers/addresses/{address}', array( CustomerController::class, 'destroyAddress' ) )->whereNumber( 'address' );
				$r->get( '/customers/{customer}', array( CustomerController::class, 'show' ) )->whereNumber( 'customer' );
				$r->patch( '/customers/{customer}', array( CustomerController::class, 'update' ) )->whereNumber( 'customer' );
				$r->put( '/customers/{customer}', array( CustomerController::class, 'update' ) )->whereNumber( 'customer' );
				// Apagar os dados pessoais (LGPD): a confirmação e o apagar.
				$r->get( '/customers/{customer}/personal-data', array( PrivacyController::class, 'show' ) )->whereNumber( 'customer' );
				$r->delete( '/customers/{customer}/personal-data', array( PrivacyController::class, 'destroy' ) )->whereNumber( 'customer' );
			}
		);
	}
}
