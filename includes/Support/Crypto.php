<?php
/**
 * Segredos guardados cifrados (tokens de gateway, chaves de API) e assinaturas.
 *
 * A chave sai dos salts do wp-config.php: um dump do banco sozinho não abre
 * os tokens. Usa libsodium (padrão desde o PHP 7.2).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

final class Crypto {

	private const PREFIX = 'dd1:';

	private static function key( string $purpose = 'secrets' ): string {
		$material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' )
			. ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' )
			. ( defined( 'NONCE_SALT' ) ? NONCE_SALT : '' );

		if ( '' === $material ) {
			// Instalação sem salts (raríssimo): ao menos algo único do site.
			$material = (string) get_option( 'siteurl' ) . DB_NAME . DB_USER;
		}

		return hash_hmac( 'sha256', 'drope-delivery:' . $purpose, $material, true );
	}

	/** Cifra um texto. Vazio continua vazio. */
	public static function encrypt( ?string $plain ): string {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $plain; // sem sodium: guarda como veio (o WordPress já exige 7.4+ com sodium_compat).
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** Decifra; texto que não foi cifrado por nós volta como está. */
	public static function decrypt( ?string $value ): string {
		$value = (string) $value;
		if ( '' === $value || ! str_starts_with( $value, self::PREFIX ) ) {
			return $value;
		}
		$raw = base64_decode( substr( $value, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		return false === $plain ? '' : $plain;
	}

	/** Assinatura HMAC-SHA256 (hex) para links e arquivos públicos. */
	public static function sign( string $data, string $purpose = 'sign' ): string {
		return hash_hmac( 'sha256', $data, self::key( $purpose ) );
	}

	public static function verify( string $data, string $signature, string $purpose = 'sign' ): bool {
		return hash_equals( self::sign( $data, $purpose ), $signature );
	}

	/** Mostra só o fim de um segredo: "••••a1b2". */
	public static function mask( ?string $secret ): string {
		$secret = (string) $secret;
		if ( '' === $secret ) {
			return '';
		}
		return '••••' . substr( $secret, -4 );
	}
}
