<?php
/**
 * Itens enviados pelas telas do painel (PDV, "Adicionar item"): confere o
 * formato e devolve só o que o motor usa. Preços enviados são ignorados (o
 * motor calcula tudo pelo banco); aqui só entram ids e quantidades.
 *
 *   items[]: { product_id, quantity, options[]: { option_id, quantity }, observation }
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders\Controllers;

use DropeDelivery\Orders\Placement;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class CartInput {

	/** Opções (adicionais) por item. */
	public const MAX_OPTIONS = 50;

	/**
	 * @param mixed $raw
	 * @return list<array{product_id:int, quantity:int, options:list<array{option_id:int, quantity:int}>, observation:?string}>
	 * @throws ValidationException
	 */
	public static function items( $raw ): array {
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			throw ValidationException::with( 'items', 'Adicione pelo menos um item.' );
		}
		if ( count( $raw ) > Placement::MAX_ITEMS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( 'items', sprintf( 'Use no máximo %d itens por pedido.', Placement::MAX_ITEMS ) );
		}

		$out = array();
		foreach ( array_values( $raw ) as $i => $item ) {
			if ( ! is_array( $item ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw ValidationException::with( "items.{$i}", 'Item inválido. Tire o item e coloque de novo.' );
			}
			$productId = self::int( $item['product_id'] ?? null );
			if ( $productId < 1 ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw ValidationException::with( "items.{$i}.product_id", 'Produto inválido. Tire o item e coloque de novo.' );
			}
			$quantity = self::int( $item['quantity'] ?? null );
			if ( $quantity < 1 || $quantity > Placement::MAX_QUANTITY ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw ValidationException::with( "items.{$i}.quantity", sprintf( 'Quantidade inválida: use de 1 a %d.', Placement::MAX_QUANTITY ) );
			}
			$note = $item['observation'] ?? $item['observations'] ?? null;
			$note = is_scalar( $note ) ? mb_substr( trim( sanitize_textarea_field( (string) $note ) ), 0, 255 ) : '';

			$out[] = array(
				'product_id'  => $productId,
				'quantity'    => $quantity,
				'options'     => self::options( $item['options'] ?? null, "items.{$i}.options" ),
				'observation' => '' !== $note ? $note : null,
			);
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return list<array{option_id:int, quantity:int}>
	 * @throws ValidationException
	 */
	public static function options( $raw, string $field ): array {
		if ( null === $raw || '' === $raw || array() === $raw ) {
			return array();
		}
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_OPTIONS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, 'Adicionais inválidos. Escolha de novo.' );
		}

		$out = array();
		foreach ( array_values( $raw ) as $j => $option ) {
			if ( ! is_array( $option ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw ValidationException::with( "{$field}.{$j}", 'Adicional inválido. Escolha de novo.' );
			}
			$id = self::int( $option['option_id'] ?? null );
			if ( $id < 1 ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw ValidationException::with( "{$field}.{$j}.option_id", 'Adicional inválido. Escolha de novo.' );
			}
			$qty = isset( $option['quantity'] ) && '' !== $option['quantity'] ? self::int( $option['quantity'] ) : 1;
			if ( $qty < 1 || $qty > Placement::MAX_OPTION_QTY ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw ValidationException::with( "{$field}.{$j}.quantity", sprintf( 'Quantidade do adicional inválida: use de 1 a %d.', Placement::MAX_OPTION_QTY ) );
			}
			$out[] = array(
				'option_id' => $id,
				'quantity'  => $qty,
			);
		}
		return $out;
	}

	/** Inteiro positivo de um valor do JSON (-1 = inválido). */
	private static function int( $value ): int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^\d{1,9}$/', trim( $value ) ) ) {
			return (int) trim( $value );
		}
		if ( is_float( $value ) && floor( $value ) === $value && abs( $value ) < 1e9 ) {
			return (int) $value;
		}
		return -1;
	}
}
