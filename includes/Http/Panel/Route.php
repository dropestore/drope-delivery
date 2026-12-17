<?php
/**
 * Uma rota do painel: método + caminho virtual + quem atende.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Http\Panel;

defined( 'ABSPATH' ) || exit;

final class Route {

	public string $method;
	public string $pattern;

	/** @var callable|array{0:class-string|object,1:string} */
	public $handler;

	/** Capacidade exigida (current_user_can). */
	public string $capability = 'drope_manage';

	/** Módulo que precisa estar ativo (ver Modules). Vazio = sempre. */
	public string $module = '';

	/** @var array<string, string> regex por parâmetro */
	private array $wheres = array();

	private ?string $regex = null;

	/** @var string[] */
	private array $paramNames = array();

	public function __construct( string $method, string $pattern, $handler ) {
		$this->method  = strtoupper( $method );
		$this->pattern = '/' . trim( $pattern, '/' );
		$this->handler = $handler;
	}

	/** Restringe o formato de um parâmetro: ->where('order', '\d+'). */
	public function where( string $param, string $regex ): self {
		$this->wheres[ $param ] = $regex;
		$this->regex            = null;
		return $this;
	}

	/** Atalho: parâmetros numéricos. */
	public function whereNumber( string ...$params ): self {
		foreach ( $params as $param ) {
			$this->where( $param, '\d+' );
		}
		return $this;
	}

	public function can( string $capability ): self {
		$this->capability = $capability;
		return $this;
	}

	public function module( string $module ): self {
		$this->module = $module;
		return $this;
	}

	/** @return array<string, string>|null parâmetros, se casar. */
	public function match( string $method, string $path ): ?array {
		if ( $method !== $this->method && ! ( 'HEAD' === $method && 'GET' === $this->method ) ) {
			return null;
		}

		if ( null === $this->regex ) {
			$this->compile();
		}

		if ( ! preg_match( $this->regex, $path, $m ) ) {
			return null;
		}

		$params = array();
		foreach ( $this->paramNames as $name ) {
			$params[ $name ] = isset( $m[ $name ] ) ? rawurldecode( $m[ $name ] ) : null;
		}
		return $params;
	}

	private function compile(): void {
		$this->paramNames = array();
		$parts            = preg_split( '/(\{[A-Za-z_][A-Za-z0-9_]*\})/', $this->pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$regex            = '';

		foreach ( (array) $parts as $part ) {
			if ( preg_match( '/^\{([A-Za-z_][A-Za-z0-9_]*)\}$/', $part, $m ) ) {
				$this->paramNames[] = $m[1];
				$regex             .= '(?P<' . $m[1] . '>' . ( $this->wheres[ $m[1] ] ?? '[^/]+' ) . ')';
			} else {
				$regex .= preg_quote( $part, '#' );
			}
		}

		$this->regex = '#^' . $regex . '$#';
	}
}
