<?php
/**
 * A página atual usa a loja? Decidido antes do <head> (para o CSS ir no
 * <head>, o SEO e o PWA), olhando o conteúdo da página: shortcodes, blocos
 * e widgets do Elementor do DROPE Delivery, e as páginas da loja escolhidas
 * nas configurações. Quem tiver outro jeito de pôr a loja numa página usa
 * os filtros drope_delivery_is_store_page / drope_delivery_is_store_app_page.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Page {

	private static ?array $memo = null;

	/** Alguma tela da loja (qualquer uma). */
	public static function isStore(): bool {
		return self::detect()['any'];
	}

	/** A loja completa (view "app"): SEO da loja, PWA, JSON-LD. */
	public static function isApp(): bool {
		return self::detect()['app'];
	}

	/** Página de acompanhamento. */
	public static function isTracking(): bool {
		return self::detect()['tracking'];
	}

	/** @return array{any:bool, app:bool, tracking:bool} */
	private static function detect(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		$any      = false;
		$app      = false;
		$tracking = false;
		$post     = is_singular() ? get_post() : null;

		if ( $post instanceof \WP_Post ) {
			$id      = (int) $post->ID;
			$content = (string) $post->post_content;

			$app      = (int) Settings::get( 'pages.store', 0 ) === $id
				|| (bool) preg_match( '/\[drope_delivery(?:\s|\]|\/)/', $content )
				|| str_contains( $content, '<!-- wp:drope-delivery/store' )
				|| str_contains( $content, '[drope-delivery-products' );
			$tracking = (int) Settings::get( 'pages.track', 0 ) === $id
				|| str_contains( $content, '[drope_delivery_tracking' )
				|| str_contains( $content, '<!-- wp:drope-delivery/tracking' )
				|| str_contains( $content, '[drope-delivery-track-order' );
			$any      = $app || $tracking
				|| str_contains( $content, '[drope_delivery' )
				|| str_contains( $content, '[drope-delivery' )
				|| str_contains( $content, '<!-- wp:drope-delivery/' );

			if ( ! $any && class_exists( '\Elementor\Plugin' ) ) {
				$data = get_post_meta( $id, '_elementor_data', true );
				if ( is_string( $data ) && str_contains( $data, 'drope' ) ) {
					$any = true;
					$app = $app || str_contains( $data, 'drope-delivery-store' ) || str_contains( $data, 'drope_delivery_store' );
				}
			}
		}

		/**
		 * A página atual tem a loja completa (cardápio)?
		 *
		 * @param bool          $app
		 * @param \WP_Post|null $post
		 */
		$app = (bool) apply_filters( 'drope_delivery_is_store_app_page', $app, $post );

		/**
		 * A página atual tem alguma tela da loja?
		 *
		 * @param bool          $any
		 * @param \WP_Post|null $post
		 */
		$any = (bool) apply_filters( 'drope_delivery_is_store_page', $any || $app || $tracking, $post );

		return self::$memo = array(
			'any'      => $any,
			'app'      => $app,
			'tracking' => $tracking,
		);
	}

	/** wp_enqueue_scripts: CSS no <head> quando a página já é da loja. */
	public static function enqueue(): void {
		if ( self::isStore() ) {
			Assets::enqueueStyle();
		}
	}

	/**
	 * template_redirect: links com token ou hash de pedido não vão para o
	 * cache de página (cada um é único e o legado mostra dado ao vivo).
	 */
	public static function noCacheForOrders(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só lê se existe.
		$hasOrder = isset( $_GET[ Urls::TRACKING_PARAM ] ) || ( isset( $_GET['hash'] ) && self::isTracking() );
		if ( ! $hasOrder ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- constante que os plugins de cache leem (não guardar esta página); o nome é deles.
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Referrer-Policy: same-origin' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}

	/** body_class: marca as páginas da loja. */
	public static function bodyClass( array $classes ): array {
		if ( self::isStore() ) {
			$classes[] = 'dd-store-page';
		}
		return $classes;
	}
}
