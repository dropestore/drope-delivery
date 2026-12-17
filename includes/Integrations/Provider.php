<?php
/**
 * Integrações: páginas prontas, Elementor, blocos do editor e shortcodes.
 * Com o WooCommerce ativo, a equipe continua entrando no painel (WooCommerceCompat).
 *
 * Tudo o que põe a loja dentro de uma página do site passa por View::render(),
 * que chama o Storefront\Renderer (área Loja online).
 *
 * Rotas do painel:
 *   GET  /dashboard/paginas           tela "Páginas e Elementor" (manage_options)
 *   POST /dashboard/paginas           cria ou refaz uma página {page, builder, layout?}
 *   POST /dashboard/paginas/todas     cria as que faltam {builder?}
 *   POST /dashboard/paginas/publicar  publica ou tira da lixeira {page}
 *   POST /dashboard/paginas/usar      usa uma página que já existe {page, id}
 *   POST /dashboard/paginas/inicial   cardápio como página inicial {enable}
 *   GET  /dashboard/boas-vindas       primeiros passos (Capabilities::MANAGE)
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Http\Panel\Router;
use DropeDelivery\Integrations\Controllers\PagesController;
use DropeDelivery\Integrations\Controllers\WelcomeController;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		Shortcodes::hooks();
		Blocks::hooks();
		Assets::hooks();
		Elementor\Loader::hooks();
		WooCommerceCompat::hooks();

		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );
		add_filter( 'display_post_states', array( self::class, 'postStates' ), 10, 2 );
	}

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => 'manage_options',
			),
			static function ( Router $r ): void {
				$r->get( '/paginas', array( PagesController::class, 'index' ) );
				$r->post( '/paginas', array( PagesController::class, 'store' ) );
				$r->post( '/paginas/todas', array( PagesController::class, 'createAll' ) );
				$r->post( '/paginas/publicar', array( PagesController::class, 'publish' ) );
				$r->post( '/paginas/usar', array( PagesController::class, 'adopt' ) );
				$r->post( '/paginas/inicial', array( PagesController::class, 'front' ) );
			}
		);

		$r->get( '/dashboard/boas-vindas', array( WelcomeController::class, 'index' ) )->can( Capabilities::MANAGE );
	}

	/**
	 * Lista de páginas do WordPress: marca as páginas da loja ("— Cardápio do
	 * DROPE Delivery"), para ninguém apagar sem querer.
	 *
	 * @param array<string,string> $states
	 * @param \WP_Post|mixed       $post
	 * @return array<string,string>
	 */
	public static function postStates( $states, $post ): array {
		$states = is_array( $states ) ? $states : array();
		if ( ! $post instanceof \WP_Post || 'page' !== $post->post_type ) {
			return $states;
		}
		$id = (int) $post->ID;
		if ( Pages::id( 'store' ) === $id ) {
			$states['drope_delivery_store'] = 'Cardápio do DROPE Delivery';
		} elseif ( Pages::id( 'track' ) === $id ) {
			$states['drope_delivery_track'] = 'Acompanhar pedido do DROPE Delivery';
		}
		return $states;
	}
}
