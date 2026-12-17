<?php
/**
 * Resultado de Placement::quote(): tudo calculado com preços do BANCO (nada
 * do que o cliente mandou de preço é usado). Valores em centavos.
 *
 * toArray():
 *   valid, channel, order_type, payment_method,
 *   items: [{index, product_id, name, quantity, unit_price, options: [{option_id, group_id, group_title, name, price, quantity}],
 *            options_total, line_total, pricing: [{kind, quantity, unit_price, label, subtotal}], observation, is_bump}],
 *   subtotal, delivery_fee, card_surcharge, coupon: {id, code, discount}|null, coupon_discount, wallet_discount,
 *   manual_discount, discount, total, minimum_order,
 *   delivery: {zone_id, zone_name, estimated_minutes, free_above}|null, estimated_minutes,
 *   payment_methods: string[], errors: [{code, message, field, item}], warnings: [...]
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

defined( 'ABSPATH' ) || exit;

final class Quote {

	public string $channel        = 'web';
	public string $orderType      = 'delivery';
	public ?string $paymentMethod = null;

	/** @var list<array> itens apresentáveis */
	public array $items = array();

	/** @var list<array> itens para gravar (com _line_total, _real_units, _product) */
	public array $orderItems = array();

	public int $subtotal       = 0;
	public int $deliveryFee    = 0;
	public int $cardSurcharge  = 0;
	public int $couponDiscount = 0;
	public int $walletDiscount = 0;
	public int $manualDiscount = 0;
	public int $minimumOrder   = 0;

	/** @var array{id:int, code:string, type?:string, format?:string, amount?:int}|null */
	public ?array $coupon = null;

	public ?array $address = null;

	/** @var array{zone_id:?int, zone_name:?string, estimated_minutes:?int, free_above:?int}|null */
	public ?array $delivery = null;

	public ?int $estimatedMinutes = null;

	/** @var array{at:string, released_at:?string, label:?string}|null pedido agendado (UTC do banco) */
	public ?array $schedule = null;

	/** @var list<int> ofertas aceitas */
	public array $bumpIds = array();

	/** @var list<string> */
	public array $paymentMethods = array();

	/** @var list<array{code:string, message:string, field:?string, item:?int}> */
	public array $errors = array();

	public array $warnings = array();

	public function isValid(): bool {
		return empty( $this->errors );
	}

	public function discount(): int {
		return $this->couponDiscount + $this->manualDiscount + $this->walletDiscount;
	}

	public function total(): int {
		return max( 0, $this->subtotal + $this->deliveryFee + $this->cardSurcharge - $this->discount() );
	}

	/** Total antes do saldo (o máximo que o saldo pode cobrir). */
	public function totalBeforeWallet(): int {
		return max( 0, $this->subtotal + $this->deliveryFee + $this->cardSurcharge - $this->couponDiscount - $this->manualDiscount );
	}

	public function withWalletDiscount( int $amount ): self {
		$copy                 = clone $this;
		$copy->walletDiscount = max( 0, min( $amount, $this->totalBeforeWallet() ) );
		return $copy;
	}

	public function addError( string $code, string $message, ?string $field = null, ?int $item = null ): void {
		$this->errors[] = array(
			'code'    => $code,
			'message' => $message,
			'field'   => $field,
			'item'    => $item,
		);
	}

	public function toArray(): array {
		return array(
			'valid'             => $this->isValid(),
			'channel'           => $this->channel,
			'order_type'        => $this->orderType,
			'payment_method'    => $this->paymentMethod,
			'items'             => $this->items,
			'subtotal'          => $this->subtotal,
			'delivery_fee'      => $this->deliveryFee,
			'card_surcharge'    => $this->cardSurcharge,
			'coupon'            => null !== $this->coupon ? array(
				'id'       => (int) $this->coupon['id'],
				'code'     => (string) $this->coupon['code'],
				// order | delivery | total: a prévia do cashback na loja tira da conta o cupom de entrega.
				'type'     => (string) ( $this->coupon['type'] ?? 'order' ),
				'discount' => $this->couponDiscount,
			) : null,
			'coupon_discount'   => $this->couponDiscount,
			'wallet_discount'   => $this->walletDiscount,
			'manual_discount'   => $this->manualDiscount,
			'discount'          => $this->discount(),
			'total'             => $this->total(),
			'minimum_order'     => $this->minimumOrder,
			'delivery'          => $this->delivery,
			'estimated_minutes' => $this->estimatedMinutes,
			'scheduled_for'     => null !== $this->schedule ? \DropeDelivery\Support\Date::iso( $this->schedule['at'] ) : null,
			'bump_ids'          => $this->bumpIds,
			'payment_methods'   => $this->paymentMethods,
			'errors'            => $this->errors,
			'warnings'          => $this->warnings,
		);
	}
}
