<?php
/**
 * Importador do DROPE Delivery 2.2.1 → 3.0 (docs/importar-2x.md).
 *
 * Lê os dados do 2.x (posts, metas, opções e a tabela de clientes), mostra
 * o que achou em /dashboard/importar e grava pelos serviços do núcleo, em
 * lotes pela fila, guardando de onde veio cada registro (import_map). Nada
 * do 2.x é apagado; o "Desfazer" apaga só o que foi importado.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\Router;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );
		add_action( 'drope_delivery_job_' . Runner::JOB, array( Runner::class, 'job' ), 10, 2 );
		add_filter( 'drope_delivery_shared_props', array( Notices::class, 'sharedProps' ), 30, 2 );
		add_action( 'admin_notices', array( Notices::class, 'adminNotice' ) );
		add_filter( 'drope_delivery_tracking_legacy_hash', array( self::class, 'trackingToken' ), 10, 2 );
		add_action( 'wp_loaded', array( Autostart::class, 'maybeStart' ) ); // Pedido da ponte 2.2.2.
		LegacyShortcodes::hooks(); // [status_store] e [produtos_destaque] nos posts → shortcodes novos.
	}

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => 'manage_options',
			),
			static function ( Router $r ): void {
				$r->get( '/importar', array( Controller::class, 'show' ) );
				$r->post( '/importar', array( Controller::class, 'start' ) );
				$r->get( '/importar/andamento', array( Controller::class, 'status' ) );
				$r->post( '/importar/continuar', array( Controller::class, 'step' ) );
				$r->post( '/importar/tentar-de-novo', array( Controller::class, 'resume' ) );
				$r->post( '/importar/desfazer', array( Controller::class, 'undo' ) );
			}
		);
	}

	/**
	 * Link de acompanhamento do 2.x (?hash=base64 do id do post) → token do
	 * pedido importado. A loja mostra só número, etapa e data.
	 *
	 * @param string|null $token
	 * @param string      $hash
	 * @return string|null
	 */
	public static function trackingToken( $token, $hash ) {
		if ( is_string( $token ) && '' !== $token ) {
			return $token;
		}
		$hash = is_string( $hash ) ? trim( $hash ) : '';
		if ( '' === $hash || strlen( $hash ) > 32 || null === Runner::get() ) {
			return $token; // nunca importou: nem consulta o mapa.
		}

		$decoded = base64_decode( $hash, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $decoded || ! ctype_digit( $decoded ) ) {
			return $token;
		}

		$id = Map::newId( 'order', (string) (int) $decoded );
		if ( null === $id ) {
			return $token;
		}
		$value = DB::query( 'orders' )->where( 'id', $id )->where( 'source', 'import' )->value( 'token' );
		return null !== $value ? (string) $value : $token;
	}
}
