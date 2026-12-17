<?php
/**
 * Rotas do DROPE Delivery na REST API do WordPress (drope-delivery/v1).
 *
 *   /panel     o painel (equipe logada)
 *   /pulse     tempo real do painel, quando o arquivo estático não serve
 *   /store/*   a loja online (público, com limites de uso)
 *   /webhooks/* avisos de gateways e do Drope CRM (assinados)
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Http\Rest;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Realtime\Pulse;

defined( 'ABSPATH' ) || exit;

final class RestApi {

	public const NS = 'drope-delivery/v1';

	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'register' ) );
	}

	public static function register(): void {
		PanelEndpoint::register();

		register_rest_route(
			self::NS,
			'/pulse',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'pulse' ),
				'permission_callback' => static fn () => is_user_logged_in() && Capabilities::canAccessPanel(),
			)
		);

		/**
		 * Registre aqui rotas REST de extensões (use o namespace próprio).
		 */
		do_action( 'drope_delivery_rest_init' );
	}

	public static function pulse(): \WP_REST_Response {
		$response = new \WP_REST_Response( Pulse::current() );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
