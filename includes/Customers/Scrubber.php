<?php
/**
 * Tira o nome, o telefone e o e-mail de um cliente de textos que ficam
 * guardados (linha do tempo do pedido, histórico de etapas, registros do PRO
 * e das extensões) quando os dados dele são apagados (LGPD).
 *
 * Recebe o cliente como sai de Privacy::subject*(). API pública para o PRO e
 * as extensões: docs/extensoes.md §5.5.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers;

use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Scrubber {

	public const NAME  = '[nome apagado]';
	public const PHONE = '[telefone apagado]';
	public const EMAIL = '[e-mail apagado]';

	/** Campos de JSON que são dado pessoal por si: o valor sai inteiro. */
	public const KEYS = array( 'address', 'addresses', 'customer_name', 'customer_phone', 'customer_email', 'phone', 'phone_key', 'email', 'observations', 'notes', 'device_id', 'ip', 'user_agent', 'lat', 'lng' );

	/** Partículas de nome: sozinhas não identificam ninguém. */
	private const PARTICLES = array( 'das', 'dos', 'del', 'las', 'los', 'van', 'von' );

	/** "Nomes" que não são de ninguém (venda no balcão, mesa, pedido já anonimizado). */
	private const GENERIC = array( 'cliente', 'cliente removido', 'cliente removida', 'consumidor', 'consumidor final', 'balcão', 'balcao', 'sem nome' );

	/** @var array<string, array<string, string>> expressão => texto que entra, por cliente */
	private static array $rules = array();

	/**
	 * Texto sem o nome, o telefone (com ou sem máscara, 55 e DDD) e o e-mail.
	 *
	 * @param bool $parts tira também cada parte do nome ("Ana", "Souza"). Só em
	 *                    texto que é deste cliente: em outros, "Ana" é de outra pessoa.
	 */
	public static function text( ?string $text, array $subject, bool $parts = true ): string {
		$text = (string) $text;
		if ( '' === trim( $text ) ) {
			return $text;
		}
		$rules = self::rules( $subject, $parts );
		// "Maria da Silva" por partes: "[nome apagado] da [nome apagado]" vira uma marca só.
		$mark = preg_quote( self::NAME, '/' );

		$rules[ '/' . $mark . '(?:\s+(?:(?:da|de|do|das|dos|e)\s+)?' . $mark . ')+/u' ] = self::NAME;
		foreach ( $rules as $pattern => $mask ) {
			$clean = preg_replace( $pattern, $mask, $text );
			$text  = is_string( $clean ) ? $clean : $text;
		}
		return $text;
	}

	/**
	 * JSON guardado em coluna de texto: limpa cada valor e zera os campos que
	 * são dado pessoal por si ($keys). Texto que não é JSON passa por text().
	 *
	 * @param mixed $json
	 */
	public static function json( $json, array $subject, bool $parts = true, array $keys = self::KEYS ): ?string {
		if ( ! is_string( $json ) || '' === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return self::text( $json, $subject, $parts );
		}
		return (string) wp_json_encode( self::value( $data, $subject, $parts, $keys ) );
	}

	/**
	 * O mesmo para um valor já decodificado.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function value( $value, array $subject, bool $parts = true, array $keys = self::KEYS ) {
		if ( is_string( $value ) ) {
			return self::text( $value, $subject, $parts );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = is_string( $key ) && in_array( $key, $keys, true ) ? null : self::value( $item, $subject, $parts, $keys );
		}
		return $value;
	}

	/**
	 * Expressão para o REGEXP do banco achar linhas que citam o cliente: o
	 * telefone (com ou sem máscara), o e-mail e, com $names, o nome completo.
	 * Vazia = nada a procurar. Só acha; quem limpa é text()/json().
	 */
	public static function pattern( array $subject, bool $names = false ): string {
		$out = array();
		foreach ( self::numbers( $subject, false ) as $digits ) {
			$out[] = implode( '[^0-9]{0,3}', str_split( $digits ) );
		}
		$texts = (array) ( $subject['emails'] ?? array() );
		if ( $names ) {
			// Nome de uma palavra só acha gente demais.
			$texts = array_merge( $texts, array_filter( self::names( $subject ), static fn ( string $name ): bool => str_contains( $name, ' ' ) ) );
		}
		foreach ( $texts as $text ) {
			$out[] = self::literal( (string) $text );
			// Dentro de JSON, "Conceição" pode estar como "Concei\u00e7\u00e3o".
			$out[] = self::literal( trim( (string) wp_json_encode( (string) $text ), '"' ) );
		}
		return implode( '|', array_values( array_unique( array_filter( $out ) ) ) );
	}

	/** Nomes completos do cliente, do maior para o menor, sem os genéricos. */
	public static function names( array $subject ): array {
		$out = array();
		foreach ( (array) ( $subject['names'] ?? array() ) as $name ) {
			$name  = trim( (string) preg_replace( '/\s+/u', ' ', (string) $name ) );
			$lower = mb_strtolower( $name );
			if ( mb_strlen( $name ) < 3 || in_array( $lower, self::GENERIC, true ) || preg_match( '/^mesa\b/u', $lower ) ) {
				continue;
			}
			$out[ $lower ] = $name;
		}
		usort( $out, static fn ( string $a, string $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );
		return $out;
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/** @return array<string, string> */
	private static function rules( array $subject, bool $parts ): array {
		$id = md5( (string) wp_json_encode( array( $subject['phones'] ?? array(), $subject['emails'] ?? array(), $subject['names'] ?? array(), $parts ) ) );
		if ( isset( self::$rules[ $id ] ) ) {
			return self::$rules[ $id ];
		}

		$rules = array();
		foreach ( (array) ( $subject['emails'] ?? array() ) as $email ) {
			if ( '' !== (string) $email ) {
				$rules[ '/' . preg_quote( (string) $email, '/' ) . '/iu' ] = self::EMAIL;
			}
		}

		$gap = '[\s().\-]{0,3}';
		foreach ( self::numbers( $subject, true ) as $digits ) {
			$rules[ '/(?<!\d)(?:\+?\s?55' . $gap . ')?\(?' . implode( $gap, str_split( $digits ) ) . '(?!\d)/u' ] = self::PHONE;
		}

		$names = self::names( $subject );
		foreach ( $names as $name ) {
			$rules[ self::word( $name ) ] = self::NAME;
		}
		if ( $parts ) {
			foreach ( $names as $name ) {
				foreach ( explode( ' ', $name ) as $part ) {
					if ( mb_strlen( $part ) >= 3 && ! in_array( mb_strtolower( $part ), self::PARTICLES, true ) && preg_match( '/^[\p{L}\'’\-]+$/u', $part ) ) {
						$rules[ self::word( $part ) ] = self::NAME;
					}
				}
			}
		}

		self::$rules = array( $id => $rules ); // um cliente por vez.
		return $rules;
	}

	private static function word( string $text ): string {
		return '/(?<![\p{L}\p{N}])' . preg_quote( $text, '/' ) . '(?![\p{L}\p{N}])/iu';
	}

	/** Números do cliente só com os dígitos, sem o 55 ($local: também sem o DDD). */
	private static function numbers( array $subject, bool $local ): array {
		$full  = array();
		$short = array();
		foreach ( (array) ( $subject['phones'] ?? array() ) as $phone ) {
			$n = Phone::normalize( (string) $phone );
			if ( str_starts_with( $n, '55' ) && strlen( $n ) >= 12 ) {
				$n = substr( $n, 2 );
				if ( $local ) {
					$short[] = substr( $n, 2 );
				}
			}
			if ( strlen( $n ) >= 8 ) {
				$full[] = $n;
			}
		}
		// O número com DDD antes: senão o DDD sobraria no texto.
		return array_values( array_unique( array_merge( $full, $short ) ) );
	}

	/** Texto fixo numa expressão do banco, sem barra invertida (cada banco a lê de um jeito). */
	private static function literal( string $text ): string {
		$out = '';
		foreach ( mb_str_split( $text ) as $char ) {
			if ( in_array( $char, array( '\\', '^', ']', '[' ), true ) ) {
				$out .= '.';
			} elseif ( false !== strpos( '.*+?(){}|$', $char ) ) {
				$out .= '[' . $char . ']';
			} else {
				$out .= $char;
			}
		}
		return $out;
	}
}
