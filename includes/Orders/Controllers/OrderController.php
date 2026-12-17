<?php
/**
 * Painel › Pedidos (porte do OrderController do SaaS): gestor de pedidos em
 * tempo real, histórico com filtros, detalhes do pedido e as edições.
 *
 * Mesmas props, textos e respostas do SaaS. As telas que usam fetch leem
 * JSON (e `message` nos erros); as que usam o router recebem back/errors.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders\Controllers;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Core\Modules;
use DropeDelivery\Core\Settings;
use DropeDelivery\Customers\Customers;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Orders\OrderEditor;
use DropeDelivery\Orders\OrderMerge;
use DropeDelivery\Orders\Orders;
use DropeDelivery\Orders\OrderService;
use DropeDelivery\Orders\PanelOrders;
use DropeDelivery\Orders\PaymentMethods;
use DropeDelivery\Orders\Placement;
use DropeDelivery\Orders\PlacementException;
use DropeDelivery\Orders\Statuses;
use DropeDelivery\Payments\Charges;
use DropeDelivery\Payments\Gateways;
use DropeDelivery\Realtime\Pulse;
use DropeDelivery\Storefront\Urls;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\RateLimiter;
use DropeDelivery\Support\Str;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class OrderController {

	/** Token de exemplo: a tela troca pelo token do pedido no link de acompanhamento. */
	public const TRACKING_PLACEHOLDER = '00000000-0000-4000-8000-000000000000';

	private const ORDER_TYPES      = array( 'delivery', 'pickup', 'dine_in' );
	private const PAYMENT_STATUSES = array( 'pending', 'paid', 'failed', 'refunded', 'expired' );
	private const REFUND_FORBIDDEN = 'Só o gerente ou o dono da loja pode devolver pagamentos.';

	// ── Telas ───────────────────────────────────────────────────────────────

	/** Gestor de pedidos (quadro e lista), atualizado pelo pulso da loja. */
	public function manager( Request $request ): Response {
		$rows = PanelOrders::managerRows();
		$open = PanelOrders::openTotal( $rows );

		// Impressão automática: é do PRO (eventos do gestor + encaixe "orders.manager.toolbar").
		$props = array(
			'orders'            => array(
				'data'       => PanelOrders::forList( $rows ),
				'total'      => count( $rows ),
				'open_total' => $open,
				'truncated'  => $open > PanelOrders::OPEN_LIMIT,
			),
			'scheduledOrders'   => PanelOrders::forList( PanelOrders::scheduledRows() ),
			'schedulingEnabled' => Modules::active( 'scheduling' ),
			'statuses'          => Statuses::ordered(),
			'drivers'           => PanelOrders::drivers(),
			'deliveryZones'     => self::zoneOptions(),
			'filters'           => (object) array(),
			'tenantId'          => (string) get_current_blog_id(),
			'storeSlug'         => self::storeSlug(),
			'storeName'         => Settings::storeName(),
			'storePhone'        => self::storePhone(),
			'printerSettings'   => self::printerSettings(),
			'appName'           => 'DROPE Delivery',
			'appUrl'            => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'trackingUrl'       => self::trackingTemplate(),
			'soundEnabled'      => Settings::bool( 'sound_enabled' ),
			'pulseOrders'       => (int) ( Pulse::current()['orders'] ?? 0 ),
		);

		/**
		 * Props do gestor de pedidos: extensões acrescentam as suas, que os encaixes
		 * delas leem (a extensão Mesas: tables e usesTables).
		 *
		 * @param array   $props
		 * @param Request $request
		 */
		return Response::page( 'Owner/Orders/OrderManager', (array) apply_filters( 'drope_delivery_order_manager_props', $props, $request ) );
	}

	/**
	 * Dados do gestor em JSON (a tela busca de novo quando o pulso muda). As
	 * etapas vão junto: uma etapa criada, renomeada ou reordenada na tela
	 * Etapas aparece no gestor aberto sem recarregar.
	 */
	public function live( Request $request ): Response {
		$rows = PanelOrders::managerRows();
		$open = PanelOrders::openTotal( $rows );
		return Response::json(
			array(
				'orders'          => array(
					'data'       => PanelOrders::forList( $rows ),
					'total'      => count( $rows ),
					// Mais em aberto que a lista leva (OPEN_LIMIT): a tela avisa quantos ficaram de fora.
					'open_total' => $open,
					'truncated'  => $open > PanelOrders::OPEN_LIMIT,
				),
				'scheduledOrders' => PanelOrders::forList( PanelOrders::scheduledRows() ),
				'statuses'        => Statuses::ordered(),
				'pulse_orders'    => (int) ( Pulse::current()['orders'] ?? 0 ),
			)
		);
	}

	/** Histórico de pedidos com filtros (25 por página). */
	public function index( Request $request ): Response {
		$filters = self::historyFilters( $request );

		return Response::page(
			'Owner/Orders/Index',
			array(
				'orders'         => PanelOrders::history( $filters, $request->page() ),
				'statuses'       => Statuses::ordered(),
				// Formas do filtro: as do núcleo e as de extensões que já têm pedidos.
				'paymentMethods' => PaymentMethods::options(),
				'filters'        => (object) array_filter( $filters, static fn ( $v ): bool => '' !== (string) $v ),
				'tenantId'       => (string) get_current_blog_id(),
				'trackingUrl'    => self::trackingTemplate(),
			)
		);
	}

	/** Página do pedido. */
	public function show( Request $request, string $order ): Response {
		$row = self::rowOrFail( (int) $order );

		return Response::page(
			'Owner/Orders/Show',
			array(
				'order'       => self::withOnlineRefund( PanelOrders::detail( $row ), $row ),
				'statuses'    => Statuses::ordered(),
				'products'    => PanelOrders::productsForEditing(),
				'trackingUrl' => self::trackingTemplate(),
			)
		);
	}

	/** GET /orders/{id}/detail: o painel de detalhes do gestor (JSON). */
	public function detail( Request $request, string $order ): Response {
		$row = self::rowOrFail( (int) $order );

		return Response::json(
			array(
				'order'    => self::withOnlineRefund( PanelOrders::detail( $row ), $row ),
				'products' => PanelOrders::productsForEditing(),
			)
		);
	}

	// ── Etapa e pagamento ───────────────────────────────────────────────────

	/**
	 * PATCH /orders/{id}/status: muda a etapa (cancelar = etapa de cancelamento + motivo).
	 * Cancelar com refund=true (pedido pago online): devolve o pagamento pelo
	 * gateway depois de cancelar e responde em JSON {success, message, refund: {ok, error?}}.
	 * Devolver é do dono e do gerente (Capabilities::canRefund): o atendente que
	 * pede refund=true recebe 403 e o pedido não muda.
	 */
	public function updateStatus( Request $request, string $order ): Response {
		return self::guard(
			static function () use ( $request, $order ): Response {
				$data = self::input(
					$request,
					array(
						'status_id' => 'required|integer|min:1',
						'notes'     => 'nullable|text|max:500',
						'refund'    => 'nullable|boolean',
					),
					array( 'status_id' => 'a etapa' )
				);
				$status = Statuses::find( (int) $data['status_id'] );
				if ( null === $status ) {
					throw ValidationException::with( 'status_id', 'Etapa do pedido não encontrada.' );
				}
				$row = self::rowOrFail( (int) $order );

				if ( ! empty( $data['refund'] ) && ! empty( $status['is_cancellation'] ) && ! Capabilities::canRefund() ) {
					return Response::error( 403, self::REFUND_FORBIDDEN . ' Cancele sem devolver e peça a devolução a eles.' );
				}

				OrderService::changeStatus( (int) $order, (int) $status['id'], get_current_user_id(), $data['notes'] ?? null );

				if ( ! empty( $data['refund'] ) && ! empty( $status['is_cancellation'] ) ) {
					$refund = OrderService::refund( (int) $order, get_current_user_id() );
					$error  = empty( $refund['ok'] ) ? self::refundError( (string) ( $refund['error'] ?? '' ) ) : null;
					return Response::json(
						array(
							'success' => true,
							'message' => null === $error ? 'Pedido cancelado e pagamento devolvido ao cliente.' : 'Pedido cancelado, mas o pagamento não foi devolvido. ' . $error,
							'refund'  => array(
								'ok'    => null === $error,
								'error' => $error,
							),
						)
					);
				}

				return Response::back()->with( 'success', 'Status atualizado.' );
			}
		);
	}

	/**
	 * POST /orders/{id}/refund: "Devolver pagamento" do pedido pago online
	 * (gateway registrado). Devolve o valor todo pelo gateway e registra no
	 * histórico (OrderService::refund). Só o dono e o gerente (Capabilities::canRefund).
	 * → {success, payment_status, message, history, online_refund} | 422 {message} | 403 {message}
	 */
	public function refund( Request $request, string $order ): Response {
		return self::guard(
			static function () use ( $order ): Response {
				$id  = (int) $order;
				$row = self::rowOrFail( $id );

				if ( ! Capabilities::canRefund() ) {
					return Response::error( 403, self::REFUND_FORBIDDEN );
				}

				if ( ! RateLimiter::hit( 'order-refund:' . get_current_user_id() . ':' . $id, 5, 60 ) ) {
					return Response::error( 429, 'Muitas tentativas seguidas. Aguarde um minuto e tente de novo.' );
				}
				$info = self::onlineRefund( $row );
				if ( null === $info ) {
					return Response::error( 422, 'Este pedido não foi pago online. Devolva o valor direto ao cliente.' );
				}
				// Clique repetido (ou duas abas): já devolvido, nada é registrado de novo.
				if ( 'refunded' === (string) $row['payment_status'] ) {
					return Response::json(
						array(
							'success'        => true,
							'payment_status' => 'refunded',
							'message'        => 'Este pagamento já foi devolvido.',
							'history'        => null,
							'online_refund'  => $info,
						)
					);
				}

				$result = OrderService::refund( $id, get_current_user_id() );
				$fresh  = Orders::find( $id ) ?? $row;
				if ( empty( $result['ok'] ) ) {
					return Response::json(
						array(
							'message' => self::refundError( (string) ( $result['error'] ?? '' ) ),
							'history' => self::lastEvent( $id, array( 'refund_failed' ) ),
						),
						422
					);
				}

				return Response::json(
					array(
						'success'        => true,
						'payment_status' => (string) $fresh['payment_status'],
						'message'        => sprintf( 'Pagamento de %s devolvido ao cliente %s.', Money::format( $info['amount'] ), self::by( $info['gateway'], $info['label'] ) ),
						'history'        => self::lastEvent( $id, array( 'refunded' ) ),
						'online_refund'  => self::onlineRefund( $fresh ),
					)
				);
			}
		);
	}

	/** PATCH /orders/{id}/payment-status: marcar como pago ou desfazer. */
	public function updatePaymentStatus( Request $request, string $order ): Response {
		return self::guard(
			static function () use ( $request, $order ): Response {
				$data = self::input(
					$request,
					array( 'payment_status' => 'required|in:paid,pending' ),
					array( 'payment_status' => 'a situação do pagamento' )
				);
				$id     = (int) $order;
				$row    = self::rowOrFail( $id );
				$status = (string) $data['payment_status'];

				// Clique repetido (ou duas abas): nada muda, nada é registrado de novo.
				if ( (string) $row['payment_status'] === $status ) {
					return Response::json(
						array(
							'success'        => true,
							'payment_status' => $status,
							'history'        => null,
						)
					);
				}

				OrderService::setPaymentStatus( $id, $status, get_current_user_id() );

				$event = DB::query( 'order_events' )
					->where( 'order_id', $id )
					->whereIn( 'action', array( 'payment_marked', 'payment_unmarked' ) )
					->orderBy( 'id', 'desc' )
					->first();
				$user  = wp_get_current_user();

				return Response::json(
					array(
						'success'        => true,
						'payment_status' => $status,
						'history'        => null !== $event ? array(
							'id'          => (int) $event['id'],
							'action'      => (string) $event['action'],
							'description' => (string) $event['description'],
							'created_at'  => \DropeDelivery\Support\Date::iso( $event['created_at'] ),
							'user'        => $user->exists() ? array( 'name' => (string) $user->display_name ) : null,
						) : null,
					)
				);
			}
		);
	}

	// ── Edições ─────────────────────────────────────────────────────────────

	/** PATCH /orders/{id}/phone */
	public function updatePhone( Request $request, string $order ): Response {
		return self::guard(
			static function () use ( $request, $order ): Response {
				$data = self::input( $request, array( 'phone' => 'required|string|max:20' ), array( 'phone' => 'o telefone' ) );
				return Response::json( OrderEditor::changePhone( (int) $order, (string) $data['phone'], get_current_user_id() ) );
			}
		);
	}

	/** PATCH /orders/{id}/type: entrega, retirada ou consumo no local. */
	public function updateType( Request $request, string $order ): Response {
		return self::guard(
			static function () use ( $request, $order ): Response {
				$data = self::input(
					$request,
					array(
						'order_type'       => 'required|in:' . implode( ',', self::ORDER_TYPES ),
						'delivery_zone_id' => 'nullable|integer|min:1',
						'street'           => 'nullable|string|max:150',
						'number'           => 'nullable|string|max:20',
						'bairro'           => 'nullable|string|max:100',
						'reference'        => 'nullable|string|max:150',
						'table_id'         => 'nullable|integer|min:1',
					),
					array(
						'order_type' => 'o tipo do pedido',
						'street'     => 'a rua',
						'number'     => 'o número',
					)
				);
				return Response::json( OrderEditor::changeType( (int) $order, $data, get_current_user_id() ) );
			}
		);
	}

	/** PATCH /orders/{id}/items/{item}/notes */
	public function updateItemNotes( Request $request, string $order, string $item ): Response {
		return self::guard(
			static function () use ( $request, $order, $item ): Response {
				$data = self::input( $request, array( 'notes' => 'nullable|text|max:500' ) );
				return Response::json( OrderEditor::updateItemNotes( (int) $order, (int) $item, $data['notes'] ?? null, get_current_user_id() ) );
			}
		);
	}

	/**
	 * POST /orders/{id}/items: soma um produto. O preço é o do cardápio
	 * (servidor); preço enviado pela tela é ignorado.
	 */
	public function addItem( Request $request, string $order ): Response {
		return self::guard(
			static function () use ( $request, $order ): Response {
				$data = self::input(
					$request,
					array(
						'product_id'   => 'required|integer|min:1',
						'quantity'     => 'required|integer|min:1|max:' . Placement::MAX_QUANTITY,
						'options'      => 'nullable|array|max:50',
						'observations' => 'nullable|text|max:500',
					),
					array(
						'product_id' => 'o produto',
						'quantity'   => 'a quantidade',
					)
				);
				self::rowOrFail( (int) $order );

				$item = array(
					'product_id'  => (int) $data['product_id'],
					'quantity'    => (int) $data['quantity'],
					'options'     => CartInput::options( $request->input( 'options' ), 'options' ),
					'observation' => $data['observations'] ?? null,
				);

				return Response::json( OrderEditor::addItem( (int) $order, $item, get_current_user_id() ) );
			}
		);
	}

	/** DELETE /orders/{id}/items/{item} */
	public function removeItem( Request $request, string $order, string $item ): Response {
		return self::guard(
			static fn (): Response => Response::json( OrderEditor::removeItem( (int) $order, (int) $item, get_current_user_id() ) )
		);
	}

	/** POST /orders/{id}/extra-fee: {name, amount (centavos)} */
	public function addExtraFee( Request $request, string $order ): Response {
		return self::guard(
			static function () use ( $request, $order ): Response {
				$data = self::input(
					$request,
					array(
						'name'   => 'required|string|max:100',
						'amount' => 'required|integer|min:1|max:' . OrderEditor::MAX_FEE,
					),
					array(
						'name'   => 'o nome da taxa',
						'amount' => 'o valor',
					)
				);
				return Response::json( OrderEditor::addExtraFee( (int) $order, (string) $data['name'], (int) $data['amount'], get_current_user_id() ) );
			}
		);
	}

	// ── Juntar e excluir ────────────────────────────────────────────────────

	/** GET /orders/{id}/merge-candidates */
	public function mergeCandidates( Request $request, string $order ): Response {
		$row = self::rowOrFail( (int) $order );

		return Response::json(
			array(
				'order'      => array(
					'id'           => (int) $row['id'],
					'order_number' => (int) $row['order_number'],
					'order_type'   => (string) $row['order_type'],
					'delivery_fee' => (int) $row['delivery_fee'],
					'total'        => (int) $row['total'],
				),
				'candidates' => OrderMerge::candidates( $row ),
			)
		);
	}

	/** POST /orders/{id}/merge: {source_order_id} */
	public function merge( Request $request, string $order ): Response {
		return self::guard(
			static function () use ( $request, $order ): Response {
				$data = self::input( $request, array( 'source_order_id' => 'required|integer|min:1' ), array( 'source_order_id' => 'o pedido' ) );
				self::rowOrFail( (int) $order );

				$result = OrderMerge::merge( (int) $order, (int) $data['source_order_id'], get_current_user_id() );
				$target = Orders::find( (int) $order );

				return Response::json(
					array(
						'order'                => null !== $target ? PanelOrders::forList( array( $target ) )[0] : null,
						'removed_order_id'     => (int) $result['source']['id'],
						'removed_order_number' => (int) $result['source']['order_number'],
					)
				);
			}
		);
	}

	/** DELETE /orders/{id}: exclui (soft delete). */
	public function destroy( Request $request, string $order ): Response {
		if ( ! OrderEditor::delete( (int) $order, get_current_user_id() ) ) {
			throw HttpException::notFound( 'Pedido não encontrado. Ele pode ter sido excluído.' );
		}
		return Response::json( array( 'success' => true ) );
	}

	/** POST /orders/bulk-delete: {ids: int[]} */
	public function bulkDelete( Request $request ): Response {
		$data = self::input(
			$request,
			array(
				'ids'   => 'required|array|min:1|max:' . OrderEditor::MAX_BULK,
				'ids.*' => 'required|integer|min:1',
			),
			array( 'ids' => 'os pedidos' )
		);

		return Response::json(
			array(
				'success' => true,
				'deleted' => OrderEditor::deleteMany( (array) $data['ids'], get_current_user_id() ),
			)
		);
	}

	// ── Endereços do cliente ────────────────────────────────────────────────

	/**
	 * GET /orders/addresses-by-phone?phone=: endereços salvos do cliente (para
	 * mudar o tipo do pedido e para o PDV). Menos de 10 dígitos: lista vazia.
	 */
	public function addressesByPhone( Request $request ): Response {
		$phone = (string) $request->query( 'phone', '' );
		if ( strlen( Str::digits( $phone ) ) < 10 ) {
			return Response::json( array() );
		}

		if ( class_exists( Customers::class ) ) {
			$customer = Customers::findByPhone( $phone );
			if ( null === $customer ) {
				return Response::json( array() );
			}
			return Response::json(
				array_map(
					static fn ( array $a ): array => array(
						'id'         => (int) $a['id'],
						'label'      => $a['label'] ?? null,
						'street'     => (string) $a['street'],
						'number'     => (string) $a['number'],
						'complement' => $a['complement'] ?? null,
						'reference'  => $a['reference'] ?? null,
						'bairro'     => $a['bairro'] ?? null,
						'city'       => $a['city'] ?? null,
						'state'      => $a['state'] ?? null,
						'cep'        => $a['cep'] ?? null,
					),
					Customers::addresses( (int) $customer['id'], 10 )
				)
			);
		}

		// Sem a área de clientes: endereços dos últimos pedidos de entrega do mesmo telefone.
		$rows = DB::query( 'orders' )
			->select( 'id', 'address' )
			->where( 'customer_phone_key', Phone::key( $phone ) )
			->where( 'order_type', 'delivery' )
			->whereNotNull( 'address' )
			->whereNull( 'deleted_at' )
			->orderBy( 'id', 'desc' )
			->limit( 30 )
			->get();
		$out  = array();
		$seen = array();
		foreach ( $rows as $row ) {
			$a = DB::json( $row['address'], null );
			if ( ! is_array( $a ) || '' === trim( (string) ( $a['street'] ?? '' ) ) ) {
				continue;
			}
			$mark = mb_strtolower( trim( (string) $a['street'] ) . '|' . trim( (string) ( $a['number'] ?? '' ) ) . '|' . trim( (string) ( $a['complement'] ?? '' ) ) );
			if ( isset( $seen[ $mark ] ) ) {
				continue;
			}
			$seen[ $mark ] = true;
			$out[]         = array(
				'id'         => (int) $row['id'],
				'label'      => null,
				'street'     => (string) $a['street'],
				'number'     => (string) ( $a['number'] ?? '' ),
				'complement' => $a['complement'] ?? null,
				'reference'  => $a['reference'] ?? null,
				'bairro'     => $a['bairro'] ?? null,
				'city'       => $a['city'] ?? null,
				'state'      => $a['state'] ?? null,
				'cep'        => $a['cep'] ?? null,
			);
			if ( count( $out ) >= 10 ) {
				break;
			}
		}
		return Response::json( $out );
	}

	// ── Apoio ───────────────────────────────────────────────────────────────

	/**
	 * Roda a ação e converte as recusas do motor e da validação na resposta
	 * que as telas esperam ({message} + campos).
	 *
	 * @param callable():Response $action
	 */
	public static function guard( callable $action ): Response {
		try {
			return $action();
		} catch ( PlacementException $e ) {
			if ( 422 === $e->status() ) {
				$errors = array();
				foreach ( $e->errors() as $error ) {
					$field = ! empty( $error['field'] ) ? (string) $error['field'] : 'order';
					if ( ! isset( $errors[ $field ] ) ) {
						$errors[ $field ] = (string) $error['message'];
					}
				}
				return Response::errors( $errors, $e->getMessage() );
			}
			return Response::error( $e->status(), $e->getMessage() );
		} catch ( ValidationException $e ) {
			return Response::errors( $e->errors(), self::firstMessage( $e ) );
		}
	}

	/**
	 * Valida e, no erro, usa a primeira mensagem como mensagem geral (as
	 * telas com fetch mostram `message`).
	 *
	 * @throws ValidationException
	 */
	public static function input( Request $request, array $rules, array $labels = array() ): array {
		try {
			return $request->validate( $rules, $labels );
		} catch ( ValidationException $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $e->errors(), self::firstMessage( $e ) );
		}
	}

	private static function firstMessage( ValidationException $e ): string {
		$errors = $e->errors();
		$first  = (string) reset( $errors );
		return '' !== $first ? $first : $e->getMessage();
	}

	// ── Devolver pagamento (pedido pago online) ─────────────────────────────

	/** Detalhe do pedido + online_refund (só com um gateway registrado: no grátis puro, nada muda). */
	private static function withOnlineRefund( array $detail, array $row ): array {
		$info = self::onlineRefund( $row );
		if ( null !== $info ) {
			$detail['online_refund'] = $info;
		}
		// Pagamento online a mais num pedido já pago (o cliente pode ter pago duas vezes): o aviso do detalhe.
		$twice = OrderService::paidTwice( (int) $row['id'] );
		if ( ! empty( $twice ) ) {
			$detail['paid_twice'] = $twice;
		}
		return $detail;
	}

	/**
	 * O pedido foi pago online por um gateway registrado (PRO)? Então ele pode
	 * ser devolvido por aqui:
	 *   {gateway, label, amount (centavos), can, allowed, refunded, paid_after_cancel, reversal}
	 * can: o gateway aceita a devolução; allowed: quem está logado pode devolver
	 * (dono e gerente, Capabilities::canRefund). O botão aparece com os dois.
	 * reversal: 'charged_back' (contestação no cartão: o gateway devolveu ao
	 * cliente) ou 'disputed' (disputa aberta: não dá para devolver por aqui), feitos
	 * fora do DROPE Delivery; null no resto.
	 * Null = pagamento na entrega, gateway desligado ou não pago.
	 */
	private static function onlineRefund( array $row ): ?array {
		$id     = (string) ( $row['payment_gateway'] ?? '' );
		$status = (string) ( $row['payment_status'] ?? '' );
		if ( '' === $id || ! in_array( $status, array( 'paid', 'refunded' ), true ) || ! class_exists( Gateways::class ) ) {
			return null;
		}
		$gateway = Gateways::get( $id );
		if ( null === $gateway ) {
			return null;
		}

		// O que falta devolver da cobrança aprovada (pedido do 2.2.1 sem cobrança registrada: o total).
		$charge   = Charges::approvedFor( $row );
		$amount   = null !== $charge ? max( 0, (int) $charge['amount'] - (int) $charge['refunded_amount'] ) : (int) $row['total'];
		$paid     = 'paid' === $status;
		$reversal = null !== $charge && in_array( (string) $charge['status'], array( 'charged_back', 'disputed' ), true ) ? (string) $charge['status'] : null;

		return array(
			'gateway'           => $id,
			'label'             => $gateway->label(),
			'amount'            => $paid ? $amount : 0,
			// Em disputa ou contestado, o gateway não aceita estorno.
			'can'               => $paid && $amount > 0 && null === $reversal,
			'allowed'           => Capabilities::canRefund(),
			'refunded'          => ! $paid,
			// O Pix (ou o cartão) chegou com o pedido já cancelado: a loja reabre ou devolve.
			'paid_after_cancel' => $paid && ! empty( $row['cancelled_at'] )
				&& DB::query( 'order_events' )->where( 'order_id', (int) $row['id'] )->where( 'action', 'paid_after_cancel' )->exists(),
			'reversal'          => $reversal,
		);
	}

	/** Erro da devolução para a tela (o motor já fala o nome certo do gateway: Gateways::named). */
	private static function refundError( string $error ): string {
		$error = trim( $error );
		return '' !== $error ? $error : 'O gateway não respondeu.';
	}

	/** "pela Stripe", "pelo Mercado Pago". */
	private static function by( string $gatewayId, string $label ): string {
		return Gateways::named( $gatewayId, $label, 'pelo' );
	}

	/** Último evento do pedido destas ações, no formato do histórico da tela (ou null). */
	private static function lastEvent( int $orderId, array $actions ): ?array {
		$event = DB::query( 'order_events' )
			->where( 'order_id', $orderId )
			->whereIn( 'action', $actions )
			->orderBy( 'id', 'desc' )
			->first();
		if ( null === $event ) {
			return null;
		}
		$user = wp_get_current_user();
		return array(
			'id'          => (int) $event['id'],
			'action'      => (string) $event['action'],
			'description' => (string) $event['description'],
			'created_at'  => Date::iso( $event['created_at'] ),
			'user'        => $user->exists() ? array( 'name' => (string) $user->display_name ) : null,
		);
	}

	/** Pedido visível (não excluído) ou 404. */
	private static function rowOrFail( int $id ): array {
		$row = $id > 0 ? Orders::find( $id ) : null;
		if ( null === $row || ! empty( $row['deleted_at'] ) ) {
			throw HttpException::notFound( 'Pedido não encontrado. Ele pode ter sido excluído.' );
		}
		return $row;
	}

	/** Filtros do histórico (o que vier fora do formato é ignorado). */
	private static function historyFilters( Request $request ): array {
		$text  = static fn ( string $key ): string => is_scalar( $request->query( $key ) ) ? trim( sanitize_text_field( (string) $request->query( $key ) ) ) : '';
		$date  = static fn ( string $key ): string => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $text( $key ) ) ? $text( $key ) : '';
		$type  = $text( 'order_type' );
		$pay   = $text( 'payment_method' );
		$state = $text( 'payment_status' );

		return array(
			'status_id'      => ctype_digit( $text( 'status_id' ) ) ? $text( 'status_id' ) : '',
			'order_type'     => in_array( $type, self::ORDER_TYPES, true ) ? $type : '',
			// Qualquer chave no formato (as formas de extensões também filtram).
			'payment_method' => 1 === preg_match( PaymentMethods::KEY_PATTERN, $pay ) ? $pay : '',
			'payment_status' => in_array( $state, self::PAYMENT_STATUSES, true ) ? $state : '',
			'date_from'      => $date( 'date_from' ),
			'date_to'        => $date( 'date_to' ),
			'search'         => mb_substr( $text( 'search' ), 0, 80 ),
		);
	}

	/** Bairros com taxa para "Mudar tipo" (formato do SaaS: {id, name, fee}). */
	private static function zoneOptions(): array {
		return array_map(
			static fn ( array $z ): array => array(
				'id'   => $z['id'],
				'name' => $z['name'],
				'fee'  => $z['fee'],
			),
			PanelOrders::deliveryZones()
		);
	}

	/** Link de acompanhamento com um token de exemplo (a tela troca pelo do pedido). */
	public static function trackingTemplate(): ?string {
		return class_exists( Urls::class ) ? Urls::tracking( self::TRACKING_PLACEHOLDER ) : null;
	}

	private static function storeSlug(): string {
		$slug = sanitize_title( Settings::storeName() );
		return '' !== $slug ? $slug : 'loja';
	}

	private static function storePhone(): ?string {
		$phone = Settings::string( 'whatsapp' );
		if ( '' === $phone ) {
			$phone = Settings::string( 'phone' );
		}
		return '' !== $phone ? $phone : null;
	}

	private static function printerSettings(): array {
		$settings = Settings::get( 'printer_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		return array(
			'paper_width'      => (int) ( $settings['paper_width'] ?? 80 ),
			'font_size'        => (int) ( $settings['font_size'] ?? 12 ),
			'show_service_fee' => ! empty( $settings['show_service_fee'] ),
		);
	}
}
