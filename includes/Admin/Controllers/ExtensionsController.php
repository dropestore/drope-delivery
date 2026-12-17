<?php
/**
 * Extensões e licenças: o PRO, as extensões oficiais (por categoria) e as de
 * outros desenvolvedores.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin\Controllers;

use DropeDelivery\Admin\SharedProps;
use DropeDelivery\Core\Extensions;
use DropeDelivery\Core\Modules;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;

defined( 'ABSPATH' ) || exit;

final class ExtensionsController {

	public function index( Request $request ): Response {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$products = array();
		foreach ( Modules::products() as $key => $product ) {
			if ( 'core' === $key ) {
				continue;
			}
			$plugin    = (string) ( $product['plugin'] ?? '' );
			$installed = '' !== $plugin && file_exists( WP_PLUGIN_DIR . '/' . $plugin );
			$extId     = '' !== $plugin ? dirname( $plugin ) : $key;

			$modules = array();
			foreach ( Modules::all() as $mKey => $module ) {
				if ( ( $module['product'] ?? '' ) === $key ) {
					$modules[] = array(
						'key'     => $mKey,
						'title'   => $module['title'],
						'icon'    => $module['icon'] ?? 'Puzzle',
						'active'  => (bool) $module['active'],
						'bullets' => array_values( array_map( 'strval', (array) ( $module['bullets'] ?? array() ) ) ),
					);
				}
			}

			$products[] = array(
				'key'         => $key,
				'name'        => $product['name'],
				'description' => $product['description'] ?? '',
				'url'         => SharedProps::utm( (string) $product['url'], 'extensoes' ),
				'installed'   => $installed,
				'active'      => '' !== $plugin && is_plugin_active( $plugin ),
				'registered'  => Extensions::has( $extId ),
				'licensed'    => Extensions::licensed( $extId ),
				'version'     => Extensions::get( $extId )['version'] ?? null,
				'modules'     => $modules,
				'kind'        => 'pro' === $key ? 'pro' : 'addon',
				'category'    => (string) ( $product['category'] ?? '' ),
				// Ainda não está à venda: a tela mostra "Em breve" (a não ser que já esteja instalado).
				'released'    => ! empty( $product['released'] ),
			);
		}

		$thirdParty = array();
		foreach ( Extensions::all() as $id => $ext ) {
			if ( ! empty( $ext['official'] ) || 'drope-delivery-pro' === $id || isset( Modules::products()[ $id ] ) ) {
				continue;
			}
			$thirdParty[] = array(
				'id'       => $id,
				'name'     => (string) $ext['name'],
				'version'  => (string) $ext['version'],
				'author'   => (string) $ext['author'],
				'url'      => (string) $ext['url'],
				'licensed' => Extensions::licensed( $id ),
			);
		}

		return Response::page(
			'Core/Extensions',
			array(
				'products'    => $products,
				'third_party' => $thirdParty,
				'rejected'    => array_values( Extensions::rejected() ),
				'plugins_url' => admin_url( 'plugins.php' ),
				'store_url'   => SharedProps::utm( Modules::STORE_URL, 'extensoes' ),
				// '' = o Completo ainda não está à venda: a tela não mostra a oferta.
				'bundle_url'  => Modules::BUNDLE_RELEASED ? SharedProps::utm( Modules::BUNDLE_URL, 'extensoes' ) : '',
				'categories'  => Modules::CATEGORIES,
				/**
				 * Telas de licença das extensões (o PRO e os addons registram as suas).
				 *
				 * @param array $licenses lista de { id, name, status, ... }
				 */
				'licenses'    => (array) apply_filters( 'drope_delivery_license_cards', array() ),
			)
		);
	}
}
