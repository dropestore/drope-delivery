<?php
/**
 * Endereços da loja online.
 *
 *   Urls::store()            página da loja (Configurações › páginas › loja; sem ela, o início do site)
 *   Urls::tracking($token)   acompanhamento do pedido (página de acompanhamento ou a loja + ?pedido=)
 *   Urls::rest($path)        rota pública da loja (drope-delivery/v1)
 *
 * Use Urls::tracking() em qualquer lugar que mande o link do pedido para o
 * cliente (WhatsApp, e-mail, CRM). O token do pedido é o segredo do
 * acompanhamento: nunca monte esse link com outro dado.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Urls {

	/** Modelo de página "tela cheia" (sem cabeçalho e rodapé do tema). Grave em _wp_page_template. */
	public const CANVAS_TEMPLATE = 'drope-delivery-canvas';

	/** Parâmetro do link de acompanhamento (?pedido=<token>). */
	public const TRACKING_PARAM = 'pedido';

	public static function store(): string {
		return Settings::storeUrl();
	}

	/** Página de acompanhamento configurada (ou null). */
	public static function trackingPage(): ?string {
		$id = (int) Settings::get( 'pages.track', 0 );
		if ( $id > 0 && 'publish' === get_post_status( $id ) ) {
			$url = get_permalink( $id );
			if ( $url ) {
				return (string) $url;
			}
		}
		return null;
	}

	/** Link de acompanhamento de um pedido. */
	public static function tracking( string $token ): string {
		$base = self::trackingPage() ?? self::store();
		$url  = add_query_arg( self::TRACKING_PARAM, rawurlencode( $token ), $base );

		/**
		 * Link de acompanhamento do pedido (enviado ao cliente).
		 *
		 * @param string $url
		 * @param string $token
		 */
		return (string) apply_filters( 'drope_delivery_tracking_url', $url, $token );
	}

	public static function rest( string $path = '' ): string {
		return rest_url( 'drope-delivery/v1/' . ltrim( $path, '/' ) );
	}

	/** Caminho do endereço (para o escopo do PWA): "/loja/". */
	public static function path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '' === $path ? '/' : trailingslashit( $path );
	}
}
