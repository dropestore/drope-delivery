<?php
/**
 * Utilidades de texto.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

final class Str {

	private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

	/** Texto aleatório criptograficamente seguro (base62). */
	public static function random( int $length = 32 ): string {
		$out = '';
		$max = strlen( self::ALPHABET ) - 1;
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= self::ALPHABET[ random_int( 0, $max ) ];
		}
		return $out;
	}

	/** Código curto legível (sem 0/O/1/I), para cupons e comandas. */
	public static function code( int $length = 8 ): string {
		$alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
		$out      = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
		}
		return $out;
	}

	public static function uuid(): string {
		return wp_generate_uuid4();
	}

	public static function isUuid( ?string $value ): bool {
		return is_string( $value ) && (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value );
	}

	/** "Pão de Queijo" → "pao-de-queijo". */
	public static function slug( string $text ): string {
		// Sem acento e sem emoji/símbolo (o WordPress os viraria "%f0%9f...").
		$text = preg_replace( '/[^A-Za-z0-9\s_-]+/', ' ', remove_accents( $text ) );
		return trim( sanitize_title( (string) $text ), '-' );
	}

	/** Minúsculas e sem acento (para busca). */
	public static function normalize( string $text ): string {
		return mb_strtolower( remove_accents( $text ) );
	}

	public static function limit( string $text, int $limit, string $end = '…' ): string {
		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, $limit ) ) . $end;
	}

	/** Texto de uma linha só, sem tags e espaços repetidos. */
	public static function clean( $text, int $limit = 255 ): string {
		$text = sanitize_text_field( (string) $text );
		return mb_substr( $text, 0, $limit );
	}

	/** Texto de várias linhas, sem tags. */
	public static function cleanMultiline( $text, int $limit = 2000 ): string {
		$text = sanitize_textarea_field( (string) $text );
		return mb_substr( $text, 0, $limit );
	}

	/** Primeiro nome (para mensagens). */
	public static function firstName( string $name ): string {
		$name = trim( $name );
		if ( '' === $name ) {
			return '';
		}
		$parts = preg_split( '/\s+/', $name );
		return (string) ( $parts[0] ?? $name );
	}

	/** Só dígitos. */
	public static function digits( $value ): string {
		return (string) preg_replace( '/\D+/', '', (string) $value );
	}
}
