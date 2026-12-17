<?php
/**
 * Cardápio: categorias, produtos e adicionais.
 *
 * Rotas do painel (todas pedem Capabilities::CATALOG). As de reordenar vêm
 * antes das que têm {id}, e os ids só aceitam números.
 *
 * Contratos para as outras áreas (docs/contratos.md §6):
 *  - Menu::get()            cardápio público pronto (loja online);
 *  - Extras::forProducts()  adicionais de cada produto (motor de pedidos).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

use DropeDelivery\Catalog\Controllers\CategoryController;
use DropeDelivery\Catalog\Controllers\ExtraGroupController;
use DropeDelivery\Catalog\Controllers\ExtraOptionController;
use DropeDelivery\Catalog\Controllers\GlobalExtraController;
use DropeDelivery\Catalog\Controllers\ProductController;
use DropeDelivery\Core\Capabilities;
use DropeDelivery\Http\Panel\Router;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );
	}

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::CATALOG,
			),
			static function ( Router $r ): void {
				// Categorias.
				$r->get( '/categories', array( CategoryController::class, 'index' ) );
				$r->post( '/categories', array( CategoryController::class, 'store' ) );
				// Antes de /categories/{category}, para "reorder" não virar id.
				$r->patch( '/categories/reorder', array( CategoryController::class, 'reorder' ) );
				$r->patch( '/categories/{category}', array( CategoryController::class, 'update' ) )->whereNumber( 'category' );
				$r->put( '/categories/{category}', array( CategoryController::class, 'update' ) )->whereNumber( 'category' );
				$r->delete( '/categories/{category}', array( CategoryController::class, 'destroy' ) )->whereNumber( 'category' );

				// Produtos.
				$r->get( '/products', array( ProductController::class, 'index' ) );
				$r->get( '/products/create', array( ProductController::class, 'create' ) );
				$r->post( '/products', array( ProductController::class, 'store' ) );
				$r->patch( '/products/reorder', array( ProductController::class, 'reorder' ) );
				$r->get( '/products/{product}/edit', array( ProductController::class, 'edit' ) )->whereNumber( 'product' );
				$r->patch( '/products/{product}', array( ProductController::class, 'update' ) )->whereNumber( 'product' );
				$r->put( '/products/{product}', array( ProductController::class, 'update' ) )->whereNumber( 'product' );
				// A edição manda FormData (com a foto) como POST.
				$r->post( '/products/{product}', array( ProductController::class, 'update' ) )->whereNumber( 'product' );
				$r->delete( '/products/{product}', array( ProductController::class, 'destroy' ) )->whereNumber( 'product' );
				$r->patch( '/products/{product}/toggle', array( ProductController::class, 'toggle' ) )->whereNumber( 'product' );
				$r->patch( '/products/{product}/feature', array( ProductController::class, 'feature' ) )->whereNumber( 'product' );
				$r->post( '/products/{product}/duplicate', array( ProductController::class, 'duplicate' ) )->whereNumber( 'product' );

				// Grupos de adicionais do produto.
				$r->post( '/products/{product}/extra-groups', array( ExtraGroupController::class, 'store' ) )->whereNumber( 'product' );
				$r->patch( '/extra-groups/reorder', array( ExtraGroupController::class, 'reorder' ) );
				$r->patch( '/extra-groups/{group}', array( ExtraGroupController::class, 'update' ) )->whereNumber( 'group' );
				$r->delete( '/extra-groups/{group}', array( ExtraGroupController::class, 'destroy' ) )->whereNumber( 'group' );

				// Opções (grupos do produto e compartilhados).
				$r->post( '/extra-groups/{group}/options', array( ExtraOptionController::class, 'store' ) )->whereNumber( 'group' );
				$r->patch( '/extra-options/reorder', array( ExtraOptionController::class, 'reorder' ) );
				$r->patch( '/extra-options/{option}/toggle-availability', array( ExtraOptionController::class, 'toggleAvailability' ) )->whereNumber( 'option' );
				$r->patch( '/extra-options/{option}', array( ExtraOptionController::class, 'update' ) )->whereNumber( 'option' );
				// A edição com foto manda FormData como POST.
				$r->post( '/extra-options/{option}', array( ExtraOptionController::class, 'update' ) )->whereNumber( 'option' );
				$r->delete( '/extra-options/{option}', array( ExtraOptionController::class, 'destroy' ) )->whereNumber( 'option' );

				// Adicionais compartilhados (página "Adicionais").
				$r->get( '/global-extras', array( GlobalExtraController::class, 'index' ) );
				$r->post( '/global-extras', array( GlobalExtraController::class, 'store' ) );
				$r->patch( '/global-extras/reorder', array( GlobalExtraController::class, 'reorder' ) );
				$r->patch( '/global-extras/{group}', array( GlobalExtraController::class, 'update' ) )->whereNumber( 'group' );
				$r->delete( '/global-extras/{group}', array( GlobalExtraController::class, 'destroy' ) )->whereNumber( 'group' );
			}
		);
	}
}
