<?php
/**
 * Contas de cor da loja (contraste legível sobre a cor da marca).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

defined( 'ABSPATH' ) || exit;

final class Color {

	/** "#abc" / "#AABBCC" válido → "#aabbcc"; outra coisa → $fallback. */
	public static function hex( ?string $color, string $fallback = '#FF7E01' ): string {
		$color = strtolower( trim( (string) $color ) );
		if ( preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $color, $m ) ) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		if ( preg_match( '/^#[0-9a-f]{6}$/', $color ) ) {
			return $color;
		}
		return strtolower( $fallback );
	}

	/** @return array{0:int,1:int,2:int} */
	public static function rgb( string $hex ): array {
		$hex = ltrim( self::hex( $hex ), '#' );
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	/** Luminância relativa (WCAG). */
	public static function luminance( string $hex ): float {
		$out = array();
		foreach ( self::rgb( $hex ) as $c ) {
			$c     = $c / 255;
			$out[] = $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		}
		return 0.2126 * $out[0] + 0.7152 * $out[1] + 0.0722 * $out[2];
	}

	public static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/** Texto sobre a cor (botões): branco, ou quase preto em cores claras. */
	public static function readableOn( string $background ): string {
		// Branco como na loja do SaaS (o laranja padrão, #FF7E01, dá 2,55:1); quase
		// preto só nas cores claras (amarelo, verde-limão...), onde o branco some.
		return self::contrast( $background, '#ffffff' ) >= 2.5 ? '#ffffff' : '#1a1a1a';
	}

	/**
	 * A cor da marca escurecida até dar 4,5:1 sobre branco (preços e links).
	 * Com $ratio 3.0: o bastante para texto grande (24px, ou 19px em negrito),
	 * como os valores dos cupons, que assim ficam bem perto da cor da loja.
	 */
	public static function textOnWhite( string $color, float $ratio = 4.5 ): string {
		$hex = self::hex( $color );
		for ( $i = 0; $i < 20 && self::contrast( $hex, '#ffffff' ) < $ratio; $i++ ) {
			$hex = self::mix( $hex, '#000000', 0.1 );
		}
		return $hex;
	}

	/** Mistura $a com $b ($amount de $b). */
	public static function mix( string $a, string $b, float $amount ): string {
		$ca = self::rgb( $a );
		$cb = self::rgb( $b );
		$o  = '#';
		for ( $i = 0; $i < 3; $i++ ) {
			$o .= str_pad( dechex( (int) round( $ca[ $i ] * ( 1 - $amount ) + $cb[ $i ] * $amount ) ), 2, '0', STR_PAD_LEFT );
		}
		return $o;
	}
}
