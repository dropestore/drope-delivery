<?php
/**
 * Saldo no pedido da loja online (o núcleo responde ao contexto "wallet" do
 * motor de pedidos, docs/contratos.md §1 e "Saldo").
 *
 * - A loja manda wallet_requested (centavos) e device_id. Só com a prova do
 *   aparelho (Wallet\Identity) o contexto ganha o saldo; sem ela o pedido segue
 *   sem saldo e sem erro.
 * - Cotação: o motor mostra a prévia (o que o saldo cobre do total).
 * - Criação: o débito é dentro da transação do pedido (Ledger::debit, tudo ou
 *   nada). Se o saldo mudou desde a cotação (outro pedido gastou), o pedido é
 *   recusado com wallet_changed: o total nunca sobe escondido do cliente.
 * - Saldo que cobre o pedido todo: a forma "store_credit" (Saldo da loja) passa a
 *   valer, nada é cobrado online e o pedido nasce pago.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

use DropeDelivery\Database\DB;
use DropeDelivery\Orders\OrderService;
use DropeDelivery\Orders\Placement;
use DropeDelivery\Orders\PlacementException;
use DropeDelivery\Orders\Quote;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Checkout {

	/** Forma de pagamento do pedido pago todo com o saldo. */
	public const METHOD = 'store_credit';

	/** Erro do pedido quando o saldo mudou entre a cotação e a criação. */
	public const CHANGED = 'wallet_changed';

	/**
	 * Saldos que este módulo pôs no contexto (id do objeto da função de débito).
	 *
	 * @var array<int, array{requested:int, available:int, total:?int}>
	 */
	private static array $marks = array();

	/**
	 * Filtro drope_delivery_place_context (contexto cru, antes de normalizar).
	 *
	 * @param mixed $c
	 * @return mixed
	 */
	public static function context( $c ) {
		if ( ! is_array( $c ) || isset( $c['wallet'] ) ) {
			return $c; // saldo já decidido por quem chamou no servidor (PDV, outra extensão)
		}
		$channel = is_string( $c['channel'] ?? null ) ? $c['channel'] : Placement::CHANNEL_WEB;
		if ( Placement::CHANNEL_WEB !== $channel ) {
			return $c;
		}
		$requested = $c['wallet_requested'] ?? null;
		if ( ! is_numeric( $requested ) || (int) $requested <= 0 ) {
			return $c;
		}
		$requested = min( (int) $requested, Ledger::MAX_AMOUNT );

		$phone  = is_array( $c['customer'] ?? null ) && is_scalar( $c['customer']['phone'] ?? null ) ? (string) $c['customer']['phone'] : '';
		$device = Identity::device( $c['device_id'] ?? null );
		if ( '' === $phone || '' === $device || ! Identity::proven( $phone, $device ) ) {
			return $c;
		}
		$normalized = Phone::normalize( $phone );
		$available  = Ledger::balance( $normalized );
		if ( $available <= 0 ) {
			return $c;
		}

		$debit = static function ( int $amount, int $orderId ) use ( $normalized ): int {
			try {
				$used = Ledger::debit( $normalized, $amount, $orderId, true );
			} catch ( InsufficientBalance $e ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw PlacementException::single( self::CHANGED, 'Seu saldo mudou. Confira o novo total e envie de novo.', 'wallet_requested' );
			}
			OrderService::addEvent( $orderId, 'wallet_debited', sprintf( 'Saldo do cliente usado: %s', Money::format( $used ) ), array( 'amount' => $used ) );
			return $used;
		};

		self::$marks[ spl_object_id( $debit ) ] = array(
			'requested' => $requested,
			'available' => $available,
			'total'     => null,
		);
		$c['wallet'] = array(
			'requested' => $requested,
			'available' => $available,
			'debit'     => $debit,
		);
		return $c;
	}

	/**
	 * Ação drope_delivery_quote (no fim): na criação o motor não faz a prévia do
	 * saldo; aqui ela entra, para o troco e a decisão de cobrar online usarem o
	 * total certo. Confere também a forma "Saldo da loja".
	 *
	 * @param mixed $q
	 * @param mixed $cart
	 * @param mixed $ctx
	 */
	public static function quote( $q, $cart = array(), $ctx = array() ): void {
		if ( ! $q instanceof Quote ) {
			return;
		}
		$id   = self::markOf( is_array( $ctx ) ? $ctx : array() );
		$mark = null !== $id ? self::$marks[ $id ] : null;

		if ( null !== $mark && 0 === $q->walletDiscount ) {
			$q->walletDiscount = max( 0, min( $mark['requested'], $mark['available'], $q->totalBeforeWallet() ) );
		}
		if ( null !== $id ) {
			self::$marks[ $id ]['total'] = $q->total();
		}

		if ( self::METHOD === $q->paymentMethod && ( null === $mark || $q->total() > 0 ) ) {
			$q->addError(
				'payment_method_not_allowed',
				null === $mark ? 'Forma de pagamento não disponível nesta loja.' : 'Seu saldo não cobre o pedido todo. Escolha como pagar o resto.',
				'payment_method'
			);
		}
	}

	/**
	 * Filtro drope_delivery_payment_methods: "Saldo da loja" vale para quem tem saldo provado.
	 *
	 * @param mixed $methods
	 * @param mixed $ctx
	 */
	public static function methods( $methods, $ctx = array() ): array {
		$methods = is_array( $methods ) ? $methods : array();
		if ( null !== self::markOf( is_array( $ctx ) ? $ctx : array() ) ) {
			$methods[] = self::METHOD;
		}
		return array_values( array_unique( $methods ) );
	}

	/**
	 * Filtro drope_delivery_is_online_payment: pedido pago todo com o saldo não é
	 * cobrado online (nem Pix de R$ 0,00).
	 *
	 * @param mixed $online
	 * @param mixed $method
	 * @param mixed $ctx
	 */
	public static function online( $online, $method = '', $ctx = array() ): bool {
		if ( self::METHOD === $method ) {
			return false;
		}
		$id = self::markOf( is_array( $ctx ) ? $ctx : array() );
		if ( null !== $id && 0 === self::$marks[ $id ]['total'] ) {
			return false;
		}
		return (bool) $online;
	}

	/**
	 * Ação drope_delivery_order_placing (dentro da transação): pedido que o saldo
	 * pagou todo nasce pago.
	 *
	 * @param mixed $orderId
	 * @param mixed $row
	 */
	public static function placing( $orderId, $row = array() ): void {
		$orderId = (int) $orderId;
		$row     = is_array( $row ) ? $row : array();
		$wallet  = (int) ( $row['wallet_discount'] ?? 0 );
		if ( $orderId <= 0 || $wallet <= 0 || (int) ( $row['total'] ?? 1 ) > 0 || OrderService::PAYMENT_PAID === ( $row['payment_status'] ?? '' ) ) {
			return;
		}
		DB::query( 'orders' )->where( 'id', $orderId )->update(
			array(
				'payment_status'     => OrderService::PAYMENT_PAID,
				'paid_at'            => DB::now(),
				'payment_expires_at' => null,
			)
		);
		OrderService::addEvent( $orderId, 'wallet_paid', 'Pedido pago todo com o saldo do cliente.', array( 'amount' => $wallet ) );
	}

	/**
	 * Filtro drope_delivery_order_public_view: o saldo usado aparece no resumo e
	 * no acompanhamento ("Saldo usado"), separado do desconto.
	 *
	 * @param mixed $view
	 * @param mixed $row
	 */
	public static function publicView( $view, $row = array() ) {
		if ( is_array( $view ) && is_array( $row ) ) {
			$view['wallet_discount'] = (int) ( $row['wallet_discount'] ?? 0 );
		}
		return $view;
	}

	/** Id da marca deste módulo no contexto (null = o saldo não veio daqui). */
	private static function markOf( array $ctx ): ?int {
		$debit = is_array( $ctx['wallet'] ?? null ) ? ( $ctx['wallet']['debit'] ?? null ) : null;
		if ( ! $debit instanceof \Closure ) {
			return null;
		}
		$id = spl_object_id( $debit );
		return isset( self::$marks[ $id ] ) ? $id : null;
	}
}
