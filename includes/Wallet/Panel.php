<?php
/**
 * Saldo no painel do núcleo, só para leitura: a ficha do cliente (saldo e
 * extrato, quando ele já teve algum crédito) e a ficha rápida do gestor de
 * pedidos (saldo). Dar crédito à mão e as regras de cada programa ficam nas
 * extensões (o encaixe customer.wallet da ficha é a vitrine da extensão Cashback).
 *
 *   GET /dashboard/customers/{customer}/wallet?before=<id>  → {data, has_more}
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Customers\Customers;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Http\Panel\Router;

defined( 'ABSPATH' ) || exit;

final class Panel {

	/** Movimentos por página no extrato da ficha. */
	public const PER_PAGE = 20;

	public static function routes( Router $r ): void {
		$r->get( '/dashboard/customers/{customer}/wallet', array( self::class, 'movements' ) )
			->whereNumber( 'customer' )
			->can( Capabilities::MANAGE )
			->module( 'customers' );
	}

	/** Extrato do cliente, página seguinte ("Carregar mais"). */
	public function movements( Request $request, string $customer ): Response {
		$row = Customers::findOrFail( (int) $customer );
		return Response::json( Ledger::movements( (string) $row['phone'], self::PER_PAGE, max( 0, $request->integer( 'before' ) ) ) );
	}

	/**
	 * Filtro drope_delivery_customer_profile (prioridade 5): saldo e, se o
	 * cliente já teve crédito, o resumo da carteira com a primeira página do extrato.
	 *
	 * @param mixed $customer
	 * @param mixed $row
	 */
	public static function profile( $customer, $row = array() ) {
		if ( ! is_array( $customer ) || ! is_array( $row ) ) {
			return $customer;
		}
		$phone = (string) ( $row['phone'] ?? '' );
		if ( '' === $phone || ! Ledger::hasAny( $phone ) ) {
			$customer['wallet'] = null;
			return $customer;
		}

		$summary                    = Wallet::summary( $phone );
		$customer['credit_balance'] = $summary['balance'];
		$customer['wallet']         = array(
			'balance'     => $summary['balance'],
			'by_origin'   => self::labelled( $summary['by_origin'] ),
			'on_hold'     => self::labelled( $summary['on_hold'] ),
			'next_expiry' => $summary['next_expiry'],
			'movements'   => Ledger::movements( $phone, self::PER_PAGE ),
			'more_url'    => '/dashboard/customers/' . (int) ( $row['id'] ?? 0 ) . '/wallet',
		);
		return $customer;
	}

	/**
	 * Filtro drope_delivery_customer_credits (prioridade 5): os créditos do
	 * cliente para o encaixe customer.wallet (extensão).
	 *
	 * @param mixed $credits
	 * @param mixed $row
	 */
	public static function credits( $credits, $row = array() ): array {
		$credits = is_array( $credits ) ? $credits : array();
		$phone   = is_array( $row ) ? (string) ( $row['phone'] ?? '' ) : '';
		if ( '' === $phone || ! empty( $credits ) ) {
			return $credits;
		}
		return Ledger::credits( $phone, array( 'limit' => 100 ) );
	}

	/**
	 * Filtro drope_delivery_customer_credit_balance (ficha rápida do gestor de pedidos).
	 *
	 * @param mixed $balance
	 * @param mixed $phoneKey
	 */
	public static function creditBalance( $balance, $phoneKey = '' ): int {
		$key = is_string( $phoneKey ) ? $phoneKey : '';
		return '' !== $key ? Ledger::balanceForKey( $key ) : (int) $balance;
	}

	/**
	 * Origem → {origin, label, amount}, na ordem do maior valor.
	 *
	 * @param array<string, int> $byOrigin
	 */
	private static function labelled( array $byOrigin ): array {
		arsort( $byOrigin );
		$out = array();
		foreach ( $byOrigin as $origin => $amount ) {
			$out[] = array(
				'origin' => (string) $origin,
				'label'  => Origins::label( (string) $origin ),
				'amount' => (int) $amount,
			);
		}
		return $out;
	}
}
