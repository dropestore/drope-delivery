<?php
/**
 * Links de acompanhamento do plugin 2.2.1 (?hash=base64(ID do pedido)).
 *
 * O hash antigo é adivinhável: com ele o cliente vê só o número do pedido,
 * a data e a etapa atual. Nada de dado pessoal, itens ou endereço, e o token
 * novo nunca é mostrado. Quem traduz o hash é o importador do 2.2.1, pelo
 * filtro:
 *
 *   apply_filters( 'drope_delivery_tracking_legacy_hash', null, string $hash ): ?string  // token novo ou null
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Support\Date;
use DropeDelivery\Support\RateLimiter;
use DropeDelivery\Support\Str;

defined( 'ABSPATH' ) || exit;

final class Legacy {

	/** Consultas por minuto por IP (o hash antigo é sequencial). */
	private const LOOKUPS_PER_MINUTE = 20;

	/**
	 * @return array{found:bool, limited?:bool, number?:int, status?:string, color?:string, created_at?:?string, cancelled?:bool, done?:bool}
	 */
	public static function status( string $hash ): array {
		if ( ! RateLimiter::hit( 'storefront:legacy:' . RateLimiter::ip(), self::LOOKUPS_PER_MINUTE, MINUTE_IN_SECONDS ) ) {
			return array(
				'found'   => false,
				'limited' => true,
			);
		}

		/**
		 * Link antigo de acompanhamento (2.2.1): hash → token do pedido novo.
		 *
		 * @param string|null $token
		 * @param string      $hash
		 */
		$token = apply_filters( 'drope_delivery_tracking_legacy_hash', null, $hash );
		if ( ! is_string( $token ) || ! Str::isUuid( $token ) ) {
			return array( 'found' => false );
		}

		$orders = '\DropeDelivery\Orders\Orders';
		$row    = class_exists( $orders ) ? $orders::findByToken( strtolower( $token ) ) : null;
		if ( ! is_array( $row ) ) {
			return array( 'found' => false );
		}

		$status = null;
		if ( class_exists( '\DropeDelivery\Orders\Statuses' ) ) {
			$status = \DropeDelivery\Orders\Statuses::find( (int) ( $row['status_id'] ?? 0 ) );
		}
		$cancelled = $orders::isCancelled( $row );

		return array(
			'found'      => true,
			'number'     => (int) ( $row['order_number'] ?? 0 ),
			'status'     => (string) ( $status['name'] ?? '' ),
			'color'      => Color::hex( (string) ( $status['color'] ?? '' ), '#6b7280' ),
			'created_at' => Date::iso( $row['created_at'] ?? null ),
			'cancelled'  => $cancelled,
			'done'       => ! $cancelled && ! empty( $status['is_terminal'] ),
		);
	}
}
