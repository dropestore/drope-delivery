<?php
/**
 * Dinheiro sempre em centavos (inteiros). Nada de float em conta de pedido.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

final class Money {

	/**
	 * Converte o que vier do formulário para centavos:
	 * 2590 (int) → 2590 | "25,90" → 2590 | "25.90" → 2590 | "1.234,56" → 123456 | 25.9 → 2590.
	 *
	 * Inteiros são tratados como centavos. Strings e floats como reais.
	 */
	public static function toCents( $value ): int {
		if ( null === $value || '' === $value ) {
			return 0;
		}
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_float( $value ) ) {
			return (int) round( $value * 100 );
		}

		$s = trim( (string) $value );
		$s = preg_replace( '/[^\d,.\-]/', '', $s );

		if ( '' === $s || '-' === $s ) {
			return 0;
		}

		$negative = str_starts_with( $s, '-' );
		$s        = ltrim( $s, '-' );

		$lastComma = strrpos( $s, ',' );
		$lastDot   = strrpos( $s, '.' );

		if ( false !== $lastComma && ( false === $lastDot || $lastComma > $lastDot ) ) {
			// Vírgula é o separador decimal (formato brasileiro).
			$s = str_replace( '.', '', $s );
			$s = str_replace( ',', '.', $s );
		} elseif ( false !== $lastDot && false !== $lastComma ) {
			// Ponto decimal com vírgula de milhar (1,234.56).
			$s = str_replace( ',', '', $s );
		} elseif ( false !== $lastDot && substr_count( $s, '.' ) > 1 ) {
			// 1.234.567 → milhar.
			$s = str_replace( '.', '', $s );
		}

		$cents = (int) round( ( (float) $s ) * 100 );

		return $negative ? -$cents : $cents;
	}

	/** Centavos → reais (float), só para exibir ou mandar a APIs que pedem decimal. */
	public static function toDecimal( int $cents ): float {
		return round( $cents / 100, 2 );
	}

	/** Centavos → "25.90" (string com ponto), para APIs de pagamento. */
	public static function toDecimalString( int $cents ): string {
		return number_format( $cents / 100, 2, '.', '' );
	}

	/** Centavos → "R$ 25,90". */
	public static function format( int $cents, bool $symbol = true ): string {
		$value = number_format( abs( $cents ) / 100, 2, ',', '.' );
		$sign  = $cents < 0 ? '-' : '';
		return $sign . ( $symbol ? 'R$ ' : '' ) . $value;
	}

	/** Porcentagem de um valor em centavos (arredondada). */
	public static function percent( int $cents, float $percent ): int {
		return (int) round( $cents * $percent / 100 );
	}
}
