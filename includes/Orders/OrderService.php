<?php
/**
 * Escrita de pedidos: criar, confirmar pagamento, mudar de etapa, cancelar,
 * expirar cobrança online. Tudo em transação, com a linha do pedido travada
 * (SELECT ... FOR UPDATE): dois cliques, dois atendentes ou um webhook
 * repetido nunca deixam o pedido num estado pela metade.
 *
 * Ganchos SEMPRE depois do commit (DB::afterCommit): ninguém fica sabendo de
 * um pedido que não foi gravado.
 *
 *   drope_delivery_order_placed     todo pedido novo, logo depois de gravado
 *   drope_delivery_order_created    o pedido ENTROU no fluxo da loja: na hora
 *                                   (pagamento na entrega/balcão) ou depois do
 *                                   pagamento online confirmado. Uma vez só por
 *                                   pedido: entered_flow_at é gravado na mesma
 *                                   escrita, com a linha travada
 *   drope_delivery_order_status_changed / _paid / _cancelled / _updated
 *   drope_delivery_order_expired    cobrança online vencida sem pagamento
 *   drope_delivery_order_restored   pedido cancelado que voltou ao fluxo
 *
 * Pedido com pagamento online pendente fica fora do gestor até ser pago.
 * Depois que entrou, nunca volta a "esperando pagamento online" nem vence.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Database\Counter;
use DropeDelivery\Database\DatabaseException;
use DropeDelivery\Database\DB;
use DropeDelivery\Database\Migrator;
use DropeDelivery\Realtime\Pulse;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;
use DropeDelivery\Wallet\Identity;

defined( 'ABSPATH' ) || exit;

final class OrderService {

	public const PAYMENT_PENDING  = 'pending';
	public const PAYMENT_PAID     = 'paid';
	public const PAYMENT_FAILED   = 'failed';
	public const PAYMENT_REFUNDED = 'refunded';
	public const PAYMENT_EXPIRED  = 'expired';

	/** Diferença aceita entre o valor pago e o total (arredondamento do gateway), em centavos. */
	private const AMOUNT_TOLERANCE = 1;

	/** Folga antes de dar uma cobrança online como vencida (webhook atrasado). */
	private const EXPIRY_GRACE_SECONDS = 120;

	/**
	 * Pagamento que chega até este tempo depois do cancelamento por cobrança
	 * vencida reabre o pedido: o cliente ainda espera. Depois disso o pedido
	 * fica cancelado (e pago) e a loja decide entre reabrir e devolver.
	 * Filtro: drope_delivery_late_payment_restore_seconds.
	 */
	private const LATE_RESTORE_SECONDS = 30 * MINUTE_IN_SECONDS;

	/**
	 * Gateways online conhecidos, para os pedidos que eles pagaram mesmo com o
	 * gateway desligado agora. Os registrados (Payments\Gateways) também contam.
	 */
	private const ONLINE_GATEWAYS = array( 'mercadopago', 'stripe', 'efi', 'pagarme', 'asaas' );

	// ── Criação ─────────────────────────────────────────────────────────────

	/**
	 * Grava o pedido de uma cotação válida. Use Placement::place(): ele cota,
	 * trava a chave de idempotência e chama este método.
	 *
	 * @internal
	 *
	 * @param array $data contexto normalizado pelo Placement (cliente, observações, origem...)
	 * @return array linha do pedido gravado
	 */
	public static function create( Quote $quote, array $data, string $idempotencyKey ): array {
		// Fora da transação: o contador não segura trava enquanto o pedido é gravado.
		$number = Counter::next( 'order_number' );
		$token  = strtolower( wp_generate_uuid4() );
		$now    = DB::now();

		$customer  = (array) ( $data['customer'] ?? array() );
		$name      = mb_substr( trim( (string) ( $customer['name'] ?? '' ) ), 0, 120 );
		$phone     = '' !== trim( (string) ( $customer['phone'] ?? '' ) ) ? Phone::normalize( (string) $customer['phone'] ) : '';
		$phoneKey  = '' !== $phone ? Phone::key( $phone ) : '';
		$status    = Statuses::default();
		$isOnline  = ! empty( $data['payment_expires_at'] );
		$isPaidNow = ! $isOnline && self::PAYMENT_PAID === ( $data['payment_status'] ?? null );

		try {
			$row = DB::transaction(
				static function () use ( $quote, $data, $idempotencyKey, $number, $token, $now, $name, $phone, $phoneKey, $customer, $status, $isPaidNow ): array {
					$customerId = null;
					if ( '' !== $phone && class_exists( \DropeDelivery\Customers\Customers::class ) ) {
						$customerId = (int) \DropeDelivery\Customers\Customers::upsertFromOrder(
							array(
								'name'      => $name,
								'phone'     => $phone,
								'phone_key' => $phoneKey,
								'email'     => isset( $customer['email'] ) && is_email( (string) $customer['email'] ) ? (string) $customer['email'] : null,
								'address'   => 'delivery' === $quote->orderType ? $quote->address : null,
								'user_id'   => isset( $data['user_id'] ) ? (int) $data['user_id'] : null,
								'verified'  => ! empty( $data['customer_verified'] ) || Identity::proven( $phone, (string) ( $data['device_id'] ?? '' ) ),
							)
						) ?: null;
					}

					$items    = self::itemRows( $quote, $now );
					$subtotal = array_sum( array_column( $items, 'total' ) );
					$wallet   = 0;
					$discount = $quote->couponDiscount + $quote->manualDiscount;
					$base     = max( 0, $subtotal + $quote->deliveryFee + $quote->cardSurcharge - $discount );

					$order = array(
						'order_number'               => $number,
						'token'                      => $token,
						'customer_id'                => $customerId,
						'customer_name'              => $name,
						'customer_phone'             => $phone,
						'customer_phone_key'         => $phoneKey,
						'device_id'                  => $data['device_id'] ?? null,
						'status_id'                  => (int) $status['id'],
						'order_type'                 => $quote->orderType,
						'source'                     => (string) ( $data['source'] ?? 'online' ),
						'subtotal'                   => $subtotal,
						'delivery_fee'               => $quote->deliveryFee,
						'discount'                   => $discount,
						'coupon_discount'            => $quote->couponDiscount,
						'wallet_discount'            => 0,
						'card_surcharge'             => $quote->cardSurcharge,
						'total'                      => $base,
						'troco_amount'               => 'cash' === $quote->paymentMethod ? ( $data['troco_amount'] ?? null ) : null,
						'payment_method'             => (string) $quote->paymentMethod,
						'payment_status'             => $isPaidNow ? self::PAYMENT_PAID : self::PAYMENT_PENDING,
						'payment_gateway'            => $data['payment_gateway'] ?? null,
						'payment_expires_at'         => $data['payment_expires_at'] ?? null,
						'paid_at'                    => $isPaidNow ? $now : null,
						'idempotency_key'            => $idempotencyKey,
						'wants_disposables'          => ! empty( $data['wants_disposables'] ),
						'observations'               => $data['observations'] ?? null,
						'address'                    => null !== $quote->address ? wp_json_encode( $quote->address ) : null,
						'delivery_zone_id'           => $quote->delivery['zone_id'] ?? null,
						'estimated_delivery_minutes' => $quote->estimatedMinutes,
						'coupon_id'                  => $quote->coupon['id'] ?? null,
						'coupon_code'                => $quote->coupon['code'] ?? null,
						'table_id'                   => $data['table_id'] ?? null,
						'created_by'                 => $data['created_by'] ?? null,
						'tracking'                   => ! empty( $data['tracking'] ) ? wp_json_encode( $data['tracking'] ) : null,
						'meta'                       => ! empty( $data['meta'] ) ? wp_json_encode( $data['meta'] ) : null,
						'scheduled_for'              => $data['scheduled_for'] ?? null,
						'released_at'                => $data['released_at'] ?? null,
						'created_at'                 => $now,
						'updated_at'                 => $now,
					);
					// Sem pagamento online pendente, o pedido já entra na loja (banco atualizado: versão 2).
					if ( empty( $data['payment_expires_at'] ) && Migrator::version() >= 2 ) {
						$order['entered_flow_at'] = $now;
					}

					$orderId = DB::query( 'orders' )->insert( $order );

					foreach ( $items as &$item ) {
						$item['order_id'] = $orderId;
					}
					unset( $item );
					DB::query( 'order_items' )->insertMany( $items );

					DB::query( 'order_status_history' )->insert(
						array(
							'order_id'    => $orderId,
							'status_id'   => (int) $status['id'],
							'status_name' => (string) $status['name'],
							'user_id'     => $data['created_by'] ?? null,
							'notes'       => 'Pedido criado',
							'created_at'  => $now,
						)
					);

					// Cupom: confere de novo com a linha do cupom travada (limite total e por cliente).
					if ( null !== $quote->coupon ) {
						$redeemed = self::redeemCoupon( (int) $quote->coupon['id'], $orderId, Placement::couponContext( $quote, $phone ) );
						if ( $redeemed !== $quote->couponDiscount ) {
							throw PlacementException::single( 'coupon_invalid', 'O desconto do cupom mudou. Confira o novo total e envie de novo.', 'coupon_code' );
						}
					}

					// Saldo/cashback (PRO): debitado aqui dentro, desfeito junto se algo falhar.
					$walletCtx = $data['wallet'] ?? null;
					if ( is_array( $walletCtx ) && ( $walletCtx['requested'] ?? 0 ) > 0 && is_callable( $walletCtx['debit'] ?? null ) ) {
						$want = min( (int) $walletCtx['requested'], $base );
						if ( $want > 0 ) {
							$wallet = max( 0, min( $want, (int) ( $walletCtx['debit'] )( $want, $orderId ) ) );
						}
					}
					if ( $wallet > 0 ) {
						DB::query( 'orders' )->where( 'id', $orderId )->update(
							array(
								'wallet_discount' => $wallet,
								'discount'        => $discount + $wallet,
								'total'           => max( 0, $base - $wallet ),
							)
						);
					}

					$row = DB::query( 'orders' )->find( $orderId );

					/**
					 * Pedido sendo gravado (DENTRO da transação). Lance PlacementException
					 * para recusar (ex.: estoque acabou); tudo é desfeito.
					 *
					 * @param int   $orderId
					 * @param array $row     linha do pedido
					 * @param Quote $quote
					 * @param array $data    contexto normalizado
					 */
					do_action( 'drope_delivery_order_placing', $orderId, $row, $quote, $data );

					return DB::query( 'orders' )->find( $orderId );
				}
			);
		} catch ( DatabaseException $e ) {
			// Mesma chave gravada por outra requisição (trava indisponível): devolve aquele pedido.
			$existing = Orders::findByIdempotencyKey( $idempotencyKey );
			if ( null !== $existing ) {
				return $existing;
			}
			throw $e;
		}

		DB::afterCommit(
			static function () use ( $row ): void {
				$order = Orders::format( $row );

				/**
				 * Pedido novo gravado (inclusive os que esperam pagamento online).
				 * Quem reservou algo no pedido deve devolver em _cancelled E _expired.
				 */
				do_action( 'drope_delivery_order_placed', (int) $row['id'], $order );

				if ( Orders::isAwaitingOnlinePayment( $row ) ) {
					Pulse::order( (string) $row['token'], Orders::pulseData( $row ) );
				} else {
					self::enteredFlow( $row, $order );
				}
			}
		);

		return $row;
	}

	/** Linhas de order_items (uma por linha de preço: pack, atacado, unidade). */
	private static function itemRows( Quote $quote, string $now ): array {
		$rows = array();
		foreach ( $quote->orderItems as $item ) {
			$extras  = array_values( (array) ( $item['extras_snapshot'] ?? array() ) );
			$perUnit = 0;
			foreach ( $extras as $extra ) {
				$perUnit += (int) ( $extra['price'] ?? 0 ) * max( 1, (int) ( $extra['quantity'] ?? 1 ) );
			}

			foreach ( (array) ( $item['_lines'] ?? array() ) as $line ) {
				$rows[] = array(
					'order_id'     => 0,
					'product_id'   => (int) $item['product_id'],
					'product_name' => mb_substr( (string) ( $item['_product']['name'] ?? 'Produto' ), 0, 160 ),
					'price'        => (int) $line['unit_price'],
					'quantity'     => (int) $line['quantity'],
					'total'        => (int) $line['subtotal'] + $perUnit * Pricing::realUnitsForLine( $line ),
					'pricing_kind' => (string) $line['kind'],
					'pack_units'   => isset( $line['pack_units'] ) ? (int) $line['pack_units'] : null,
					'extras'       => ! empty( $extras ) ? wp_json_encode( $extras ) : null,
					'observations' => $item['observations'] ?? null,
					'is_extra_fee' => 0,
					'is_bump'      => ! empty( $item['_bump'] ) ? 1 : 0,
					'created_at'   => $now,
				);
			}
		}
		return $rows;
	}

	// ── Histórico importado ─────────────────────────────────────────────────

	/** Colunas de orders que um pedido importado pode trazer. */
	private const IMPORT_COLUMNS = array( 'customer_id', 'customer_name', 'customer_phone', 'customer_phone_key', 'status_id', 'order_type', 'subtotal', 'delivery_fee', 'discount', 'coupon_discount', 'total', 'troco_amount', 'payment_method', 'payment_status', 'payment_gateway', 'payment_reference', 'paid_at', 'idempotency_key', 'observations', 'address', 'coupon_code', 'meta', 'cancelled_at', 'cancel_reason', 'created_at' );

	/**
	 * Grava um pedido HISTÓRICO trazido de outro sistema (importador do 2.x,
	 * docs/importar-2x.md): pronto, já fechado (ou em andamento, com $open)
	 * e sem avisar ninguém.
	 *
	 * Não passa pelo checkout nem pela cotação, não mexe em cupom, carteira,
	 * estoque ou cadastro do cliente e não dispara NENHUM gancho (nem
	 * order_placed, nem order_created, nem order_event) nem o Pulse: nada
	 * toca, nada imprime, nenhum WhatsApp ou webhook sai. Marca: source =
	 * 'import' e meta.import (docs/contratos.md).
	 *
	 * Idempotente pela chave: a mesma idempotency_key devolve o pedido já
	 * gravado (created = false). Quem chama liga o cliente (customer_id) e
	 * recalcula os números dele depois (Customers\Stats::refresh).
	 *
	 * Pedido EM ANDAMENTO ($open, o importador do 2.x usa para os das últimas
	 * 24 h): entra numa etapa aberta, para a loja terminar de atender no
	 * painel. Gravar continua sem gancho e sem Pulse (quem chama avisa o
	 * painel); dali em diante o pedido anda como qualquer outro, com os
	 * ganchos de etapa. Nunca "entra no fluxo" de novo (entered_flow_at já
	 * vem preenchido): nada de pedido novo, som ou impressão automática.
	 *
	 * @param array $order   colunas de orders (IMPORT_COLUMNS). Obrigatórias: idempotency_key
	 *                       (até 64), status_id (etapa final ou de cancelamento; com $open, uma
	 *                       etapa que não encerra o pedido) e created_at (UTC).
	 *                       Número, token, origem e entrada no fluxo são definidos aqui.
	 * @param array $items   linhas de order_items sem order_id; extras = lista (vira JSON)
	 * @param array $history linhas de order_status_history sem order_id (vazio = uma, com a etapa)
	 * @param array $events  linhas de order_events sem order_id
	 * @param bool  $open    pedido em andamento: etapa aberta, meta.import.open = true e kds_done = 0
	 * @return array{id:int, order_number:int, token:string, created:bool}
	 * @throws \InvalidArgumentException sem chave ou com etapa que não serve (fechada sem $open, aberta com $open)
	 */
	public static function import( array $order, array $items, array $history = array(), array $events = array(), bool $open = false ): array {
		$key = (string) ( $order['idempotency_key'] ?? '' );
		if ( '' === $key || strlen( $key ) > 64 ) {
			throw new \InvalidArgumentException( 'Pedido importado precisa de uma chave única de até 64 caracteres.' );
		}
		$status = Statuses::find( (int) ( $order['status_id'] ?? 0 ) );
		$closes = null !== $status && ( ! empty( $status['is_terminal'] ) || ! empty( $status['is_cancellation'] ) );
		if ( null === $status || $closes === $open ) {
			throw new \InvalidArgumentException(
				$open
					? 'Pedido em andamento entra aberto: use uma etapa que não encerra o pedido.'
					: 'Pedido importado entra fechado: use a etapa final ou a de cancelamento.'
			);
		}

		$existing = DB::query( 'orders' )->select( 'id', 'order_number', 'token' )->where( 'idempotency_key', $key )->first();
		if ( null !== $existing ) {
			return array(
				'id'           => (int) $existing['id'],
				'order_number' => (int) $existing['order_number'],
				'token'        => (string) $existing['token'],
				'created'      => false,
			);
		}

		$utc       = static fn ( $value ): ?string => is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ? $value : null;
		$createdAt = $utc( $order['created_at'] ?? null ) ?? DB::now();
		$meta      = is_array( $order['meta'] ?? null ) ? $order['meta'] : array();

		$meta['import'] = array_merge( array( 'imported_at' => DB::now() ), is_array( $meta['import'] ?? null ) ? $meta['import'] : array() );
		if ( $open ) {
			$meta['import']['open'] = true;
		}

		$row                    = array_intersect_key( $order, array_flip( self::IMPORT_COLUMNS ) );
		$row['order_number']    = Counter::next( 'order_number' );
		$row['token']           = strtolower( wp_generate_uuid4() );
		$row['status_id']       = (int) $status['id'];
		$row['source']          = 'import';
		$row['idempotency_key'] = $key;
		$row['entered_flow_at'] = $createdAt; // já passou pelo fluxo: nunca "entra" de novo.
		$row['kds_done']        = $open ? 0 : 1;
		$row['address']         = is_array( $order['address'] ?? null ) ? wp_json_encode( $order['address'] ) : null;
		$row['meta']            = wp_json_encode( $meta );
		$row['paid_at']         = $utc( $row['paid_at'] ?? null );
		$row['cancelled_at']    = $utc( $row['cancelled_at'] ?? null ) ?? ( ! empty( $status['is_cancellation'] ) ? $createdAt : null );
		$row['created_at']      = $createdAt;
		$row['updated_at']      = DB::now();

		$id = DB::transaction(
			static function () use ( $row, $items, $history, $events, $status, $createdAt, $utc ): int {
				$orderId = DB::query( 'orders' )->insert( $row );

				$lines = array();
				foreach ( $items as $item ) {
					$lines[] = array(
						'order_id'     => $orderId,
						'product_id'   => isset( $item['product_id'] ) && (int) $item['product_id'] > 0 ? (int) $item['product_id'] : null,
						'product_name' => mb_substr( (string) ( $item['product_name'] ?? 'Produto' ), 0, 160 ),
						'price'        => (int) ( $item['price'] ?? 0 ),
						'quantity'     => max( 1, (int) ( $item['quantity'] ?? 1 ) ),
						'total'        => (int) ( $item['total'] ?? 0 ),
						'pricing_kind' => 'unit',
						'pack_units'   => null,
						'extras'       => ! empty( $item['extras'] ) ? wp_json_encode( array_values( (array) $item['extras'] ) ) : null,
						'observations' => isset( $item['observations'] ) && '' !== (string) $item['observations'] ? (string) $item['observations'] : null,
						'is_extra_fee' => 0,
						'is_bump'      => 0,
						'created_at'   => $createdAt,
					);
				}
				DB::query( 'order_items' )->insertMany( $lines );

				if ( empty( $history ) ) {
					$history = array( array( 'notes' => 'Pedido importado' ) );
				}
				$rows = array();
				foreach ( $history as $entry ) {
					$rows[] = array(
						'order_id'    => $orderId,
						'status_id'   => (int) ( $entry['status_id'] ?? $status['id'] ),
						'status_name' => mb_substr( (string) ( $entry['status_name'] ?? $status['name'] ), 0, 100 ),
						'user_id'     => null,
						'notes'       => isset( $entry['notes'] ) ? mb_substr( (string) $entry['notes'], 0, 500 ) : null,
						'created_at'  => $utc( $entry['created_at'] ?? null ) ?? $createdAt,
					);
				}
				DB::query( 'order_status_history' )->insertMany( $rows );

				$rows = array();
				foreach ( $events as $event ) {
					$rows[] = array(
						'order_id'    => $orderId,
						'action'      => mb_substr( sanitize_key( (string) ( $event['action'] ?? 'note' ) ), 0, 40 ),
						'description' => mb_substr( (string) ( $event['description'] ?? '' ), 0, 500 ),
						'meta'        => ! empty( $event['meta'] ) ? wp_json_encode( $event['meta'] ) : null,
						'user_id'     => null,
						'created_at'  => $utc( $event['created_at'] ?? null ) ?? $createdAt,
					);
				}
				DB::query( 'order_events' )->insertMany( $rows );

				return $orderId;
			}
		);

		return array(
			'id'           => (int) $id,
			'order_number' => (int) $row['order_number'],
			'token'        => (string) $row['token'],
			'created'      => true,
		);
	}

	/**
	 * Apaga de vez pedidos importados (o "Desfazer" do importador), com o que
	 * pende deles. Só toca pedidos com source = 'import' e não dispara ganchos.
	 *
	 * @param int[] $ids
	 * @return list<array{id:int, phone_key:string}> os apagados (para recalcular os clientes)
	 */
	public static function purgeImported( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		return DB::transaction(
			static function () use ( $ids ): array {
				$rows  = DB::query( 'orders' )->select( 'id', 'customer_phone_key' )->whereIn( 'id', $ids )->where( 'source', 'import' )->lockForUpdate()->get();
				$found = array_map( 'intval', array_column( $rows, 'id' ) );
				if ( empty( $found ) ) {
					return array();
				}

				foreach ( array( 'order_items', 'order_status_history', 'order_events', 'coupon_usages', 'payment_events', 'payments', 'crm_messages' ) as $table ) {
					DB::query( $table )->whereIn( 'order_id', $found )->delete();
				}
				DB::query( 'orders' )->whereIn( 'id', $found )->where( 'source', 'import' )->delete();

				return array_map(
					static fn ( array $r ): array => array(
						'id'        => (int) $r['id'],
						'phone_key' => (string) $r['customer_phone_key'],
					),
					$rows
				);
			}
		);
	}

	// ── Pagamento ───────────────────────────────────────────────────────────

	/**
	 * Pagamento confirmado pelo gateway (webhook já conferido na API).
	 * Idempotente. Confere o valor: pago a menos não confirma (fica no histórico).
	 *
	 * @param array $payment {gateway, reference, amount (centavos), paid_at?: ISO}
	 */
	public static function markPaid( int $orderId, array $payment ): bool {
		$gateway   = sanitize_key( (string) ( $payment['gateway'] ?? '' ) );
		$reference = mb_substr( (string) ( $payment['reference'] ?? '' ), 0, 120 );
		$amount    = (int) ( $payment['amount'] ?? 0 );
		$paidAt    = ! empty( $payment['paid_at'] ) ? ( Date::toDb( $payment['paid_at'] ) ?? DB::now() ) : DB::now();

		/**
		 * Por quanto tempo, depois do cancelamento por cobrança vencida, um
		 * pagamento confirmado ainda reabre o pedido sozinho (segundos; 0 = nunca).
		 * Passado esse tempo, o pedido fica cancelado e pago, com o aviso
		 * paid_after_cancel (drope_delivery_order_paid_after_cancel).
		 *
		 * @param int $seconds padrão 30 minutos
		 * @param int $orderId
		 */
		$restoreWindow = max( 0, (int) apply_filters( 'drope_delivery_late_payment_restore_seconds', self::LATE_RESTORE_SECONDS, $orderId ) );

		$result = DB::transaction(
			static function () use ( $orderId, $gateway, $reference, $amount, $paidAt, $restoreWindow ): array {
				$row = self::lock( $orderId );
				if ( null === $row ) {
					return array( 'ok' => false );
				}
				// Pedido excluído ou juntado a outro não recebe pagamento: fica anotado para devolver.
				if ( ! empty( $row['deleted_at'] ) || ! empty( $row['merged_into_id'] ) ) {
					self::addEvent(
						$orderId,
						'payment_on_closed_order',
						sprintf( 'Pagamento de %s chegou para um pedido excluído ou juntado. Devolva o valor ao cliente.', Money::format( $amount ) ),
						array(
							'gateway'   => $gateway,
							'reference' => $reference,
							'amount'    => $amount,
						)
					);
					return array( 'ok' => false );
				}
				if ( self::PAYMENT_PAID === $row['payment_status'] ) {
					// Aviso repetido da cobrança do próprio pedido: nada muda.
					if ( '' === $reference || (string) ( $row['payment_reference'] ?? '' ) === $reference ) {
						return array( 'ok' => true, 'changed' => false );
					}
					// Pago na loja (à mão, pela etapa final, no balcão) ou por outra cobrança, e chegou
					// mais um pagamento online: o cliente pode ter pago duas vezes. A referência não vai
					// para o pedido: o estorno desta cobrança no painel do gateway não pode deixar o
					// pedido "devolvido" (o Reconciler só mexe no pedido pela cobrança dele).
					return array(
						'ok'         => true,
						'changed'    => false,
						'paid_twice' => self::notePaidTwice( $row, $gateway, $reference, $amount ),
					);
				}
				if ( $amount + self::AMOUNT_TOLERANCE < (int) $row['total'] ) {
					self::addEvent(
						$orderId,
						'payment_amount_mismatch',
						sprintf( 'Pagamento de %s não confere com o total do pedido (%s). O pedido não foi confirmado.', Money::format( $amount ), Money::format( (int) $row['total'] ) ),
						array(
							'gateway'   => $gateway,
							'reference' => $reference,
							'amount'    => $amount,
						)
					);
					return array( 'ok' => false );
				}

				$now       = DB::now();
				$cancelled = ! empty( $row['cancelled_at'] );
				$expired   = self::PAYMENT_EXPIRED === $row['payment_status'];
				$update    = array(
					'payment_status'    => self::PAYMENT_PAID,
					'paid_at'           => $paidAt,
					'payment_gateway'   => '' !== $gateway ? $gateway : $row['payment_gateway'],
					'payment_reference' => '' !== $reference ? $reference : $row['payment_reference'],
					'updated_at'        => $now,
				);

				// A cobrança venceu e o pagamento chegou logo depois (aviso do gateway
				// atrasado): o cliente ainda espera, o pedido volta. Muito depois (cartão
				// em análise, consulta que achou o pagamento dias depois), o pedido fica
				// cancelado: mandar para a cozinha um pedido que ninguém espera é pior.
				$restored = false;
				if ( $cancelled && $expired && self::cancelledWithin( $row, $restoreWindow ) ) {
					$status   = Statuses::default();
					$update  += array(
						'status_id'     => (int) $status['id'],
						'cancelled_at'  => null,
						'cancel_reason' => null,
					);
					$restored = true;
					DB::query( 'order_status_history' )->insert(
						array(
							'order_id'    => $orderId,
							'status_id'   => (int) $status['id'],
							'status_name' => (string) $status['name'],
							'user_id'     => null,
							'notes'       => 'Pagamento confirmado depois do prazo: pedido reaberto.',
							'created_at'  => $now,
						)
					);
				}

				$entersFlow = self::claimFlow( $row, $update, $now );
				DB::query( 'orders' )->where( 'id', $orderId )->update( $update );

				if ( $restored ) {
					self::reapplyCoupon( $row );
				}

				self::addEvent(
					$orderId,
					'payment_confirmed',
					sprintf( 'Pagamento confirmado: %s%s.', Money::format( $amount ), '' !== $gateway ? ' (' . self::gatewayLabel( $gateway ) . ')' : '' ),
					array(
						'gateway'   => $gateway,
						'reference' => $reference,
						'amount'    => $amount,
					)
				);
				if ( $cancelled && ! $restored ) {
					self::addEvent(
						$orderId,
						'paid_after_cancel',
						$expired
							? 'O pagamento chegou depois que o pedido foi cancelado por falta de pagamento. Reabra o pedido ou devolva o valor ao cliente.'
							: 'Pagamento recebido com o pedido cancelado. Faça o reembolso ao cliente.'
					);
				}

				return array(
					'ok'                => true,
					'changed'           => true,
					'entered_flow'      => $entersFlow,
					'restored'          => $restored,
					'paid_after_cancel' => $cancelled && ! $restored,
				);
			}
		);

		$payment = array(
			'gateway'   => $gateway,
			'reference' => $reference,
			'amount'    => $amount,
			'source'    => 'gateway',
		);

		if ( ! empty( $result['paid_twice'] ) ) {
			DB::afterCommit(
				static function () use ( $orderId, $payment ): void {
					$row = Orders::find( $orderId );
					if ( null === $row ) {
						return;
					}
					/**
					 * Chegou um pagamento online para um pedido que já estava pago (na loja ou por
					 * outra cobrança): o cliente pode ter pago duas vezes. Uma vez por referência
					 * do pagamento; o pedido não muda (continua pago, sem essa referência). A loja
					 * devolve pelo painel do gateway, se for o caso.
					 *
					 * @param int   $orderId
					 * @param array $order   pedido formatado (Orders::format)
					 * @param array $payment {gateway, reference, amount (centavos), source: 'gateway'}
					 */
					do_action( 'drope_delivery_order_paid_twice', $orderId, Orders::format( $row ), $payment );
					self::pulse( $row );
				}
			);
		}

		if ( empty( $result['changed'] ) ) {
			return (bool) $result['ok'];
		}

		DB::afterCommit(
			static function () use ( $orderId, $result, $payment ): void {
				$row   = Orders::find( $orderId );
				$order = Orders::format( $row );

				if ( $result['restored'] ) {
					do_action( 'drope_delivery_order_restored', $orderId, $order );
				}
				do_action( 'drope_delivery_order_paid', $orderId, $order, $payment );
				if ( $result['paid_after_cancel'] ) {
					do_action( 'drope_delivery_order_paid_after_cancel', $orderId, $order, $payment );
				}

				if ( $result['entered_flow'] ) {
					self::enteredFlow( $row, $order );
				} else {
					self::pulse( $row );
				}
			}
		);

		return true;
	}

	/**
	 * Tentativa de pagamento recusada (cartão negado...). O pedido continua
	 * esperando: o cliente pode tentar de novo ou trocar para Pix.
	 *
	 * @param array $info {gateway, reference, reason}
	 */
	public static function paymentFailed( int $orderId, array $info ): void {
		$row = Orders::find( $orderId );
		if ( null === $row || self::PAYMENT_PAID === $row['payment_status'] ) {
			return;
		}
		$reason = mb_substr( (string) ( $info['reason'] ?? 'Pagamento recusado.' ), 0, 300 );
		self::addEvent(
			$orderId,
			'payment_failed',
			'Pagamento recusado: ' . $reason,
			array(
				'gateway'   => (string) ( $info['gateway'] ?? '' ),
				'reference' => (string) ( $info['reference'] ?? '' ),
			)
		);
		DB::afterCommit(
			static function () use ( $orderId, $row, $info ): void {
				/**
				 * Tentativa de pagamento recusada (o pedido continua esperando).
				 *
				 * @param int   $orderId
				 * @param array $order   pedido formatado (Orders::format)
				 * @param array $info    {gateway, reference, reason}
				 */
				do_action( 'drope_delivery_order_payment_failed', $orderId, Orders::format( $row ), $info );
			}
		);
	}

	/**
	 * Pagamento desfeito no gateway, fora do DROPE Delivery (Pagamentos já
	 * conferiu na API e chama uma vez por acontecimento): o pedido fica como no
	 * estorno pela loja (refund).
	 *
	 *   refunded, charged_back  cobrança que pagou o pedido: pagamento "refunded",
	 *                           evento, drope_delivery_order_refunded,
	 *                           _order_updated('refund') e o painel atualiza. A
	 *                           contestação no cartão (chargeback) conta como
	 *                           estorno: o dinheiro voltou ao cliente.
	 *   partially_refunded      evento, _order_updated('refund') e o painel; o
	 *                           pedido continua pago (o resto ficou com a loja).
	 *   disputed, dispute_closed evento, _order_updated('payment') e o painel; o
	 *                           pagamento vale enquanto a disputa corre.
	 * Cobrança que não pagou o pedido (pagamento em dobro) e pedido excluído ou
	 * juntado: só o evento (e o painel). No evento, meta.reversed_amount é o valor
	 * deste acontecimento e meta.order_refunded diz que o pagamento do pedido
	 * passou a "refunded" agora.
	 *
	 * @param array $info {kind, gateway, reference, amount, paying, description, meta}
	 */
	public static function paymentReversed( int $orderId, array $info ): void {
		$kind = (string) ( $info['kind'] ?? '' );
		if ( ! in_array( $kind, array( 'refunded', 'partially_refunded', 'charged_back', 'disputed', 'dispute_closed' ), true ) ) {
			return;
		}
		$paying      = ! empty( $info['paying'] );
		$description = (string) ( $info['description'] ?? '' );
		$meta        = is_array( $info['meta'] ?? null ) ? $info['meta'] : array();
		// O valor deste acontecimento (estornado agora, contestado), além do valor da cobrança.
		$meta['reversed_amount'] = max( 0, (int) ( $info['amount'] ?? 0 ) );

		$hooks = DB::transaction(
			static function () use ( $orderId, $kind, $paying, $description, $meta ): ?string {
				$row = self::lock( $orderId );
				if ( null === $row ) {
					return null;
				}
				$hooks = 'pulse';
				if ( $paying && empty( $row['deleted_at'] ) && empty( $row['merged_into_id'] ) ) {
					if ( ! in_array( $kind, array( 'refunded', 'charged_back' ), true ) ) {
						$hooks = 'partially_refunded' === $kind ? 'refund' : 'payment';
					} elseif ( self::PAYMENT_PAID === $row['payment_status'] ) {
						// Já devolvido (pela loja, ou um estorno antes da contestação): só o aviso.
						DB::query( 'orders' )->where( 'id', $orderId )->update(
							array(
								'payment_status' => self::PAYMENT_REFUNDED,
								'updated_at'     => DB::now(),
							)
						);
						$meta['order_refunded'] = true;
						$hooks                  = 'refunded';
					}
				}
				self::addEvent( $orderId, 'payment_' . $kind, $description, $meta );
				return $hooks;
			}
		);
		if ( null === $hooks ) {
			return;
		}

		DB::afterCommit(
			static function () use ( $orderId, $hooks ): void {
				$row = Orders::find( $orderId );
				if ( null === $row ) {
					return;
				}
				if ( 'pulse' !== $hooks ) {
					$order = Orders::format( $row );
					if ( 'refunded' === $hooks ) {
						do_action( 'drope_delivery_order_refunded', $orderId, $order );
					}
					do_action( 'drope_delivery_order_updated', $orderId, $order, 'refunded' === $hooks ? 'refund' : $hooks );
				}
				self::pulse( $row );
			}
		);
	}

	/**
	 * Pagamento marcado à mão no painel (dinheiro, Pix direto, maquininha).
	 * 'pending' desfaz, mas não um pagamento feito por gateway online.
	 *
	 * @return array pedido formatado
	 */
	public static function setPaymentStatus( int $orderId, string $status, ?int $userId = null ): array {
		if ( ! in_array( $status, array( self::PAYMENT_PAID, self::PAYMENT_PENDING ), true ) ) {
			throw PlacementException::single( 'invalid_payment_status', 'Situação de pagamento inválida.', 'payment_status' );
		}

		$result = DB::transaction(
			static function () use ( $orderId, $status, $userId ): array {
				$row = self::lockOrFail( $orderId );
				if ( $row['payment_status'] === $status ) {
					return array( 'changed' => false );
				}

				if ( self::PAYMENT_PENDING === $status ) {
					if ( self::isOnlineGateway( (string) $row['payment_gateway'] ) && self::PAYMENT_PAID === $row['payment_status'] ) {
						throw PlacementException::single(
							'paid_online',
							'Este pedido foi pago online. Para devolver o dinheiro, cancele o pedido com reembolso.',
							'payment_status',
							null,
							409
						);
					}
					$update = array(
						'payment_status' => self::PAYMENT_PENDING,
						'paid_at'        => null,
						'updated_at'     => DB::now(),
					);
					// Já está na loja: volta a "a receber", nunca a "esperando pagamento online"
					// (sumiria do gestor e a cobrança vencida o cancelaria).
					if ( ! empty( $row['entered_flow_at'] ) ) {
						$update['payment_expires_at'] = null;
					}
					DB::query( 'orders' )->where( 'id', $orderId )->update( $update );
					self::addEvent( $orderId, 'payment_unmarked', 'Desfez o pagamento (voltou para a receber)', array(), $userId );
					return array(
						'changed' => true,
						'paid'    => false,
					);
				}

				$now = DB::now();
				// Pagamento online devolvido: o dinheiro do gateway já voltou ao cliente, então o
				// que a loja recebe agora é na loja. Sem isso o pedido parecia pago pelo gateway
				// ("Devolver pagamento" voltava e "Desfazer pagamento" era recusado). A referência
				// da cobrança devolvida sai do pedido: um aviso atrasado dela não mexe mais nele.
				$refunded = self::PAYMENT_REFUNDED === $row['payment_status'];
				$update   = array(
					'payment_status'  => self::PAYMENT_PAID,
					'paid_at'         => $now,
					'payment_gateway' => ! $refunded && $row['payment_gateway'] ? $row['payment_gateway'] : 'manual',
					'updated_at'      => $now,
				);
				$note     = 'Marcou o pagamento como recebido';
				if ( $refunded ) {
					$update['payment_reference'] = null;
					if ( self::isOnlineGateway( (string) $row['payment_gateway'] ) ) {
						$note .= ' na loja (o pagamento ' . self::gatewayPanel( (string) $row['payment_gateway'] ) . ' tinha sido devolvido)';
					}
				}
				$entersFlow = self::claimFlow( $row, $update, $now );
				DB::query( 'orders' )->where( 'id', $orderId )->update( $update );
				self::addEvent( $orderId, 'payment_marked', $note, array(), $userId );
				return array(
					'changed'      => true,
					'paid'         => true,
					'entered_flow' => $entersFlow,
					'amount'       => (int) $row['total'],
				);
			}
		);

		if ( $result['changed'] ) {
			DB::afterCommit(
				static function () use ( $orderId, $result ): void {
					$row   = Orders::find( $orderId );
					$order = Orders::format( $row );
					if ( $result['paid'] ) {
						do_action(
							'drope_delivery_order_paid',
							$orderId,
							$order,
							array(
								'gateway'   => 'manual',
								'reference' => '',
								'amount'    => $result['amount'],
								'source'    => 'manual',
							)
						);
					}
					do_action( 'drope_delivery_order_updated', $orderId, $order, 'payment' );
					if ( ! empty( $result['entered_flow'] ) ) {
						self::enteredFlow( $row, $order );
					} else {
						self::pulse( $row );
					}
				}
			);
		}

		return Orders::format( Orders::find( $orderId ), true, true );
	}

	// ── Etapas ──────────────────────────────────────────────────────────────

	/**
	 * Muda a etapa do pedido (gestor, KDS, entregador, API).
	 * Etapa final de sucesso marca como pago; cancelamento devolve o cupom;
	 * sair do cancelamento reabre o pedido.
	 *
	 * @return array pedido formatado (com histórico)
	 */
	public static function changeStatus( int $orderId, int $statusId, ?int $userId = null, ?string $notes = null ): array {
		$to = Statuses::find( $statusId );
		if ( null === $to ) {
			throw PlacementException::single( 'invalid_status', 'Etapa do pedido não encontrada.', 'status_id' );
		}
		$notes = null !== $notes && '' !== trim( $notes ) ? mb_substr( trim( $notes ), 0, 500 ) : null;

		$result = DB::transaction(
			static function () use ( $orderId, $to, $userId, $notes ): array {
				// Antes de travar o pedido, nada gravado ainda: quem ouve pode recusar com PlacementException (docs/contratos.md §1).
				do_action( 'drope_delivery_order_status_changing', $orderId, $to );
				$row  = self::lockOrFail( $orderId );
				$from = Statuses::find( (int) $row['status_id'] );

				if ( (int) $row['status_id'] === (int) $to['id'] ) {
					return array( 'changed' => false );
				}
				if ( Orders::isAwaitingOnlinePayment( $row ) && ! $to['is_cancellation'] ) {
					throw PlacementException::single(
						'awaiting_payment',
						'Este pedido ainda espera o pagamento online do cliente.',
						'status_id',
						null,
						409
					);
				}
				if ( ! empty( $row['merged_into_id'] ) ) {
					throw PlacementException::single( 'order_merged', 'Este pedido foi juntado a outro. Mude a etapa do pedido principal.', 'status_id', null, 409 );
				}
				$now        = DB::now();
				$update     = array(
					'status_id'  => (int) $to['id'],
					'updated_at' => $now,
				);
				$autoPaid   = false;
				$cancelling = $to['is_cancellation'] && empty( $row['cancelled_at'] );
				$restoring  = ! $to['is_cancellation'] && ! empty( $row['cancelled_at'] );

				if ( $to['is_terminal'] && ! $to['is_cancellation'] && self::PAYMENT_PAID !== $row['payment_status'] && self::PAYMENT_REFUNDED !== $row['payment_status'] ) {
					$update['payment_status'] = self::PAYMENT_PAID;
					$update['paid_at']        = $now;
					$autoPaid                 = true;
				}
				if ( $cancelling ) {
					$update['cancelled_at']  = $now;
					$update['cancel_reason'] = null !== $notes ? mb_substr( $notes, 0, 255 ) : null;
					if ( Orders::isAwaitingOnlinePayment( $row ) ) {
						$update['payment_status'] = self::PAYMENT_FAILED;
					}
				}
				if ( $restoring ) {
					$update['cancelled_at']  = null;
					$update['cancel_reason'] = null;
					if ( self::PAYMENT_EXPIRED === $row['payment_status'] ) {
						$update['payment_status'] = self::PAYMENT_PENDING;
					}
				}
				// Agendado que ainda esperava a hora: a loja já mexeu, vai para a cozinha agora.
				$released = false;
				if ( ! empty( $row['scheduled_for'] ) && empty( $row['released_at'] ) && ! $to['is_default'] && ! $to['is_cancellation'] ) {
					$update['released_at'] = $now;
					$released              = true;
				}

				$entersFlow = self::claimFlow( $row, $update, $now );
				DB::query( 'orders' )->where( 'id', $orderId )->update( $update );
				DB::query( 'order_status_history' )->insert(
					array(
						'order_id'    => $orderId,
						'status_id'   => (int) $to['id'],
						'status_name' => (string) $to['name'],
						'user_id'     => $userId,
						'notes'       => $notes,
						'created_at'  => $now,
					)
				);

				if ( $cancelling ) {
					self::releaseCoupon( $orderId );
				}
				if ( $restoring ) {
					self::reapplyCoupon( $row );
				}

				return array(
					'changed'      => true,
					'from'         => $from,
					'auto_paid'    => $autoPaid,
					'cancelling'   => $cancelling,
					'restoring'    => $restoring,
					'released'     => $released,
					'amount'       => (int) $row['total'],
					'entered_flow' => $entersFlow,
				);
			}
		);

		if ( $result['changed'] ) {
			DB::afterCommit(
				static function () use ( $orderId, $result, $to, $notes ): void {
					$row   = Orders::find( $orderId );
					$order = Orders::format( $row );
					$from  = $result['from'] ?? array();

					do_action( 'drope_delivery_order_status_changed', $orderId, $order, $from, $to );
					if ( ! empty( $result['released'] ) ) {
						// Agendado mandado para a cozinha antes da hora (a loja mudou a etapa): o mesmo aviso do "Preparar agora".
						do_action( 'drope_delivery_order_released', $orderId, $order, true );
					}
					if ( $result['cancelling'] ) {
						do_action( 'drope_delivery_order_cancelled', $orderId, $order, $notes );
					}
					if ( $result['restoring'] ) {
						do_action( 'drope_delivery_order_restored', $orderId, $order );
					}
					if ( $result['auto_paid'] ) {
						do_action(
							'drope_delivery_order_paid',
							$orderId,
							$order,
							array(
								'gateway'   => (string) ( $row['payment_gateway'] ?? '' ),
								'reference' => '',
								'amount'    => $result['amount'],
								'source'    => 'status',
							)
						);
					}
					if ( ! empty( $result['entered_flow'] ) ) {
						self::enteredFlow( $row, $order );
					} else {
						self::pulse( $row );
					}
				}
			);
		}

		return Orders::format( Orders::find( $orderId ), true, true );
	}

	/**
	 * Cancela o pedido. Com $refund, devolve o pagamento online (Mercado Pago)
	 * depois de cancelar; se a devolução falhar, o pedido fica cancelado e o
	 * motivo volta em ['refund']['error'].
	 *
	 * @return array pedido formatado (+ 'refund' => {ok, error?} quando pedido)
	 */
	public static function cancel( int $orderId, ?string $reason = null, ?int $userId = null, bool $refund = false ): array {
		$status = Statuses::cancellation();
		if ( null === $status ) {
			throw PlacementException::single( 'no_cancellation_status', 'Crie uma etapa de cancelamento em Etapas do pedido.', 'status_id' );
		}

		$order = self::changeStatus( $orderId, (int) $status['id'], $userId, $reason );

		if ( $refund ) {
			$order['refund'] = self::refund( $orderId, $userId );
			$order           = array_merge( Orders::format( Orders::find( $orderId ), true, true ), array( 'refund' => $order['refund'] ) );
		}

		return $order;
	}

	/**
	 * Devolve um pagamento online pelo gateway (fora de transação: chama a API).
	 *
	 * @return array{ok:bool, error?:string}
	 */
	public static function refund( int $orderId, ?int $userId = null ): array {
		$row = Orders::find( $orderId );
		if ( null === $row ) {
			return array(
				'ok'    => false,
				'error' => 'Pedido não encontrado.',
			);
		}
		if ( self::PAYMENT_REFUNDED === $row['payment_status'] ) {
			return array( 'ok' => true );
		}
		if ( self::PAYMENT_PAID !== $row['payment_status'] || ! self::isOnlineGateway( (string) $row['payment_gateway'] ) ) {
			return array(
				'ok'    => false,
				'error' => 'Só pagamentos online podem ser devolvidos por aqui. Devolva o valor direto ao cliente.',
			);
		}
		if ( ! class_exists( \DropeDelivery\Payments\Gateways::class ) || ! method_exists( \DropeDelivery\Payments\Gateways::class, 'refund' ) ) {
			return array(
				'ok'    => false,
				'error' => 'Reembolso indisponível. Faça pelo painel ' . self::gatewayPanel( (string) $row['payment_gateway'] ) . '.',
			);
		}

		try {
			\DropeDelivery\Payments\Gateways::refund( $row );
		} catch ( \Throwable $e ) {
			$message = $e instanceof \DropeDelivery\Payments\PaymentException || $e instanceof PlacementException
				? $e->getMessage()
				: 'O gateway não respondeu.';
			self::addEvent( $orderId, 'refund_failed', 'Reembolso não concluído: ' . $message, array(), $userId );
			// "Faça pelo painel" só quando não adianta tentar de novo aqui. Num erro passageiro
			// (gateway fora do ar, lento), num estorno que acabou de ser feito ou num pagamento
			// contestado (a mensagem já diz o que fazer), a frase contradiz a mensagem.
			$passing = $e instanceof \DropeDelivery\Payments\PaymentException
				&& ( $e->isRetryable() || in_array( $e->errorCode(), array( 'refund_duplicate', 'payment_contested' ), true ) );
			return array(
				'ok'    => false,
				'error' => $passing ? $message : $message . ' Faça pelo painel ' . self::gatewayPanel( (string) $row['payment_gateway'] ) . '.',
			);
		}

		$changed = DB::transaction(
			static function () use ( $orderId, $userId, $row ): bool {
				$locked = self::lockOrFail( $orderId );
				// O aviso do gateway de um estorno feito fora (paymentReversed) pode ter chegado agora: nada em dobro.
				if ( self::PAYMENT_REFUNDED === $locked['payment_status'] ) {
					return false;
				}
				DB::query( 'orders' )->where( 'id', $orderId )->update(
					array(
						'payment_status' => self::PAYMENT_REFUNDED,
						'updated_at'     => DB::now(),
					)
				);
				self::addEvent( $orderId, 'refunded', 'Pagamento devolvido ao cliente: ' . Money::format( (int) $row['total'] ) . '.', array(), $userId );
				return true;
			}
		);
		if ( ! $changed ) {
			return array( 'ok' => true );
		}

		DB::afterCommit(
			static function () use ( $orderId ): void {
				$row   = Orders::find( $orderId );
				$order = Orders::format( $row );
				do_action( 'drope_delivery_order_refunded', $orderId, $order );
				do_action( 'drope_delivery_order_updated', $orderId, $order, 'refund' );
				self::pulse( $row );
			}
		);

		return array( 'ok' => true );
	}

	// ── Cobrança online vencida ─────────────────────────────────────────────

	/**
	 * Cancela pedidos cuja cobrança online venceu sem pagamento (a cada minuto).
	 * Antes, dá ao gateway a chance de conferir (webhook perdido):
	 * drope_delivery_payment_reconcile pode chamar markPaid.
	 *
	 * @return int pedidos expirados
	 */
	public static function expireUnpaid( int $limit = 50 ): int {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::EXPIRY_GRACE_SECONDS );
		$rows   = DB::query( 'orders' )
			->where( 'payment_status', self::PAYMENT_PENDING )
			->whereNotNull( 'payment_expires_at' )
			->where( 'payment_expires_at', '<', $cutoff )
			->whereNull( 'cancelled_at' )
			->orderBy( 'payment_expires_at' )
			->limit( $limit )
			->get();

		$expired = 0;
		foreach ( $rows as $row ) {
			/**
			 * Última conferência no gateway antes de cancelar (pode chamar OrderService::markPaid).
			 *
			 * @param array $row linha do pedido
			 */
			do_action( 'drope_delivery_payment_reconcile', $row );

			if ( self::expireOne( (int) $row['id'], $cutoff ) ) {
				++$expired;
			}
		}
		return $expired;
	}

	/** Cancelado há no máximo $seconds (cancelled_at em UTC, como DB::now()). */
	private static function cancelledWithin( array $row, int $seconds ): bool {
		if ( $seconds <= 0 || empty( $row['cancelled_at'] ) ) {
			return false;
		}
		$at = strtotime( (string) $row['cancelled_at'] . ' UTC' );
		return false !== $at && time() - $at <= $seconds;
	}

	private static function expireOne( int $orderId, string $cutoff ): bool {
		$status = Statuses::cancellation();

		$done = DB::transaction(
			static function () use ( $orderId, $cutoff, $status ): bool {
				$row = self::lock( $orderId );
				if ( null === $row
					|| self::PAYMENT_PENDING !== $row['payment_status']
					|| empty( $row['payment_expires_at'] )
					|| $row['payment_expires_at'] >= $cutoff
					|| ! empty( $row['cancelled_at'] )
					|| ! empty( $row['entered_flow_at'] ) ) {
					return false;
				}

				$now    = DB::now();
				$update = array(
					'payment_status' => self::PAYMENT_EXPIRED,
					'cancelled_at'   => $now,
					'cancel_reason'  => 'Pagamento não concluído a tempo.',
					'updated_at'     => $now,
				);
				if ( null !== $status ) {
					$update['status_id'] = (int) $status['id'];
					DB::query( 'order_status_history' )->insert(
						array(
							'order_id'    => $orderId,
							'status_id'   => (int) $status['id'],
							'status_name' => (string) $status['name'],
							'user_id'     => null,
							'notes'       => 'Pagamento online não concluído no prazo.',
							'created_at'  => $now,
						)
					);
				}
				DB::query( 'orders' )->where( 'id', $orderId )->update( $update );
				self::releaseCoupon( $orderId );
				self::addEvent( $orderId, 'payment_expired', 'Cobrança online vencida sem pagamento. Pedido cancelado automaticamente.' );
				return true;
			}
		);

		if ( $done ) {
			DB::afterCommit(
				static function () use ( $orderId ): void {
					$row = Orders::find( $orderId );
					do_action( 'drope_delivery_order_expired', $orderId, Orders::format( $row ) );
					Pulse::order( (string) $row['token'], Orders::pulseData( $row ) );
				}
			);
		}
		return $done;
	}

	// ── Histórico ───────────────────────────────────────────────────────────

	/** Registro na linha do tempo do pedido (pagamento, edição, aviso). */
	public static function addEvent( int $orderId, string $action, string $description, array $meta = array(), ?int $userId = null ): void {
		DB::query( 'order_events' )->insert(
			array(
				'order_id'    => $orderId,
				'action'      => mb_substr( sanitize_key( $action ), 0, 40 ),
				'description' => mb_substr( $description, 0, 500 ),
				'meta'        => ! empty( $meta ) ? wp_json_encode( $meta ) : null,
				'user_id'     => $userId,
				'created_at'  => DB::now(),
			)
		);
		// Evento registrado (pode estar dentro da transação do pedido: quem ouve deixa o trabalho para DB::afterCommit). Ver docs/contratos.md.
		do_action( 'drope_delivery_order_event', $orderId, $action, $description, $meta, $userId );
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/** O pedido entrou no fluxo da loja: avisa todo mundo e acorda o painel. */
	private static function enteredFlow( array $row, array $order ): void {
		/**
		 * Pedido entrou no fluxo da loja (na hora, ou depois do pagamento online).
		 * É aqui que a loja é avisada (som, WhatsApp, impressão) e o cliente recebe a confirmação.
		 */
		do_action( 'drope_delivery_order_created', (int) $row['id'], $order );
		Pulse::touch( true );
		Pulse::order( (string) $row['token'], Orders::pulseData( $row ) );
	}

	/**
	 * Esta escrita põe o pedido no fluxo da loja? Só quando ele estava fora e
	 * entra, e só uma vez: a linha está travada (FOR UPDATE) e entered_flow_at,
	 * gravado na mesma escrita, marca quem já entrou. Webhook repetido, pagamento
	 * desfeito e refeito ou pedido reaberto nunca disparam
	 * drope_delivery_order_created de novo.
	 *
	 * @param array $row    linha travada, antes da escrita
	 * @param array $update o que a escrita muda (ganha entered_flow_at quando entra)
	 */
	private static function claimFlow( array $row, array &$update, string $now ): bool {
		if ( ! empty( $row['entered_flow_at'] ) ) {
			return false;
		}
		$hasColumn = array_key_exists( 'entered_flow_at', $row ); // falso só enquanto o banco atualiza
		if ( self::inFlow( $row ) ) {
			// Já estava na loja sem a marca (gravado por fora: importação, dados de teste): marca, sem aviso.
			if ( $hasColumn ) {
				$update['entered_flow_at'] = empty( $row['payment_expires_at'] ) ? $row['created_at'] : ( $row['paid_at'] ?: $row['created_at'] );
			}
			return false;
		}
		if ( ! self::inFlow( array_merge( $row, $update ) ) ) {
			return false;
		}
		if ( $hasColumn ) {
			$update['entered_flow_at'] = $now;
		}
		return true;
	}

	/** Visível no gestor: sem cancelamento, exclusão, junção ou pagamento online pendente. */
	private static function inFlow( array $row ): bool {
		return empty( $row['cancelled_at'] )
			&& empty( $row['deleted_at'] )
			&& empty( $row['merged_into_id'] )
			&& ! Orders::isAwaitingOnlinePayment( $row );
	}

	private static function pulse( array $row ): void {
		Pulse::touch( false );
		Pulse::order( (string) $row['token'], Orders::pulseData( $row ) );
	}

	private static function lock( int $orderId ): ?array {
		return DB::query( 'orders' )->where( 'id', $orderId )->lockForUpdate()->first();
	}

	private static function lockOrFail( int $orderId ): array {
		$row = self::lock( $orderId );
		if ( null === $row || ! empty( $row['deleted_at'] ) ) {
			throw PlacementException::single( 'order_not_found', 'Pedido não encontrado. Ele pode ter sido excluído.', null, null, 404 );
		}
		return $row;
	}

	private static function redeemCoupon( int $couponId, int $orderId, array $ctx ): int {
		if ( ! class_exists( \DropeDelivery\Coupons\CouponService::class ) ) {
			throw PlacementException::single( 'coupon_invalid', 'Cupons indisponíveis no momento. Remova o cupom para continuar.', 'coupon_code' );
		}
		try {
			return (int) \DropeDelivery\Coupons\CouponService::redeem( $couponId, $orderId, $ctx );
		} catch ( \DropeDelivery\Coupons\CouponException $e ) {
			$code = method_exists( $e, 'errorCode' ) ? (string) $e->errorCode() : '';
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw PlacementException::single( '' !== $code ? $code : 'coupon_invalid', $e->getMessage() . ' Remova o cupom para continuar.', 'coupon_code' );
		}
	}

	private static function releaseCoupon( int $orderId ): void {
		if ( class_exists( \DropeDelivery\Coupons\CouponService::class ) ) {
			\DropeDelivery\Coupons\CouponService::release( $orderId );
		}
	}

	/**
	 * Pedido reaberto: tenta usar o cupom de novo. Se não der mais (esgotou),
	 * o pedido segue com o desconto que o cliente já viu, e fica anotado.
	 */
	private static function reapplyCoupon( array $row ): void {
		if ( empty( $row['coupon_id'] ) || ! class_exists( \DropeDelivery\Coupons\CouponService::class ) ) {
			return;
		}
		try {
			\DropeDelivery\Coupons\CouponService::redeem(
				(int) $row['coupon_id'],
				(int) $row['id'],
				array(
					'subtotal'         => (int) $row['subtotal'],
					'delivery_fee'     => (int) $row['delivery_fee'],
					'phone'            => (string) $row['customer_phone'],
					'phone_key'        => (string) $row['customer_phone_key'],
					'order_type'       => (string) $row['order_type'],
					'channel'          => 'pos' === $row['source'] ? 'pos' : 'web',
					'items'            => array(),
					'exclude_order_id' => (int) $row['id'],
				)
			);
		} catch ( \Throwable $e ) {
			self::addEvent( (int) $row['id'], 'coupon_not_reapplied', 'O cupom ' . $row['coupon_code'] . ' não pôde ser usado de novo: ' . $e->getMessage() );
		}
	}

	/**
	 * Pago por gateway online: não se desfaz à mão, se devolve pelo gateway e
	 * não troca de forma de pagamento (OrderEditor::changePayment).
	 */
	public static function isOnlineGateway( string $gateway ): bool {
		if ( '' === $gateway ) {
			return false;
		}
		return in_array( $gateway, self::ONLINE_GATEWAYS, true )
			|| ( class_exists( \DropeDelivery\Payments\Gateways::class ) && null !== \DropeDelivery\Payments\Gateways::get( $gateway ) );
	}

	/**
	 * Pagamentos online a mais num pedido que já estava pago, ainda não devolvidos: os
	 * avisos paid_twice (pago na loja e online, markPaid) e payment_duplicate (duas
	 * cobranças online, Payments\Reconciler), menos as cobranças estornadas ou
	 * contestadas depois (payment_refunded, payment_charged_back com a mesma referência).
	 * O detalhe do pedido no painel mostra o aviso com isto.
	 *
	 * @return list<array{kind:string, gateway:string, label:string, by:string, panel:string, reference:string, amount:int, at:?string}>
	 */
	public static function paidTwice( int $orderId ): array {
		$rows = DB::query( 'order_events' )
			->select( 'action', 'meta', 'created_at' )
			->where( 'order_id', $orderId )
			->whereIn( 'action', array( 'paid_twice', 'payment_duplicate', 'payment_refunded', 'payment_charged_back' ) )
			->orderBy( 'id' )
			->limit( 100 )
			->get();

		$open = array();
		foreach ( $rows as $row ) {
			$meta      = DB::json( $row['meta'] ?? null, array() );
			$reference = is_array( $meta ) ? (string) ( $meta['reference'] ?? '' ) : '';
			if ( '' === $reference ) {
				continue;
			}
			if ( 'payment_refunded' === $row['action'] || 'payment_charged_back' === $row['action'] ) {
				unset( $open[ $reference ] ); // devolvida (ou contestada) depois: resolvido.
				continue;
			}
			$gateway            = sanitize_key( (string) ( $meta['gateway'] ?? '' ) );
			$open[ $reference ] = array(
				'kind'      => 'paid_twice' === $row['action'] ? 'store' : 'online',
				'gateway'   => $gateway,
				'label'     => '' !== $gateway ? self::gatewayLabel( $gateway ) : 'gateway de pagamento',
				'by'        => self::gatewayBy( $gateway ),
				'panel'     => self::gatewayPanel( $gateway ),
				'reference' => $reference,
				'amount'    => max( 0, (int) ( $meta['amount'] ?? 0 ) ),
				'at'        => Date::iso( $row['created_at'] ),
			);
		}
		return array_values( $open );
	}

	/**
	 * markPaid num pedido já pago, com outro pagamento (referência que não é a do pedido):
	 * grava o aviso na linha do tempo, uma vez por referência (o gateway manda o mesmo
	 * aviso várias vezes). Roda com a linha do pedido travada.
	 *
	 * @return bool true = aviso novo (dispara drope_delivery_order_paid_twice depois do commit)
	 */
	private static function notePaidTwice( array $row, string $gateway, string $reference, int $amount ): bool {
		$orderId = (int) $row['id'];
		$known   = DB::query( 'order_events' )->where( 'order_id', $orderId )->where( 'action', 'paid_twice' )->pluck( 'meta' );
		foreach ( $known as $meta ) {
			$meta = DB::json( $meta, array() );
			if ( is_array( $meta ) && $reference === (string) ( $meta['reference'] ?? '' ) ) {
				return false;
			}
		}

		// Sem a cobrança atual de um gateway online, o pedido foi pago na loja (dinheiro, maquininha, Pix direto).
		$inStore = '' === (string) ( $row['payment_reference'] ?? '' ) || ! self::isOnlineGateway( (string) $row['payment_gateway'] );
		self::addEvent(
			$orderId,
			'paid_twice',
			sprintf(
				'Chegou um pagamento online de %s %s para um pedido %s. Se o cliente pagou duas vezes, devolva este valor pelo painel %s.',
				Money::format( $amount ),
				self::gatewayBy( $gateway ),
				$inStore ? 'já pago na loja' : 'que já estava pago',
				self::gatewayPanel( $gateway )
			),
			array(
				'gateway'   => $gateway,
				'reference' => $reference,
				'amount'    => $amount,
			)
		);
		return true;
	}

	/** "pelo Mercado Pago", "pela Stripe". */
	private static function gatewayBy( string $gateway ): string {
		if ( '' === $gateway || ! class_exists( \DropeDelivery\Payments\Gateways::class ) ) {
			return 'pelo gateway de pagamento';
		}
		return \DropeDelivery\Payments\Gateways::named( $gateway, self::gatewayLabel( $gateway ), 'pelo' );
	}

	/** "do Mercado Pago", "da Stripe" (para "Faça pelo painel …"). */
	private static function gatewayPanel( string $gateway ): string {
		if ( '' === $gateway || ! class_exists( \DropeDelivery\Payments\Gateways::class ) ) {
			return 'do gateway de pagamento';
		}
		return \DropeDelivery\Payments\Gateways::named( $gateway, self::gatewayLabel( $gateway ), 'do' );
	}

	private static function gatewayLabel( string $gateway ): string {
		$registered = class_exists( \DropeDelivery\Payments\Gateways::class ) ? \DropeDelivery\Payments\Gateways::get( $gateway ) : null;
		if ( null !== $registered ) {
			return $registered->label();
		}
		$labels = array(
			'mercadopago' => 'Mercado Pago',
			'manual'      => 'manual',
			'pix_manual'  => 'Pix',
		);
		return $labels[ $gateway ] ?? $gateway;
	}
}
