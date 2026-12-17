<?php
/**
 * REST pública de leitura da loja (namespace drope-delivery/v1, sem nonce:
 * a página pode estar em cache).
 *
 *   GET /store/menu      cardápio enxuto para o navegador {menu, hash} (ETag + 304)
 *   GET /store/config    dados públicos da loja + situação agora (ETag + 304)
 *   GET /store/manifest  manifesto do aplicativo (PWA)
 *
 * Respostas com "Cache-Control: no-cache": o navegador guarda, mas sempre
 * confere com o servidor (If-None-Match → 304 sem corpo).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Http\Rest\RestApi;
use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class Rest {

	/** Leituras por minuto por IP (o cardápio e a configuração por visita). */
	private const READS_PER_MINUTE = 120;

	public static function register(): void {
		$ns = RestApi::NS;

		register_rest_route(
			$ns,
			'/store/menu',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'menu' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$ns,
			'/store/config',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'config' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$ns,
			'/store/manifest',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'manifest' ),
				'permission_callback' => '__return_true',
			)
		);

		add_filter( 'rest_pre_serve_request', array( self::class, 'notModified' ), 10, 2 );
	}

	public static function menu( \WP_REST_Request $request ) {
		$limited = self::limit();
		if ( $limited ) {
			return $limited;
		}
		$client = MenuData::client();
		return self::cached( $request, $client, $client['hash'] );
	}

	public static function config( \WP_REST_Request $request ) {
		$limited = self::limit();
		if ( $limited ) {
			return $limited;
		}
		$config = StoreConfig::get();
		return self::cached( $request, $config, substr( md5( (string) wp_json_encode( $config ) ), 0, 16 ) );
	}

	public static function manifest( \WP_REST_Request $request ) {
		$limited = self::limit();
		if ( $limited ) {
			return $limited;
		}
		$manifest = Pwa::manifest();
		if ( null === $manifest ) {
			return new \WP_Error( 'pwa_disabled', 'O aplicativo da loja está desligado.', array( 'status' => 404 ) );
		}
		$response = self::cached( $request, $manifest, substr( md5( (string) wp_json_encode( $manifest ) ), 0, 16 ) );
		$response->header( 'Content-Type', 'application/manifest+json; charset=UTF-8' );
		return $response;
	}

	/** Resposta com ETag; 304 quando o navegador já tem a mesma versão. */
	private static function cached( \WP_REST_Request $request, array $data, string $hash ): \WP_REST_Response {
		$etag = '"' . $hash . '"';
		$sent = (string) $request->get_header( 'if_none_match' );
		$tags = array_map( static fn ( string $t ): string => trim( str_replace( 'W/', '', $t ) ), explode( ',', $sent ) );

		if ( '' !== $sent && ( in_array( $etag, $tags, true ) || in_array( '*', $tags, true ) ) ) {
			$response = new \WP_REST_Response( null, 304 );
		} else {
			$response = new \WP_REST_Response( $data, 200 );
		}
		$response->header( 'ETag', $etag );
		$response->header( 'Cache-Control', 'no-cache' );
		$response->header( 'Vary', 'Accept-Encoding' );
		return $response;
	}

	/** 304 sai sem corpo (o servidor REST escreveria "null"). */
	public static function notModified( $served, $result ) {
		if ( ! $served && $result instanceof \WP_HTTP_Response && 304 === $result->get_status() ) {
			return true;
		}
		return $served;
	}

	/** Limite por IP; devolve o erro 429 ou null. */
	private static function limit(): ?\WP_Error {
		if ( RateLimiter::hit( 'storefront:read:' . RateLimiter::ip(), self::READS_PER_MINUTE, MINUTE_IN_SECONDS ) ) {
			return null;
		}
		return new \WP_Error( 'too_many_requests', 'Muitas tentativas seguidas. Aguarde um minuto e tente de novo.', array( 'status' => 429 ) );
	}
}
