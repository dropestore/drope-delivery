<?php
/**
 * PDV do balcão (/dashboard/pos), porte do PosController + CounterOrder do
 * SaaS. A tela manda só o que foi escolhido (produto, quantidade e os ids das
 * opções); preço de produto, adicional, taxa de entrega, cupom e desconto
 * vêm do servidor (Orders\Placement, canal 'pos' com as regras do balcão).
 *
 * Desconto do caixa: só gerente e dono (Capabilities::MANAGE), como no SaaS.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders\Controllers;

use DropeDelivery\Catalog\Menu;
use DropeDelivery\Core\Capabilities;
use DropeDelivery\Core\Modules;
use DropeDelivery\Core\Settings;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Orders\PanelOrders;
use DropeDelivery\Orders\Placement;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class PosController {

	public function index( Request $request ): Response {
		$props = array(
			'categories'     => self::categories(),
			// "store" e não "tenant": o prop "tenant" do painel (logo, mesas) fica intacto no menu.
			'store'          => self::storeInfo(),
			'delivery_zones' => PanelOrders::deliveryZones(),
			// Mesas: a extensão Mesas preenche (store.uses_tables e tables) pelo filtro abaixo.
			'tables'         => array(),
			'permissions'    => self::permissions(),
		);

		/**
		 * Props do PDV: extensões acrescentam as suas (a extensão Mesas: store.uses_tables
		 * e tables, sem as mesas juntadas a outra).
		 *
		 * @param array   $props
		 * @param Request $request
		 */
		return Response::page( 'Owner/Pos/Index', (array) apply_filters( 'drope_delivery_pos_props', $props, $request ) );
	}

	/**
	 * Prévia com os valores do servidor (taxa de entrega, cupom, desconto,
	 * taxa do cartão e total). Erro de formato: 422 {errors: {campo: [mensagem]}}.
	 */
	public function quote( Request $request ): Response {
		try {
			[ $cart, $context ] = self::build( $request, false );
		} catch ( ValidationException $e ) {
			$errors = array();
			foreach ( $e->errors() as $field => $message ) {
				$errors[ $field ] = array( (string) $message );
			}
			return Response::json(
				array(
					'message' => $e->getMessage(),
					'errors'  => $errors,
				),
				422
			);
		}

		$quote = Placement::quote( $cart, $context )->toArray();
		unset( $quote['channel'] );

		return Response::json( array( 'quote' => $quote ) );
	}

	/**
	 * Cria o pedido. Recusa do motor vira erro de campo (a tela mostra a
	 * mensagem); a mesma idempotency_key devolve o mesmo pedido.
	 */
	public function store( Request $request ): Response {
		return OrderController::guard(
			static function () use ( $request ): Response {
				[ $cart, $context, $key ] = self::build( $request, true );
				$order                    = Placement::place( $cart, $context, $key );

				return Response::back()->with( 'success', 'Pedido #' . (int) $order['order_number'] . ' criado.' );
			}
		);
	}

	// ── Pedido ──────────────────────────────────────────────────────────────

	/**
	 * Monta o carrinho e o contexto do balcão a partir do que a tela mandou.
	 *
	 * @return array{0:array, 1:array, 2:?string} [cart, context, idempotency key]
	 * @throws ValidationException
	 */
	private static function build( Request $request, bool $placing ): array {
		$data = OrderController::input(
			$request,
			array(
				'order_type'         => 'required|in:dine_in,pickup,delivery',
				'table_id'           => 'nullable|integer|min:1',
				'delivery_zone_id'   => 'nullable|integer|min:1',
				'address'            => 'nullable|array',
				'address.street'     => 'nullable|string|max:150',
				'address.number'     => 'nullable|string|max:20',
				'address.complement' => 'nullable|string|max:150',
				'address.bairro'     => 'nullable|string|max:100',
				'payment_method'     => ( $placing ? 'required' : 'nullable' ) . '|string|max:30',
				'troco_amount'       => 'nullable|integer|min:0|max:100000000',
				'customer_name'      => 'nullable|string|max:100',
				'customer_phone'     => 'nullable|string|max:20',
				'coupon_code'        => 'nullable|string|max:50',
				'discount_type'      => 'nullable|in:fixed,percent',
				'discount_value'     => 'nullable|numeric|min:0|max:1000000',
				'observations'       => 'nullable|text|max:500',
				'paid'               => 'sometimes|boolean',
				'idempotency_key'    => 'nullable|string|max:64|regex:/^[A-Za-z0-9_-]+$/',
			),
			array(
				'order_type'     => 'o tipo do pedido',
				'payment_method' => 'a forma de pagamento',
			)
		);
		$cart = CartInput::items( $request->input( 'items' ) );
		$type = (string) $data['order_type'];

		// Mesa só no consumo no local (PRO). Mesa juntada a outra: o pedido vai para a principal.
		$tableId = null;
		if ( 'dine_in' === $type && ! empty( $data['table_id'] ) ) {
			$table = PanelOrders::table( (int) $data['table_id'] );
			if ( null === $table ) {
				throw ValidationException::with( 'table_id', 'Mesa não encontrada. Atualize a lista de mesas.' );
			}
			$tableId = null !== $table['merged_into_table_id'] ? (int) $table['merged_into_table_id'] : (int) $table['id'];
		}

		// Desconto no caixa: só gerente e dono.
		$discount = null;
		$value    = (float) ( $data['discount_value'] ?? 0 );
		if ( $value > 0 ) {
			if ( ! current_user_can( Capabilities::MANAGE ) ) {
				throw ValidationException::with( 'discount_value', 'Só o gerente ou o dono podem dar desconto.' );
			}
			$discount = 'percent' === ( $data['discount_type'] ?? 'fixed' )
				? array(
					'type'    => 'percent',
					'percent' => min( 100.0, $value ),
				)
				: array(
					'type'   => 'fixed',
					'amount' => (int) round( $value * 100 ),
				);
		}

		$address = null;
		if ( 'delivery' === $type ) {
			$a       = is_array( $data['address'] ?? null ) ? $data['address'] : array();
			$address = array(
				'street'     => (string) ( $a['street'] ?? '' ),
				'number'     => (string) ( $a['number'] ?? '' ),
				'complement' => (string) ( $a['complement'] ?? '' ),
				'bairro'     => (string) ( $a['bairro'] ?? '' ),
			);
		}

		$method  = isset( $data['payment_method'] ) && '' !== (string) $data['payment_method'] ? (string) $data['payment_method'] : null;
		$context = array(
			'channel'          => Placement::CHANNEL_POS,
			'counter'          => true,
			'online_payment'   => false,
			'paid'             => ! empty( $data['paid'] ),
			'order_type'       => $type,
			'table_id'         => $tableId,
			'delivery_zone_id' => 'delivery' === $type && ! empty( $data['delivery_zone_id'] ) ? (int) $data['delivery_zone_id'] : null,
			'address'          => $address,
			'payment_method'   => $method,
			'troco_amount'     => 'cash' === $method && ! empty( $data['troco_amount'] ) ? (int) $data['troco_amount'] : null,
			'coupon_code'      => $data['coupon_code'] ?? null,
			'observations'     => $data['observations'] ?? null,
			'customer'         => array(
				'name'  => trim( (string) ( $data['customer_name'] ?? '' ) ),
				'phone' => trim( (string) ( $data['customer_phone'] ?? '' ) ),
			),
			'manual_discount'  => $discount,
			'created_by'       => get_current_user_id(),
			'source'           => 'pos',
		);

		// Chave gerada no navegador a cada tentativa: o mesmo clique não vira dois pedidos.
		$key = ! empty( $data['idempotency_key'] ) ? 'pos:' . (string) $data['idempotency_key'] : null;

		return array( $cart, $context, $key );
	}

	// ── Dados da tela ───────────────────────────────────────────────────────

	/**
	 * Cardápio do balcão: categorias ativas e produtos à venda, cada um com os
	 * adicionais que valem para ele (o mesmo cardápio da loja, Catalog\Menu).
	 * Os preços servem para a tela somar; o pedido é recalculado no servidor.
	 */
	private static function categories(): array {
		if ( ! class_exists( Menu::class ) ) {
			return array();
		}
		$menu = Menu::get();
		$out  = array();
		foreach ( (array) ( $menu['categories'] ?? array() ) as $category ) {
			$products = array();
			foreach ( (array) ( $category['products'] ?? array() ) as $p ) {
				if ( ! is_array( $p ) || empty( $p['id'] ) ) {
					continue;
				}
				$product = array(
					'id'             => (int) $p['id'],
					'name'           => (string) $p['name'],
					'price'          => (int) $p['price'],
					'image_url'      => ! empty( $p['image_url'] ) ? (string) $p['image_url'] : null,
					'manage_stock'   => ! empty( $p['manage_stock'] ),
					'stock_quantity' => (int) ( $p['stock_quantity'] ?? 0 ),
					'is_available'   => true,
					'schedule_note'  => $p['schedule_note'] ?? null,
					'off_hours'      => ! empty( $p['off_hours'] ),
					'extra_groups'   => PanelOrders::extraGroups( (array) ( $p['extra_groups'] ?? array() ) ),
				);
				// Dados de extensões (formas de venda do PRO): os mesmos ext.<id> do cardápio.
				if ( ! empty( $p['ext'] ) && is_array( $p['ext'] ) ) {
					$product['ext'] = $p['ext'];
				}
				$products[] = $product;
			}
			if ( empty( $products ) ) {
				continue;
			}
			$out[] = array(
				'id'       => (int) $category['id'],
				'name'     => (string) $category['name'],
				'products' => $products,
			);
		}
		return $out;
	}

	private static function storeInfo(): array {
		$name = Settings::storeName();
		$logo = Settings::string( 'logo_url' );
		return array(
			'id'                   => (string) get_current_blog_id(),
			'name'                 => '' !== $name ? $name : 'PDV',
			'logo_url'             => '' !== $logo ? $logo : null,
			'card_surcharge_type'  => Settings::string( 'card_surcharge_type', 'none' ),
			'card_surcharge_value' => max( 0, Settings::int( 'card_surcharge_value' ) ),
			// Já filtradas pela regra do balcão (a mesma que o servidor confere).
			'payment_methods'      => Placement::allowedPaymentMethods(
				array(
					'channel' => Placement::CHANNEL_POS,
					'counter' => true,
				)
			),
			'uses_tables'          => false, // A extensão Mesas liga (drope_delivery_pos_props).
		);
	}

	/** O que a pessoa pode fazer no PDV (mesma regra do StaffAccess do SaaS). */
	private static function permissions(): array {
		$manager = current_user_can( Capabilities::MANAGE );
		return array(
			'is_manager'    => $manager,
			'discount'      => $manager,
			'reports'       => $manager,
			'change_type'   => $manager,
			'assign_driver' => Modules::active( 'drivers' ),
		);
	}
}
