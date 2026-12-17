<?php
/**
 * REST pública da entrega (drope-delivery/v1), usada pela loja online:
 *
 *   GET  /store/cep/{cep}         endereço pelo CEP (ViaCEP no servidor)
 *   POST /store/delivery/quote    {address, subtotal, zone_id?} → Fees::quote()
 *
 * Sem login e sem nonce, com limite de uso por IP. Erros no formato
 * {code, message, errors[]}.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Delivery;

use DropeDelivery\Http\Rest\RestApi;
use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class PublicRoutes {

	/** Consultas de CEP por IP a cada 10 minutos. */
	private const CEP_LIMIT = 60;

	/** Cotações de entrega por IP a cada 10 minutos. */
	private const QUOTE_LIMIT = 120;

	private const WINDOW = 600;

	public const MSG_TOO_MANY = 'Muitas tentativas. Aguarde um pouco e tente de novo.';

	public static function register(): void {
		register_rest_route(
			RestApi::NS,
			'/store/cep/(?P<cep>[^/]+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'cep' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			RestApi::NS,
			'/store/delivery/quote',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'quote' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function cep( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! RateLimiter::hit( 'cep:' . RateLimiter::ip(), self::CEP_LIMIT, self::WINDOW ) ) {
			return self::error( 429, 'too_many_requests', self::MSG_TOO_MANY );
		}

		$result = Cep::lookup( (string) $request->get_param( 'cep' ) );
		if ( 200 !== $result['status'] ) {
			return self::error( $result['status'], (string) $result['code'], (string) $result['message'] );
		}

		$address        = $result['address'];
		$address['cep'] = Zones::formatCep( (string) $address['cep'] ) ?? (string) $address['cep']; // "01001-000"

		$response = new \WP_REST_Response( $address, 200 );
		$response->header( 'Cache-Control', 'public, max-age=86400' );
		return $response;
	}

	public static function quote( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! RateLimiter::hit( 'delivery-quote:' . RateLimiter::ip(), self::QUOTE_LIMIT, self::WINDOW ) ) {
			return self::error( 429, 'too_many_requests', self::MSG_TOO_MANY );
		}

		$address  = self::address( $request->get_param( 'address' ) );
		$subtotal = $request->get_param( 'subtotal' );
		$subtotal = is_numeric( $subtotal ) ? max( 0, min( 100000000, (int) $subtotal ) ) : 0;
		$zoneId   = $request->get_param( 'zone_id' );
		$zoneId   = is_numeric( $zoneId ) && (int) $zoneId > 0 ? (int) $zoneId : null;

		$response = new \WP_REST_Response( Fees::quote( $address, $subtotal, $zoneId ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Endereço do formulário da loja, limpo (formato de docs/contratos.md).
	 *
	 * @param mixed $raw
	 */
	public static function address( $raw ): array {
		$raw   = is_array( $raw ) ? $raw : array();
		$state = strtoupper( self::text( $raw['state'] ?? '', 2 ) );
		$lat   = $raw['lat'] ?? null;
		$lng   = $raw['lng'] ?? null;

		return array(
			'cep'        => Zones::cleanCep( $raw['cep'] ?? '' ),
			'street'     => self::text( $raw['street'] ?? '', 200 ),
			'number'     => self::text( $raw['number'] ?? '', 20 ),
			'complement' => self::nullable( self::text( $raw['complement'] ?? '', 100 ) ),
			'bairro'     => self::text( $raw['bairro'] ?? '', 100 ),
			'city'       => self::nullable( self::text( $raw['city'] ?? '', 100 ) ),
			'state'      => preg_match( '/^[A-Z]{2}$/', $state ) ? $state : null,
			'reference'  => self::nullable( self::text( $raw['reference'] ?? '', 200 ) ),
			'lat'        => is_numeric( $lat ) && abs( (float) $lat ) <= 90 ? (float) $lat : null,
			'lng'        => is_numeric( $lng ) && abs( (float) $lng ) <= 180 ? (float) $lng : null,
		);
	}

	private static function text( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, $max );
	}

	private static function nullable( string $value ): ?string {
		return '' !== $value ? $value : null;
	}

	private static function error( int $status, string $code, string $message ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'code'    => $code,
				'message' => $message,
				'errors'  => array(),
			),
			$status
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
