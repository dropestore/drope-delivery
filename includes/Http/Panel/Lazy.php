<?php
/**
 * Prop calculada só quando precisa.
 *
 *   Response::page('Dashboard', [
 *       'today'   => fn () => $service->today(),          // calculada na hora
 *       'history' => Lazy::defer( fn () => $service->history() ), // vem num 2º pedido
 *   ]);
 *
 * Props adiadas (defer) não vão na primeira resposta: a tela aparece logo e o
 * painel busca o resto em seguida (componente <Deferred>). Em recargas
 * parciais (router.reload({ only: [...] })), só as props pedidas são calculadas.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Http\Panel;

defined( 'ABSPATH' ) || exit;

final class Lazy {

	/** @var callable */
	public $callback;

	public bool $deferred;

	public function __construct( callable $callback, bool $deferred = false ) {
		$this->callback = $callback;
		$this->deferred = $deferred;
	}

	public static function defer( callable $callback ): self {
		return new self( $callback, true );
	}

	public static function optional( callable $callback ): self {
		return new self( $callback, false );
	}

	public function resolve() {
		return call_user_func( $this->callback );
	}
}
