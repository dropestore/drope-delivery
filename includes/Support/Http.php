<?php
/**
 * Chamadas HTTP de saída (gateways, CRM, CEP): TLS conferido, tempo curto,
 * sem seguir redirecionamento por padrão e resposta já decodificada.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

final class Http {

	/**
	 * @param array{headers?:array, body?:mixed, json?:mixed, timeout?:int, redirects?:int, query?:array} $options
	 * @return array{ok:bool, status:int, json:mixed, body:string, headers:array, error:string}
	 */
	public static function request( string $method, string $url, array $options = array() ): array {
		if ( ! empty( $options['query'] ) ) {
			$url = add_query_arg( array_map( 'rawurlencode', $options['query'] ), $url );
		}

		$headers = array_merge(
			array(
				'Accept'     => 'application/json',
				'User-Agent' => 'DROPE-Delivery/' . ( defined( 'DROPE_DELIVERY_VERSION' ) ? DROPE_DELIVERY_VERSION : '3' ) . '; ' . home_url( '/' ),
			),
			$options['headers'] ?? array()
		);

		$body = $options['body'] ?? null;
		if ( array_key_exists( 'json', $options ) ) {
			$body                    = wp_json_encode( $options['json'] );
			$headers['Content-Type'] = 'application/json';
		}

		$response = wp_safe_remote_request(
			$url,
			array(
				'method'      => strtoupper( $method ),
				'headers'     => $headers,
				'body'        => $body,
				'timeout'     => $options['timeout'] ?? 15,
				'redirection' => $options['redirects'] ?? 0,
				'sslverify'   => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'json'    => null,
				'body'    => '',
				'headers' => array(),
				'error'   => $response->get_error_message(),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$json   = json_decode( $raw, true );

		return array(
			'ok'      => $status >= 200 && $status < 300,
			'status'  => $status,
			'json'    => JSON_ERROR_NONE === json_last_error() ? $json : null,
			'body'    => $raw,
			'headers' => self::headers( $response ),
			'error'   => '',
		);
	}

	/** Cabeçalhos como array (o WP devolve um objeto; respostas imitadas, um array). */
	private static function headers( $response ): array {
		$headers = wp_remote_retrieve_headers( $response );
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			return (array) $headers->getAll();
		}
		return is_array( $headers ) ? array_change_key_case( $headers, CASE_LOWER ) : array();
	}

	public static function get( string $url, array $options = array() ): array {
		return self::request( 'GET', $url, $options );
	}

	public static function post( string $url, $json = null, array $options = array() ): array {
		if ( null !== $json ) {
			$options['json'] = $json;
		}
		return self::request( 'POST', $url, $options );
	}

	/**
	 * Dispara e não espera resposta (ex.: acordar a fila de tarefas).
	 */
	public static function fireAndForget( string $url, array $body = array() ): void {
		wp_remote_post(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'body'      => $body,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro do WordPress (o mesmo do cron): pedido para o próprio site.
			)
		);
	}
}
