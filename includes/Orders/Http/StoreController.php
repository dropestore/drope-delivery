<?php
/**
 * Rotas públicas de pedido da loja online (drope-delivery/v1/store/*).
 *
 * Sem nonce (a página da loja pode estar em cache e o nonce venceria): são
 * anônimas, com limite por IP, corpo limitado e lista fechada do que o
 * navegador pode mandar no contexto (preço, desconto do caixa, canal etc.
 * nunca vêm de fora). A criação exige idempotency_key (uuid gerado no
 * navegador por tentativa): clique duplo ou rede instável nunca criam dois pedidos.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders\Http;

use DropeDelivery\Database\DB;
use DropeDelivery\Http\Rest\RestApi;
use DropeDelivery\Orders\OrderMerge;
use DropeDelivery\Orders\Orders;
use DropeDelivery\Orders\Placement;
use DropeDelivery\Orders\PlacementException;
use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class StoreController {

	/** Corpo máximo aceito (bytes). */
	private const MAX_BODY = 65536;

	/** Chaves do contexto que o navegador pode mandar. */
	private const PUBLIC_CONTEXT = array(
		'customer',
		'order_type',
		'address',
		'payment_method',
		'troco_amount',
		'change_for',
		'coupon_code',
		'observations',
		'wants_disposables',
		'order_bump_ids',
		'scheduled_for',
		'device_id',
		'tracking',
		'table_token',
		'wallet_requested',
		'ext', // campos de extensões (api.field da loja): Placement::normalizeContext limpa
	);

	private const TOKEN = '(?P<token>[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})';

	public static function routes(): void {
		$public = static fn (): bool => true;

		register_rest_route(
			RestApi::NS,
			'/store/quote',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'quote' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			RestApi::NS,
			'/store/orders',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'store' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			RestApi::NS,
			'/store/orders/' . self::TOKEN,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'show' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			RestApi::NS,
			'/store/orders/' . self::TOKEN . '/payment',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'payment' ),
				'permission_callback' => $public,
			)
		);
	}

	/** POST /store/quote {cart, context} → Quote::toArray(). Não grava nada. */
	public static function quote( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! RateLimiter::hit( 'store-quote:' . RateLimiter::ip(), 90, 60 ) ) {
			return self::tooMany();
		}
		$body = self::body( $request );
		if ( null === $body ) {
			return self::tooLarge();
		}

		try {
			$quote = Placement::quote( self::cart( $body ), self::context( $body ) );
		} catch ( \Throwable $e ) {
			return self::failure( $e );
		}
		return self::json( $quote->toArray() );
	}

	/** POST /store/orders {cart, context, idempotency_key} → 201 {order, payment}. */
	public static function store( \WP_REST_Request $request ): \WP_REST_Response {
		$ip = RateLimiter::ip();
		if ( ! RateLimiter::hit( 'store-order:' . $ip, 20, 300 ) ) {
			return self::tooMany( 'Muitos pedidos seguidos deste aparelho. Aguarde alguns minutos ou fale com a loja.' );
		}
		$body = self::body( $request );
		if ( null === $body ) {
			return self::tooLarge();
		}

		$key = is_string( $body['idempotency_key'] ?? null ) ? strtolower( trim( $body['idempotency_key'] ) ) : '';
		if ( ! wp_is_uuid( $key ) ) {
			return self::error( 'invalid_request', 'Atualize a página e tente de novo.', 400 );
		}

		try {
			$order = Placement::place( self::cart( $body ), self::context( $body ), 'web:' . $key );
		} catch ( \Throwable $e ) {
			return self::failure( $e );
		}

		$row = Orders::find( (int) $order['id'] );
		return self::json(
			array(
				'order'   => Orders::publicView( $row ),
				'payment' => $order['payment'] ?? null,
			),
			201
		);
	}

	/** GET /store/orders/{token} → acompanhamento. */
	public static function show( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! RateLimiter::hit( 'store-track:' . RateLimiter::ip(), 180, 60 ) ) {
			return self::tooMany();
		}
		$row = Orders::findByToken( self::routeToken( $request ) );
		if ( null === $row ) {
			// Juntado a outro pela loja: 404 com o número do destino (e o token, só para o mesmo aparelho).
			$into = self::mergedInto( self::routeToken( $request ) );
			if ( null !== $into ) {
				$response = self::error( 'order_merged', sprintf( 'Este pedido foi juntado ao pedido nº %d.', $into['order_number'] ), 404 );
				$response->set_data( (array) $response->get_data() + array( 'merged_into' => $into ) );
				return $response;
			}
			return self::error( 'order_not_found', 'Pedido não encontrado.', 404 );
		}
		return self::json( Orders::publicView( $row ) );
	}

	/**
	 * Pedido que a loja juntou a outro (OrderMerge): para onde ele foi. Segue
	 * a cadeia (A → B → C, até 5 saltos) até um pedido que ainda existe. O
	 * token do destino abre o nome, o endereço e os itens dele, e a loja junta
	 * pelo telefone, que é só digitado: ele só sai quando os dois pedidos são
	 * do mesmo aparelho (OrderMerge::sameDevice). Senão, só o número.
	 *
	 * @return array{order_number:int, token?:string}|null
	 */
	private static function mergedInto( string $token ): ?array {
		$token = strtolower( trim( $token ) );
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $token ) ) {
			return null;
		}

		$columns = array( 'id', 'token', 'order_number', 'merged_into_id', 'deleted_at', 'device_id' );
		$row     = DB::query( 'orders' )->select( ...$columns )->where( 'token', $token )->first();
		$origin  = $row;
		for ( $hop = 0; $hop < 5 && null !== $row && ! empty( $row['merged_into_id'] ); $hop++ ) {
			$row = DB::query( 'orders' )->select( ...$columns )->where( 'id', (int) $row['merged_into_id'] )->first();
			if ( null !== $row && empty( $row['deleted_at'] ) ) {
				$into = array( 'order_number' => (int) $row['order_number'] );
				if ( OrderMerge::sameDevice( $origin, $row ) ) {
					$into['token'] = (string) $row['token'];
				}
				return $into;
			}
		}
		return null;
	}

	/** GET /store/orders/{token}/payment → consulta leve do "aguardando pagamento". */
	public static function payment( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! RateLimiter::hit( 'store-track:' . RateLimiter::ip(), 180, 60 ) ) {
			return self::tooMany();
		}
		$row = Orders::findByToken( self::routeToken( $request ) );
		if ( null === $row ) {
			return self::error( 'order_not_found', 'Pedido não encontrado.', 404 );
		}
		$info = Placement::paymentInfo( $row );
		return self::json(
			array(
				'payment_status'   => (string) $row['payment_status'],
				'paid'             => 'paid' === $row['payment_status'],
				'awaiting_payment' => Orders::isAwaitingOnlinePayment( $row ),
				'expires_at'       => $info['expires_at'] ?? null,
				'cancelled'        => Orders::isCancelled( $row ),
				'payment'          => $info,
			)
		);
	}

	// ── Entrada ─────────────────────────────────────────────────────────────

	/** Corpo JSON (null = grande demais). */
	private static function body( \WP_REST_Request $request ): ?array {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return null;
		}
		$body = $request->get_json_params();
		return is_array( $body ) ? $body : array();
	}

	private static function cart( array $body ): array {
		$cart = $body['cart'] ?? $body['items'] ?? array();
		return is_array( $cart ) ? array_slice( array_values( $cart ), 0, Placement::MAX_ITEMS + 1 ) : array();
	}

	/** Só o que o navegador pode decidir; o resto é do servidor. */
	private static function context( array $body ): array {
		$raw     = isset( $body['context'] ) && is_array( $body['context'] ) ? $body['context'] : array();
		$context = array_intersect_key( $raw, array_flip( self::PUBLIC_CONTEXT ) );

		$context['channel'] = Placement::CHANNEL_WEB;
		$context['source']  = 'online';
		$userId             = get_current_user_id();
		if ( $userId > 0 ) {
			$context['user_id'] = $userId;
		}
		return $context;
	}

	// ── Saída ───────────────────────────────────────────────────────────────

	private static function failure( \Throwable $e ): \WP_REST_Response {
		if ( $e instanceof PlacementException ) {
			return self::json( $e->toArray(), $e->status() );
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DROPE Delivery] Pedido da loja: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() );
		}
		do_action( 'drope_delivery_store_exception', $e );
		return self::error( 'server_error', 'Não foi possível concluir agora. Tente de novo em instantes.', 500 );
	}

	private static function tooMany( string $message = 'Muitas tentativas. Aguarde um instante e tente de novo.' ): \WP_REST_Response {
		$response = self::error( 'rate_limited', $message, 429 );
		$response->header( 'Retry-After', '60' );
		return $response;
	}

	private static function tooLarge(): \WP_REST_Response {
		return self::error( 'invalid_request', 'Pedido grande demais.', 413 );
	}

	private static function error( string $code, string $message, int $status ): \WP_REST_Response {
		return self::json(
			array(
				'code'    => $code,
				'message' => $message,
				'errors'  => array(
					array(
						'code'    => $code,
						'message' => $message,
						'field'   => null,
						'item'    => null,
					),
				),
			),
			$status
		);
	}

	private static function json( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		return $response;
	}

	/**
	 * Token do pedido tirado do CAMINHO da rota. $request['token'] daria
	 * prioridade a ?token= da query ou ao corpo, trocando o pedido lido.
	 */
	private static function routeToken( \WP_REST_Request $request ): string {
		$params = $request->get_url_params();
		return (string) ( $params['token'] ?? '' );
	}

}
