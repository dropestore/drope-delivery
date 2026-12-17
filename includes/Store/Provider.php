<?php
/**
 * Loja: Configurações, horários de funcionamento e abrir/fechar na hora.
 *
 * Também guarda as regras de horário (Hours), o "ao vivo" do topo do painel
 * (LiveStatus), a capa do perfil (ProfileCover), as redes sociais
 * (SocialLinks) e a chave Pix (PixKey).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Store;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Http\Panel\Router;
use DropeDelivery\Store\Controllers\BusinessHoursController;
use DropeDelivery\Store\Controllers\StoreController;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );
	}

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::MANAGE,
			),
			static function ( Router $r ): void {
				$r->get( '/store', array( StoreController::class, 'index' ) );
				$r->patch( '/store', array( StoreController::class, 'update' ) );
				$r->put( '/store', array( StoreController::class, 'update' ) );

				$r->get( '/store/hours', array( BusinessHoursController::class, 'index' ) );
				$r->patch( '/store/hours', array( BusinessHoursController::class, 'update' ) );
				$r->put( '/store/hours', array( BusinessHoursController::class, 'update' ) );

				// Abrir/fechar na hora: quem atende pedidos também pode (botão no topo do painel).
				$r->patch( '/store/force-status', array( BusinessHoursController::class, 'forceStatus' ) )->can( Capabilities::ORDERS );
			}
		);
	}
}
