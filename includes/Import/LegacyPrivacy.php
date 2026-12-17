<?php
/**
 * Dados pessoais que o 2.x deixou no site (LGPD). O importador só lê os dados
 * antigos, nunca os apaga: sem isto, quem pediu para apagar os dados
 * continuaria nos pedidos antigos (posts) e na tabela de clientes do 2.x, e
 * uma importação nova traria a pessoa de volta.
 *
 * Como nos pedidos do 3.0, o pedido antigo fica (itens, valores, datas e forma
 * de pagamento) e perde nome, telefone, endereço e observações.
 *
 * Registrado por Customers\Privacy::handlers() quando há dados do 2.x.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Customers\Privacy;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class LegacyPrivacy {

	public const ID = 'drope-delivery-2x';

	private const PER_PAGE = 50;

	/** Metas do pedido antigo com o telefone. */
	private const PHONE_KEYS = array( 'customer_phone', 'order_customer_phone' );

	/** Metas do pedido antigo com dado pessoal (o nome vira "Cliente removido"). */
	private const PERSONAL_KEYS = array( 'customer_phone', 'order_customer_phone', 'order_address', 'order_address_number', 'order_address_comp', 'order_neighborhood', 'order_zipcode', 'order_notes' );

	public static function found(): bool {
		return Source::found();
	}

	public static function handler(): array {
		return array(
			'name'   => 'DROPE Delivery 2.x (dados antigos)',
			'export' => array( self::class, 'export' ),
			'erase'  => array( self::class, 'erase' ),
			'count'  => array( self::class, 'count' ),
		);
	}

	public static function count( array $subject ): int {
		return count( self::orders( $subject ) ) + count( self::customers( $subject ) );
	}

	public static function export( array $subject, int $page ): array {
		$ids   = self::orders( $subject );
		$items = array();
		foreach ( array_slice( $ids, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $id ) {
			$meta    = static fn ( string $key ): string => is_scalar( $value = get_post_meta( $id, $key, true ) ) ? (string) $value : '';
			$address = array_filter( array_map( $meta, array( 'order_address', 'order_address_number', 'order_address_comp', 'order_neighborhood', 'order_zipcode' ) ) );
			$items[] = Privacy::item(
				'drope-delivery-2x-orders',
				'Pedidos do DROPE Delivery 2.x',
				'drope-delivery-2x-order-' . $id,
				array(
					'Pedido'      => '#' . $id,
					'Data'        => $meta( 'order_date' ),
					'Nome'        => $meta( 'order_customer_name' ),
					'Telefone'    => $meta( 'customer_phone' ),
					'Endereço'    => implode( ', ', $address ),
					'Observações' => $meta( 'order_notes' ),
					'Total'       => $meta( 'order_total' ),
				),
				'Pedidos feitos na versão antiga do plugin.'
			);
		}
		if ( 1 === $page ) {
			foreach ( self::customers( $subject ) as $id => $row ) {
				$items[] = Privacy::item(
					'drope-delivery-2x-customers',
					'Clientes do DROPE Delivery 2.x',
					'drope-delivery-2x-customer-' . $id,
					array(
						'Nome'     => $row['name'],
						'Telefone' => $row['phone'],
					)
				);
			}
		}
		return Privacy::exported( $items, count( $ids ) <= $page * self::PER_PAGE );
	}

	/** Cada chamada pega os próximos pedidos que ainda têm o telefone. */
	public static function erase( array $subject, int $page ): array {
		global $wpdb;

		$all   = self::orders( $subject );
		$batch = array_slice( $all, 0, self::PER_PAGE );
		if ( ! empty( $batch ) ) {
			$ids  = implode( ',', $batch ); // inteiros.
			$keys = implode( ', ', array_fill( 0, count( self::PERSONAL_KEYS ), '%s' ) );
			foreach ( $batch as $id ) {
				self::cleanItems( $id );
			}
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id IN ({$ids}) AND meta_key = 'order_customer_name'", Privacy::REMOVED_NAME ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids são inteiros.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = '' WHERE post_id IN ({$ids}) AND meta_key IN ({$keys})", self::PERSONAL_KEYS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $ids são inteiros; $keys são "%s".
			foreach ( $batch as $id ) {
				clean_post_cache( $id );
			}
		}

		$customers = array();
		if ( count( $all ) <= self::PER_PAGE ) {
			$customers = array_keys( self::customers( $subject ) );
			$table     = Source::customersTable();
			if ( ! empty( $customers ) && null !== $table ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_map( 'intval', $customers ) ) . ')', $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids inteiros.
			}
		}
		return Privacy::erased( count( $batch ) + count( $customers ), 0, array(), count( $all ) <= self::PER_PAGE );
	}

	// ── Busca ───────────────────────────────────────────────────────────────

	/** @return int[] pedidos antigos (também os da lixeira) com um telefone do cliente */
	private static function orders( array $subject ): array {
		global $wpdb;

		$pattern = self::pattern( $subject );
		if ( '' === $pattern ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE p.post_type = %s AND m.meta_key IN (%s, %s) AND m.meta_value REGEXP %s
				ORDER BY m.post_id",
				Source::ORDER,
				self::PHONE_KEYS[0],
				self::PHONE_KEYS[1],
				$pattern
			),
			ARRAY_A
		);
		$ids = array();
		foreach ( (array) $rows as $row ) {
			if ( in_array( Phone::key( (string) $row['meta_value'] ), $subject['phone_keys'], true ) ) {
				$ids[ (int) $row['post_id'] ] = (int) $row['post_id'];
			}
		}
		return array_values( $ids );
	}

	/** @return array<int, array{name: string, phone: string}> */
	private static function customers( array $subject ): array {
		global $wpdb;

		$table   = Source::customersTable();
		$pattern = self::pattern( $subject );
		if ( null === $table || '' === $pattern ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, phone FROM %i WHERE phone REGEXP %s', $table, $pattern ), ARRAY_A ) as $row ) {
			if ( in_array( Phone::key( (string) $row['phone'] ), $subject['phone_keys'], true ) ) {
				$out[ (int) $row['id'] ] = array(
					'name'  => (string) $row['name'],
					'phone' => (string) $row['phone'],
				);
			}
		}
		return $out;
	}

	/** Os 8 últimos dígitos, com ou sem máscara: só para achar; quem decide é a chave do telefone. */
	private static function pattern( array $subject ): string {
		$out = array();
		foreach ( (array) $subject['phone_keys'] as $key ) {
			if ( strlen( (string) $key ) >= 8 ) {
				$out[] = implode( '[^0-9]{0,3}', str_split( substr( (string) $key, -8 ) ) );
			}
		}
		return implode( '|', $out );
	}

	/** Observações dos itens do pedido antigo. */
	private static function cleanItems( int $postId ): void {
		$items = get_post_meta( $postId, 'myd_order_items', true );
		if ( ! is_array( $items ) ) {
			return;
		}
		$clean = $items;
		foreach ( $clean as $i => $item ) {
			foreach ( array( 'product_note', 'order_item_note' ) as $key ) {
				if ( is_array( $item ) && ! empty( $item[ $key ] ) ) {
					$clean[ $i ][ $key ] = '';
				}
			}
		}
		if ( $clean !== $items ) {
			update_post_meta( $postId, 'myd_order_items', wp_slash( $clean ) );
		}
	}
}
