<?php
/**
 * Pedido ao painel: caminho virtual (/dashboard/...), método e dados.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Http\Panel;

use DropeDelivery\Support\Arr;
use DropeDelivery\Support\Validator;

defined( 'ABSPATH' ) || exit;

final class Request {

	private string $method;
	private string $path;
	private array $query;
	private array $data;
	private array $params = array();
	private ?\WP_REST_Request $rest;

	public function __construct( string $method, string $path, array $query = array(), array $data = array(), ?\WP_REST_Request $rest = null ) {
		$this->method = strtoupper( $method );
		$this->path   = '/' . trim( $path, '/' );
		$this->query  = $query;
		$this->data   = $data;
		$this->rest   = $rest;
	}

	public function method(): string {
		return $this->method;
	}

	public function path(): string {
		return $this->path;
	}

	public function isGet(): bool {
		return 'GET' === $this->method;
	}

	/** Parâmetros da rota ({coupon} → 12). */
	public function setParams( array $params ): void {
		$this->params = $params;
	}

	public function param( string $key, $default = null ) {
		return $this->params[ $key ] ?? $default;
	}

	/** Dados do corpo (POST/PUT) e, no GET, da query string. */
	public function all(): array {
		return array_merge( $this->query, $this->data );
	}

	public function input( string $key, $default = null ) {
		$value = Arr::get( $this->data, $key );
		if ( null === $value ) {
			$value = Arr::get( $this->query, $key );
		}
		return null === $value ? $default : $value;
	}

	/** Só da query string (filtros de listas). */
	public function query( string $key, $default = null ) {
		$value = Arr::get( $this->query, $key );
		return null === $value ? $default : $value;
	}

	public function has( string $key ): bool {
		return null !== $this->input( $key );
	}

	public function string( string $key, string $default = '' ): string {
		$value = $this->input( $key );
		return is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : $default;
	}

	public function integer( string $key, int $default = 0 ): int {
		$value = $this->input( $key );
		return is_numeric( $value ) ? (int) $value : $default;
	}

	public function boolean( string $key, bool $default = false ): bool {
		$value = $this->input( $key );
		if ( null === $value ) {
			return $default;
		}
		return (bool) filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/** Recarga parcial: props pedidas (_only=today,live). */
	public function only(): array {
		$raw = $this->query['_only'] ?? '';
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		// Nomes de props mantêm maiúsculas (recentOrders): sanitize_key as apagaria.
		$keys = array_map(
			static fn( $key ) => substr( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', $key ), 0, 64 ),
			array_slice( explode( ',', $raw ), 0, 30 )
		);
		return array_values( array_filter( $keys ) );
	}

	/** Página atual da listagem (?page=2). */
	public function page(): int {
		return max( 1, $this->integer( 'page', 1 ) );
	}

	/**
	 * Valida e devolve os dados limpos (erro → 422 com os campos).
	 *
	 * @throws \DropeDelivery\Support\ValidationException
	 */
	public function validate( array $rules, array $labels = array() ): array {
		return Validator::make( $this->all(), $rules, $labels );
	}

	/**
	 * Arquivo enviado no formulário (FormData do painel). O painel manda os
	 * campos como data[...], então "image" fica em $_FILES['data'][*]['image']
	 * e "seo.og_image" em $_FILES['data'][*]['seo']['og_image'].
	 *
	 * @return array{name:string, type:string, tmp_name:string, error:int, size:int}|null
	 */
	public function file( string $key ): ?array {
		if ( null === $this->rest ) {
			return null;
		}
		$files = $this->rest->get_file_params();
		if ( empty( $files['data'] ) || ! is_array( $files['data'] ) ) {
			return null;
		}

		$out = array();
		foreach ( array( 'name', 'type', 'tmp_name', 'error', 'size' ) as $prop ) {
			$value = $files['data'][ $prop ] ?? null;
			foreach ( explode( '.', $key ) as $segment ) {
				if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
					return null;
				}
				$value = $value[ $segment ];
			}
			if ( is_array( $value ) ) {
				return null;
			}
			$out[ $prop ] = $value;
		}

		$out['error'] = (int) $out['error'];
		$out['size']  = (int) $out['size'];
		if ( UPLOAD_ERR_NO_FILE === $out['error'] ) {
			return null;
		}
		return $out;
	}

	public function hasFile( string $key ): bool {
		return null !== $this->file( $key );
	}

	public function rest(): ?\WP_REST_Request {
		return $this->rest;
	}

	public function user(): \WP_User {
		return wp_get_current_user();
	}

	public function userId(): int {
		return get_current_user_id();
	}
}
