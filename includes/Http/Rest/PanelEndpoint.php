<?php
/**
 * Porta única do painel na REST API do WordPress:
 *
 *   GET  /wp-json/drope-delivery/v1/panel?path=/dashboard/coupons&screen_query=page%3D2
 *   POST /wp-json/drope-delivery/v1/panel  {"method":"put","path":"/dashboard/coupons/12","data":{...}}
 *
 * Autenticação: cookie do WordPress + cabeçalho X-WP-Nonce (padrão da REST
 * API). Cada rota confere a própria capacidade e o módulo (Router).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Http\Rest;

use DropeDelivery\Admin\SharedProps;
use DropeDelivery\Core\Capabilities;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Router;

defined( 'ABSPATH' ) || exit;

final class PanelEndpoint {

	public const NS = 'drope-delivery/v1';

	public static function register(): void {
		register_rest_route(
			self::NS,
			'/panel',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'handleGet' ),
					'permission_callback' => array( self::class, 'permission' ),
					'args'                => array(
						'path' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'handlePost' ),
					'permission_callback' => array( self::class, 'permission' ),
				),
			)
		);
	}

	public static function permission(): bool {
		return is_user_logged_in() && Capabilities::canAccessPanel();
	}

	public static function handleGet( \WP_REST_Request $rest ): \WP_REST_Response {
		$params = $rest->get_query_params();
		$path   = self::cleanPath( is_string( $params['path'] ?? null ) ? $params['path'] : '/dashboard' );
		// A query da tela vem fechada num parâmetro só (src/admin/lib/panel.ts). Solta na URL ainda vale (?path=...&page=2).
		if ( isset( $params['screen_query'] ) && is_string( $params['screen_query'] ) ) {
			wp_parse_str( $params['screen_query'], $params );
		}
		unset( $params['path'], $params['_locale'], $params['rest_route'], $params['_wpnonce'] );

		return self::run( new Request( 'GET', $path, self::cleanArray( $params ), array(), $rest ) );
	}

	public static function handlePost( \WP_REST_Request $rest ): \WP_REST_Response {
		$body   = $rest->get_json_params();
		$body   = is_array( $body ) ? $body : $rest->get_body_params();
		$method = strtoupper( (string) ( $body['method'] ?? 'POST' ) );

		if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE', 'GET' ), true ) ) {
			$method = 'POST';
		}

		$path  = self::cleanPath( (string) ( $body['path'] ?? '' ) );
		$data  = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
		$query = isset( $body['query'] ) && is_array( $body['query'] ) ? $body['query'] : array();

		return self::run( new Request( $method, $path, self::cleanArray( $query ), $data, $rest ) );
	}

	private static function run( Request $request ): \WP_REST_Response {
		$response = Router::instance()->dispatch( $request );
		$only     = $request->only();
		// Recarga parcial: o painel já tem as props compartilhadas.
		$shared = 'page' === $response->type() && empty( $only ) ? SharedProps::build( $request ) : array();

		$rest = new \WP_REST_Response( $response->toArray( $shared, $only ), $response->status() );
		$rest->header( 'Cache-Control', 'no-store, private' );
		$rest->header( 'X-Content-Type-Options', 'nosniff' );

		return $rest;
	}

	/** "/dashboard/coupons?x=1" → "/dashboard/coupons" (sem ../ nem lixo). */
	private static function cleanPath( string $path ): string {
		$path = (string) wp_parse_url( $path, PHP_URL_PATH );
		$path = preg_replace( '#[^A-Za-z0-9/_\-.]#', '', $path );
		$path = preg_replace( '#/+#', '/', (string) $path );
		$path = str_replace( '..', '', (string) $path );
		return '/' . trim( (string) $path, '/' );
	}

	/** Remove barras invertidas mágicas e limita a profundidade. */
	private static function cleanArray( array $data, int $depth = 0 ): array {
		if ( $depth > 8 ) {
			return array();
		}
		$out = array();
		foreach ( $data as $key => $value ) {
			$out[ $key ] = is_array( $value ) ? self::cleanArray( $value, $depth + 1 ) : $value;
		}
		return $out;
	}
}
