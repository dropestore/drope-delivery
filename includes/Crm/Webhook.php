<?php
/**
 * Avisos do Drope CRM para este site (POST /wp-json/drope-delivery/v1/webhooks/crm).
 *
 * Rota pública, protegida como no SaaS:
 *  - limite por IP;
 *  - assinatura HMAC-SHA256 com o segredo do webhook do aparelho
 *    (X-Drope-Signature-V2 "t=...,v1=..." com janela de 5 min; ou o V1 +
 *    X-Drope-Timestamp), sempre sobre o corpo cru;
 *  - só o aparelho desta loja (device_id);
 *  - cada evento uma vez só (X-Drope-Event-Id; o CRM reenvia até 5 vezes).
 *
 * O plano grátis usa "connection" e "qr" (estado do WhatsApp na tela). Os
 * outros eventos seguem para quem quiser pelo gancho drope_delivery_crm_webhook
 * (o PRO usa para respostas automáticas e atendente).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Settings;
use DropeDelivery\Http\Rest\RestApi;
use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class Webhook {

	private const MAX_BODY = 1000000;

	private const SKEW_SECONDS = 300;

	public static function hooks(): void {
		add_action( 'drope_delivery_rest_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route(
			RestApi::NS,
			Connection::WEBHOOK_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'receive' ),
				// Pública: quem chama é o servidor do CRM; a assinatura HMAC autentica.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @return \WP_REST_Response
	 */
	public static function receive( \WP_REST_Request $request ) {
		if ( ! RateLimiter::hit( 'crm-webhook:' . RateLimiter::ip(), 600, MINUTE_IN_SECONDS ) ) {
			return self::reply( 429, 'rate_limited' );
		}

		// A assinatura é sobre os bytes recebidos, nunca sobre o JSON recodificado.
		$raw = (string) $request->get_body();
		if ( '' === $raw || strlen( $raw ) > self::MAX_BODY ) {
			return self::reply( 400, 'invalid_body' );
		}
		$payload = json_decode( $raw, true );
		if ( ! is_array( $payload ) ) {
			return self::reply( 400, 'invalid_json' );
		}

		$event    = substr( strtolower( (string) preg_replace( '/[^A-Za-z0-9._]/', '', (string) ( $payload['event'] ?? $request->get_header( 'X-Drope-Event' ) ?? '' ) ) ), 0, 60 );
		$deviceId = (int) ( $payload['device_id'] ?? 0 );

		// Eventos da conta (sem aparelho) ou de outro aparelho: não são desta loja.
		// Sem 404 explícito: não contamos quais aparelhos existem.
		if ( $deviceId <= 0 || $deviceId !== Connection::deviceId() ) {
			return self::reply( 204 );
		}

		$secret = Settings::secret( 'crm_webhook_secret' );
		$valid  = Client::verifyWebhook(
			$raw,
			$request->get_header( 'X-Drope-Signature-V2' ),
			$request->get_header( 'X-Drope-Signature' ),
			$request->get_header( 'X-Drope-Timestamp' ),
			$secret,
			self::SKEW_SECONDS
		);
		if ( ! $valid ) {
			return self::reply( 401, 'invalid_signature' );
		}

		// Cada evento uma vez (reentregas do CRM).
		$eventId = (string) ( $request->get_header( 'X-Drope-Event-Id' ) ?? '' );
		if ( '' === $eventId ) {
			$eventId = (string) ( $payload['id'] ?? ( is_array( $payload['data'] ?? null ) ? ( $payload['data']['id'] ?? '' ) : '' ) );
		}
		if ( '' === $eventId ) {
			$eventId = hash( 'sha256', $raw );
		}
		$onceKey = 'crm-event:' . $deviceId . ':' . hash( 'sha256', $eventId );
		if ( ! RateLimiter::hit( $onceKey, 1, DAY_IN_SECONDS ) ) {
			return self::reply( 204 );
		}

		try {
			self::dispatch( $event, $payload );
		} catch ( \Throwable $e ) {
			// Libera para a próxima tentativa do CRM processar o evento.
			RateLimiter::clear( $onceKey );
			return self::reply( 500, 'error' );
		}

		return self::reply( 204 );
	}

	/** Aplica o evento. */
	public static function dispatch( string $event, array $payload ): void {
		$data = is_array( $payload['data'] ?? null ) ? $payload['data'] : array();
		$ms   = (int) ( $payload['timestamp_ms'] ?? 0 );

		switch ( $event ) {
			case 'connection':
				$status = strtolower( (string) ( $data['status'] ?? '' ) );
				if ( in_array( $status, array( 'connected', 'disconnected', 'connecting' ), true ) ) {
					if ( Connection::markStatus( $status, $ms ) ) {
						Device::forgetSnapshot();
					}
				}
				break;

			case 'qr':
				// O QR em si não é guardado: a tela pede um novo ao CRM.
				if ( 'connecting' !== Connection::get( 'status' ) ) {
					Connection::markStatus( 'connecting', $ms );
				}
				Device::forgetSnapshot();
				break;
		}

		/**
		 * Evento do Drope CRM já conferido (assinatura, aparelho e repetição).
		 * Lance uma exceção para o CRM reenviar mais tarde.
		 *
		 * @param string $event   ex.: connection, qr, messages.received
		 * @param array  $payload corpo do aviso
		 */
		do_action( 'drope_delivery_crm_webhook', $event, $payload );
	}

	/**
	 * Eventos que o site pede ao CRM.
	 *
	 * @return string[]
	 */
	public static function events(): array {
		/**
		 * Eventos assinados no webhook do aparelho (o PRO acrescenta os de mensagens).
		 *
		 * @param string[] $events
		 */
		$events = (array) apply_filters( 'drope_delivery_crm_webhook_events', Client::WEBHOOK_EVENTS );
		$events = array_values( array_unique( array_filter( array_map( static fn ( $e ): string => preg_replace( '/[^a-z0-9._]/', '', strtolower( (string) $e ) ), $events ) ) ) );
		return ! empty( $events ) ? $events : Client::WEBHOOK_EVENTS;
	}

	private static function reply( int $status, string $error = '' ): \WP_REST_Response {
		$response = new \WP_REST_Response( '' === $error ? null : array( 'error' => $error ), $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
