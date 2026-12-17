<?php
/**
 * Endereço pelo CEP (ViaCEP, consultado pelo servidor).
 *
 * Serviço externo: https://viacep.com.br (gratuito, sem cadastro). Só o CEP
 * sai do site; nada do cliente é guardado. A resposta fica em cache por 30
 * dias (CEP não encontrado: 1 dia; falha de rede: sem cache).
 *
 * Outra fonte (BrasilAPI, base própria) entra pelo filtro
 * "drope_delivery_cep_lookup".
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Delivery;

use DropeDelivery\Support\Http;

defined( 'ABSPATH' ) || exit;

final class Cep {

	public const SERVICE_URL = 'https://viacep.com.br/ws/%s/json/';

	/** Identificação na consulta (sem o endereço do site, como no Drope CRM). */
	public const USER_AGENT_PREFIX = 'DropeDelivery-WordPress/';

	private const CACHE_PREFIX = 'drope_cep_';

	private const TTL_FOUND = 30 * DAY_IN_SECONDS;

	private const TTL_NOT_FOUND = DAY_IN_SECONDS;

	public const MSG_INVALID     = 'Informe um CEP válido.';
	public const MSG_NOT_FOUND   = 'Não encontramos esse CEP. Confira os números ou preencha o endereço.';
	public const MSG_UNAVAILABLE = 'Não foi possível consultar o CEP agora. Preencha o endereço manualmente.';

	/**
	 * @return array{status:int, code?:string, message?:string, address?:array{cep:string, street:string, bairro:string, city:string, state:string}}
	 */
	public static function lookup( string $value ): array {
		$cep = Zones::cleanCep( $value );
		if ( null === $cep || '00000000' === $cep ) {
			return self::fail( 422, 'cep_invalid', self::MSG_INVALID );
		}

		/**
		 * Troque a fonte do CEP: devolva um endereço {cep, street, bairro,
		 * city, state} para pular o ViaCEP (false = CEP não existe).
		 *
		 * @param array|false|null $address null = segue para o ViaCEP
		 * @param string           $cep     8 dígitos
		 */
		$custom = apply_filters( 'drope_delivery_cep_lookup', null, $cep );
		if ( false === $custom ) {
			return self::fail( 404, 'cep_not_found', self::MSG_NOT_FOUND );
		}
		if ( is_array( $custom ) ) {
			return array(
				'status'  => 200,
				'address' => self::address( $custom, $cep ),
			);
		}

		$key    = self::CACHE_PREFIX . $cep;
		$cached = get_site_transient( $key );
		if ( is_array( $cached ) ) {
			if ( ! empty( $cached['not_found'] ) ) {
				return self::fail( 404, 'cep_not_found', self::MSG_NOT_FOUND );
			}
			return array(
				'status'  => 200,
				'address' => self::address( $cached, $cep ),
			);
		}

		// Só o CEP sai do site: o User-Agent padrão do Support\Http leva o endereço do site, este não (readme, "External services").
		$response = Http::get(
			sprintf( self::SERVICE_URL, $cep ),
			array(
				'timeout' => 8,
				'headers' => array( 'User-Agent' => self::USER_AGENT_PREFIX . ( defined( 'DROPE_DELIVERY_VERSION' ) ? DROPE_DELIVERY_VERSION : '3' ) ),
			)
		);
		$json     = is_array( $response['json'] ) ? $response['json'] : null;

		// ViaCEP: CEP inexistente responde 200 com {"erro": true} (ou "true"); formato errado, 400.
		if ( null !== $json && ! empty( $json['erro'] ) && 'false' !== $json['erro'] ) {
			set_site_transient( $key, array( 'not_found' => true ), self::TTL_NOT_FOUND );
			return self::fail( 404, 'cep_not_found', self::MSG_NOT_FOUND );
		}
		if ( ! $response['ok'] || null === $json || empty( $json['cep'] ) ) {
			return self::fail( 503, 'cep_unavailable', self::MSG_UNAVAILABLE );
		}

		$address = self::address(
			array(
				'street' => $json['logradouro'] ?? '',
				'bairro' => $json['bairro'] ?? '',
				'city'   => $json['localidade'] ?? '',
				'state'  => $json['uf'] ?? '',
			),
			$cep
		);
		set_site_transient( $key, $address, self::TTL_FOUND );

		return array(
			'status'  => 200,
			'address' => $address,
		);
	}

	/** Endereço limpo, sempre com as mesmas chaves. */
	private static function address( array $raw, string $cep ): array {
		$state = strtoupper( sanitize_text_field( (string) ( $raw['state'] ?? '' ) ) );
		return array(
			'cep'    => $cep,
			'street' => sanitize_text_field( (string) ( $raw['street'] ?? '' ) ),
			'bairro' => sanitize_text_field( (string) ( $raw['bairro'] ?? '' ) ),
			'city'   => sanitize_text_field( (string) ( $raw['city'] ?? '' ) ),
			'state'  => preg_match( '/^[A-Z]{2}$/', $state ) ? $state : '',
		);
	}

	private static function fail( int $status, string $code, string $message ): array {
		return array(
			'status'  => $status,
			'code'    => $code,
			'message' => $message,
		);
	}
}
