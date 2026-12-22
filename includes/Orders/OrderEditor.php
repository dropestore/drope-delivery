<?php
/**
 * Edições do pedido pelo painel (porte das ações do OrderController do SaaS):
 * telefone, tipo (entrega/retirada/mesa), mesa, observação de item, somar e
 * tirar item, taxa extra, "Preparar agora" do agendado e exclusão. Também
 * para extensões (Atendente IA): forma de pagamento e troco (changePayment) e
 * uma linha a mais na observação do pedido (appendNotes).
 *
 * Mesmo padrão do OrderService: transação com a linha do pedido travada
 * (FOR UPDATE), subtotal e total refeitos a partir de order_items (centavos;
 * total = subtotal + delivery_fee + card_surcharge − discount), evento na
 * linha do tempo (order_events) e ganchos só depois do commit:
 *
 *   drope_delivery_order_updated  (int $orderId, array $order, string $reason = 'edit')   toda edição
 *   drope_delivery_order_released (int $orderId, array $order, bool $manual)   agendado foi para a cozinha
 *                                 ("Preparar agora": $manual = true; na hora, releaseDue(): false)
 *   drope_delivery_order_deleted  (int $orderId, array $order)   excluído (soft delete) ou juntado a outro
 *
 * O preço de item somado vem sempre do banco (Placement::priceLine).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Core\Settings;
use DropeDelivery\Customers\Customers;
use DropeDelivery\Database\DB;
use DropeDelivery\Delivery\Fees;
use DropeDelivery\Delivery\Zones;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Realtime\Pulse;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\Str;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class OrderEditor {

	/** Maior taxa extra aceita (R$ 1.000.000,00). */
	public const MAX_FEE = 100000000;

	/** Pedidos por exclusão em lote (proteção). */
	public const MAX_BULK = 200;

	/** Tamanho de uma linha acrescentada à observação do pedido (appendNotes). */
	public const NOTE_MAX = 500;

	/** Tamanho da observação do pedido depois de acrescentar (o que passar é cortado no fim). */
	public const NOTES_MAX = 1000;

	private const TYPE_LABELS = array(
		'delivery' => 'Entrega',
		'pickup'   => 'Retirada',
		'dine_in'  => 'Mesa',
	);

	// ── Cliente ─────────────────────────────────────────────────────────────

	/**
	 * Troca o telefone do cliente no pedido.
	 *
	 * @return array{phone:string}
	 * @throws ValidationException|HttpException
	 */
	public static function changePhone( int $orderId, string $phone, ?int $userId = null ): array {
		$digits = Str::digits( $phone );
		if ( strlen( $digits ) < 10 || strlen( $digits ) > 13 ) {
			throw ValidationException::with( 'phone', 'Confira o telefone do cliente: informe o DDD e o número.' );
		}
		$normalized = Phone::normalize( $phone );

		DB::transaction(
			static function () use ( $orderId, $normalized, $userId ): void {
				$row = self::lockOrFail( $orderId );
				$old = (string) $row['customer_phone'];
				if ( $old === $normalized ) {
					return;
				}
				DB::query( 'orders' )->where( 'id', $orderId )->update(
					array(
						'customer_phone'     => $normalized,
						'customer_phone_key' => Phone::key( $normalized ),
						'updated_at'         => DB::now(),
					)
				);
				OrderService::addEvent(
					$orderId,
					'phone_updated',
					sprintf( 'Telefone alterado de %s para %s', self::phoneLabel( $old ), self::phoneLabel( $normalized ) ),
					array(
						'before' => '' !== $old ? $old : null,
						'after'  => $normalized,
					),
					$userId
				);
				self::changed( $orderId );
			}
		);

		return array( 'phone' => '+' . $normalized );
	}

	// ── Itens ───────────────────────────────────────────────────────────────

	/**
	 * Observação de um item (some na impressão e na cozinha também).
	 *
	 * @return array{notes:?string, items_snapshot:list<array>}
	 */
	public static function updateItemNotes( int $orderId, int $itemId, ?string $notes, ?int $userId = null ): array {
		$notes = null !== $notes && '' !== trim( $notes ) ? mb_substr( trim( $notes ), 0, 500 ) : null;

		DB::transaction(
			static function () use ( $orderId, $itemId, $notes, $userId ): void {
				self::lockOrFail( $orderId );
				$item = self::itemOrFail( $orderId, $itemId );
				if ( (string) ( $item['observations'] ?? '' ) === (string) $notes ) {
					return;
				}
				DB::query( 'order_items' )->where( 'id', $itemId )->update( array( 'observations' => $notes ) );
				DB::query( 'orders' )->where( 'id', $orderId )->update( array( 'updated_at' => DB::now() ) );
				OrderService::addEvent(
					$orderId,
					'item_notes_updated',
					sprintf( "Obs. de '%s' atualizada", self::itemName( $item ) ),
					array(
						'order_item_id' => $itemId,
						'notes'         => $notes,
					),
					$userId
				);
				self::changed( $orderId );
			}
		);

		return array(
			'notes'          => $notes,
			'items_snapshot' => PanelOrders::snapshotFor( $orderId ),
		);
	}

	/**
	 * Soma um produto ao pedido com o preço do banco (mesmas regras do
	 * carrinho: adicionais, sabores, atacado e pack).
	 *
	 * @param array $item {product_id, quantity, options: list<{option_id, quantity}>, observation}
	 * @return array{item:?array, items:list<array>, order_totals:array, items_snapshot:list<array>}
	 * @throws PlacementException|HttpException
	 */
	public static function addItem( int $orderId, array $item, ?int $userId = null ): array {
		$priced  = Placement::priceLine( $item );
		$product = (array) $priced['product'];
		$name    = mb_substr( (string) ( $product['name'] ?? 'Produto' ), 0, 160 );
		$extras  = array_values( (array) ( $priced['extras_snapshot'] ?? array() ) );
		$perUnit = 0;
		foreach ( $extras as $extra ) {
			$perUnit += (int) ( $extra['price'] ?? 0 ) * max( 1, (int) ( $extra['quantity'] ?? 1 ) );
		}

		$result = DB::transaction(
			static function () use ( $orderId, $priced, $product, $name, $extras, $perUnit, $userId ): array {
				$row = self::lockOrFail( $orderId );
				$now = DB::now();
				$ids = array();
				foreach ( (array) $priced['lines'] as $line ) {
					$ids[] = DB::query( 'order_items' )->insert(
						array(
							'order_id'     => $orderId,
							'product_id'   => (int) $product['id'],
							'product_name' => $name,
							'price'        => (int) $line['unit_price'],
							'quantity'     => (int) $line['quantity'],
							'total'        => (int) $line['subtotal'] + $perUnit * Pricing::realUnitsForLine( $line ),
							'pricing_kind' => (string) $line['kind'],
							'pack_units'   => isset( $line['pack_units'] ) ? (int) $line['pack_units'] : null,
							'extras'       => ! empty( $extras ) ? wp_json_encode( $extras ) : null,
							'observations' => $priced['observations'] ?? null,
							'is_extra_fee' => 0,
							'is_bump'      => 0,
							'created_at'   => $now,
						)
					);
				}
				$row = self::recalculate( $row );
				OrderService::addEvent(
					$orderId,
					'item_added',
					sprintf( "Produto '%s' adicionado x%d", $name, (int) $priced['quantity'] ),
					array(
						'product_id' => (int) $product['id'],
						'quantity'   => (int) $priced['quantity'],
						'unit_price' => (int) $priced['price'],
						'line_total' => (int) $priced['line_total'],
					),
					$userId
				);
				self::changed( $orderId );
				return array(
					'ids' => $ids,
					'row' => $row,
				);
			}
		);

		$items = array_map(
			static fn ( array $r ): array => PanelOrders::panelItem( Orders::formatItem( $r ) ),
			DB::query( 'order_items' )->whereIn( 'id', $result['ids'] )->orderBy( 'id' )->get()
		);

		return array(
			'item'           => $items[0] ?? null,
			'items'          => $items,
			'order_totals'   => self::totals( $result['row'] ),
			'items_snapshot' => PanelOrders::snapshotFor( $orderId ),
		);
	}

	/**
	 * Tira um item (ou uma taxa extra) do pedido. O pedido fica com pelo menos um produto.
	 *
	 * @return array{order_totals:array, items_snapshot:list<array>}
	 */
	public static function removeItem( int $orderId, int $itemId, ?int $userId = null ): array {
		$row = DB::transaction(
			static function () use ( $orderId, $itemId, $userId ): array {
				$row  = self::lockOrFail( $orderId );
				$item = self::itemOrFail( $orderId, $itemId );
				$fee  = ! empty( $item['is_extra_fee'] );

				if ( ! $fee ) {
					$products = DB::query( 'order_items' )->where( 'order_id', $orderId )->where( 'is_extra_fee', 0 )->count();
					if ( $products <= 1 ) {
						throw ValidationException::with( 'item', 'Pedido deve ter ao menos 1 item.' );
					}
				}

				DB::query( 'order_items' )->where( 'id', $itemId )->delete();
				$row  = self::recalculate( $row );
				$name = self::itemName( $item );
				OrderService::addEvent(
					$orderId,
					$fee ? 'extra_fee_removed' : 'item_removed',
					$fee ? sprintf( "Taxa '%s' removida do pedido", $name ) : sprintf( "Produto '%s' removido do pedido", $name ),
					array(
						'product_name' => $name,
						'quantity'     => (int) $item['quantity'],
						'total'        => (int) $item['total'],
					),
					$userId
				);
				self::changed( $orderId );
				return $row;
			}
		);

		return array(
			'order_totals'   => self::totals( $row ),
			'items_snapshot' => PanelOrders::snapshotFor( $orderId ),
		);
	}

	/**
	 * Taxa extra (embalagem, taxa de serviço...): vira uma linha do pedido
	 * (order_items com is_extra_fee) e entra no subtotal.
	 *
	 * @return array{order_totals:array, items_snapshot:list<array>}
	 */
	public static function addExtraFee( int $orderId, string $name, int $amount, ?int $userId = null ): array {
		$name = mb_substr( trim( $name ), 0, 100 );
		if ( '' === $name ) {
			throw ValidationException::with( 'name', 'Dê um nome para a taxa.' );
		}
		if ( $amount < 1 || $amount > self::MAX_FEE ) {
			throw ValidationException::with( 'amount', 'Informe um valor maior que zero.' );
		}

		$row = DB::transaction(
			static function () use ( $orderId, $name, $amount, $userId ): array {
				$row = self::lockOrFail( $orderId );
				DB::query( 'order_items' )->insert(
					array(
						'order_id'     => $orderId,
						'product_id'   => null,
						'product_name' => $name,
						'price'        => $amount,
						'quantity'     => 1,
						'total'        => $amount,
						'pricing_kind' => 'unit',
						'pack_units'   => null,
						'extras'       => null,
						'observations' => null,
						'is_extra_fee' => 1,
						'is_bump'      => 0,
						'created_at'   => DB::now(),
					)
				);
				$row = self::recalculate( $row );
				OrderService::addEvent(
					$orderId,
					'extra_fee_added',
					sprintf( "Taxa '%s' de R$ %s adicionada", $name, number_format( $amount / 100, 2, ',', '.' ) ),
					array(
						'name'   => $name,
						'amount' => $amount,
					),
					$userId
				);
				self::changed( $orderId );
				return $row;
			}
		);

		return array(
			'order_totals'   => self::totals( $row ),
			'items_snapshot' => PanelOrders::snapshotFor( $orderId ),
		);
	}

	// ── Pagamento e observação do pedido ────────────────────────────────────

	/**
	 * Troca a forma de pagamento (e o troco) de um pedido feito. O tipo
	 * (entrega ou retirada) e o endereço podem mudar junto, numa gravação só,
	 * quando o cliente pede tudo de uma vez ("vou buscar e pago no cartão", no
	 * Atendente IA). Mesmas contas do checkout: taxa de entrega pelas regras da
	 * loja (Delivery\Fees, cotada antes de travar o pedido, como em
	 * changeType), taxa do cartão (cardSurcharge) e total.
	 *
	 * Não muda: pedido finalizado ou cancelado; pedido pago (pago à mão:
	 * desfaça o pagamento antes; pago online: nunca, a devolução é pelo
	 * gateway, 409 paid_online) ou com o pagamento devolvido; pedido esperando o
	 * pagamento online (409 awaiting_payment). O troco só vale no dinheiro e não
	 * pode ser menor que o total novo. A forma de pagamento quem escolhe é quem
	 * chama, entre as que a loja aceita (Placement::allowedPaymentMethods).
	 * Nada mudou: nada é gravado e volta 'changed' => false.
	 *
	 * Evento order_changed na linha do tempo, com before/after
	 * {payment_method, troco_amount, order_type, delivery_fee, card_surcharge, total}
	 * (e address, a linha do endereço, quando ele mudou).
	 *
	 * @param array $data    {payment_method?: string, troco_amount?: int|null (centavos; sem a chave, o
	 *                       troco atual continua enquanto for dinheiro), order_type?: 'delivery'|'pickup',
	 *                       address?: array (formato de docs/contratos.md; obrigatório para virar entrega),
	 *                       delivery_zone_id?: int|null (bairro escolhido, nas lojas com bairros)}
	 * @param array $options {meta?: array, via?: string, check?: callable(array $row): void} (veja eventOptions())
	 * @return array{changed: bool, payment_method: string, payment_method_label: string, troco_amount: ?int, order_type: string, delivery_fee: int, delivery_zone_id: ?int, address_snapshot: ?array, card_surcharge: int, subtotal: int, total: int}
	 * @throws ValidationException|HttpException|PlacementException
	 */
	public static function changePayment( int $orderId, array $data, ?int $userId = null, array $options = array() ): array {
		$input = self::paymentInput( $data );
		$opts  = self::eventOptions( $options );

		// A cotação da entrega pode consultar um serviço de mapas (PRO: taxa por
		// distância) e levar alguns segundos: é feita antes da transação, para
		// não segurar a linha do pedido travada enquanto espera a resposta.
		$early = null;
		if ( null !== $input['address'] ) {
			$peek = DB::query( 'orders' )->where( 'id', $orderId )->first();
			if ( null === $peek || ! empty( $peek['deleted_at'] ) ) {
				throw HttpException::notFound( 'Pedido não encontrado. Ele pode ter sido excluído.' );
			}
			$early = array(
				'subtotal' => (int) $peek['subtotal'],
				'quote'    => self::deliveryQuote( $input['address'], (int) $peek['subtotal'], $input['zone_id'] ),
			);
		}

		$result = DB::transaction(
			static function () use ( $orderId, $input, $opts, $userId, $early ): array {
				// A trava vem antes de qualquer outra leitura: o check de quem chama
				// (chave de idempotência, regra própria) vê o que já foi gravado.
				$row = self::lockOrFail( $orderId );
				if ( null !== $opts['check'] ) {
					( $opts['check'] )( $row );
				}
				self::assertPaymentChangeable( $row );

				$oldType   = (string) $row['order_type'];
				$oldMethod = (string) $row['payment_method'];
				$oldTroco  = null !== $row['troco_amount'] && (int) $row['troco_amount'] > 0 ? (int) $row['troco_amount'] : null;
				$oldAddr   = DB::json( $row['address'] ?? null, null );
				$type      = $input['order_type'] ?? $oldType;
				$method    = $input['payment_method'] ?? $oldMethod;
				$subtotal  = (int) $row['subtotal'];

				$fee     = (int) $row['delivery_fee'];
				$address = is_array( $oldAddr ) ? $oldAddr : null;
				$zoneId  = null !== $row['delivery_zone_id'] ? (int) $row['delivery_zone_id'] : null;
				$tableId = null !== $row['table_id'] ? (int) $row['table_id'] : null;
				if ( 'pickup' === $type ) {
					$fee     = 0;
					$address = null;
					$zoneId  = null;
				}
				if ( $type !== $oldType ) {
					$tableId = null;
				}
				if ( 'delivery' === $type && null !== $input['address'] ) {
					// Se o pedido mudou entre a cotação e a trava (raro), cota de novo.
					[ $fee, $address, $zoneId ] = null !== $early && $early['subtotal'] === $subtotal
						? $early['quote']
						: self::deliveryQuote( $input['address'], $subtotal, $input['zone_id'] );
				} elseif ( 'delivery' === $type && 'delivery' !== $oldType ) {
					throw ValidationException::with( 'address', 'Informe o endereço de entrega.' );
				}

				$card  = self::cardSurcharge( $method, $subtotal, $fee );
				$total = max( 0, $subtotal + $fee + $card - (int) $row['discount'] );

				// Troco: só no dinheiro; sem a chave, o de antes continua.
				$troco = null;
				if ( 'cash' === $method ) {
					$troco = $input['has_troco'] ? $input['troco'] : ( 'cash' === $oldMethod ? $oldTroco : null );
					if ( null !== $troco && $troco < $total ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
						throw ValidationException::with( 'troco_amount', sprintf( 'O troco para %s é menor que o total do pedido (%s).', Money::format( $troco ), Money::format( $total ) ) );
					}
				}

				$addressChanged = 'delivery' === $type && is_array( $address ) && $address != $oldAddr; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- mesmo endereço com as chaves em outra ordem.
				$parts          = array();
				if ( $method !== $oldMethod ) {
					$parts[] = sprintf( 'forma de pagamento de %s para %s', self::methodLabel( $oldMethod ), self::methodLabel( $method ) );
				}
				if ( 'cash' === $method && $troco !== ( 'cash' === $oldMethod ? $oldTroco : null ) ) {
					$parts[] = null !== $troco ? 'troco para ' . Money::format( $troco ) : 'sem troco';
				}
				if ( $type !== $oldType ) {
					$parts[] = sprintf( 'tipo de %s para %s', self::TYPE_LABELS[ $oldType ] ?? $oldType, self::TYPE_LABELS[ $type ] );
				} elseif ( $addressChanged ) {
					$parts[] = 'endereço: ' . self::addressLine( $address );
				}
				if ( $type === $oldType && $fee !== (int) $row['delivery_fee'] ) {
					$parts[] = sprintf( 'taxa de entrega de %s para %s', Money::format( (int) $row['delivery_fee'] ), Money::format( $fee ) );
				}
				if ( array() === $parts ) {
					return array(
						'changed' => false,
						'row'     => $row,
					);
				}

				$update = array(
					'payment_method'   => $method,
					'troco_amount'     => $troco,
					'order_type'       => $type,
					'delivery_fee'     => $fee,
					'address'          => is_array( $address ) ? wp_json_encode( $address ) : null,
					'delivery_zone_id' => $zoneId,
					'table_id'         => $tableId,
					'card_surcharge'   => $card,
					'total'            => $total,
					'updated_at'       => DB::now(),
				);
				DB::query( 'orders' )->where( 'id', $orderId )->update( $update );

				// Endereço de entrega novo fica guardado para o próximo pedido do cliente (como em changeType).
				if ( $addressChanged && '' !== (string) $row['customer_phone'] && class_exists( Customers::class ) ) {
					self::rememberAddress( $row, $address );
				}

				$before = array(
					'payment_method' => $oldMethod,
					'troco_amount'   => 'cash' === $oldMethod ? $oldTroco : null,
					'order_type'     => $oldType,
					'delivery_fee'   => (int) $row['delivery_fee'],
					'card_surcharge' => (int) $row['card_surcharge'],
					'total'          => (int) $row['total'],
				);
				$after  = array(
					'payment_method' => $method,
					'troco_amount'   => $troco,
					'order_type'     => $type,
					'delivery_fee'   => $fee,
					'card_surcharge' => $card,
					'total'          => $total,
				);
				if ( $addressChanged ) {
					$before['address'] = is_array( $oldAddr ) ? self::addressLine( $oldAddr ) : null;
					$after['address']  = self::addressLine( $address );
				}

				$description = ucfirst( implode( '; ', $parts ) ) . ( '' !== $opts['via'] ? ' (' . $opts['via'] . ')' : '' );
				if ( $total !== (int) $row['total'] ) {
					$description .= sprintf( '. Total de %s para %s', Money::format( (int) $row['total'] ), Money::format( $total ) );
				}
				OrderService::addEvent(
					$orderId,
					'order_changed',
					$description . '.',
					array_merge(
						$opts['meta'],
						array(
							'before' => $before,
							'after'  => $after,
						)
					),
					$userId
				);
				self::changed( $orderId );

				return array(
					'changed' => true,
					'row'     => array_merge( $row, $update ),
				);
			}
		);

		$row = $result['row'];
		return array(
			'changed'              => $result['changed'],
			'payment_method'       => (string) $row['payment_method'],
			'payment_method_label' => PaymentMethods::label( (string) $row['payment_method'] ),
			'troco_amount'         => null !== $row['troco_amount'] ? (int) $row['troco_amount'] : null,
			'order_type'           => (string) $row['order_type'],
			'delivery_fee'         => (int) $row['delivery_fee'],
			'delivery_zone_id'     => null !== $row['delivery_zone_id'] ? (int) $row['delivery_zone_id'] : null,
			'address_snapshot'     => DB::json( $row['address'] ?? null, null ),
			'card_surcharge'       => (int) $row['card_surcharge'],
			'subtotal'             => (int) $row['subtotal'],
			'total'                => (int) $row['total'],
		);
	}

	/**
	 * Uma linha a mais na observação do pedido (a que vai para a cozinha e para
	 * o cupom impresso), sem apagar o que o cliente escreveu. A linha tem até
	 * NOTE_MAX caracteres, numa linha só; a observação inteira fica com até
	 * NOTES_MAX (o que passar é cortado no fim). Vale em qualquer etapa: quem
	 * chama decide se o pedido ainda aceita (o Atendente IA confere no check).
	 *
	 * Evento notes_added na linha do tempo, com {notes: a linha}.
	 *
	 * @param array $options {meta?: array, via?: string, check?: callable(array $row): void} (veja eventOptions())
	 * @return array{changed: bool, observations: ?string}
	 * @throws ValidationException|HttpException
	 */
	public static function appendNotes( int $orderId, string $line, ?int $userId = null, array $options = array() ): array {
		$line = mb_substr( sanitize_text_field( $line ), 0, self::NOTE_MAX );
		if ( '' === $line ) {
			throw ValidationException::with( 'notes', 'Escreva a observação.' );
		}
		$opts = self::eventOptions( $options );

		return DB::transaction(
			static function () use ( $orderId, $line, $userId, $opts ): array {
				$row = self::lockOrFail( $orderId );
				if ( null !== $opts['check'] ) {
					( $opts['check'] )( $row );
				}
				$current = trim( (string) ( $row['observations'] ?? '' ) );
				$notes   = mb_substr( '' !== $current ? $current . "\n" . $line : $line, 0, self::NOTES_MAX );
				if ( $notes === $current ) {
					// Observação já cheia: nada muda.
					return array(
						'changed'      => false,
						'observations' => '' !== $current ? $current : null,
					);
				}
				DB::query( 'orders' )->where( 'id', $orderId )->update(
					array(
						'observations' => $notes,
						'updated_at'   => DB::now(),
					)
				);
				OrderService::addEvent(
					$orderId,
					'notes_added',
					'Observação adicionada' . ( '' !== $opts['via'] ? ' (' . $opts['via'] . ')' : '' ) . ': ' . $line,
					array_merge( $opts['meta'], array( 'notes' => $line ) ),
					$userId
				);
				self::changed( $orderId );

				return array(
					'changed'      => true,
					'observations' => $notes,
				);
			}
		);
	}

	/**
	 * Opções do evento de changePayment e appendNotes:
	 *   meta  array    vai junto no meta do evento (ex.: source e a chave de
	 *                  idempotência de quem chama); before, after e notes são do núcleo
	 *   via   string   quem pediu, quando não foi alguém do painel; entra na
	 *                  descrição entre parênteses ("pelo cliente no WhatsApp")
	 *   check callable roda dentro da transação, logo depois de travar o pedido
	 *                  e antes de qualquer gravação, com a linha travada; lance uma
	 *                  exceção para desistir (nada é gravado, a exceção chega a quem
	 *                  chamou). Ex.: a mesma chave de idempotência já está num evento.
	 *
	 * @return array{meta: array, via: string, check: ?callable}
	 */
	private static function eventOptions( array $options ): array {
		$via = isset( $options['via'] ) && is_scalar( $options['via'] ) ? trim( sanitize_text_field( (string) $options['via'] ) ) : '';
		return array(
			'meta'  => isset( $options['meta'] ) && is_array( $options['meta'] ) ? $options['meta'] : array(),
			'via'   => mb_substr( $via, 0, 120 ),
			'check' => isset( $options['check'] ) && is_callable( $options['check'] ) ? $options['check'] : null,
		);
	}

	/**
	 * Confere e normaliza o que changePayment recebeu.
	 *
	 * @return array{payment_method: ?string, has_troco: bool, troco: ?int, order_type: ?string, address: ?array, zone_id: ?int}
	 * @throws ValidationException
	 */
	private static function paymentInput( array $data ): array {
		$method = null;
		if ( isset( $data['payment_method'] ) && '' !== trim( (string) $data['payment_method'] ) ) {
			$method = trim( (string) $data['payment_method'] );
			if ( 1 !== preg_match( PaymentMethods::KEY_PATTERN, $method ) ) {
				throw ValidationException::with( 'payment_method', 'Escolha a forma de pagamento.' );
			}
		}

		$hasTroco = array_key_exists( 'troco_amount', $data );
		$troco    = null;
		if ( $hasTroco && null !== $data['troco_amount'] && '' !== $data['troco_amount'] ) {
			if ( ! is_numeric( $data['troco_amount'] ) || (int) $data['troco_amount'] < 0 || (int) $data['troco_amount'] > self::MAX_FEE ) {
				throw ValidationException::with( 'troco_amount', 'Confira o valor do troco.' );
			}
			$troco = (int) $data['troco_amount'] > 0 ? (int) $data['troco_amount'] : null;
		}

		$type = null;
		if ( isset( $data['order_type'] ) && '' !== (string) $data['order_type'] ) {
			$type = (string) $data['order_type'];
			if ( ! in_array( $type, array( 'delivery', 'pickup' ), true ) ) {
				throw ValidationException::with( 'order_type', 'Escolha entrega ou retirada.' );
			}
		}

		$address = null;
		if ( isset( $data['address'] ) ) {
			if ( 'pickup' === $type ) {
				throw ValidationException::with( 'address', 'Na retirada o pedido não tem endereço de entrega.' );
			}
			$address = is_array( $data['address'] ) ? Placement::normalizeAddress( $data['address'] ) : null;
			if ( null === $address ) {
				throw ValidationException::with( 'address', 'Endereço incompleto: falta a rua ou o bairro.' );
			}
		}

		return array(
			'payment_method' => $method,
			'has_troco'      => $hasTroco,
			'troco'          => $troco,
			'order_type'     => $type,
			'address'        => $address,
			'zone_id'        => ! empty( $data['delivery_zone_id'] ) ? (int) $data['delivery_zone_id'] : null,
		);
	}

	/**
	 * Recusa a troca de pagamento: pedido encerrado, pago (à mão ou online),
	 * devolvido ou esperando o pagamento online. Com a linha travada.
	 *
	 * @throws ValidationException|PlacementException
	 */
	private static function assertPaymentChangeable( array $row ): void {
		if ( Orders::isClosed( $row ) || ! empty( $row['cancelled_at'] ) ) {
			throw ValidationException::with( 'payment_method', 'Não é possível alterar a forma de pagamento de um pedido finalizado ou cancelado.' );
		}
		$status = (string) $row['payment_status'];
		if ( OrderService::PAYMENT_REFUNDED === $status ) {
			throw ValidationException::with( 'payment_method', 'O pagamento deste pedido foi devolvido e a forma de pagamento não muda mais.' );
		}
		if ( OrderService::PAYMENT_PAID === $status ) {
			if ( OrderService::isOnlineGateway( (string) ( $row['payment_gateway'] ?? '' ) ) ) {
				throw PlacementException::single(
					'paid_online',
					'Este pedido foi pago online e a forma de pagamento não muda. Para devolver o dinheiro, cancele o pedido com reembolso.',
					'payment_method',
					null,
					409
				);
			}
			throw ValidationException::with( 'payment_method', 'Este pedido já está pago. Desfaça o pagamento antes de trocar a forma de pagamento.' );
		}
		if ( Orders::isAwaitingOnlinePayment( $row ) ) {
			throw PlacementException::single( 'awaiting_payment', 'Este pedido ainda espera o pagamento online do cliente.', 'payment_method', null, 409 );
		}
	}

	/**
	 * Taxa, endereço e zona da entrega para um endereço já no formato do
	 * pedido (Delivery\Fees; sem a área de entrega, a taxa fixa).
	 *
	 * @return array{0:int, 1:array, 2:?int} [taxa, endereço, zona]
	 * @throws ValidationException
	 */
	private static function deliveryQuote( array $address, int $subtotal, ?int $zoneId ): array {
		if ( ! class_exists( Fees::class ) ) {
			return array( max( 0, Settings::int( 'delivery_fee_fixed' ) ), $address, null );
		}
		$quote = Fees::quote( $address, $subtotal, $zoneId );
		if ( empty( $quote['available'] ) ) {
			$message = trim( (string) ( $quote['message'] ?? '' ) );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( null !== $zoneId ? 'delivery_zone_id' : 'address', '' !== $message ? $message : 'Não entregamos neste endereço.' );
		}
		$zone = ! empty( $quote['zone_id'] ) ? (int) $quote['zone_id'] : $zoneId;
		if ( null !== $zone && '' === (string) ( $address['bairro'] ?? '' ) && class_exists( Zones::class ) ) {
			$found = Zones::findActive( $zone );
			if ( null !== $found ) {
				$address['bairro'] = Zones::label( $found );
			}
		}
		return array( max( 0, (int) $quote['fee'] ), $address, $zone );
	}

	/** "Rua X, 10 - Centro" (para a linha do tempo). */
	private static function addressLine( array $address ): string {
		$street = trim( (string) ( $address['street'] ?? '' ) );
		$number = trim( (string) ( $address['number'] ?? '' ) );
		$bairro = trim( (string) ( $address['bairro'] ?? '' ) );
		$line   = $street . ( '' !== $number ? ', ' . $number : '' );
		return mb_substr( $line . ( '' !== $bairro ? ' - ' . $bairro : '' ), 0, 200 );
	}

	/** Nome da forma de pagamento para a linha do tempo ("sem forma" quando vazia). */
	private static function methodLabel( string $method ): string {
		$label = PaymentMethods::label( $method );
		return '' !== $label ? $label : 'sem forma';
	}

	// ── Tipo, mesa e agendamento ────────────────────────────────────────────

	/**
	 * Muda o tipo do pedido (entrega, retirada, consumo no local). A taxa de
	 * entrega vem das regras da loja (Delivery\Fees) e a taxa do cartão é refeita.
	 *
	 * @param array $data {order_type, delivery_zone_id, street, number, bairro, reference, table_id}
	 * @return array{order_type:string, delivery_fee:int, address_snapshot:?array, table_id:?int, table:?array, card_surcharge:int, subtotal:int, total:int}
	 */
	public static function changeType( int $orderId, array $data, ?int $userId = null ): array {
		$newType = (string) ( $data['order_type'] ?? '' );
		if ( ! isset( self::TYPE_LABELS[ $newType ] ) ) {
			throw ValidationException::with( 'order_type', 'Escolha entrega, retirada ou mesa.' );
		}

		// A cotação da entrega pode consultar um serviço de mapas (PRO: taxa por
		// distância) e levar alguns segundos. Ela é feita antes da transação, para
		// não segurar a linha do pedido travada enquanto espera a resposta.
		$early = null;
		if ( 'delivery' === $newType ) {
			$peek = DB::query( 'orders' )->where( 'id', $orderId )->first();
			if ( null === $peek || ! empty( $peek['deleted_at'] ) ) {
				throw HttpException::notFound( 'Pedido não encontrado. Ele pode ter sido excluído.' );
			}
			if ( Orders::isClosed( $peek ) ) {
				throw ValidationException::with( 'order_type', 'Não é possível alterar o tipo de um pedido finalizado ou cancelado.' );
			}
			$early = array(
				'subtotal' => (int) $peek['subtotal'],
				'address'  => (string) ( $peek['address'] ?? '' ),
				'quote'    => self::deliveryFor( $peek, $data ),
			);
		}

		$row = DB::transaction(
			static function () use ( $orderId, $data, $newType, $userId, $early ): array {
				$row = self::lockOrFail( $orderId );
				if ( Orders::isClosed( $row ) ) {
					throw ValidationException::with( 'order_type', 'Não é possível alterar o tipo de um pedido finalizado ou cancelado.' );
				}

				$oldType = (string) $row['order_type'];
				$fee     = 0;
				$address = null;
				$zoneId  = null;
				$tableId = null;

				if ( 'delivery' === $newType ) {
					// Se o pedido mudou entre a cotação e a trava (raro), cota de novo.
					$same = null !== $early
						&& (int) $row['subtotal'] === $early['subtotal']
						&& (string) ( $row['address'] ?? '' ) === $early['address'];
					[ $fee, $address, $zoneId ] = $same ? $early['quote'] : self::deliveryFor( $row, $data );
				} elseif ( 'dine_in' === $newType && ! empty( $data['table_id'] ) ) {
					$tableId = self::tableIdOrFail( (int) $data['table_id'], 'Mesa inválida.' );
				}

				$subtotal = (int) $row['subtotal'];
				$card     = self::cardSurcharge( (string) $row['payment_method'], $subtotal, $fee );
				$update   = array(
					'order_type'       => $newType,
					'delivery_fee'     => $fee,
					'address'          => null !== $address ? wp_json_encode( $address ) : null,
					'delivery_zone_id' => $zoneId,
					'table_id'         => $tableId,
					'card_surcharge'   => $card,
					'total'            => max( 0, $subtotal + $fee + $card - (int) $row['discount'] ),
					'updated_at'       => DB::now(),
				);
				DB::query( 'orders' )->where( 'id', $orderId )->update( $update );

				// Endereço de entrega fica guardado para o próximo pedido do cliente.
				if ( null !== $address && '' !== (string) $row['customer_phone'] && class_exists( Customers::class ) ) {
					self::rememberAddress( $row, $address );
				}

				OrderService::addEvent(
					$orderId,
					'order_type_changed',
					sprintf( 'Tipo alterado de %s para %s', self::TYPE_LABELS[ $oldType ] ?? $oldType, self::TYPE_LABELS[ $newType ] ),
					array(
						'before'       => $oldType,
						'after'        => $newType,
						'delivery_fee' => $fee,
						'table_id'     => $tableId,
					),
					$userId
				);
				self::changed( $orderId );

				return array_merge( $row, $update );
			}
		);

		return array(
			'order_type'       => (string) $row['order_type'],
			'delivery_fee'     => (int) $row['delivery_fee'],
			'address_snapshot' => DB::json( $row['address'] ?? null, null ),
			'table_id'         => null !== $row['table_id'] ? (int) $row['table_id'] : null,
			'table'            => PanelOrders::table( $row['table_id'] ),
			'card_surcharge'   => (int) $row['card_surcharge'],
			'subtotal'         => (int) $row['subtotal'],
			'total'            => (int) $row['total'],
		);
	}

	/**
	 * Mesa do pedido (PRO). Com mesa, o pedido vira consumo no local; "Sem
	 * mesa" não muda o tipo (a equipe escolhe a mesa depois).
	 *
	 * @return array{table_id:?int, table:?array, order_type:string}
	 */
	public static function setTable( int $orderId, ?int $tableId, ?int $userId = null ): array {
		$row = DB::transaction(
			static function () use ( $orderId, $tableId, $userId ): array {
				$row    = self::lockOrFail( $orderId );
				$update = array( 'updated_at' => DB::now() );
				if ( null !== $tableId && $tableId > 0 ) {
					$update['table_id']   = self::tableIdOrFail( $tableId, 'Mesa não encontrada.' );
					$update['order_type'] = 'dine_in';
					if ( 'delivery' === $row['order_type'] ) {
						$update['delivery_fee'] = 0;
						$update['address']      = null;
						$update['card_surcharge'] = self::cardSurcharge( (string) $row['payment_method'], (int) $row['subtotal'], 0 );
						$update['total']          = max( 0, (int) $row['subtotal'] + $update['card_surcharge'] - (int) $row['discount'] );
					}
				} else {
					$update['table_id'] = null;
				}
				DB::query( 'orders' )->where( 'id', $orderId )->update( $update );
				$row = array_merge( $row, $update );

				OrderService::addEvent(
					$orderId,
					'table_updated',
					null !== $row['table_id'] ? 'Mesa vinculada ao pedido' : 'Mesa removida do pedido',
					array( 'table_id' => null !== $row['table_id'] ? (int) $row['table_id'] : null ),
					$userId
				);
				self::changed( $orderId );
				return $row;
			}
		);

		return array(
			'table_id'   => null !== $row['table_id'] ? (int) $row['table_id'] : null,
			'table'      => PanelOrders::table( $row['table_id'] ),
			'order_type' => (string) $row['order_type'],
		);
	}

	/**
	 * "Preparar agora": o agendado vai para a cozinha (e para a impressora)
	 * antes da hora, uma vez só.
	 *
	 * @return array{released_at:?string}
	 */
	public static function release( int $orderId, ?int $userId = null ): array {
		$row = DB::transaction(
			static function () use ( $orderId, $userId ): array {
				$row = self::lockOrFail( $orderId );
				if ( Orders::isClosed( $row ) ) {
					throw ValidationException::with( 'order', 'Este pedido já foi encerrado.' );
				}
				if ( empty( $row['scheduled_for'] ) || ! empty( $row['released_at'] ) ) {
					return $row;
				}
				$now = DB::now();
				DB::query( 'orders' )->where( 'id', $orderId )->update(
					array(
						'released_at' => $now,
						'updated_at'  => $now,
					)
				);
				$row['released_at'] = $now;
				OrderService::addEvent( $orderId, 'released', 'Pedido agendado mandado para a cozinha antes do horário', array(), $userId );

				DB::afterCommit(
					static function () use ( $orderId ): void {
						$fresh = Orders::find( $orderId );
						if ( null === $fresh ) {
							return;
						}
						/**
						 * Pedido agendado foi para a cozinha: antes da hora ("Preparar
						 * agora", $manual = true) ou na hora de preparar (releaseDue(),
						 * $manual = false).
						 *
						 * @param int   $orderId
						 * @param array $order  pedido formatado
						 * @param bool  $manual alguém da loja mandou antes da hora
						 */
						do_action( 'drope_delivery_order_released', $orderId, Orders::format( $fresh ), true );
					}
				);
				self::changed( $orderId );
				return $row;
			}
		);

		return array( 'released_at' => Date::iso( $row['released_at'] ?? null ) );
	}

	/**
	 * Agendado chegou na hora de preparar: vai para a cozinha (tarefa de todo
	 * minuto do PRO, Scheduling\Releaser). UPDATE condicional (released_at IS
	 * NULL e pedido ainda valendo): rodar duas vezes, em dois processos ou junto
	 * com o "Preparar agora" solta uma vez só, e só quem soltou avisa.
	 *
	 * Fica de fora: excluído, juntado, cancelado, encerrado e o que ainda
	 * espera o pagamento online (entra no fluxo quando pagar).
	 *
	 * @return bool true se soltou agora
	 */
	public static function releaseDue( int $orderId ): bool {
		if ( $orderId <= 0 ) {
			return false;
		}
		$closed = Statuses::closedIds();

		return (bool) DB::transaction(
			static function () use ( $orderId, $closed ): bool {
				$now = DB::now();
				$q   = DB::query( 'orders' )
					->where( 'id', $orderId )
					->whereNotNull( 'scheduled_for' )
					->whereNull( 'released_at' )
					->whereNull( 'deleted_at' )
					->whereNull( 'merged_into_id' )
					->whereNull( 'cancelled_at' )
					->whereRaw( 'NOT (payment_status = ? AND payment_expires_at IS NOT NULL)', array( OrderService::PAYMENT_PENDING ) );
				if ( ! empty( $closed ) ) {
					$q->whereNotIn( 'status_id', $closed );
				}
				if ( 0 === $q->update(
					array(
						'released_at' => $now,
						'updated_at'  => $now,
					)
				) ) {
					return false;
				}

				OrderService::addEvent( $orderId, 'released_auto', 'Pedido agendado foi para a cozinha na hora de preparar' );

				DB::afterCommit(
					static function () use ( $orderId ): void {
						$fresh = Orders::find( $orderId );
						if ( null === $fresh ) {
							return;
						}
						// Mesmo gancho do "Preparar agora" (documentado em release()).
						do_action( 'drope_delivery_order_released', $orderId, Orders::format( $fresh ), false );
						Pulse::touch( false );
						Pulse::order( (string) $fresh['token'], Orders::pulseData( $fresh ) );
					}
				);
				return true;
			}
		);
	}

	// ── Exclusão ────────────────────────────────────────────────────────────

	/** Exclui o pedido (soft delete: deleted_at). Já excluído = nada muda. */
	public static function delete( int $orderId, ?int $userId = null ): bool {
		return DB::transaction(
			static function () use ( $orderId, $userId ): bool {
				$row = DB::query( 'orders' )->where( 'id', $orderId )->lockForUpdate()->first();
				if ( null === $row || ! empty( $row['deleted_at'] ) ) {
					return false;
				}
				$now = DB::now();
				DB::query( 'orders' )->where( 'id', $orderId )->update(
					array(
						'deleted_at' => $now,
						'updated_at' => $now,
					)
				);
				OrderService::addEvent( $orderId, 'deleted', 'Pedido excluído', array(), $userId );
				self::deleted( $orderId );
				return true;
			}
		);
	}

	/**
	 * Exclui vários (um a um: cada exclusão fica no histórico do pedido).
	 *
	 * @param int[] $ids
	 * @return int quantos foram excluídos agora
	 */
	public static function deleteMany( array $ids, ?int $userId = null ): int {
		$ids     = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, self::MAX_BULK );
		$deleted = 0;
		foreach ( $ids as $id ) {
			if ( self::delete( $id, $userId ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	// ── Apoio (também usado ao juntar pedidos) ──────────────────────────────

	/**
	 * Trava a linha do pedido (dentro da transação). Excluído ou inexistente → 404.
	 *
	 * @throws HttpException
	 */
	public static function lockOrFail( int $orderId ): array {
		$row = DB::query( 'orders' )->where( 'id', $orderId )->lockForUpdate()->first();
		if ( null === $row || ! empty( $row['deleted_at'] ) ) {
			throw HttpException::notFound( 'Pedido não encontrado. Ele pode ter sido excluído.' );
		}
		return $row;
	}

	/**
	 * Refaz subtotal e total a partir de order_items. A taxa do cartão em %
	 * acompanha o subtotal novo (mesma conta do checkout); a fixa não muda.
	 * Dentro da transação, com a linha travada.
	 */
	public static function recalculate( array $row ): array {
		$id       = (int) $row['id'];
		$subtotal = (int) DB::query( 'order_items' )->where( 'order_id', $id )->sum( 'total' );
		$card     = (int) $row['card_surcharge'];
		if ( $card > 0 && 'percent' === Settings::string( 'card_surcharge_type', 'none' ) ) {
			$card = self::cardSurcharge( (string) $row['payment_method'], $subtotal, (int) $row['delivery_fee'] );
		}
		$update = array(
			'subtotal'       => $subtotal,
			'card_surcharge' => $card,
			'total'          => max( 0, $subtotal + (int) $row['delivery_fee'] + $card - (int) $row['discount'] ),
			'updated_at'     => DB::now(),
		);
		DB::query( 'orders' )->where( 'id', $id )->update( $update );
		return array_merge( $row, $update );
	}

	/** Taxa do cartão para a forma de pagamento (a mesma conta do Placement). */
	public static function cardSurcharge( string $method, int $subtotal, int $deliveryFee ): int {
		if ( ! in_array( $method, Placement::CARD_METHODS, true ) ) {
			return 0;
		}
		$type  = Settings::string( 'card_surcharge_type', 'none' );
		$value = max( 0, Settings::int( 'card_surcharge_value' ) );
		if ( 'fixed' === $type && $value > 0 ) {
			return $value;
		}
		if ( 'percent' === $type && $value > 0 ) {
			// Pontos-base: 350 = 3,50%.
			return (int) round( ( $subtotal + $deliveryFee ) * $value / 10000 );
		}
		return 0;
	}

	/**
	 * Pedido mudou: avisa os outros (depois do commit) e acorda o painel.
	 *
	 * @param string $reason edit (itens, endereço, tipo, forma de pagamento) ou merge (recebeu outro pedido)
	 */
	public static function changed( int $orderId, string $reason = 'edit' ): void {
		DB::afterCommit(
			static function () use ( $orderId, $reason ): void {
				$row = Orders::find( $orderId );
				if ( null === $row ) {
					return;
				}
				do_action( 'drope_delivery_order_updated', $orderId, Orders::format( $row ), $reason );
				Pulse::touch( false );
				Pulse::order( (string) $row['token'], Orders::pulseData( $row ) );
			}
		);
	}

	/** Pedido saiu das listas (excluído ou juntado): avisa depois do commit. */
	public static function deleted( int $orderId ): void {
		DB::afterCommit(
			static function () use ( $orderId ): void {
				$row = Orders::find( $orderId );
				if ( null === $row ) {
					return;
				}
				/**
				 * Pedido excluído no painel (soft delete) ou juntado a outro
				 * pedido ($order['merged_into_id'] preenchido).
				 *
				 * @param int   $orderId
				 * @param array $order pedido formatado
				 */
				do_action( 'drope_delivery_order_deleted', $orderId, Orders::format( $row ) );
				Pulse::touch( false );
			}
		);
	}

	/** {subtotal, total, card_surcharge} para a tela. */
	public static function totals( array $row ): array {
		return array(
			'subtotal'       => (int) $row['subtotal'],
			'total'          => (int) $row['total'],
			'card_surcharge' => (int) $row['card_surcharge'],
		);
	}

	private static function itemOrFail( int $orderId, int $itemId ): array {
		$item = DB::query( 'order_items' )->where( 'id', $itemId )->first();
		if ( null === $item ) {
			throw HttpException::notFound( 'Item não encontrado. Atualize o pedido.' );
		}
		if ( (int) $item['order_id'] !== $orderId ) {
			throw HttpException::forbidden( 'Item não pertence a este pedido.' );
		}
		return $item;
	}

	private static function itemName( array $item ): string {
		$name = trim( (string) ( $item['product_name'] ?? '' ) );
		return '' !== $name ? $name : 'item';
	}

	private static function phoneLabel( string $phone ): string {
		return '' !== $phone ? Phone::format( $phone ) : 'sem telefone';
	}

	/** Id da mesa (a principal, se ela foi juntada a outra) ou erro. */
	private static function tableIdOrFail( int $tableId, string $message ): int {
		$table = PanelOrders::table( $tableId );
		if ( null === $table ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( 'table_id', $message );
		}
		return null !== $table['merged_into_table_id'] ? (int) $table['merged_into_table_id'] : (int) $table['id'];
	}

	/**
	 * Taxa, endereço e zona da entrega (Delivery\Fees). Com bairros/faixas na
	 * loja, a zona escolhida vale; na taxa fixa, o bairro é digitado.
	 *
	 * @return array{0:int, 1:array, 2:?int} [taxa, endereço, zona]
	 */
	private static function deliveryFor( array $row, array $data ): array {
		$street    = mb_substr( trim( (string) ( $data['street'] ?? '' ) ), 0, 150 );
		$number    = mb_substr( trim( (string) ( $data['number'] ?? '' ) ), 0, 20 );
		$reference = mb_substr( trim( (string) ( $data['reference'] ?? '' ) ), 0, 150 );
		$bairro    = mb_substr( trim( (string) ( $data['bairro'] ?? '' ) ), 0, 100 );
		$zoneId    = ! empty( $data['delivery_zone_id'] ) ? (int) $data['delivery_zone_id'] : null;

		if ( '' === $street ) {
			throw ValidationException::with( 'street', 'Informe a rua.' );
		}
		if ( '' === $number ) {
			throw ValidationException::with( 'number', 'Informe o número.' );
		}

		$zones = PanelOrders::deliveryZones();
		if ( ! empty( $zones ) ) {
			$zone = null;
			foreach ( $zones as $z ) {
				if ( null !== $zoneId && $z['id'] === $zoneId ) {
					$zone = $z;
					break;
				}
			}
			if ( null === $zone ) {
				throw ValidationException::with( 'delivery_zone_id', 'Bairro de entrega inválido.' );
			}
			$bairro = $zone['name'];
		} else {
			$zoneId = null;
		}

		$previous = DB::json( $row['address'] ?? null, null );
		$previous = is_array( $previous ) ? $previous : array();
		$address  = array(
			'cep'        => null,
			'street'     => $street,
			'number'     => $number,
			'complement' => null,
			'bairro'     => $bairro,
			'city'       => isset( $previous['city'] ) && '' !== (string) $previous['city'] ? (string) $previous['city'] : null,
			'state'      => isset( $previous['state'] ) && '' !== (string) $previous['state'] ? (string) $previous['state'] : null,
			'reference'  => '' !== $reference ? $reference : null,
			'lat'        => null,
			'lng'        => null,
		);

		if ( class_exists( Fees::class ) ) {
			$quote = Fees::quote( $address, (int) $row['subtotal'], $zoneId );
			if ( empty( $quote['available'] ) ) {
				$message = (string) ( $quote['message'] ?? '' );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw ValidationException::with( null !== $zoneId ? 'delivery_zone_id' : 'bairro', '' !== $message ? $message : 'Não entregamos neste endereço.' );
			}
			$fee = max( 0, (int) $quote['fee'] );
			if ( null === $zoneId && ! empty( $quote['zone_id'] ) ) {
				$zoneId = (int) $quote['zone_id'];
			}
		} else {
			$fee = max( 0, Settings::int( 'delivery_fee_fixed' ) );
		}

		if ( null !== $zoneId && class_exists( Zones::class ) ) {
			$zone = Zones::findActive( $zoneId );
			if ( null !== $zone && '' === $address['bairro'] ) {
				$address['bairro'] = Zones::label( $zone );
			}
		}

		return array( $fee, $address, $zoneId );
	}

	/** "R$ 12,50" (para mensagens). */
	public static function money( int $cents ): string {
		return Money::format( $cents );
	}

	/**
	 * Endereço que a equipe pôs no pedido fica guardado para o próximo. O nome do
	 * pedido não vai para a ficha: ele é o que foi digitado na loja, e o telefone
	 * pode ser de outra pessoa.
	 */
	private static function rememberAddress( array $row, array $address ): void {
		$customer = Customers::findByPhone( (string) $row['customer_phone'] );
		if ( null !== $customer ) {
			Customers::rememberAddress( $customer['id'], $address );
			return;
		}
		Customers::upsertFromOrder(
			array(
				'name'      => (string) $row['customer_name'],
				'phone'     => (string) $row['customer_phone'],
				'phone_key' => (string) $row['customer_phone_key'],
				'address'   => $address,
			)
		);
	}
}
