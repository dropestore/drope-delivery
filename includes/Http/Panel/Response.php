<?php
/**
 * Respostas do painel, no mesmo espírito do Inertia:
 *
 *   Response::page('Owner/Coupons/Index', [...])   tela com as props
 *   Response::redirect('/dashboard/coupons')->with('success', 'Cupom salvo.')
 *   Response::back()->with('error', '...')        recarrega a tela atual
 *   Response::json([...])                          dados crus (fetch)
 *
 * O cliente reconhece as respostas de navegação pela chave "__drope".
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Http\Panel;

defined( 'ABSPATH' ) || exit;

final class Response {

	private string $type;
	private array $payload;
	private int $status;
	private array $flash = array();

	private function __construct( string $type, array $payload = array(), int $status = 200 ) {
		$this->type    = $type;
		$this->payload = $payload;
		$this->status  = $status;
	}

	public static function page( string $component, array $props = array() ): self {
		return new self( 'page', array( 'component' => $component, 'props' => $props ) );
	}

	public static function redirect( string $location ): self {
		return new self( 'redirect', array( 'location' => $location ) );
	}

	public static function back(): self {
		return new self( 'back' );
	}

	/** Dados crus para chamadas fetch do painel. */
	public static function json( $data, int $status = 200 ): self {
		return new self( 'json', array( 'data' => $data ), $status );
	}

	public static function errors( array $errors, string $message = 'Confira os campos destacados.' ): self {
		return new self( 'errors', array( 'errors' => $errors, 'message' => $message ), 422 );
	}

	public static function error( int $status, string $message ): self {
		return new self( 'error', array( 'message' => $message ), $status );
	}

	/** Mensagem que vira toast no painel (success, error, warning, info). */
	public function with( string $type, string $message ): self {
		$this->flash[ $type ] = $message;
		return $this;
	}

	public function status(): int {
		return $this->status;
	}

	public function type(): string {
		return $this->type;
	}

	/**
	 * Corpo final. Telas recebem também as props compartilhadas.
	 *
	 * @param array    $shared props compartilhadas (vazio em recarga parcial)
	 * @param string[] $only   recarga parcial: só estas props
	 */
	public function toArray( array $shared = array(), array $only = array() ) {
		if ( 'json' === $this->type ) {
			return $this->payload['data'] instanceof Lazy ? $this->payload['data']->resolve() : $this->payload['data'];
		}

		$body = array( '__drope' => $this->type ) + $this->payload;

		if ( ! empty( $this->flash ) ) {
			$body['flash'] = $this->flash;
		}

		if ( 'page' === $this->type ) {
			$props    = array();
			$deferred = array();
			foreach ( (array) $body['props'] as $key => $value ) {
				if ( ! empty( $only ) && ! in_array( (string) $key, $only, true ) ) {
					continue;
				}
				if ( $value instanceof Lazy ) {
					if ( $value->deferred && empty( $only ) ) {
						$deferred[] = (string) $key;
						continue;
					}
					$value = $value->resolve();
				} elseif ( $value instanceof \Closure ) {
					$value = $value();
				}
				$props[ $key ] = $value;
			}
			$body['props'] = array_merge( $shared, $props );
			if ( ! empty( $deferred ) ) {
				$body['deferred'] = $deferred;
			}
			if ( ! empty( $only ) ) {
				$body['partial'] = true;
			}
		}

		return $body;
	}
}
