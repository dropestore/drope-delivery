<?php
/**
 * Utilidades de array.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

final class Arr {

	/** Lê "a.b.c" de um array aninhado. */
	public static function get( $array, string $key, $default = null ) {
		if ( ! is_array( $array ) ) {
			return $default;
		}
		if ( array_key_exists( $key, $array ) ) {
			return $array[ $key ];
		}
		foreach ( explode( '.', $key ) as $segment ) {
			if ( ! is_array( $array ) || ! array_key_exists( $segment, $array ) ) {
				return $default;
			}
			$array = $array[ $segment ];
		}
		return $array;
	}

	public static function only( array $array, array $keys ): array {
		return array_intersect_key( $array, array_flip( $keys ) );
	}

	public static function except( array $array, array $keys ): array {
		return array_diff_key( $array, array_flip( $keys ) );
	}

	/** Lista de ids inteiros positivos, sem repetição. */
	public static function ids( $value ): array {
		if ( ! is_array( $value ) ) {
			$value = '' === (string) $value ? array() : explode( ',', (string) $value );
		}
		$ids = array_map( 'intval', $value );
		return array_values( array_unique( array_filter( $ids, static fn( int $id ) => $id > 0 ) ) );
	}

	/** Agrupa linhas por uma coluna. */
	public static function groupBy( array $rows, string $key ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[ $row[ $key ] ?? '' ][] = $row;
		}
		return $out;
	}

	/** Indexa linhas por uma coluna. */
	public static function keyBy( array $rows, string $key ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[ $row[ $key ] ] = $row;
		}
		return $out;
	}

	/**
	 * Lista (chaves 0..n-1, em ordem)? Mesmo resultado do array_is_list do PHP 8.1, escrito
	 * aqui porque o Plugin Check cobra o WordPress 6.5 (que traz o array_is_list para PHP antigo).
	 */
	public static function isList( $value ): bool {
		return is_array( $value ) && array_values( $value ) === $value;
	}
}
