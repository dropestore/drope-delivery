<?php
/**
 * Fidelização: boas-vindas (grátis) e as extensões de roleta, raspadinha,
 * cartão fidelidade, cashback, indicação e níveis VIP.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin\Controllers;

use DropeDelivery\Admin\Engagement;
use DropeDelivery\Admin\SharedProps;
use DropeDelivery\Core\Modules;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;

defined( 'ABSPATH' ) || exit;

final class EngagementController {

	public function index( Request $request ): Response {
		$products  = Modules::products();
		$mechanics = array();

		foreach ( array_keys( Engagement::MECHANICS ) as $key ) {
			$info    = Modules::info( $key );
			$product = $products[ $info['product'] ?? '' ] ?? array();

			$mechanics[] = array(
				'key'          => $key,
				'title'        => (string) $info['title'],
				'description'  => (string) ( $info['description'] ?? '' ),
				'bullets'      => array_values( array_map( 'strval', (array) ( $info['bullets'] ?? array() ) ) ),
				'icon'         => (string) ( $info['icon'] ?? 'Gift' ),
				'active'       => (bool) $info['active'],
				'href'         => Engagement::href( $key ),
				'unlock_href'  => '/dashboard/extensoes?recurso=' . rawurlencode( $key ),
				'product_name' => (string) $info['product_name'],
				'product_url'  => SharedProps::utm( (string) $info['product_url'], 'fidelizacao' ),
				'installed'    => (bool) $info['product_installed'],
				'released'     => (bool) ( $product['released'] ?? false ),
			);
		}

		return Response::page(
			'Core/Engagement',
			array(
				'mechanics'  => $mechanics,
				// Boas-vindas (grátis): cupom de primeiro pedido para quem entra na loja.
				'welcome'    => array(
					'ready'        => Engagement::WELCOME_READY,
					'href'         => Engagement::WELCOME_HREF,
					'coupons_href' => '/dashboard/coupons/create?primeiro_pedido=1',
				),
				// '' = o Completo ainda não está à venda: a tela não mostra a oferta.
				'bundle_url' => Modules::BUNDLE_RELEASED ? SharedProps::utm( Modules::BUNDLE_URL, 'fidelizacao' ) : '',
			)
		);
	}
}
