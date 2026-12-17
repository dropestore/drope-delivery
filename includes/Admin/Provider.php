<?php
/**
 * Painel: rotas gerais (início, ao vivo, extensões, boas-vindas) e as telas
 * de recursos que o site ainda não tem (upgrade).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin;

use DropeDelivery\Admin\Controllers\DashboardController;
use DropeDelivery\Admin\Controllers\EngagementController;
use DropeDelivery\Admin\Controllers\ExtensionsController;
use DropeDelivery\Core\Capabilities;
use DropeDelivery\Http\Panel\Router;
use DropeDelivery\Store\LiveStatus;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );
		// Telas bloqueadas por último: rotas de verdade (PRO, addons) passam na frente.
		add_action( 'drope_delivery_panel_routes', array( self::class, 'lockedRoutes' ), 1000 );
	}

	public static function routes( Router $r ): void {
		// Início mostra faturamento: só para quem vê relatórios (a equipe começa nos pedidos, como no SaaS).
		$r->get( '/dashboard', array( DashboardController::class, 'index' ) )->can( Capabilities::REPORTS );
		$r->get( '/dashboard/live-status', static fn () => LiveStatus::get() )->can( Capabilities::ORDERS );

		$r->get( '/dashboard/extensoes', array( ExtensionsController::class, 'index' ) )->can( 'manage_options' );
		$r->get( '/dashboard/fidelidade', array( EngagementController::class, 'index' ) )->can( Capabilities::MANAGE );
	}

	/** Cada item do menu com recurso pago vira tela de upgrade enquanto não for liberado. */
	public static function lockedRoutes( Router $r ): void {
		foreach ( Navigation::definition() as $group ) {
			foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
				$module = (string) ( $item['module'] ?? '' );
				if ( '' === $module ) {
					continue;
				}
				$info = \DropeDelivery\Core\Modules::info( $module );
				if ( 'core' !== ( $info['product'] ?? 'core' ) ) {
					$r->locked( (string) $item['href'], $module );
				}
			}
		}

		// Telas das mecânicas de fidelização (cada extensão registra a sua de verdade).
		foreach ( array_keys( Engagement::MECHANICS ) as $module ) {
			$r->locked( Engagement::href( $module ), $module );
		}
	}
}
