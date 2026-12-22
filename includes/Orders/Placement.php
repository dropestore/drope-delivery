<?php
/**
 * Cotação e criação de pedido: o MESMO caminho para todos os canais (loja
 * online, PDV, robô do WhatsApp, API e addons). O servidor é a fonte da
 * verdade: preço de produto, adicionais, sabores, frete, cupom e saldo vêm do
 * banco; nenhum preço enviado pelo cliente é usado. Porte do
 * OrderPlacementService do SaaS (mesmas regras e mensagens).
 *
 * ─────────────────────────────────────────────────────────────────────────
 * $cart (máx. 50 itens):
 *   [ { product_id: int, quantity: 1..99,
 *       options: [ {option_id: int, quantity: int>=1} ],   // alias: extras / qty
 *       observation: ?string (500) } ]                      // alias: observations
 *   Qualquer price/base_price/option_name enviado é IGNORADO.
 *
 * $context:
 *   channel: 'web'|'whatsapp_bot'|'pos' (padrão web)
 *   customer: {name, phone, email?}              obrigatório no place() (menos no balcão)
 *   order_type: 'delivery'|'pickup'|'dine_in'    (table_id força dine_in)
 *   address: {cep, street, number, complement, bairro, city, state, reference, lat, lng}
 *   payment_method: cash|card_on_delivery|pix_on_delivery|pix|credit_card|debit_card
 *   troco_amount (alias change_for): ?int centavos
 *   coupon_code, observations, wants_disposables, order_bump_ids[] (id repetido = mais unidades), scheduled_for, device_id, tracking{}
 *   Só para quem chama do servidor (a rota pública NUNCA repassa):
 *   allowed_payment_methods[], online_payment, check_store_hours, check_product_hours,
 *   product_hours_at, counter (balcão do PDV), delivery_zone_id, manual_discount {type, amount|percent},
 *   created_by (usuário que lançou), source, paid (recebido no balcão), user_id, table_id,
 *   wallet {requested, available?, debit: callable(int $amount, int $orderId): int}, meta{}
 *
 * Erros: quote() devolve em Quote::$errors; place() lança PlacementException
 * (422; 409 pedido duplicado em andamento). Cada erro: {code, message (pt-BR,
 * pode mostrar ao cliente), field, item (índice no $cart)}. Códigos: ERROR_CODES.
 *
 * Extensões:
 *   filtro drope_delivery_place_context (array $context)            antes de tudo (PRO: saldo)
 *   filtro drope_delivery_schedule_check (null, $when, $orderType, $ctx) → {ok, code?, message?, at, released_at?}
 *   filtro drope_delivery_table (null, int $tableId)                 → array da mesa ou null (indisponível)
 *   filtro drope_delivery_order_bumps (array(), int[] $ids, array $info{..., quantities}) → [bump_id => {product: row, price, quantity?}|{error}]
 *   ação   drope_delivery_quote (Quote $quote, array $cart, array $ctx)  confere/ajusta (estoque, PRO)
 *   filtro drope_delivery_payment_methods (string[] $methods, array $ctx)
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

defined( 'ABSPATH' ) || exit;

use DropeDelivery\Catalog\Availability;
use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Store\Hours;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;

final class Placement {

	public const CHANNEL_WEB          = 'web';
	public const CHANNEL_WHATSAPP_BOT = 'whatsapp_bot';
	public const CHANNEL_POS          = 'pos';
	public const CHANNELS             = array( self::CHANNEL_WEB, self::CHANNEL_WHATSAPP_BOT, self::CHANNEL_POS );

	public const ORDER_TYPES     = array( 'delivery', 'pickup', 'dine_in' );
	public const ONLINE_METHODS  = array( 'pix', 'credit_card', 'debit_card' );
	public const OFFLINE_METHODS = array( 'cash', 'card_on_delivery', 'pix_on_delivery' );
	public const CARD_METHODS    = array( 'credit_card', 'debit_card', 'card_on_delivery' );
	public const DEFAULT_METHODS = array( 'pix', 'cash' );

	public const MAX_ITEMS      = 50;
	public const MAX_QUANTITY   = 99;
	public const MAX_OPTION_QTY = 99;

	/** Validade da cobrança online (minutos). */
	public const PIX_MINUTES  = 30;
	public const CARD_MINUTES = 10;

	public const ERROR_CODES = array(
		'store_closed',
		'invalid_channel',
		'empty_cart',
		'too_many_items',
		'invalid_item',
		'invalid_quantity',
		'product_not_found',
		'product_unavailable',
		'product_outside_hours',
		'option_invalid',
		'option_unavailable',
		'group_min_not_met',
		'group_max_exceeded',
		'out_of_stock',
		'bump_unavailable',
		'below_minimum',
		'order_type_not_allowed',
		'table_unavailable',
		'address_required',
		'delivery_unavailable',
		'payment_method_required',
		'payment_method_not_allowed',
		'coupon_invalid',
		'coupon_exhausted',
		'invalid_change',
		'customer_name_required',
		'customer_phone_invalid',
		'customer_email_required',
		'duplicate_in_progress',
		'rate_limited',
		'scheduling_disabled',
		'schedule_type_not_allowed',
		'schedule_invalid',
		'schedule_too_soon',
		'schedule_too_far',
		'schedule_unavailable',
		'schedule_slot_full',
	);

	/** @var array|null capacidades dos gateways (por requisição) */
	private static ?array $capabilities = null;

	// ── API pública ─────────────────────────────────────────────────────────

	/** Valida o carrinho e calcula tudo com preços do banco. Não grava nada. */
	public static function quote( array $cart, array $context = array() ): Quote {
		return self::buildQuote( $cart, self::normalizeContext( $context ), true );
	}

	/**
	 * Cria o pedido com as mesmas regras do quote(). Idempotente pela chave:
	 * a mesma chave devolve o pedido já criado (sem cobrar de novo); duas
	 * chamadas simultâneas com a mesma chave são serializadas (trava no MySQL).
	 *
	 * @return array pedido formatado (Orders::format) + 'payment' => paymentInfo()
	 * @throws PlacementException regra de negócio (mensagem segura para o cliente)
	 */
	public static function place( array $cart, array $context = array(), ?string $idempotencyKey = null ): array {
		$key = null !== $idempotencyKey ? mb_substr( trim( $idempotencyKey ), 0, 64 ) : '';
		if ( '' === $key ) {
			return self::doPlace( $cart, $context, strtolower( wp_generate_uuid4() ) );
		}

		$existing = Orders::findByIdempotencyKey( $key );
		if ( null !== $existing ) {
			return self::result( $existing );
		}

		$wpdb = DB::wpdb();
		$lock = 'dd' . substr( md5( $wpdb->prefix . '|' . $key ), 0, 40 );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 10 ) );
		if ( '1' !== (string) $got ) {
			throw PlacementException::single( 'duplicate_in_progress', 'Seu pedido já está sendo processado. Aguarde alguns segundos.', null, null, 409 );
		}

		try {
			$existing = Orders::findByIdempotencyKey( $key );
			if ( null !== $existing ) {
				return self::result( $existing );
			}
			return self::doPlace( $cart, $context, $key );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Formas de pagamento aceitas neste canal. */
	public static function allowedPaymentMethods( array $context = array() ): array {
		return self::methodsFor( self::normalizeContext( $context ) );
	}

	/**
	 * Um item avulso com preço do banco (mesmas regras do carrinho). Usado para
	 * acrescentar um produto a um pedido aberto (PDV, mesa).
	 *
	 * @return array{product: array, quantity: int, price: int, extras_snapshot: array, observations: ?string, lines: array, line_total: int}
	 * @throws PlacementException
	 */
	public static function priceLine( array $item ): array {
		$quote = new Quote();
		[ , $orderItems ] = self::priceItems( array( $item ), $quote, null );
		do_action( 'drope_delivery_quote', $quote, array( $item ), array( 'channel' => self::CHANNEL_POS ) );

		if ( ! $quote->isValid() || ! isset( $orderItems[0] ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new PlacementException(
				$quote->errors ? $quote->errors : array(
					array(
						'code'    => 'invalid_item',
						'message' => 'Item inválido.',
						'field'   => 'items',
						'item'    => 0,
					),
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		$line = $orderItems[0];
		return array(
			'product'         => $line['_product'],
			'quantity'        => (int) $line['quantity'],
			'price'           => (int) $line['price'],
			'extras_snapshot' => $line['extras_snapshot'],
			'observations'    => $line['observations'],
			'lines'           => $line['_lines'],
			'line_total'      => (int) $line['_line_total'],
		);
	}

	/**
	 * Dados de pagamento que o cliente precisa ver agora (Pix para pagar,
	 * cartão pendente...). null = nada a pagar online.
	 */
	public static function paymentInfo( array $row ): ?array {
		$method   = (string) $row['payment_method'];
		$status   = (string) $row['payment_status'];
		$awaiting = Orders::isAwaitingOnlinePayment( $row );
		$base     = array(
			'method'     => $method,
			'status'     => $status,
			'paid'       => OrderService::PAYMENT_PAID === $status,
			'expires_at' => Date::iso( $row['payment_expires_at'] ?? null ),
			'online'     => ! empty( $row['payment_expires_at'] ),
		);

		if ( 'pix' === $method && $base['online'] ) {
			$meta = DB::json( $row['meta'] ?? null, array() );
			$pix  = is_array( $meta['pix'] ?? null ) ? $meta['pix'] : null;
			return $base + array(
				'type' => 'pix_online',
				'pix'  => $awaiting && null !== $pix ? array(
					'qr_code'    => (string) ( $pix['qr_code'] ?? '' ),
					'ticket_url' => $pix['ticket_url'] ?? null,
					'expires_at' => $pix['expires_at'] ?? $base['expires_at'],
				) : null,
			);
		}

		if ( 'pix' === $method ) {
			$static = null;
			if ( OrderService::PAYMENT_PAID !== $status && class_exists( \DropeDelivery\Payments\StaticPix::class ) ) {
				try {
					$static = \DropeDelivery\Payments\StaticPix::forOrder( Orders::format( $row, false ) );
				} catch ( \Throwable $e ) {
					$static = null;
				}
			}
			return $base + array(
				'type' => 'pix_manual',
				'pix'  => $static,
			);
		}

		if ( in_array( $method, array( 'credit_card', 'debit_card' ), true ) && $base['online'] ) {
			$caps = self::capabilities();
			return $base + array(
				'type'       => 'card_online',
				'public_key' => $awaiting ? ( $caps['public_key'] ?? null ) : null,
			);
		}

		return null;
	}

	/**
	 * Endereço limpo, no formato do contrato, ou null se faltar rua e bairro/CEP.
	 *
	 * @param bool $requireArea false = só a rua (o bairro vem da zona escolhida no balcão)
	 */
	public static function normalizeAddress( ?array $a, bool $requireArea = true ): ?array {
		if ( null === $a ) {
			return null;
		}
		$limits = array(
			'street'     => 150,
			'number'     => 20,
			'complement' => 150,
			'bairro'     => 100,
			'city'       => 100,
			'state'      => 2,
			'reference'  => 150,
		);
		$out    = array( 'cep' => null );
		foreach ( $limits as $key => $max ) {
			$value       = 'bairro' === $key ? ( $a['bairro'] ?? $a['neighborhood'] ?? '' ) : ( $a[ $key ] ?? '' );
			$value       = is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
			$out[ $key ] = mb_substr( $value, 0, $max );
		}
		$cep        = preg_replace( '/\D/', '', (string) ( is_scalar( $a['cep'] ?? null ) ? $a['cep'] : '' ) );
		$out['cep'] = 8 === strlen( $cep ) ? $cep : null;
		if ( '' !== $out['state'] ) {
			$out['state'] = mb_strtoupper( $out['state'] );
		}
		foreach ( array( 'lat' => 90, 'lng' => 180 ) as $key => $range ) {
			$value       = $a[ $key ] ?? null;
			$out[ $key ] = is_numeric( $value ) && abs( (float) $value ) <= $range ? round( (float) $value, 7 ) : null;
		}
		foreach ( array( 'complement', 'city', 'state', 'reference' ) as $key ) {
			if ( '' === $out[ $key ] ) {
				$out[ $key ] = null;
			}
		}

		if ( '' === $out['street'] || ( $requireArea && '' === $out['bairro'] && null === $out['cep'] ) ) {
			return null;
		}
		return array(
			'cep'        => $out['cep'],
			'street'     => $out['street'],
			'number'     => $out['number'],
			'complement' => $out['complement'],
			'bairro'     => $out['bairro'],
			'city'       => $out['city'],
			'state'      => $out['state'],
			'reference'  => $out['reference'],
			'lat'        => $out['lat'],
			'lng'        => $out['lng'],
		);
	}

	/** Contexto do cupom (formato de CouponService::check/redeem). */
	public static function couponContext( Quote $quote, string $phone ): array {
		$phone = '' !== $phone ? Phone::normalize( $phone ) : '';
		return array(
			'subtotal'     => $quote->subtotal,
			'delivery_fee' => $quote->deliveryFee,
			'phone'        => '' !== $phone ? $phone : null,
			'phone_key'    => '' !== $phone ? Phone::key( $phone ) : null,
			'order_type'   => $quote->orderType,
			'channel'      => $quote->channel,
			'items'        => array_map(
				static fn ( array $item ): array => array(
					'product_id'  => (int) $item['product_id'],
					'category_id' => isset( $item['category_id'] ) ? (int) $item['category_id'] : null,
					'quantity'    => (int) $item['_real_units'],
					'total'       => (int) $item['_line_total'],
				),
				$quote->orderItems
			),
		);
	}

	// ── Criação ─────────────────────────────────────────────────────────────

	private static function doPlace( array $cart, array $context, string $key ): array {
		$context['customer'] = isset( $context['customer'] ) && is_array( $context['customer'] )
			? $context['customer']
			: array(
				'name'  => '',
				'phone' => '',
			);

		$ctx   = self::normalizeContext( $context );
		$quote = self::buildQuote( $cart, $ctx, false );
		if ( ! $quote->isValid() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new PlacementException( $quote->errors );
		}

		$online  = self::isOnlinePayment( $ctx, $quote->paymentMethod );
		$minutes = 'pix' === $quote->paymentMethod ? self::PIX_MINUTES : self::CARD_MINUTES;

		$row = OrderService::create(
			$quote,
			array(
				'customer'           => (array) $ctx['customer'],
				// Balcão e WhatsApp: a equipe ou o próprio número. Na loja o telefone é só digitado: quem prova é o aparelho.
				'customer_verified'  => self::CHANNEL_WEB !== $ctx['channel'],
				'user_id'            => $ctx['user_id'],
				'source'             => $ctx['source'],
				'created_by'         => $ctx['created_by'],
				'troco_amount'       => $ctx['troco_amount'],
				'wants_disposables'  => $ctx['wants_disposables'],
				'observations'       => $ctx['observations'],
				'table_id'           => $ctx['table_id'],
				'tracking'           => $ctx['tracking'],
				'device_id'          => $ctx['device_id'],
				'scheduled_for'      => $quote->schedule['at'] ?? null,
				'released_at'        => $quote->schedule['released_at'] ?? null,
				'payment_expires_at' => $online ? gmdate( 'Y-m-d H:i:s', time() + 60 * $minutes ) : null,
				'payment_gateway'    => $online ? (string) ( self::capabilities()[ 'pix' === $quote->paymentMethod ? 'pix_gateway' : 'card_gateway' ] ?? self::capabilities()['gateway'] ?? '' ) : null,
				'payment_status'     => $ctx['counter'] && $ctx['paid'] ? OrderService::PAYMENT_PAID : OrderService::PAYMENT_PENDING,
				'wallet'             => $ctx['wallet'],
				'meta'               => $ctx['meta'],
				'ext'                => $ctx['ext'],
			),
			$key
		);

		// Pix online: a cobrança é criada depois do commit (chamada externa fora de transação).
		if ( $online && 'pix' === $quote->paymentMethod && Orders::isAwaitingOnlinePayment( $row ) ) {
			self::startPix( $row );
			$row = Orders::find( (int) $row['id'] ) ?? $row;
		}

		return self::result( $row );
	}

	private static function result( array $row ): array {
		$order            = Orders::format( $row );
		$order['payment'] = self::paymentInfo( $row );
		return $order;
	}

	/** Gera a cobrança Pix no gateway e guarda o copia e cola no pedido. */
	public static function startPix( array $row ): ?array {
		if ( ! class_exists( \DropeDelivery\Payments\Gateways::class ) ) {
			return null;
		}
		try {
			$pix = \DropeDelivery\Payments\Gateways::startPix( Orders::format( $row ) );
		} catch ( \Throwable $e ) {
			$message = $e instanceof \DropeDelivery\Payments\PaymentException ? $e->getMessage() : 'o gateway não respondeu';
			OrderService::addEvent( (int) $row['id'], 'pix_failed', 'Não foi possível gerar o Pix: ' . $message );
			return null;
		}

		self::storeMeta(
			(int) $row['id'],
			'pix',
			array(
				'qr_code'    => mb_substr( (string) ( $pix['qr_code'] ?? '' ), 0, 2000 ),
				'ticket_url' => isset( $pix['ticket_url'] ) ? esc_url_raw( (string) $pix['ticket_url'] ) : null,
				'expires_at' => $pix['expires_at'] ?? null,
				'reference'  => isset( $pix['reference'] ) ? (string) $pix['reference'] : null,
			)
		);
		return $pix;
	}

	/** Grava uma chave em orders.meta (linha travada: sem perder escrita concorrente). */
	public static function storeMeta( int $orderId, string $key, $value ): void {
		DB::transaction(
			static function () use ( $orderId, $key, $value ): void {
				$row = DB::query( 'orders' )->where( 'id', $orderId )->lockForUpdate()->first();
				if ( null === $row ) {
					return;
				}
				$meta         = DB::json( $row['meta'] ?? null, array() );
				$meta         = is_array( $meta ) ? $meta : array();
				$meta[ $key ] = $value;
				DB::query( 'orders' )->where( 'id', $orderId )->update( array( 'meta' => wp_json_encode( $meta ) ) );
			}
		);
	}

	// ── Cotação ─────────────────────────────────────────────────────────────

	private static function buildQuote( array $cart, array $ctx, bool $walletPreview ): Quote {
		$q                = new Quote();
		$q->channel       = $ctx['channel'];
		$q->orderType     = $ctx['order_type'];
		$q->paymentMethod = $ctx['payment_method'];

		if ( ! in_array( $ctx['channel'], self::CHANNELS, true ) ) {
			$q->addError( 'invalid_channel', 'Canal de venda inválido.', 'channel' );
		}

		// 1. Loja aberta? Agendado: as regras do agendamento decidem (PRO).
		$scheduledAt = null;
		if ( null !== $ctx['scheduled_for'] ) {
			$check = apply_filters( 'drope_delivery_schedule_check', null, $ctx['scheduled_for'], $ctx['order_type'], $ctx );
			if ( ! is_array( $check ) ) {
				$q->addError( 'scheduling_disabled', 'Esta loja não aceita pedidos agendados.', 'scheduled_for' );
			} elseif ( empty( $check['ok'] ) ) {
				$q->addError( (string) ( $check['code'] ?? 'schedule_invalid' ), (string) ( $check['message'] ?? 'Escolha outro horário para o pedido.' ), 'scheduled_for' );
			} else {
				$at = Date::toDb( $check['at'] ?? null );
				if ( null === $at ) {
					$q->addError( 'schedule_invalid', 'Escolha outro horário para o pedido.', 'scheduled_for' );
				} else {
					$q->schedule = array(
						'at'          => $at,
						'released_at' => isset( $check['released_at'] ) ? Date::toDb( $check['released_at'] ) : null,
						'label'       => isset( $check['label'] ) ? (string) $check['label'] : null,
					);
					$scheduledAt = Date::fromDb( $at );
				}
			}
		} elseif ( $ctx['check_store_hours'] && ! Hours::isOpen() ) {
			$message = trim( Settings::string( 'closed_message' ) );
			$q->addError( 'store_closed', '' !== $message ? $message : 'A loja está fechada no momento.' );
		}

		// 2. Tipo de pedido.
		$orderType = $ctx['order_type'];
		if ( ! in_array( $orderType, self::ORDER_TYPES, true ) ) {
			$q->addError( 'order_type_not_allowed', 'Tipo de pedido inválido.', 'order_type' );
		} elseif ( null === $ctx['table_id'] && ! $ctx['counter'] ) {
			// Os tipos da loja online não valem no balcão: a equipe atende quem está na loja.
			$modes = array_values( array_filter( (array) Settings::get( 'operation_modes', array() ) ) );
			if ( ! empty( $modes ) && ! in_array( $orderType, $modes, true ) ) {
				$messages = array(
					'delivery' => 'Esta loja não está fazendo entregas no momento.',
					'pickup'   => 'Esta loja não aceita retirada no local.',
				);
				$q->addError( 'order_type_not_allowed', $messages[ $orderType ] ?? 'Esta loja não aceita pedidos para consumo no local.', 'order_type' );
			}
		}
		if ( null !== $ctx['table_id'] && ! is_array( apply_filters( 'drope_delivery_table', null, $ctx['table_id'] ) ) ) {
			$q->addError( 'table_unavailable', 'Esta mesa não está disponível. Chame um atendente.', 'table_id' );
		}

		// 3. Itens (preços do banco).
		$hoursAt = self::productHoursAt( $ctx, $scheduledAt );
		[ $items, $orderItems, $productIds, $categoryIds ] = self::priceItems( $cart, $q, $hoursAt );

		// 4. Ofertas (order bumps, PRO).
		[ $bumpItems, $bumpOrderItems, $bumpIds ] = self::priceBumps( $ctx['order_bump_ids'], $q, $orderType, self::sumLines( $orderItems ), $productIds, $categoryIds, count( $cart ), $hoursAt, $ctx['order_bump_qty'] ?? array() );

		$q->items      = array_merge( $items, $bumpItems );
		$q->orderItems = array_merge( $orderItems, $bumpOrderItems );
		$q->bumpIds    = $bumpIds;
		$q->subtotal   = self::sumLines( $q->orderItems );

		// 5. Entrega.
		$zoneMinimum = 0;
		$zoneName    = null;
		if ( 'delivery' === $orderType && null === $ctx['table_id'] ) {
			$byZone  = $ctx['counter'] && null !== $ctx['delivery_zone_id'];
			$address = self::normalizeAddress( $ctx['address'], ! $byZone );
			if ( null === $address ) {
				$q->addError( 'address_required', $byZone ? 'Informe a rua do endereço de entrega.' : 'Informe o endereço de entrega (rua e bairro).', 'address' );
			} else {
				$fee = self::deliveryQuote( $address, $q->subtotal, $byZone ? $ctx['delivery_zone_id'] : null );
				if ( empty( $fee['available'] ) ) {
					$q->addError( 'delivery_unavailable', (string) ( $fee['message'] ?? '' ) !== '' ? (string) $fee['message'] : 'Endereço fora da área de entrega.', $byZone ? 'delivery_zone_id' : 'address' );
				} else {
					if ( $byZone && '' === $address['bairro'] && ! empty( $fee['zone_name'] ) ) {
						$address['bairro'] = mb_substr( (string) $fee['zone_name'], 0, 100 );
					}
					$q->deliveryFee = max( 0, (int) $fee['fee'] );
					$q->delivery    = array(
						'zone_id'           => isset( $fee['zone_id'] ) ? (int) $fee['zone_id'] : null,
						'zone_name'         => $fee['zone_name'] ?? null,
						'estimated_minutes' => isset( $fee['estimated_minutes'] ) ? (int) $fee['estimated_minutes'] : null,
						'free_above'        => isset( $fee['free_above'] ) ? (int) $fee['free_above'] : null,
					);
					$zoneMinimum    = max( 0, (int) ( $fee['minimum_order'] ?? 0 ) );
					$zoneName       = $fee['zone_name'] ?? null;
				}
				$q->address = $address;
			}
		}

		// 6. Pedido mínimo (produtos, antes de frete e descontos). No balcão não vale.
		$minimum         = max( 0, Settings::int( 'minimum_order_value' ) );
		$q->minimumOrder = max( $minimum, $zoneMinimum );
		if ( ! $ctx['counter'] && $q->minimumOrder > 0 && ! empty( $q->orderItems ) && $q->subtotal < $q->minimumOrder ) {
			$q->addError(
				'below_minimum',
				$zoneMinimum > $minimum && null !== $zoneName
					? sprintf( 'Pedido mínimo para entrega em %s: %s.', $zoneName, Money::format( $q->minimumOrder ) )
					: 'Pedido mínimo: ' . Money::format( $q->minimumOrder ) . '.',
				'items'
			);
		}

		// 7. Pagamento.
		$q->paymentMethods = self::methodsFor( $ctx );
		$method            = $ctx['payment_method'];
		if ( null === $method || '' === $method ) {
			$q->addError( 'payment_method_required', 'Escolha a forma de pagamento.', 'payment_method' );
			$method = null;
		} elseif ( ! in_array( $method, $q->paymentMethods, true ) ) {
			// Cartão online pausado (muitas recusas na loja, Payments\CardBreaker): a mensagem oferece as outras formas.
			if ( ! $ctx['counter'] && in_array( $method, array( 'credit_card', 'debit_card' ), true ) && ! empty( self::capabilities()['card_paused'] ) ) {
				$q->addError( 'card_paused', \DropeDelivery\Payments\CardBreaker::CHECKOUT_MESSAGE, 'payment_method' );
			} else {
				$q->addError( 'payment_method_not_allowed', 'Forma de pagamento não disponível nesta loja.', 'payment_method' );
			}
		}
		$q->paymentMethod = $method;

		if ( null !== $method && in_array( $method, self::CARD_METHODS, true ) ) {
			$type  = Settings::string( 'card_surcharge_type', 'none' );
			$value = max( 0, Settings::int( 'card_surcharge_value' ) );
			if ( 'fixed' === $type && $value > 0 ) {
				$q->cardSurcharge = $value;
			} elseif ( 'percent' === $type && $value > 0 ) {
				// Pontos-base: 350 = 3,50%.
				$q->cardSurcharge = (int) round( ( $q->subtotal + $q->deliveryFee ) * $value / 10000 );
			}
		}

		// 8. Cupom.
		$phone = (string) ( $ctx['customer']['phone'] ?? '' );
		if ( null !== $ctx['coupon_code'] && ! empty( $q->orderItems ) ) {
			if ( ! class_exists( \DropeDelivery\Coupons\CouponService::class ) ) {
				$q->addError( 'coupon_invalid', 'Cupons indisponíveis no momento. Remova o cupom para continuar.', 'coupon_code' );
			} else {
				$result = \DropeDelivery\Coupons\CouponService::check( $ctx['coupon_code'], self::couponContext( $q, $phone ) );
				if ( ! empty( $result['valid'] ) && is_array( $result['coupon'] ?? null ) ) {
					$q->coupon         = $result['coupon'];
					$q->couponDiscount = max( 0, min( (int) $result['discount'], $q->subtotal + $q->deliveryFee + $q->cardSurcharge ) );
				} else {
					$q->addError( 'coupon_invalid', rtrim( (string) ( $result['message'] ?? 'Cupom inválido.' ) ) . ' Remova o cupom para continuar.', 'coupon_code' );
				}
			}
		}

		// 8b. Desconto do caixa (balcão): nunca deixa o total negativo.
		if ( $ctx['counter'] && null !== $ctx['manual_discount'] ) {
			$md                = $ctx['manual_discount'];
			$discount          = 'percent' === $md['type'] ? (int) round( $q->subtotal * $md['percent'] / 100 ) : (int) $md['amount'];
			$q->manualDiscount = max( 0, min( $discount, $q->subtotal + $q->deliveryFee + $q->cardSurcharge - $q->couponDiscount ) );
		}

		// 9. Saldo (prévia; o débito de verdade é na criação, dentro da transação).
		if ( $walletPreview && null !== $ctx['wallet'] ) {
			$preview = (int) $ctx['wallet']['requested'];
			if ( null !== $ctx['wallet']['available'] ) {
				$preview = min( $preview, (int) $ctx['wallet']['available'] );
			}
			$q->walletDiscount = max( 0, min( $preview, $q->totalBeforeWallet() ) );
		}

		// 10. Cliente. No balcão nome e telefone são opcionais (o telefone, se vier, precisa ser válido).
		self::checkCustomer( $q, $ctx );

		// 11. Tempo estimado.
		$q->estimatedMinutes = 'delivery' === $orderType
			? ( $q->delivery['estimated_minutes'] ?? ( Settings::int( 'estimated_delivery_minutes' ) ?: null ) )
			: ( Settings::int( 'estimated_pickup_minutes' ) ?: null );

		/**
		 * Confere ou ajusta a cotação (estoque, regras do PRO). Use $quote->addError().
		 *
		 * @param Quote $quote
		 * @param array $cart
		 * @param array $ctx   contexto normalizado
		 */
		do_action( 'drope_delivery_quote', $q, $cart, $ctx );

		// 12. Troco (depois do total final).
		$troco = $ctx['troco_amount'];
		if ( 'cash' === $method && null !== $troco && $troco > 0 && $troco < $q->total() ) {
			$q->addError(
				'invalid_change',
				sprintf( 'O valor para troco (%s) é menor que o total do pedido (%s).', Money::format( $troco ), Money::format( $q->total() ) ),
				'troco_amount'
			);
		}

		return $q;
	}

	private static function checkCustomer( Quote $q, array $ctx ): void {
		$customer = $ctx['customer'];
		if ( null === $customer ) {
			return;
		}
		$digits = preg_replace( '/\D/', '', (string) ( $customer['phone'] ?? '' ) );

		if ( $ctx['counter'] ) {
			if ( '' !== $digits && ( strlen( $digits ) < 10 || strlen( $digits ) > 13 ) ) {
				$q->addError( 'customer_phone_invalid', 'Confira o telefone do cliente: informe o DDD e o número.', 'customer.phone' );
			}
			return;
		}

		if ( '' === trim( (string) ( $customer['name'] ?? '' ) ) ) {
			$q->addError( 'customer_name_required', 'Informe seu nome.', 'customer.name' );
		}
		if ( strlen( $digits ) < 10 || strlen( $digits ) > 13 ) {
			$q->addError( 'customer_phone_invalid', 'Informe um telefone válido com DDD.', 'customer.phone' );
		} elseif ( self::CHANNEL_WEB === $ctx['channel'] && ! Phone::looksLikeBr( $digits ) ) {
			$q->addError( 'customer_phone_invalid', 'Confira seu telefone: informe o DDD e o número completo.', 'customer.phone' );
		}
		if ( self::CHANNEL_WEB === $ctx['channel'] && Settings::bool( 'require_customer_email' ) && ! is_email( (string) ( $customer['email'] ?? '' ) ) ) {
			$q->addError( 'customer_email_required', 'Informe um e-mail válido.', 'customer.email' );
		}
	}

	// ── Itens ───────────────────────────────────────────────────────────────

	/**
	 * @return array{0: array, 1: array, 2: array<int,bool>, 3: array<int,bool>}
	 *         [itens apresentáveis, itens para gravar, product_ids, category_ids]
	 */
	private static function priceItems( array $cart, Quote $q, ?\DateTimeImmutable $hoursAt ): array {
		$cart = array_values( $cart );
		if ( empty( $cart ) ) {
			$q->addError( 'empty_cart', 'Seu carrinho está vazio.', 'items' );
			return array( array(), array(), array(), array() );
		}
		if ( count( $cart ) > self::MAX_ITEMS ) {
			$q->addError( 'too_many_items', 'O pedido pode ter no máximo ' . self::MAX_ITEMS . ' itens.', 'items' );
			return array( array(), array(), array(), array() );
		}

		$ids = array();
		foreach ( $cart as $raw ) {
			if ( is_array( $raw ) && is_numeric( $raw['product_id'] ?? null ) ) {
				$ids[] = (int) $raw['product_id'];
			}
		}
		$products   = self::loadProducts( $ids );
		$categories = self::loadCategories( array_column( $products, 'category_id' ) );
		$groups     = class_exists( \DropeDelivery\Catalog\Extras::class ) && ! empty( $products )
			? \DropeDelivery\Catalog\Extras::forProducts( array_keys( $products ) )
			: array();

		$items      = array();
		$orderItems = array();
		$productIds = array();
		$catIds     = array();

		foreach ( $cart as $index => $raw ) {
			if ( ! is_array( $raw ) || ! is_numeric( $raw['product_id'] ?? null ) ) {
				$q->addError( 'invalid_item', 'Item inválido no carrinho.', "items.{$index}", $index );
				continue;
			}
			$qty = filter_var( $raw['quantity'] ?? null, FILTER_VALIDATE_INT );
			if ( false === $qty || $qty < 1 || $qty > self::MAX_QUANTITY ) {
				$q->addError( 'invalid_quantity', 'Quantidade inválida (1 a ' . self::MAX_QUANTITY . ').', "items.{$index}.quantity", $index );
				continue;
			}

			$product = $products[ (int) $raw['product_id'] ] ?? null;
			if ( null === $product ) {
				$q->addError( 'product_not_found', 'Um produto do seu carrinho não existe mais. Remova-o para continuar.', "items.{$index}", $index );
				continue;
			}
			$category = null !== $product['category_id'] ? ( $categories[ (int) $product['category_id'] ] ?? null ) : null;
			if ( empty( $product['is_available'] ) || ( null !== $category && empty( $category['is_active'] ) ) ) {
				$q->addError( 'product_unavailable', sprintf( '"%s" está indisponível no momento. Remova-o para continuar.', $product['name'] ), "items.{$index}", $index );
				continue;
			}
			if ( null !== $hoursAt && ! Availability::isWithinWindowsAt( $product, $hoursAt, $category ) ) {
				$q->addError( 'product_outside_hours', Availability::outsideWindowMessage( $product, $hoursAt, $category ) . ' Remova-o para continuar.', "items.{$index}", $index );
				continue;
			}

			$priced = self::priceOptions( $product, $groups[ (int) $product['id'] ] ?? array(), $raw, $index, $q );
			if ( null === $priced ) {
				continue;
			}
			[ $unitPrice, $snapshot, $present, $perUnit ] = $priced;

			$observation = $raw['observation'] ?? $raw['observations'] ?? null;
			$observation = is_string( $observation ) && '' !== trim( $observation ) ? mb_substr( sanitize_textarea_field( trim( $observation ) ), 0, 500 ) : null;

			$lines     = Pricing::breakdown( $product, $qty, $unitPrice );
			$lineTotal = 0;
			foreach ( $lines as $line ) {
				$lineTotal += (int) $line['subtotal'] + $perUnit * Pricing::realUnitsForLine( $line );
			}

			$orderItems[] = array(
				'product_id'      => (int) $product['id'],
				'category_id'     => null !== $product['category_id'] ? (int) $product['category_id'] : null,
				'quantity'        => $qty,
				'price'           => $unitPrice,
				'extras_snapshot' => $snapshot,
				'observations'    => $observation,
				'_line_total'     => $lineTotal,
				'_real_units'     => Pricing::totalRealUnits( $lines ),
				'_lines'          => $lines,
				'_product'        => $product,
				'_bump'           => false,
			);
			$items[]      = array(
				'index'         => $index,
				'product_id'    => (int) $product['id'],
				'name'          => (string) $product['name'],
				'image_url'     => ! empty( $product['image_url'] ) ? (string) $product['image_url'] : null,
				'quantity'      => $qty,
				'unit_price'    => $unitPrice,
				'options'       => $present,
				'options_total' => $perUnit,
				'line_total'    => $lineTotal,
				'pricing'       => self::presentLines( $lines ),
				'observation'   => $observation,
				'is_bump'       => false,
			);

			$productIds[ (int) $product['id'] ] = true;
			if ( null !== $product['category_id'] ) {
				$catIds[ (int) $product['category_id'] ] = true;
			}
		}

		return array( $items, $orderItems, $productIds, $catIds );
	}

	/**
	 * Confere e precifica as opções de UM item com os dados do banco.
	 *
	 * @return array{0:int, 1:array, 2:array, 3:int}|null [preço base unitário, snapshot, opções apresentáveis, adicionais por unidade]
	 */
	private static function priceOptions( array $product, array $groups, array $raw, int $index, Quote $q ): ?array {
		$name       = (string) $product['name'];
		$rawOptions = $raw['options'] ?? $raw['extras'] ?? array();
		if ( ! is_array( $rawOptions ) ) {
			$q->addError( 'option_invalid', "Adicionais inválidos em \"{$name}\".", "items.{$index}.options", $index );
			return null;
		}
		if ( count( $rawOptions ) > 50 ) {
			$q->addError( 'option_invalid', "Adicionais demais em \"{$name}\".", "items.{$index}.options", $index );
			return null;
		}

		$optionIndex = array(); // option_id => [option, group]
		foreach ( $groups as $group ) {
			foreach ( (array) $group['options'] as $option ) {
				$optionIndex[ (int) $option['id'] ] = array( $option, $group );
			}
		}

		$selected = array(); // option_id => quantidade (soma se repetida)
		foreach ( $rawOptions as $o ) {
			$optionId = is_array( $o ) ? filter_var( $o['option_id'] ?? $o['id'] ?? null, FILTER_VALIDATE_INT ) : false;
			$optQty   = is_array( $o ) ? filter_var( $o['quantity'] ?? $o['qty'] ?? 1, FILTER_VALIDATE_INT ) : false;
			if ( false === $optionId || false === $optQty || $optQty < 1 || $optQty > self::MAX_OPTION_QTY ) {
				$q->addError( 'option_invalid', "Um adicional de \"{$name}\" é inválido. Remova o item e adicione novamente.", "items.{$index}.options", $index );
				return null;
			}
			if ( ! isset( $optionIndex[ $optionId ] ) ) {
				$q->addError( 'option_invalid', "Um adicional de \"{$name}\" não está mais disponível. Remova o item e adicione novamente.", "items.{$index}.options", $index );
				return null;
			}
			$option = $optionIndex[ $optionId ][0];
			if ( 'available' !== ( $option['availability'] ?? 'available' ) ) {
				$q->addError( 'option_unavailable', sprintf( '"%s" está indisponível no momento.', $option['name'] ), "items.{$index}.options", $index );
				return null;
			}
			$selected[ $optionId ] = ( $selected[ $optionId ] ?? 0 ) + $optQty;
		}

		// Regras de cada grupo (obrigatório / máximo).
		foreach ( $groups as $group ) {
			$count = 0;
			foreach ( (array) $group['options'] as $option ) {
				$count += $selected[ (int) $option['id'] ] ?? 0;
			}
			$min = max( 1, (int) $group['min_selections'] );
			if ( ! empty( $group['is_required'] ) && $count < $min ) {
				$q->addError(
					'group_min_not_met',
					sprintf( 'Escolha %s em "%s" para "%s".', $min > 1 ? "pelo menos {$min} opções" : 'uma opção', $group['title'], $name ),
					"items.{$index}.options",
					$index
				);
				return null;
			}
			$max = (int) $group['max_selections'];
			if ( $max > 0 && $count > $max ) {
				$q->addError(
					'group_max_exceeded',
					sprintf( 'Máximo de %d %s em "%s" para "%s".', $max, $max > 1 ? 'opções' : 'opção', $group['title'], $name ),
					"items.{$index}.options",
					$index
				);
				return null;
			}
		}

		// Sabores com preço "maior" ou "média" substituem o preço base.
		$unitPrice      = (int) $product['price'];
		$flavorReplaced = array();
		foreach ( $groups as $group ) {
			if ( 'flavor' !== ( $group['type'] ?? 'addon' ) || 'sum' === ( $group['pricing_mode'] ?? 'sum' ) ) {
				continue;
			}
			$prices = array();
			foreach ( (array) $group['options'] as $option ) {
				for ( $i = 0; $i < ( $selected[ (int) $option['id'] ] ?? 0 ); $i++ ) {
					$prices[] = (int) $option['price'];
				}
			}
			if ( ! empty( $prices ) ) {
				$unitPrice = 'highest' === $group['pricing_mode']
					? max( $prices )
					: (int) round( array_sum( $prices ) / count( $prices ) );
				foreach ( (array) $group['options'] as $option ) {
					$flavorReplaced[ (int) $option['id'] ] = true;
				}
			}
		}

		$snapshot = array();
		$present  = array();
		$perUnit  = 0;
		foreach ( $selected as $optionId => $optQty ) {
			[ $option, $group ] = $optionIndex[ $optionId ];
			$price              = isset( $flavorReplaced[ $optionId ] ) ? 0 : (int) $option['price'];
			$perUnit           += $price * $optQty;
			$entry              = array(
				'name'        => (string) $option['name'],
				'price'       => $price,
				'quantity'    => $optQty,
				'option_id'   => (int) $option['id'],
				'group_id'    => (int) $group['id'],
				'group_title' => (string) $group['title'],
			);
			$snapshot[]         = $entry;
			$present[]          = $entry;
		}

		return array( $unitPrice, $snapshot, $present, $perUnit );
	}

	/**
	 * Ofertas aceitas na finalização (módulo do PRO, pelo filtro drope_delivery_order_bumps).
	 * A linha da oferta sai sempre na unidade, no preço que o filtro devolveu
	 * (sem atacado nem pack), e leva _bump_id / bump_id.
	 *
	 * @param array<int, int> $quantities unidades pedidas de cada oferta
	 * @return array{0: array, 1: array, 2: int[]}
	 */
	private static function priceBumps( array $bumpIds, Quote $q, string $orderType, int $itemsSubtotal, array $productIds, array $categoryIds, int $cartSize, ?\DateTimeImmutable $hoursAt, array $quantities = array() ): array {
		if ( empty( $bumpIds ) ) {
			return array( array(), array(), array() );
		}

		$resolved = (array) apply_filters(
			'drope_delivery_order_bumps',
			array(),
			$bumpIds,
			array(
				'order_type'     => $orderType,
				'items_subtotal' => $itemsSubtotal,
				'product_ids'    => array_keys( $productIds ),
				'category_ids'   => array_keys( $categoryIds ),
				'hours_at'       => $hoursAt,
				'quantities'     => $quantities,
			)
		);

		$items      = array();
		$orderItems = array();
		$accepted   = array();
		$n          = 0;

		foreach ( $bumpIds as $bumpId ) {
			$bump    = $resolved[ $bumpId ] ?? null;
			$product = is_array( $bump ) ? ( $bump['product'] ?? null ) : null;
			if ( ! is_array( $bump ) || ! empty( $bump['error'] ) || ! is_array( $product ) ) {
				$q->addError(
					'bump_unavailable',
					is_array( $bump ) && ! empty( $bump['error'] ) ? (string) $bump['error'] : 'Uma oferta não está mais disponível para este pedido. Desmarque-a para continuar.',
					'order_bump_ids.' . (int) $bumpId
				);
				continue;
			}

			$price     = max( 0, (int) ( $bump['price'] ?? 0 ) );
			$units     = max( 1, min( 10, (int) ( $bump['quantity'] ?? 1 ) ) );
			$lines     = array( Pricing::line( 'unit', $units, $price ) );
			$lineTotal = (int) array_sum( array_column( $lines, 'subtotal' ) );

			$orderItems[] = array(
				'product_id'      => (int) $product['id'],
				'category_id'     => isset( $product['category_id'] ) ? (int) $product['category_id'] : null,
				'quantity'        => $units,
				'price'           => $price,
				'extras_snapshot' => array(),
				'observations'    => 'Oferta',
				'_line_total'     => $lineTotal,
				'_real_units'     => Pricing::totalRealUnits( $lines ),
				'_lines'          => $lines,
				'_product'        => $product,
				'_bump'           => true,
				'_bump_id'        => (int) $bumpId,
			);
			$items[]      = array(
				'index'         => $cartSize + $n++,
				'product_id'    => (int) $product['id'],
				'name'          => (string) $product['name'],
				'image_url'     => ! empty( $product['image_url'] ) ? (string) $product['image_url'] : null,
				'quantity'      => $units,
				'unit_price'    => $price,
				'options'       => array(),
				'options_total' => 0,
				'line_total'    => $lineTotal,
				'pricing'       => self::presentLines( $lines ),
				'observation'   => 'Oferta',
				'is_bump'       => true,
				'bump_id'       => (int) $bumpId,
			);
			$accepted[]   = (int) $bumpId;
		}

		return array( $items, $orderItems, $accepted );
	}

	/**
	 * Ofertas marcadas, com as unidades: id repetido = mais uma unidade
	 * ([5, 5, 7] → [5 => 2, 7 => 1]). Até 10 ofertas e 10 unidades de cada.
	 *
	 * @param mixed $raw
	 * @return array<int, int>
	 */
	private static function bumpCounts( $raw ): array {
		$counts = array();
		foreach ( array_slice( (array) $raw, 0, 100 ) as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$counts[ (int) $id ] = min( 10, ( $counts[ (int) $id ] ?? 0 ) + 1 );
			}
		}
		return array_slice( $counts, 0, 10, true );
	}

	/** Produtos não excluídos, por id. */
	private static function loadProducts( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$out = array();
		foreach ( DB::query( 'products' )->whereIn( 'id', $ids )->whereNull( 'deleted_at' )->get() as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	private static function loadCategories( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$out = array();
		foreach ( DB::query( 'categories' )->whereIn( 'id', $ids )->get() as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	private static function sumLines( array $orderItems ): int {
		return (int) array_sum( array_column( $orderItems, '_line_total' ) );
	}

	private static function presentLines( array $lines ): array {
		return array_map(
			static fn ( array $l ): array => array(
				'kind'       => (string) $l['kind'],
				'quantity'   => (int) $l['quantity'],
				'unit_price' => (int) $l['unit_price'],
				'pack_units' => isset( $l['pack_units'] ) ? (int) $l['pack_units'] : null,
				'label'      => (string) $l['label'],
				'subtotal'   => (int) $l['subtotal'],
			),
			$lines
		);
	}

	// ── Entrega ─────────────────────────────────────────────────────────────

	private static function deliveryQuote( array $address, int $subtotal, ?int $zoneId ): array {
		if ( class_exists( \DropeDelivery\Delivery\Fees::class ) ) {
			try {
				return (array) \DropeDelivery\Delivery\Fees::quote( $address, $subtotal, $zoneId );
			} catch ( \Throwable $e ) {
				return array(
					'available' => false,
					'message'   => 'Não foi possível calcular a taxa de entrega para este endereço.',
				);
			}
		}

		// Sem a área de entrega: taxa fixa das configurações.
		$fixed = max( 0, Settings::int( 'delivery_fee_fixed' ) );
		$free  = max( 0, Settings::int( 'free_delivery_above' ) );
		return array(
			'available'         => true,
			'fee'               => $free > 0 && $subtotal >= $free ? 0 : $fixed,
			'zone_id'           => null,
			'zone_name'         => null,
			'minimum_order'     => 0,
			'estimated_minutes' => null,
			'free_above'        => $free > 0 ? $free : null,
			'message'           => null,
		);
	}

	// ── Contexto e pagamento ────────────────────────────────────────────────

	/** Contexto limpo (tipos certos, limites de tamanho). */
	public static function normalizeContext( array $c ): array {
		/**
		 * Contexto do pedido antes de tudo (o PRO injeta o saldo do cliente aqui).
		 *
		 * @param array $context
		 */
		$c = (array) apply_filters( 'drope_delivery_place_context', $c );

		$channel = is_string( $c['channel'] ?? null ) ? $c['channel'] : self::CHANNEL_WEB;
		$tableId = isset( $c['table_id'] ) && is_numeric( $c['table_id'] ) && (int) $c['table_id'] > 0 ? (int) $c['table_id'] : null;

		$customer = null;
		if ( isset( $c['customer'] ) && is_array( $c['customer'] ) ) {
			$customer = array(
				'name'  => mb_substr( sanitize_text_field( (string) ( $c['customer']['name'] ?? '' ) ), 0, 120 ),
				'phone' => mb_substr( preg_replace( '/[^\d+()\s.-]/', '', (string) ( $c['customer']['phone'] ?? '' ) ), 0, 30 ),
				'email' => mb_substr( sanitize_email( (string) ( $c['customer']['email'] ?? '' ) ), 0, 190 ),
			);
		}

		$coupon = isset( $c['coupon_code'] ) && is_string( $c['coupon_code'] ) ? trim( $c['coupon_code'] ) : '';
		$troco  = $c['troco_amount'] ?? $c['change_for'] ?? null;
		$troco  = is_numeric( $troco ) ? max( 0, (int) $troco ) : null;

		$wallet = null;
		if ( isset( $c['wallet'] ) && is_array( $c['wallet'] ) ) {
			$wallet = array(
				'requested' => max( 0, (int) ( $c['wallet']['requested'] ?? 0 ) ),
				'available' => isset( $c['wallet']['available'] ) ? max( 0, (int) $c['wallet']['available'] ) : null,
				'debit'     => $c['wallet']['debit'] ?? null,
			);
		}

		$tracking = self::cleanTracking( isset( $c['tracking'] ) && is_array( $c['tracking'] ) ? $c['tracking'] : ( isset( $c['tracking_data'] ) && is_array( $c['tracking_data'] ) ? $c['tracking_data'] : array() ) );
		if ( self::CHANNEL_WEB !== $channel ) {
			$tracking['channel'] = $channel;
		}

		$obs      = isset( $c['observations'] ) && is_string( $c['observations'] ) ? trim( sanitize_textarea_field( $c['observations'] ) ) : '';
		$counter  = self::CHANNEL_POS === $channel && filter_var( $c['counter'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$schedule = $c['scheduled_for'] ?? null;
		$device   = isset( $c['device_id'] ) && is_string( $c['device_id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', $c['device_id'] ) : '';
		$meta     = isset( $c['meta'] ) && is_array( $c['meta'] ) ? $c['meta'] : array();
		if ( strlen( (string) wp_json_encode( $meta ) ) > 16384 ) {
			$meta = array();
		}

		$defaultSource = array(
			self::CHANNEL_POS          => 'pos',
			self::CHANNEL_WHATSAPP_BOT => 'whatsapp',
		);

		return array(
			'channel'             => $channel,
			'customer'            => $customer,
			'user_id'             => isset( $c['user_id'] ) && is_numeric( $c['user_id'] ) && (int) $c['user_id'] > 0 ? (int) $c['user_id'] : null,
			'order_type'          => null !== $tableId ? 'dine_in' : ( is_string( $c['order_type'] ?? null ) ? $c['order_type'] : 'delivery' ),
			'table_id'            => $tableId,
			'address'             => isset( $c['address'] ) && is_array( $c['address'] ) ? $c['address'] : null,
			'payment_method'      => isset( $c['payment_method'] ) && is_string( $c['payment_method'] ) && '' !== $c['payment_method'] ? $c['payment_method'] : null,
			'troco_amount'        => $troco,
			'coupon_code'         => '' !== $coupon ? mb_substr( $coupon, 0, 60 ) : null,
			'observations'        => '' !== $obs ? mb_substr( $obs, 0, 500 ) : null,
			'scheduled_for'       => is_string( $schedule ) && '' !== trim( $schedule ) ? mb_substr( trim( $schedule ), 0, 40 ) : ( $schedule instanceof \DateTimeInterface ? $schedule : null ),
			'wants_disposables'   => filter_var( $c['wants_disposables'] ?? false, FILTER_VALIDATE_BOOLEAN ),
			// Id repetido = mais unidades da oferta ([5, 5, 7] → 5 ×2, 7 ×1): até 10 ofertas.
			'order_bump_ids'      => array_keys( self::bumpCounts( $c['order_bump_ids'] ?? array() ) ),
			'order_bump_qty'      => self::bumpCounts( $c['order_bump_ids'] ?? array() ),
			'allowed_methods'     => isset( $c['allowed_payment_methods'] ) && is_array( $c['allowed_payment_methods'] ) ? array_values( array_map( 'strval', $c['allowed_payment_methods'] ) ) : null,
			'online_payment'      => isset( $c['online_payment'] ) ? (bool) $c['online_payment'] : self::CHANNEL_WEB === $channel,
			'check_store_hours'   => isset( $c['check_store_hours'] ) ? (bool) $c['check_store_hours'] : self::CHANNEL_POS !== $channel,
			'check_product_hours' => isset( $c['check_product_hours'] ) ? (bool) $c['check_product_hours'] : null,
			'product_hours_at'    => $c['product_hours_at'] ?? null,
			'wallet'              => $wallet,
			'tracking'            => ! empty( $tracking ) ? $tracking : null,
			'device_id'           => '' !== $device ? substr( $device, 0, 64 ) : null,
			'counter'             => $counter,
			'paid'                => $counter && filter_var( $c['paid'] ?? false, FILTER_VALIDATE_BOOLEAN ),
			'delivery_zone_id'    => isset( $c['delivery_zone_id'] ) && is_numeric( $c['delivery_zone_id'] ) ? (int) $c['delivery_zone_id'] : null,
			'manual_discount'     => self::manualDiscountInput( $c['manual_discount'] ?? null ),
			'created_by'          => isset( $c['created_by'] ) && is_numeric( $c['created_by'] ) ? (int) $c['created_by'] : ( isset( $c['created_by_user_id'] ) && is_numeric( $c['created_by_user_id'] ) ? (int) $c['created_by_user_id'] : null ),
			'source'              => isset( $c['source'] ) && is_string( $c['source'] ) && '' !== $c['source'] ? substr( sanitize_key( $c['source'] ), 0, 20 ) : ( $defaultSource[ $channel ] ?? 'online' ),
			'meta'                => $meta,
			'ext'                 => self::cleanExt( $c['ext'] ?? null ),
		);
	}

	/**
	 * Campos de extensões vindos do navegador (api.field da loja): no máximo
	 * 20 chaves [a-z0-9_] e 8 KB. Cada extensão valida o seu valor (é entrada
	 * do cliente) na cotação (drope_delivery_quote) e no pedido
	 * (drope_delivery_order_placing, $data['ext']).
	 *
	 * @param mixed $raw
	 * @return array<string, mixed>
	 */
	private static function cleanExt( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $key => $value ) {
			if ( count( $out ) >= 20 ) {
				break;
			}
			if ( is_string( $key ) && preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $key ) && null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return strlen( (string) wp_json_encode( $out ) ) > 8192 ? array() : $out;
	}

	/** Rastreio de campanha (utm, clids): só textos curtos, no máximo 20 chaves. */
	private static function cleanTracking( array $raw ): array {
		$out = array();
		foreach ( $raw as $key => $value ) {
			if ( count( $out ) >= 20 ) {
				break;
			}
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]{1,40}$/', $key ) || ! is_scalar( $value ) ) {
				continue;
			}
			$out[ $key ] = mb_substr( sanitize_text_field( (string) $value ), 0, 300 );
		}
		return $out;
	}

	/** Desconto do caixa normalizado (null = sem desconto). */
	private static function manualDiscountInput( $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		if ( 'percent' === ( $value['type'] ?? null ) ) {
			$pct = is_numeric( $value['percent'] ?? null ) ? (float) $value['percent'] : 0.0;
			$pct = max( 0.0, min( 100.0, $pct ) );
			return $pct > 0 ? array(
				'type'    => 'percent',
				'percent' => $pct,
				'amount'  => 0,
			) : null;
		}
		$amount = is_numeric( $value['amount'] ?? null ) ? max( 0, (int) $value['amount'] ) : 0;
		return $amount > 0 ? array(
			'type'    => 'fixed',
			'percent' => 0.0,
			'amount'  => $amount,
		) : null;
	}

	/**
	 * Quando conferir os dias e horários dos produtos (null = não confere).
	 * Loja online e WhatsApp sempre; PDV só se pedir. Agendado: no horário marcado.
	 */
	private static function productHoursAt( array $ctx, ?\DateTimeImmutable $scheduledAt ): ?\DateTimeImmutable {
		$check = $ctx['check_product_hours'] ?? ( self::CHANNEL_POS !== $ctx['channel'] || $ctx['check_store_hours'] );
		if ( ! $check ) {
			return null;
		}
		$at = $ctx['product_hours_at'];
		if ( $at instanceof \DateTimeInterface ) {
			return \DateTimeImmutable::createFromInterface( $at );
		}
		if ( is_string( $at ) && '' !== trim( $at ) ) {
			$parsed = Date::fromDb( Date::toDb( $at ) );
			if ( null !== $parsed ) {
				return $parsed;
			}
		}
		return $scheduledAt ?? Date::now();
	}

	/** @param array $ctx contexto normalizado */
	private static function methodsFor( array $ctx ): array {
		$enabled = self::enabledMethods();
		$caps    = self::capabilities();
		$pixKey  = ! empty( $caps['pix_manual'] ) || Settings::hasSecret( 'pix_key' );
		$channel = $ctx['channel'];
		$online  = (bool) $ctx['online_payment'];
		$allowed = array();

		if ( $ctx['counter'] ) {
			// Balcão: o caixa só registra (nada é cobrado online).
			foreach ( $enabled as $m ) {
				if ( in_array( $m, self::OFFLINE_METHODS, true )
					|| ( 'pix' === $m && ( ! empty( $caps['pix_online'] ) || $pixKey ) )
					|| ( in_array( $m, array( 'credit_card', 'debit_card' ), true ) && ! empty( $caps['card_online'] ) ) ) {
					$allowed[] = $m;
				}
			}
		} else {
			foreach ( $enabled as $m ) {
				if ( in_array( $m, self::OFFLINE_METHODS, true ) ) {
					$allowed[] = $m;
				} elseif ( 'pix' === $m ) {
					// Online com gateway; sem gateway = Pix manual (a loja confere).
					if ( ( $online && ! empty( $caps['pix_online'] ) ) || $pixKey || self::CHANNEL_WEB === $channel ) {
						$allowed[] = 'pix';
					}
				} elseif ( in_array( $m, array( 'credit_card', 'debit_card' ), true ) ) {
					// Cartão online sem gateway não tem como ser pago; pausado (teste de cartões, CardBreaker) espera.
					if ( $online && ! empty( $caps['card_online'] ) && empty( $caps['card_paused'] ) ) {
						$allowed[] = $m;
					}
				}
			}
			if ( self::CHANNEL_WHATSAPP_BOT === $channel ) {
				$allowed = array_values( array_intersect( $allowed, array_merge( self::OFFLINE_METHODS, array( 'pix' ) ) ) );
				if ( ! $pixKey ) {
					$allowed = array_values( array_diff( $allowed, array( 'pix' ) ) );
				}
			}
		}

		if ( null !== $ctx['allowed_methods'] ) {
			$allowed = array_values( array_intersect( $allowed, $ctx['allowed_methods'] ) );
		}

		/**
		 * Formas de pagamento aceitas neste pedido.
		 *
		 * @param string[] $methods
		 * @param array    $ctx contexto normalizado
		 */
		return array_values( array_unique( (array) apply_filters( 'drope_delivery_payment_methods', array_values( array_unique( $allowed ) ), $ctx ) ) );
	}

	/** Formas ligadas nas configurações (mapa {forma: bool} ou lista). */
	private static function enabledMethods(): array {
		$raw     = Settings::get( 'payment_methods', array() );
		$enabled = array();
		foreach ( (array) $raw as $key => $value ) {
			if ( is_string( $key ) ) {
				if ( $value ) {
					$enabled[] = $key;
				}
			} elseif ( is_string( $value ) && '' !== $value ) {
				$enabled[] = $value;
			}
		}
		return empty( $enabled ) ? self::DEFAULT_METHODS : array_values( array_unique( $enabled ) );
	}

	private static function isOnlinePayment( array $ctx, ?string $method ): bool {
		if ( ! $ctx['online_payment'] || $ctx['counter'] || null === $method ) {
			return false;
		}
		$caps   = self::capabilities();
		$online = ( 'pix' === $method && ! empty( $caps['pix_online'] ) )
			|| ( in_array( $method, array( 'credit_card', 'debit_card' ), true ) && ! empty( $caps['card_online'] ) );

		/**
		 * A forma de pagamento é cobrada online? Então o pedido espera o pagamento
		 * antes de entrar na loja (com prazo). Extensões com forma própria (ex.:
		 * gateways do WooCommerce) respondem true para a sua chave.
		 *
		 * @param bool   $online
		 * @param string $method chave da forma de pagamento
		 * @param array  $ctx    contexto do pedido
		 */
		return (bool) apply_filters( 'drope_delivery_is_online_payment', $online, $method, $ctx );
	}

	/** {pix_online, card_online, pix_manual, public_key, gateway} (sem a área de pagamentos: nada online). */
	private static function capabilities(): array {
		if ( null === self::$capabilities ) {
			self::$capabilities = array();
			if ( class_exists( \DropeDelivery\Payments\Gateways::class ) ) {
				try {
					self::$capabilities = (array) \DropeDelivery\Payments\Gateways::capabilities();
				} catch ( \Throwable $e ) {
					self::$capabilities = array();
				}
			}
		}
		return self::$capabilities;
	}

	/** Depois de mudar as configurações de pagamento (mesma requisição). */
	public static function flush(): void {
		self::$capabilities = null;
	}
}
