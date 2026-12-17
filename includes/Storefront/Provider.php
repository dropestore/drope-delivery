<?php
/**
 * Loja online: vitrine, sacola, checkout, pedido, acompanhamento, meus
 * pedidos, promoções e PWA.
 *
 * Shortcodes desta área: [drope_delivery] (loja completa) e
 * [drope_delivery_tracking] (acompanhamento). Os outros (do 2.2.1, blocos e
 * Elementor) são da área Integrações e chamam Storefront\Renderer::render().
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Http\Panel\Router;
use DropeDelivery\Storefront\Controllers\WelcomeController;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		// Boas-vindas: padrões nas configurações e a tela no painel.
		add_filter( 'drope_delivery_settings_defaults', array( Welcome::class, 'settingsDefaults' ) );
		add_action( 'drope_delivery_panel_routes', array( self::class, 'panelRoutes' ) );

		add_action( 'init', array( Pwa::class, 'maybeServeWorker' ), 1 );
		add_action( 'init', array( self::class, 'shortcodes' ) );
		add_action( 'init', array( Assets::class, 'register' ), 20 );

		add_action( 'drope_delivery_rest_init', array( Rest::class, 'register' ) );
		// Contagem anônima de instalações do aplicativo da loja (Configurações › Aplicativo).
		add_action( 'drope_delivery_rest_init', array( Pwa::class, 'routes' ) );
		add_filter( 'drope_delivery_store_settings_props', array( Pwa::class, 'settingsProps' ) );

		add_action( 'wp_enqueue_scripts', array( Page::class, 'enqueue' ) );
		add_action( 'template_redirect', array( Page::class, 'noCacheForOrders' ) );
		add_filter( 'body_class', array( Page::class, 'bodyClass' ) );
		add_filter( 'document_title_parts', array( Seo::class, 'title' ) );
		add_action( 'wp_head', array( Seo::class, 'head' ), 2 );
		add_action( 'wp_head', array( Pwa::class, 'head' ), 3 );
		add_action( 'wp_footer', array( Layer::class, 'print' ), 5 );

		add_filter( 'theme_page_templates', array( Canvas::class, 'register' ) );
		add_filter( 'template_include', array( Canvas::class, 'template' ), 99 );
		add_action( 'wp_enqueue_scripts', array( Canvas::class, 'styles' ), 999 );

		add_action( 'drope_delivery_cache_bumped', array( PageCache::class, 'bumped' ) );
	}

	/** Painel › Fidelização › Boas-vindas (grátis). */
	public static function panelRoutes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::MANAGE,
				'module' => 'welcome',
			),
			static function ( Router $r ): void {
				$r->get( '/fidelidade/boas-vindas', array( WelcomeController::class, 'index' ) );
				$r->patch( '/fidelidade/boas-vindas', array( WelcomeController::class, 'update' ) );
			}
		);
	}

	public static function shortcodes(): void {
		add_shortcode( 'drope_delivery', array( self::class, 'storeShortcode' ) );
		add_shortcode( 'drope_delivery_tracking', array( self::class, 'trackingShortcode' ) );
	}

	/** [drope_delivery category="pizzas" search="1" categories="1"] */
	public static function storeShortcode( $atts ): string {
		$atts            = is_array( $atts ) ? $atts : array();
		$atts['context'] = 'shortcode';
		return Renderer::render( 'app', $atts );
	}

	/** [drope_delivery_tracking] — o pedido vem do link (?pedido=<token>). */
	public static function trackingShortcode( $atts ): string {
		$atts = is_array( $atts ) ? $atts : array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- link público do 2.2.1.
		if ( empty( $atts['legacy_hash'] ) && isset( $_GET['hash'] ) && ! isset( $_GET[ Urls::TRACKING_PARAM ] ) ) {
			$atts['legacy_hash'] = sanitize_text_field( wp_unslash( (string) $_GET['hash'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$atts['context'] = 'shortcode';
		return Renderer::render( 'tracking', $atts );
	}
}
