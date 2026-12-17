<?php
/**
 * Saldo na loja online: POST drope-delivery/v1/store/wallet {phone, device_id}
 * → {balance, next_expiry: {amount, at}|null}.
 *
 * Pública como as outras rotas da loja (sem nonce: a página pode estar em
 * cache), com limite por IP e sem cache na resposta. Sem a prova do aparelho
 * (Wallet\Identity) a resposta é a mesma de quem não tem saldo: o número
 * digitado nunca revela se tem saldo.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

use DropeDelivery\Http\Rest\RestApi;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class StoreRoutes {

	public static function routes(): void {
		register_rest_route(
			RestApi::NS,
			'/store/wallet',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'balance' ),
				'permission_callback' => static fn (): bool => true,
			)
		);
	}

	public static function balance( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! RateLimiter::hit( 'store-wallet:' . RateLimiter::ip(), 30, 600 ) ) {
			$response = self::json(
				array(
					'code'    => 'rate_limited',
					'message' => 'Muitas tentativas. Aguarde um instante e tente de novo.',
					'errors'  => array(),
				),
				429
			);
			$response->header( 'Retry-After', '60' );
			return $response;
		}

		$none = array(
			'balance'     => 0,
			'next_expiry' => null,
		);
		if ( strlen( (string) $request->get_body() ) > 2048 ) {
			return self::json( $none );
		}
		$body   = $request->get_json_params();
		$body   = is_array( $body ) ? $body : array();
		$phone  = is_string( $body['phone'] ?? null ) ? mb_substr( $body['phone'], 0, 32 ) : '';
		$device = Identity::device( $body['device_id'] ?? null );
		if ( '' === $phone || '' === $device || ! Phone::isValid( $phone ) || ! Identity::proven( $phone, $device ) ) {
			return self::json( $none );
		}

		$balance = Ledger::balance( $phone );
		return self::json(
			array(
				'balance'     => $balance,
				'next_expiry' => $balance > 0 ? Ledger::nextExpiry( $phone ) : null,
			)
		);
	}

	private static function json( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		return $response;
	}
}
