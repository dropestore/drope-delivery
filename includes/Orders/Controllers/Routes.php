<?php
/**
 * Rotas do painel de pedidos: gestor (/dashboard/gerenciar-pedidos),
 * histórico (/dashboard/orders), detalhes e edições do pedido, e o PDV do
 * balcão (/dashboard/pos). Chamado pelo Orders\Provider no gancho
 * drope_delivery_panel_routes.
 *
 * Toda rota exige a capacidade de pedidos (Capabilities::ORDERS). Recursos
 * pagos (mesas, agendamento) pedem também o módulo.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders\Controllers;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Http\Panel\Router;

defined( 'ABSPATH' ) || exit;

final class Routes {

	public static function register( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::ORDERS,
				'module' => 'orders',
			),
			static function ( Router $r ): void {
				// Gestor de pedidos (quadro/lista em tempo real) e os dados dele em JSON.
				$r->get( '/gerenciar-pedidos', array( OrderController::class, 'manager' ) );
				$r->get( '/gerenciar-pedidos/live', array( OrderController::class, 'live' ) );

				// Histórico com filtros.
				$r->get( '/orders', array( OrderController::class, 'index' ) );

				// Caminhos fixos antes dos que têm {order}.
				$r->get( '/orders/addresses-by-phone', array( OrderController::class, 'addressesByPhone' ) );
				$r->post( '/orders/bulk-delete', array( OrderController::class, 'bulkDelete' ) );

				$r->get( '/orders/{order}/detail', array( OrderController::class, 'detail' ) )->whereNumber( 'order' );
				$r->patch( '/orders/{order}/status', array( OrderController::class, 'updateStatus' ) )->whereNumber( 'order' );
				// POST /orders/{order}/release ("Preparar agora" do agendado) é do PRO (Scheduling), com OrderEditor::release.
				$r->patch( '/orders/{order}/payment-status', array( OrderController::class, 'updatePaymentStatus' ) )->whereNumber( 'order' );
				// "Devolver pagamento" do pedido pago online (gateway do PRO): só dono e gerente (o controlador confere Capabilities::canRefund).
				$r->post( '/orders/{order}/refund', array( OrderController::class, 'refund' ) )->whereNumber( 'order' );
				$r->patch( '/orders/{order}/phone', array( OrderController::class, 'updatePhone' ) )->whereNumber( 'order' );
				$r->patch( '/orders/{order}/type', array( OrderController::class, 'updateType' ) )->whereNumber( 'order' );
				// PATCH /orders/{order}/table (mesa do pedido) é da extensão Mesas, com OrderEditor::setTable.
				$r->post( '/orders/{order}/items', array( OrderController::class, 'addItem' ) )->whereNumber( 'order' );
				$r->patch( '/orders/{order}/items/{item}/notes', array( OrderController::class, 'updateItemNotes' ) )->whereNumber( 'order', 'item' );
				$r->delete( '/orders/{order}/items/{item}', array( OrderController::class, 'removeItem' ) )->whereNumber( 'order', 'item' );
				$r->post( '/orders/{order}/extra-fee', array( OrderController::class, 'addExtraFee' ) )->whereNumber( 'order' );
				$r->get( '/orders/{order}/merge-candidates', array( OrderController::class, 'mergeCandidates' ) )->whereNumber( 'order' );
				$r->post( '/orders/{order}/merge', array( OrderController::class, 'merge' ) )->whereNumber( 'order' );
				$r->get( '/orders/{order}', array( OrderController::class, 'show' ) )->whereNumber( 'order' );
				$r->delete( '/orders/{order}', array( OrderController::class, 'destroy' ) )->whereNumber( 'order' );
			}
		);

		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::ORDERS,
				'module' => 'pos',
			),
			static function ( Router $r ): void {
				$r->get( '/pos', array( PosController::class, 'index' ) );
				$r->post( '/pos/quote', array( PosController::class, 'quote' ) );
				$r->post( '/pos/orders', array( PosController::class, 'store' ) );
			}
		);

		// A janela de pagamento do PDV (componente compartilhado com o PDV da
		// equipe do SaaS) busca os endereços do cliente neste caminho.
		$r->get( '/pdv/addresses-by-phone', array( OrderController::class, 'addressesByPhone' ) )->can( Capabilities::ORDERS )->module( 'pos' );
	}
}
