<?php
/**
 * Chave Pix da loja (Pix na entrega / Pix manual): confere e deixa no formato
 * que o Pix usa.
 *
 *   cpf    → 11 dígitos (com dígito verificador certo)
 *   cnpj   → 14 caracteres (numérico ou alfanumérico, com dígitos verificadores)
 *   email  → minúsculo
 *   phone  → +55DDDNÚMERO
 *   random → chave aleatória (UUID) em minúsculo
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Store;

use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class PixKey {

	public const TYPES = array( 'cpf', 'cnpj', 'email', 'phone', 'random' );

	public const LABELS = array(
		'cpf'    => 'CPF',
		'cnpj'   => 'CNPJ',
		'email'  => 'E-mail',
		'phone'  => 'Telefone',
		'random' => 'Chave aleatória',
	);

	/**
	 * Chave limpa no formato do Pix.
	 *
	 * @throws \InvalidArgumentException com a mensagem para o lojista.
	 */
	public static function normalize( string $type, string $key ): string {
		$key = trim( $key );

		switch ( $type ) {
			case 'cpf':
				$digits = (string) preg_replace( '/\D+/', '', $key );
				if ( ! self::validCpf( $digits ) ) {
					throw new \InvalidArgumentException( 'CPF inválido. Confira os números.' );
				}
				return $digits;

			case 'cnpj':
				$cnpj = strtoupper( (string) preg_replace( '/[\s.\/\-]+/', '', $key ) );
				if ( ! self::validCnpj( $cnpj ) ) {
					throw new \InvalidArgumentException( 'CNPJ inválido. Confira os números.' );
				}
				return $cnpj;

			case 'email':
				$email = strtolower( $key );
				if ( strlen( $email ) > 77 || ! is_email( $email ) ) {
					throw new \InvalidArgumentException( 'E-mail inválido.' );
				}
				return $email;

			case 'phone':
				$number = Phone::normalize( $key );
				if ( ! str_starts_with( $number, '55' ) || ! Phone::isValid( $number ) ) {
					throw new \InvalidArgumentException( 'Telefone inválido. Use DDD + número, como está no seu banco.' );
				}
				return '+' . $number;

			case 'random':
				$uuid = strtolower( $key );
				if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid ) ) {
					throw new \InvalidArgumentException( 'Chave aleatória inválida. Copie a chave do app do seu banco (ex.: 123e4567-e89b-12d3-a456-426614174000).' );
				}
				return $uuid;
		}

		throw new \InvalidArgumentException( 'Escolha o tipo da chave.' );
	}

	public static function isValid( string $type, string $key ): bool {
		try {
			self::normalize( $type, $key );
			return true;
		} catch ( \InvalidArgumentException $e ) {
			return false;
		}
	}

	private static function validCpf( string $cpf ): bool {
		if ( 11 !== strlen( $cpf ) || preg_match( '/^(\d)\1{10}$/', $cpf ) ) {
			return false;
		}
		for ( $t = 9; $t < 11; $t++ ) {
			$sum = 0;
			for ( $i = 0; $i < $t; $i++ ) {
				$sum += (int) $cpf[ $i ] * ( ( $t + 1 ) - $i );
			}
			$digit = ( ( 10 * $sum ) % 11 ) % 10;
			if ( (int) $cpf[ $t ] !== $digit ) {
				return false;
			}
		}
		return true;
	}

	/** CNPJ numérico ou alfanumérico (Receita Federal, a partir de julho de 2026). */
	private static function validCnpj( string $cnpj ): bool {
		if ( ! preg_match( '/^[A-Z0-9]{12}\d{2}$/', $cnpj ) || preg_match( '/^(.)\1{13}$/', $cnpj ) ) {
			return false;
		}
		// Cada caractere vale o código ASCII menos 48 ("0" = 0 ... "9" = 9, "A" = 17...).
		$values = array_map( static fn ( string $c ) => ord( $c ) - 48, str_split( $cnpj ) );
		foreach ( array( 12, 13 ) as $position ) {
			$weights = 12 === $position ? array( 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 ) : array( 6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 );
			$sum     = 0;
			foreach ( $weights as $i => $weight ) {
				$sum += $values[ $i ] * $weight;
			}
			$rest  = $sum % 11;
			$digit = $rest < 2 ? 0 : 11 - $rest;
			if ( $values[ $position ] !== $digit ) {
				return false;
			}
		}
		return true;
	}
}
