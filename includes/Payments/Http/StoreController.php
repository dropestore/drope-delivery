<?php
/**
 * Rotas públicas de pagamento (drope-delivery/v1):
 *
 *   POST /store/orders/{token}/card    paga com cartão (token do formulário do gateway)
 *   POST /store/orders/{token}/pix     gera de novo o Pix vencido
 *
 * Os webhooks são de cada gateway (PRO). Sem nonce (a página da loja pode
 * estar em cache): quem tem o token do pedido pode pagá-lo. Limites por IP e
 * por pedido, corpo limitado e lista fechada do que o navegador manda (cada
 * gateway confere o formato do seu formulário: Gateway::cardData). O valor
 * cobrado é sempre o total do pedido no banco; o navegador nunca manda preço.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments\Http;

use DropeDelivery\Http\Rest\RestApi;
use DropeDelivery\Payments\Gateways;
use DropeDelivery\Payments\OrderBridge;
use DropeDelivery\Payments\PaymentException;
use DropeDelivery\Support\RateLimiter;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class StoreController {

	/** Corpo máximo aceito (bytes). */
	private const MAX_BODY = 16384;

	private const TOKEN = '(?P<token>[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})';

	public static function routes(): void {
		$public = static fn (): bool => true;

		register_rest_route(
			RestApi::NS,
			'/store/orders/' . self::TOKEN . '/card',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'card' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			RestApi::NS,
			'/store/orders/' . self::TOKEN . '/pix',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'pix' ),
				'permission_callback' => $public,
			)
		);
	}

	/**
	 * POST /store/orders/{token}/card
	 * O que o formulário do gateway que cobra o cartão gerou (token de uso
	 * único, parcelas, pagador...), como veio ou dentro de "card".
	 *
	 * → 200 {status: approved|in_process|rejected, message, paid, reference, payment}
	 */
	public static function card( \WP_REST_Request $request ): \WP_REST_Response {
		$ip = RateLimiter::ip();
		if ( ! RateLimiter::hit( 'pay-card:ip:' . $ip, 20, 600 ) ) {
			return self::tooMany( 'Muitas tentativas de pagamento seguidas. Aguarde alguns minutos e tente de novo.' );
		}
		$body = self::body( $request );
		if ( null === $body ) {
			return self::error( 'invalid_request', 'Dados do pagamento grandes demais.', 413 );
		}

		$row = OrderBridge::findByToken( self::orderToken( $request ) );
		if ( null === $row ) {
			return self::error( 'order_not_found', 'Pedido não encontrado.', 404 );
		}
		if ( ! RateLimiter::hit( 'pay-card:order:' . (int) $row['id'], 8, HOUR_IN_SECONDS ) ) {
			return self::tooMany( 'Muitas tentativas com cartão neste pedido. Fale com a loja ou faça um novo pedido.' );
		}

		$input = isset( $body['card'] ) && is_array( $body['card'] ) ? $body['card'] : $body;

		try {
			$card = Gateways::cardData( $input );
		} catch ( ValidationException $e ) {
			return self::invalid( $e );
		} catch ( PaymentException $e ) {
			return self::paymentError( $e );
		} catch ( \Throwable $e ) {
			return self::unexpected( $e );
		}

		try {
			$result = Gateways::chargeCard( $row, $card );
		} catch ( PaymentException $e ) {
			return self::paymentError( $e );
		} catch ( \Throwable $e ) {
			return self::unexpected( $e );
		}

		return self::json(
			$result + array(
				'payment' => self::paymentInfo( (int) $row['id'] ),
			)
		);
	}

	/**
	 * POST /store/orders/{token}/pix → 200 {paid, pix, payment}
	 * Devolve o Pix ainda válido; vencido, confere se foi pago e gera outro.
	 */
	public static function pix( \WP_REST_Request $request ): \WP_REST_Response {
		$ip = RateLimiter::ip();
		if ( ! RateLimiter::hit( 'pay-pix:ip:' . $ip, 10, 600 ) ) {
			return self::tooMany( 'Muitos códigos Pix pedidos seguidos. Aguarde alguns minutos e tente de novo.' );
		}

		$row = OrderBridge::findByToken( self::orderToken( $request ) );
		if ( null === $row ) {
			return self::error( 'order_not_found', 'Pedido não encontrado.', 404 );
		}
		if ( ! RateLimiter::hit( 'pay-pix:order:' . (int) $row['id'], 6, HOUR_IN_SECONDS ) ) {
			return self::tooMany( 'Muitos códigos Pix pedidos para este pedido. Fale com a loja.' );
		}

		try {
			$result = Gateways::renewPix( $row );
		} catch ( PaymentException $e ) {
			return self::paymentError( $e );
		} catch ( \Throwable $e ) {
			return self::unexpected( $e );
		}

		return self::json(
			array(
				'paid'    => (bool) $result['paid'],
				'pix'     => $result['pix'],
				'payment' => self::paymentInfo( (int) $row['id'] ),
			)
		);
	}

	// ── Entrada ─────────────────────────────────────────────────────────────

	/** Corpo JSON (null = grande demais). */
	/**
	 * Token do pedido SÓ da URL. $request['token'] daria prioridade ao corpo
	 * JSON, e o corpo do cartão também tem "token" (o do cartão).
	 */
	private static function orderToken( \WP_REST_Request $request ): string {
		$url = $request->get_url_params();
		return isset( $url['token'] ) && is_string( $url['token'] ) ? $url['token'] : '';
	}

	private static function body( \WP_REST_Request $request ): ?array {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return null;
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = $request->get_body_params();
		}
		return is_array( $body ) ? $body : array();
	}

	// ── Saída ───────────────────────────────────────────────────────────────

	/** O que a tela "aguardando pagamento" usa (mesmo formato de GET /store/orders/{token}/payment). */
	private static function paymentInfo( int $orderId ): ?array {
		$row = OrderBridge::find( $orderId );
		if ( null === $row || ! class_exists( \DropeDelivery\Orders\Placement::class ) || ! method_exists( \DropeDelivery\Orders\Placement::class, 'paymentInfo' ) ) {
			return null;
		}
		try {
			return \DropeDelivery\Orders\Placement::paymentInfo( $row );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private static function paymentError( PaymentException $e ): \WP_REST_Response {
		$status = $e->status();
		if ( $status < 400 || $status > 599 ) {
			$status = 422;
		}
		if ( $status >= 500 ) {
			OrderBridge::log( 'Pagamento recusado pelo gateway (' . $e->errorCode() . '): ' . $e->getMessage() . ' ' . wp_json_encode( $e->context() ) );
		}
		// Credencial recusada ou gateway sem configuração: o texto do gateway é
		// para o lojista (Configurações › Pagamento online), não para o cliente.
		if ( in_array( $e->errorCode(), array( 'gateway_unauthorized', 'gateway_not_configured' ), true ) ) {
			return self::error( $e->errorCode(), 'O pagamento online não está funcionando nesta loja agora. Fale com a loja para concluir o pedido.', $status );
		}
		return self::error( $e->errorCode(), $e->getMessage(), $status );
	}

	private static function invalid( ValidationException $e ): \WP_REST_Response {
		$errors = array();
		foreach ( $e->errors() as $field => $message ) {
			$errors[] = array(
				'code'    => 'invalid',
				'message' => (string) $message,
				'field'   => (string) $field,
				'item'    => null,
			);
		}
		$first = $errors[0]['message'] ?? 'Confira os dados do cartão.';
		return self::json(
			array(
				'code'    => 'invalid_card',
				'message' => $first,
				'errors'  => $errors,
			),
			422
		);
	}

	private static function unexpected( \Throwable $e ): \WP_REST_Response {
		OrderBridge::log( 'Erro inesperado no pagamento: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() );
		return self::error( 'server_error', 'Não foi possível concluir o pagamento agora. Tente de novo em instantes.', 500 );
	}

	private static function tooMany( string $message ): \WP_REST_Response {
		$response = self::error( 'rate_limited', $message, 429 );
		$response->header( 'Retry-After', '60' );
		return $response;
	}

	private static function error( string $code, string $message, int $status ): \WP_REST_Response {
		return self::json(
			array(
				'code'    => $code,
				'message' => $message,
				'errors'  => array(
					array(
						'code'    => $code,
						'message' => $message,
						'field'   => null,
						'item'    => null,
					),
				),
			),
			$status
		);
	}

	private static function json( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		return $response;
	}
}
