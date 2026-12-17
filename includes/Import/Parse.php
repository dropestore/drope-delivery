<?php
/**
 * Importador do 2.x › leitura dos valores antigos: dinheiro, datas, textos,
 * telefone, CEP e endereço.
 *
 * O 2.x gravava dinheiro de dois jeitos:
 *
 *  - digitado (preço do produto, adicional, taxa, cupom): campo numérico do
 *    navegador, com ponto ou vírgula decimal ("25.90", "25,9", "1234.5");
 *  - formatado (valores do pedido): number_format() com milhar "." e o
 *    separador decimal escolhido nas configurações ("1.234,56"; com zero
 *    casas, "1.234"). Pedidos do app e pedidos editados no painel trazem
 *    ainda o número cru ("59.8") ou "1234,56".
 *
 * Regra única: o último separador é o decimal, a não ser que venham
 * exatamente três dígitos depois dele e ele se repita ("1.234.567") ou o
 * valor seja formatado com milhar ("1.234" com zero casas decimais).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Parse {

	/** Valor digitado num campo numérico do 2.x → centavos. */
	public static function typedMoney( $value ): int {
		return self::money( $value, false );
	}

	/** Valor gravado já formatado pelo 2.x (pedidos) → centavos. */
	public static function storedMoney( $value ): int {
		return self::money( $value, true );
	}

	/**
	 * @param mixed $value
	 * @param bool  $formatted o valor saiu do number_format() do 2.x?
	 */
	public static function money( $value, bool $formatted ): int {
		if ( null === $value || '' === $value || false === $value || is_array( $value ) || is_object( $value ) ) {
			return 0;
		}
		if ( is_int( $value ) ) {
			return $value * 100; // o 2.x guarda reais, nunca centavos.
		}
		if ( is_float( $value ) ) {
			return (int) round( $value * 100 );
		}

		$s        = html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' );
		$s        = (string) preg_replace( '/[^\d,.\-]/', '', $s );
		$negative = str_starts_with( $s, '-' );
		$s        = str_replace( '-', '', $s );
		if ( '' === $s || '' === preg_replace( '/\D/', '', $s ) ) {
			return 0;
		}

		$lastComma = strrpos( $s, ',' );
		$lastDot   = strrpos( $s, '.' );

		if ( false === $lastComma && false === $lastDot ) {
			$cents = (int) $s * 100;
		} else {
			$pos    = max( false === $lastComma ? -1 : $lastComma, false === $lastDot ? -1 : $lastDot );
			$sep    = $s[ $pos ];
			$before = (string) preg_replace( '/\D/', '', substr( $s, 0, $pos ) );
			$after  = (string) preg_replace( '/\D/', '', substr( $s, $pos + 1 ) );

			$decimal = '' !== $after;
			if ( 3 === strlen( $after ) ) {
				if ( false !== $lastComma && false !== $lastDot ) {
					$decimal = true; // "1.234,567": três casas decimais.
				} elseif ( substr_count( $s, $sep ) > 1 ) {
					$decimal = false; // "1.234.567"
				} else {
					// "1.234": digitado é decimal (campo numérico); formatado, só com três casas.
					$decimal = ! $formatted || 3 === self::decimals();
				}
			}

			if ( $decimal ) {
				$cents = (int) round( (float) ( ( '' !== $before ? $before : '0' ) . '.' . $after ) * 100 );
			} else {
				$cents = (int) ( $before . $after ) * 100;
			}
		}

		return $negative ? -$cents : $cents;
	}

	/** Casas decimais escolhidas no 2.x (padrão 2). */
	public static function decimals(): int {
		$value = get_option( 'fdm-number-decimal', '2' );
		return is_numeric( $value ) ? max( 0, min( 4, (int) $value ) ) : 2;
	}

	/**
	 * Data de um pedido do 2.x ("15-12-2026 19:30", no horário da loja) →
	 * UTC do banco. Sem data legível, vale a data do post.
	 */
	public static function orderDate( $value, ?string $postDateGmt = null, ?string $postDate = null ): string {
		$local = self::localDate( $value );
		if ( null !== $local ) {
			return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}

		if ( null !== $postDateGmt && '' !== $postDateGmt && ! str_starts_with( $postDateGmt, '0000' ) ) {
			return $postDateGmt;
		}

		$local = self::localDate( $postDate, array( 'Y-m-d H:i:s' ) );
		if ( null !== $local ) {
			return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}

		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Validade de cupom ("31/12/2030") → "2030-12-31" (ou null). Validade pode estar longe no futuro. */
	public static function day( $value ): ?string {
		$local = self::localDate( $value, array( 'd/m/Y', 'Y-m-d', 'd-m-Y', 'd/m/y' ), 100 );
		return null !== $local ? $local->format( 'Y-m-d' ) : null;
	}

	/**
	 * Texto em horário da loja → data (ou null). Anos fora de 2000..(ano atual
	 * + $yearsAhead) são tratados como ilegíveis (pedido não vem do futuro).
	 */
	public static function localDate( $value, ?array $formats = null, int $yearsAhead = 1 ): ?\DateTimeImmutable {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}

		$formats = $formats ?? array( 'd-m-Y H:i', 'd-m-Y H:i:s', 'd/m/Y H:i', 'd/m/Y H:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'd-m-Y', 'd/m/Y', 'Y-m-d' );
		$tz      = wp_timezone();
		$maxYear = (int) gmdate( 'Y' ) + max( 0, $yearsAhead );

		foreach ( $formats as $format ) {
			$dt     = \DateTimeImmutable::createFromFormat( '!' . $format, $value, $tz );
			$errors = \DateTimeImmutable::getLastErrors();
			if ( false === $dt || ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
				continue;
			}
			$year = (int) $dt->format( 'Y' );
			if ( $year < 2000 || $year > $maxYear ) {
				continue;
			}
			return $dt;
		}
		return null;
	}

	/** Uma linha de texto (nome, título): sem HTML, espaços juntos, no máximo $max letras. */
	public static function line( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return mb_substr( $text, 0, $max );
	}

	/** Texto de várias linhas (descrição): sem HTML, no máximo $max letras. */
	public static function text( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = (string) $value;
		$text = (string) preg_replace( '#<br\s*/?>#i', "\n", $text );
		$text = wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
		$text = (string) preg_replace( "/[ \t]+/", ' ', str_replace( "\r", '', $text ) );
		$text = trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
		return mb_substr( $text, 0, $max );
	}

	/** Comprimento acima do limite? (para avisar que o texto foi encurtado) */
	public static function longer( $value, int $max ): bool {
		return is_scalar( $value ) && mb_strlen( trim( wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) ) ) > $max;
	}

	/** Checkbox do 2.x ("1", "yes", "on"...). */
	public static function flag( $value ): bool {
		if ( true === $value || 1 === $value ) {
			return true;
		}
		return is_scalar( $value ) && in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'sim', 'on', 'true' ), true );
	}

	/** Inteiro de campo numérico (vazio = $default). */
	public static function int( $value, int $default = 0 ): int {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) || ! is_numeric( trim( (string) $value ) ) ) {
			return $default;
		}
		return (int) round( (float) $value );
	}

	/** Telefone → [número normalizado, chave de 11 dígitos] (vazios se não der). */
	public static function phone( $value ): array {
		$raw = is_scalar( $value ) ? (string) $value : '';
		return array( Phone::normalize( $raw ), Phone::key( $raw ) );
	}

	/**
	 * CEP com 8 dígitos. Campo numérico perdia o zero da frente (7 dígitos);
	 * CEP de 5 dígitos completa com 000 (início de faixa) ou 999 (fim).
	 */
	public static function cep( $value, bool $rangeEnd = false ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$digits = (string) preg_replace( '/\D/', '', (string) $value );
		$len    = strlen( $digits );
		if ( 8 === $len ) {
			return $digits;
		}
		if ( 7 === $len ) {
			return '0' . $digits;
		}
		if ( 5 === $len ) {
			return $digits . ( $rangeEnd ? '999' : '000' );
		}
		if ( 4 === $len ) {
			return '0' . $digits . ( $rangeEnd ? '999' : '000' );
		}
		return null;
	}

	/**
	 * Endereço de entrega do pedido do 2.x no formato do 3.0 (ou null se o
	 * pedido não tem endereço).
	 *
	 * @param array $meta metas do pedido
	 */
	public static function address( array $meta ): ?array {
		$street = self::line( $meta['order_address'] ?? '', 200 );
		if ( '-' === $street ) {
			$street = '';
		}
		$number = self::line( $meta['order_address_number'] ?? '', 20 );
		if ( 'SN' === strtoupper( $number ) ) {
			$number = 'S/N';
		}
		$address = array(
			'cep'        => (string) ( self::cep( $meta['order_zipcode'] ?? '' ) ?? '' ),
			'street'     => $street,
			'number'     => $number,
			'complement' => self::line( $meta['order_address_comp'] ?? '', 100 ),
			'reference'  => '',
			'bairro'     => self::line( $meta['order_neighborhood'] ?? '', 100 ),
			'city'       => '',
			'state'      => '',
		);

		if ( '' === $address['street'] && '' === $address['bairro'] && '' === $address['cep'] ) {
			return null;
		}
		return $address;
	}
}
