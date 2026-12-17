<?php
/**
 * Telefones: guardados só com dígitos e o código do país (5511999998888),
 * celular sempre com o 9. Chave de comparação: Phone::key() (últimos 11 dígitos).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

final class Phone {

	/**
	 * Normaliza para dígitos com DDI. Número brasileiro sem DDI ganha o 55.
	 * "(11) 99999-8888" → "5511999998888" | "+351 912 345 678" → "351912345678".
	 */
	public static function normalize( ?string $phone, string $defaultCountry = '55' ): string {
		$raw    = trim( (string) $phone );
		$digits = preg_replace( '/\D+/', '', $raw );

		if ( '' === $digits ) {
			return '';
		}

		// Começou com + ou 00: já tem DDI.
		if ( str_starts_with( $raw, '+' ) || str_starts_with( $digits, '00' ) ) {
			$digits = str_starts_with( $raw, '+' ) ? $digits : substr( $digits, 2 );
			if ( str_starts_with( $digits, '55' ) && in_array( strlen( $digits ), array( 12, 13 ), true ) ) {
				return '55' . self::withMobileNine( substr( $digits, 2 ) );
			}
			return $digits;
		}

		// Zero de operadora/trunk (011...): tira.
		$digits = ltrim( $digits, '0' );

		// Brasil: DDD + 8 ou 9 dígitos = 10 ou 11 dígitos.
		if ( '55' === $defaultCountry && in_array( strlen( $digits ), array( 10, 11 ), true ) ) {
			return '55' . self::withMobileNine( $digits );
		}

		// Já veio com o 55 na frente (12 ou 13 dígitos).
		if ( '55' === $defaultCountry && str_starts_with( $digits, '55' ) && in_array( strlen( $digits ), array( 12, 13 ), true ) ) {
			return '55' . self::withMobileNine( substr( $digits, 2 ) );
		}

		return $digits;
	}

	/**
	 * Chave do cliente: os últimos 11 dígitos do número normalizado (colunas
	 * phone_key e customer_phone_key). Use SEMPRE esta função para comparar.
	 */
	public static function key( ?string $phone ): string {
		$n = self::normalize( $phone );
		return '' === $n ? '' : substr( $n, -11 );
	}

	/**
	 * Celular brasileiro antigo, sem o 9 (DDD + 8 dígitos começando de 6 a 9):
	 * recoloca o 9, como o WhatsApp às vezes manda. Nunca tira um 9 que já veio.
	 */
	private static function withMobileNine( string $local ): string {
		if ( 10 === strlen( $local ) && in_array( $local[2], array( '6', '7', '8', '9' ), true ) ) {
			return substr( $local, 0, 2 ) . '9' . substr( $local, 2 );
		}
		return $local;
	}

	/** Parece um telefone do Brasil (fixo com DDD ou celular com o 9)? */
	public static function looksLikeBr( ?string $phone ): bool {
		$n = self::normalize( $phone );
		if ( ! str_starts_with( $n, '55' ) ) {
			return false;
		}
		$local = substr( $n, 2 );
		return ( 10 === strlen( $local ) && in_array( $local[2], array( '2', '3', '4', '5' ), true ) )
			|| ( 11 === strlen( $local ) && '9' === $local[2] );
	}

	public static function isValid( ?string $phone ): bool {
		$n = self::normalize( $phone );
		if ( str_starts_with( $n, '55' ) ) {
			return (bool) preg_match( '/^55[1-9]{2}9?\d{8}$/', $n );
		}
		return strlen( $n ) >= 8 && strlen( $n ) <= 15;
	}

	/** "5511999998888" → "(11) 99999-8888". */
	public static function format( ?string $phone ): string {
		$n = self::normalize( $phone );
		if ( str_starts_with( $n, '55' ) && strlen( $n ) >= 12 ) {
			$local = substr( $n, 2 );
			$ddd   = substr( $local, 0, 2 );
			$num   = substr( $local, 2 );
			if ( 9 === strlen( $num ) ) {
				return sprintf( '(%s) %s-%s', $ddd, substr( $num, 0, 5 ), substr( $num, 5 ) );
			}
			return sprintf( '(%s) %s-%s', $ddd, substr( $num, 0, 4 ), substr( $num, 4 ) );
		}
		return '' !== $n ? '+' . $n : '';
	}

	/** Link do WhatsApp com mensagem opcional. */
	public static function whatsappLink( ?string $phone, string $message = '' ): string {
		$n   = self::normalize( $phone );
		$url = 'https://wa.me/' . $n;
		if ( '' !== $message ) {
			$url .= '?text=' . rawurlencode( $message );
		}
		return $url;
	}

	/** Últimos 4 dígitos (para mostrar sem expor o número todo). */
	public static function mask( ?string $phone ): string {
		$n = self::normalize( $phone );
		return strlen( $n ) >= 4 ? '••••' . substr( $n, -4 ) : '';
	}
}
