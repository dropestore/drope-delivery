<?php
/**
 * O pedido no formato que as mensagens usam.
 *
 * Lê pelo contrato do motor de pedidos (Orders\Orders::find + format). Se o
 * motor ainda não estiver carregado (extensão antiga, testes), lê direto das
 * tabelas. Os dados sempre vêm do banco na hora do envio: o pedido pode ter
 * sido cancelado ou pago depois do aviso entrar na fila.
 *
 * Formato normalizado:
 *   id, number, token, type (delivery|pickup|dine_in), source, created_at (UTC),
 *   paid_at (UTC|null), customer_name, customer_phone, subtotal, delivery_fee,
 *   discount, total (centavos), payment_method, payment_status,
 *   payment_expires_at, observations, items: list<{name, quantity, extras:
 *   list<{name, quantity}>, observations}>, status: {id, name, slug,
 *   is_default, is_terminal, is_cancellation}|null, scheduled_for (UTC|null),
 *   estimated_minutes, address (array|null), tracking_url, cancelled, gone.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Database\DB;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class OrderData {

	/** Pedido normalizado, lido do banco agora. Null se não existe. */
	public static function load( int $orderId ): ?array {
		if ( $orderId <= 0 ) {
			return null;
		}

		if ( class_exists( '\DropeDelivery\Orders\Orders' ) && method_exists( '\DropeDelivery\Orders\Orders', 'find' ) ) {
			$row = \DropeDelivery\Orders\Orders::find( $orderId );
			if ( ! is_array( $row ) ) {
				return null;
			}
			$formatted = \DropeDelivery\Orders\Orders::format( $row, true );
			return self::normalize( is_array( $formatted ) ? $formatted : array(), $row );
		}

		return self::fromTables( $orderId );
	}

	/**
	 * Normaliza o pedido formatado (contrato) com a linha crua como reserva.
	 *
	 * @param array $o   pedido formatado (Orders::format) ou o array do gancho
	 * @param array $row linha crua da tabela (opcional)
	 */
	public static function normalize( array $o, array $row = array() ): array {
		$pick = static function ( array $keys, $default = null ) use ( $o, $row ) {
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $o ) && null !== $o[ $key ] && '' !== $o[ $key ] ) {
					return $o[ $key ];
				}
			}
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $row ) && null !== $row[ $key ] && '' !== $row[ $key ] ) {
					return $row[ $key ];
				}
			}
			return $default;
		};

		$customer = is_array( $o['customer'] ?? null ) ? $o['customer'] : array();
		$status   = self::status( is_array( $o['status'] ?? null ) ? $o['status'] : array(), (int) $pick( array( 'status_id' ), 0 ) );

		// "items" do motor traz is_extra_fee (taxas extras não entram na lista de itens).
		$items = array();
		if ( ! empty( $o['items'] ) && is_array( $o['items'] ) ) {
			$items = $o['items'];
		} elseif ( ! empty( $o['items_snapshot'] ) && is_array( $o['items_snapshot'] ) ) {
			$items = $o['items_snapshot'];
		}

		$address = $pick( array( 'address_snapshot', 'address' ) );
		if ( is_string( $address ) ) {
			$address = DB::json( $address, null );
		}

		$cancelled = ( $status && ! empty( $status['is_cancellation'] ) ) || ! empty( $pick( array( 'cancelled_at' ) ) );
		$gone      = ! empty( $pick( array( 'deleted_at' ) ) ) || ! empty( $pick( array( 'merged_into_id' ) ) );

		return array(
			'id'                 => (int) $pick( array( 'id' ), 0 ),
			'number'             => (string) $pick( array( 'order_number', 'number' ), '' ),
			'token'              => (string) $pick( array( 'order_token', 'token' ), '' ),
			'type'               => (string) $pick( array( 'order_type', 'type' ), 'delivery' ),
			'source'             => (string) $pick( array( 'source', 'channel' ), 'online' ),
			'created_at'         => self::utc( $pick( array( 'created_at' ) ) ),
			'paid_at'            => self::utc( $pick( array( 'paid_at' ) ) ),
			'customer_name'      => trim( (string) ( $pick( array( 'customer_name' ) ) ?? ( $customer['name'] ?? '' ) ) ),
			'customer_phone'     => trim( (string) ( $pick( array( 'customer_phone' ) ) ?? ( $customer['phone'] ?? '' ) ) ),
			'subtotal'           => (int) $pick( array( 'subtotal' ), 0 ),
			'delivery_fee'       => (int) $pick( array( 'delivery_fee' ), 0 ),
			'discount'           => (int) $pick( array( 'discount' ), 0 ),
			'total'              => (int) $pick( array( 'total' ), 0 ),
			'payment_method'     => (string) $pick( array( 'payment_method' ), '' ),
			'payment_status'     => (string) $pick( array( 'payment_status' ), '' ),
			'payment_expires_at' => self::utc( $pick( array( 'payment_expires_at' ) ) ),
			'observations'       => trim( (string) $pick( array( 'observations', 'notes' ), '' ) ),
			'items'              => self::items( $items ),
			'status'             => $status,
			'scheduled_for'      => self::utc( $pick( array( 'scheduled_for' ) ) ),
			'estimated_minutes'  => null !== $pick( array( 'estimated_delivery_minutes' ) ) ? (int) $pick( array( 'estimated_delivery_minutes' ) ) : null,
			'address'            => is_array( $address ) ? $address : null,
			'tracking_url'       => (string) $pick( array( 'tracking_url' ), '' ),
			'cancelled'          => $cancelled,
			'gone'               => $gone,
		);
	}

	/**
	 * Ainda esperando o pagamento online (Pix do gateway, cartão)? A regra do
	 * SaaS: pagamento "pending" com prazo. Os avisos esperam o "pago".
	 */
	public static function awaitingOnlinePayment( array $order ): bool {
		$status = strtolower( (string) ( $order['payment_status'] ?? '' ) );
		return in_array( $status, array( 'pending', 'awaiting', 'waiting', 'processing', 'in_process' ), true )
			&& ! empty( $order['payment_expires_at'] );
	}

	/** Pedido de exemplo (pré-visualização e mensagem de teste). */
	public static function sample(): array {
		$now = gmdate( 'Y-m-d H:i:s' );
		return array(
			'id'                 => 0,
			'number'             => '1234',
			'token'              => 'exemplo',
			'type'               => 'delivery',
			'source'             => 'online',
			'created_at'         => $now,
			'paid_at'            => null,
			'customer_name'      => 'Maria Silva',
			'customer_phone'     => '5582999990000',
			'subtotal'           => 5480,
			'delivery_fee'       => 600,
			'discount'           => 0,
			'total'              => 6080,
			'payment_method'     => 'pix',
			'payment_status'     => 'paid',
			'payment_expires_at' => null,
			'observations'       => '',
			'items'              => array(
				array(
					'name'         => 'X-Tudo',
					'quantity'     => 2,
					'extras'       => array(
						array(
							'name'     => 'Bacon extra',
							'quantity' => 1,
						),
					),
					'observations' => 'Sem cebola',
				),
				array(
					'name'         => 'Coca-Cola 2 L',
					'quantity'     => 1,
					'extras'       => array(),
					'observations' => '',
				),
			),
			'status'             => array(
				'id'              => 0,
				'name'            => 'Novo',
				'slug'            => 'novo',
				'is_default'      => true,
				'is_terminal'     => false,
				'is_cancellation' => false,
			),
			'scheduled_for'      => null,
			'estimated_minutes'  => null,
			'address'            => null,
			'tracking_url'       => '',
			'cancelled'          => false,
			'gone'               => false,
		);
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/** Sem o motor: lê as tabelas (mesmos nomes de coluna do Schema). */
	private static function fromTables( int $orderId ): ?array {
		$row = DB::query( 'orders' )->where( 'id', $orderId )->first();
		if ( ! $row ) {
			return null;
		}

		$items = DB::query( 'order_items' )
			->where( 'order_id', $orderId )
			->orderBy( 'id' )
			->get();

		$statusRow = DB::query( 'order_statuses' )->where( 'id', (int) $row['status_id'] )->first();

		$o = array(
			'status'         => $statusRow ? $statusRow : array(),
			'items_snapshot' => array_map(
				static fn ( array $i ): array => array(
					'product_name'    => $i['product_name'],
					'quantity'        => (int) $i['quantity'],
					'extras_snapshot' => DB::json( $i['extras'] ?? '', array() ),
					'observations'    => $i['observations'] ?? '',
					'is_extra_fee'    => ! empty( $i['is_extra_fee'] ),
				),
				$items
			),
		);

		return self::normalize( $o, $row );
	}

	private static function status( array $status, int $statusId ): ?array {
		if ( empty( $status ) && $statusId > 0 ) {
			$status = DB::query( 'order_statuses' )->where( 'id', $statusId )->first() ?? array();
		}
		if ( empty( $status ) ) {
			return null;
		}
		return array(
			'id'              => (int) ( $status['id'] ?? 0 ),
			'name'            => (string) ( $status['name'] ?? '' ),
			'slug'            => (string) ( $status['slug'] ?? '' ),
			'is_default'      => ! empty( $status['is_default'] ),
			'is_terminal'     => ! empty( $status['is_terminal'] ),
			'is_cancellation' => ! empty( $status['is_cancellation'] ),
		);
	}

	/** Itens: aceita items_snapshot do SaaS, items do formato do painel e extras em JSON. */
	private static function items( array $items ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['is_extra_fee'] ) ) {
				continue;
			}
			$name = trim( (string) ( $item['product_name'] ?? $item['name'] ?? ( is_array( $item['product'] ?? null ) ? ( $item['product']['name'] ?? '' ) : '' ) ) );
			if ( '' === $name ) {
				$name = 'Item';
			}

			$extrasRaw = $item['extras_snapshot'] ?? $item['extras'] ?? array();
			if ( is_string( $extrasRaw ) ) {
				$extrasRaw = DB::json( $extrasRaw, array() );
			}
			$extras = array();
			foreach ( self::flattenExtras( is_array( $extrasRaw ) ? $extrasRaw : array() ) as $extra ) {
				$extraName = trim( (string) ( $extra['name'] ?? $extra['option_name'] ?? '' ) );
				if ( '' === $extraName ) {
					continue;
				}
				$extras[] = array(
					'name'     => $extraName,
					'quantity' => max( 1, (int) ( $extra['quantity'] ?? $extra['qty'] ?? 1 ) ),
				);
			}

			$out[] = array(
				'name'         => $name,
				'quantity'     => max( 1, (int) ( $item['quantity'] ?? 1 ) ),
				'extras'       => $extras,
				'observations' => trim( (string) ( $item['observations'] ?? $item['notes'] ?? '' ) ),
			);
		}
		return $out;
	}

	/** Extras podem vir em grupos ({title, options: [...]}) ou numa lista simples. */
	private static function flattenExtras( array $extras ): array {
		$out = array();
		foreach ( $extras as $extra ) {
			if ( ! is_array( $extra ) ) {
				continue;
			}
			if ( isset( $extra['options'] ) && is_array( $extra['options'] ) ) {
				foreach ( $extra['options'] as $option ) {
					if ( is_array( $option ) ) {
						$out[] = $option;
					}
				}
				continue;
			}
			$out[] = $extra;
		}
		return $out;
	}

	/** Data em qualquer formato → "Y-m-d H:i:s" em UTC (ou null). */
	private static function utc( $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$value = (string) $value;
		// ISO com fuso (formato do painel) ou texto do banco (já UTC).
		if ( preg_match( '/T\d{2}:\d{2}/', $value ) ) {
			try {
				return ( new \DateTimeImmutable( $value ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			} catch ( \Exception $e ) {
				return null;
			}
		}
		return Date::fromDb( $value ) ? $value : null;
	}
}
