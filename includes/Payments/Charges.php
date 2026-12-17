<?php
/**
 * Registro das cobranças (tabela drope_payments): cada Pix gerado e cada
 * tentativa de cartão vira uma linha, com o status do gateway.
 *
 * O pedido guarda só a cobrança atual (payment_reference); aqui fica o
 * histórico inteiro. É o que permite reconhecer o pagamento de um Pix antigo
 * (gerado de novo depois), conferir cobranças pendentes quando o aviso do
 * gateway não chega e nunca perder um pagamento recebido.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class Charges {

	/** Status que ainda podem virar pagamento. */
	public const OPEN = array( 'pending', 'in_process' );

	public static function find( string $gateway, string $reference ): ?array {
		if ( '' === $reference ) {
			return null;
		}
		return DB::query( 'payments' )->where( 'gateway', $gateway )->where( 'reference', $reference )->first();
	}

	public static function findById( int $id ): ?array {
		return $id > 0 ? DB::query( 'payments' )->find( $id ) : null;
	}

	/** Cobranças do pedido, mais novas primeiro. */
	public static function forOrder( int $orderId, int $limit = 50 ): array {
		return DB::query( 'payments' )->where( 'order_id', $orderId )->orderBy( 'id', 'desc' )->limit( $limit )->get();
	}

	/** Cobranças ainda abertas do pedido (pendente/em análise). */
	public static function openForOrder( int $orderId ): array {
		return DB::query( 'payments' )->where( 'order_id', $orderId )->whereIn( 'status', self::OPEN )->orderBy( 'id', 'desc' )->limit( 20 )->get();
	}

	/** Quantas cobranças do tipo (pix/card) o pedido já teve. */
	public static function countFor( int $orderId, string $method ): int {
		return DB::query( 'payments' )->where( 'order_id', $orderId )->where( 'method', $method )->count();
	}

	/** Cobrança aprovada do pedido (a atual primeiro). */
	public static function approvedFor( array $order ): ?array {
		$rows = DB::query( 'payments' )->where( 'order_id', (int) $order['id'] )->whereIn( 'status', array( 'approved', 'refunded', 'charged_back', 'disputed' ) )->orderBy( 'id', 'desc' )->limit( 10 )->get();
		foreach ( $rows as $row ) {
			if ( (string) $row['reference'] === (string) ( $order['payment_reference'] ?? '' ) ) {
				return $row;
			}
		}
		foreach ( $rows as $row ) {
			if ( 'approved' === $row['status'] ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Grava (ou atualiza) a cobrança a partir de um pagamento normalizado.
	 * Devolve a linha atual. O status anterior fica em $row['previous_status'] e o
	 * valor já estornado antes em $row['previous_refunded_amount'] (null nos dois
	 * quando a cobrança é nova).
	 */
	public static function record( int $orderId, array $payment ): array {
		$gateway   = (string) $payment['gateway'];
		$reference = (string) $payment['reference'];
		$now       = DB::now();
		$current   = self::find( $gateway, $reference );

		$data = array(
			'status'          => substr( (string) $payment['status'], 0, 20 ),
			'status_detail'   => substr( (string) ( $payment['status_detail'] ?? '' ), 0, 80 ),
			'amount'          => (int) ( $payment['amount'] ?? 0 ),
			'refunded_amount' => (int) ( $payment['refunded_amount'] ?? 0 ),
			'live_mode'       => ! empty( $payment['live_mode'] ) ? 1 : 0,
			'paid_at'         => OrderBridge::utc( $payment['paid_at'] ?? null ),
			'checked_at'      => $now,
			'updated_at'      => $now,
		);
		foreach ( array( 'installments', 'card_brand', 'card_last4', 'ticket_url' ) as $field ) {
			if ( isset( $payment[ $field ] ) && '' !== (string) $payment[ $field ] ) {
				$data[ $field ] = $payment[ $field ];
			}
		}
		if ( ! empty( $payment['qr_code'] ) ) {
			$data['qr_code'] = (string) $payment['qr_code'];
		}
		if ( ! empty( $payment['expires_at'] ) ) {
			$data['expires_at'] = OrderBridge::utc( (string) $payment['expires_at'] );
		}
		if ( isset( $data['card_brand'] ) ) {
			$data['card_brand'] = substr( sanitize_key( (string) $data['card_brand'] ), 0, 30 );
		}
		if ( isset( $data['card_last4'] ) ) {
			$data['card_last4'] = substr( preg_replace( '/\D/', '', (string) $data['card_last4'] ), -4 );
		}
		if ( isset( $data['installments'] ) ) {
			$data['installments'] = max( 1, min( 99, (int) $data['installments'] ) );
		}
		if ( isset( $data['ticket_url'] ) ) {
			$data['ticket_url'] = substr( esc_url_raw( (string) $data['ticket_url'], array( 'https' ) ), 0, 500 );
		}

		if ( null === $current ) {
			// INSERT ... ON DUPLICATE KEY UPDATE: dois processos gravando a mesma
			// cobrança ao mesmo tempo não dão erro (único por gateway + referência).
			DB::query( 'payments' )->upsert(
				$data + array(
					'order_id'   => $orderId,
					'gateway'    => substr( $gateway, 0, 30 ),
					'reference'  => substr( $reference, 0, 120 ),
					'method'     => substr( (string) ( $payment['method'] ?? '' ), 0, 20 ),
					'created_at' => $now,
				),
				$data
			);
			$row                             = (array) self::find( $gateway, $reference );
			$row['previous_status']          = null;
			$row['previous_refunded_amount'] = null;
			return $row;
		}

		// Cobrança de um pedido nunca muda de pedido.
		DB::query( 'payments' )->where( 'id', (int) $current['id'] )->update( $data );
		$row                             = (array) self::findById( (int) $current['id'] );
		$row['previous_status']          = (string) $current['status'];
		$row['previous_refunded_amount'] = (int) $current['refunded_amount'];
		return $row;
	}

	/** Marca que os efeitos deste status já foram aplicados ao pedido (evita repetir avisos). */
	public static function markApplied( int $id, string $status ): void {
		DB::query( 'payments' )->where( 'id', $id )->update(
			array(
				'applied_status' => substr( $status, 0, 20 ),
				'updated_at'     => DB::now(),
			)
		);
	}

	public static function touchChecked( int $id ): void {
		DB::query( 'payments' )->where( 'id', $id )->update( array( 'checked_at' => DB::now() ) );
	}

	/** Pix pendente e ainda válido por pelo menos $marginSeconds. */
	public static function validPix( array $order, int $marginSeconds = 60 ): ?array {
		$row = DB::query( 'payments' )
			->where( 'order_id', (int) $order['id'] )
			->where( 'method', 'pix' )
			->where( 'status', 'pending' )
			->where( 'expires_at', '>', gmdate( 'Y-m-d H:i:s', time() + $marginSeconds ) )
			->orderBy( 'id', 'desc' )
			->first();
		return ( null !== $row && '' !== (string) $row['qr_code'] ) ? $row : null;
	}

	/** Último Pix gerado para o pedido (qualquer status), ou null. */
	public static function latestPix( int $orderId ): ?array {
		return DB::query( 'payments' )
			->where( 'order_id', $orderId )
			->where( 'method', 'pix' )
			->orderBy( 'id', 'desc' )
			->first();
	}

	/** Para o painel e para o acompanhamento (sem dados sensíveis). */
	public static function format( array $row ): array {
		return array(
			'id'              => (int) $row['id'],
			'gateway'         => (string) $row['gateway'],
			'reference'       => (string) $row['reference'],
			'method'          => (string) $row['method'],
			'status'          => (string) $row['status'],
			'status_detail'   => (string) ( $row['status_detail'] ?? '' ),
			'amount'          => (int) $row['amount'],
			'refunded_amount' => (int) $row['refunded_amount'],
			'installments'    => null !== $row['installments'] ? (int) $row['installments'] : null,
			'card_brand'      => $row['card_brand'] ?: null,
			'card_last4'      => $row['card_last4'] ?: null,
			'live_mode'       => (bool) $row['live_mode'],
			'expires_at'      => OrderBridge::iso( $row['expires_at'] ?? null ),
			'paid_at'         => OrderBridge::iso( $row['paid_at'] ?? null ),
			'created_at'      => OrderBridge::iso( $row['created_at'] ?? null ),
		);
	}
}
