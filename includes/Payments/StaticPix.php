<?php
/**
 * Pix com a chave da própria loja (grátis, sem gateway): o "copia e cola"
 * (BR Code) com o valor do pedido, no padrão do Banco Central (EMV + CRC16).
 *
 * Porte do PixPayloadService do SaaS. Diferença: a chave é normalizada pelo
 * tipo (telefone vira +55DDDNUMERO, CPF/CNPJ só dígitos, e-mail e chave
 * aleatória em minúsculas), senão o app do banco recusa o código.
 *
 * Quem confirma o pagamento é o lojista (o Pix manual não avisa o sistema).
 * Referência: Manual de Padrões para Iniciação do Pix (BCB).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class StaticPix {

	public const KEY_TYPES = array( 'phone', 'email', 'cpf', 'cnpj', 'random' );

	/** Formas de pagamento que mostram o Pix da chave da loja. */
	public const MANUAL_METHODS = array( 'pix_on_delivery', 'pix' );

	/**
	 * Pix manual do pedido (acompanhamento, confirmação, PDV).
	 *
	 * Vale para "Pix na entrega" e para "Pix" quando a loja não tem Pix online
	 * (gateway). Nada (null) se o pedido já foi pago, se o total é zero ou se a
	 * loja não cadastrou a chave.
	 *
	 * @param array $order linha do banco ou pedido formatado (precisa de total,
	 *                     order_number, payment_method, payment_status).
	 * @return array{type:string, payload:string, key:string, key_type:string, beneficiary:string, city:string, amount:int, txid:string}|null
	 */
	public static function forOrder( array $order ): ?array {
		$method = (string) ( $order['payment_method'] ?? '' );
		$status = (string) ( $order['payment_status'] ?? 'pending' );
		$total  = (int) ( $order['total'] ?? 0 );

		if ( ! in_array( $method, self::MANUAL_METHODS, true ) || in_array( $status, array( 'paid', 'refunded' ), true ) || $total <= 0 ) {
			return null;
		}

		// "Pix" com cobrança online (feito com gateway: prazo e gateway gravados)
		// não é manual: o pedido espera a confirmação automática e o código é o
		// do gateway. Vale o que o pedido gravou, não a configuração de agora.
		if ( 'pix' === $method && ( ! empty( $order['payment_expires_at'] ) || ! empty( $order['payment_gateway'] ) ) ) {
			return null;
		}

		$number = (int) ( $order['order_number'] ?? 0 );
		$txid   = $number > 0 ? 'PEDIDO' . $number : '***';
		$pix    = self::forAmount( $total, $txid );

		/**
		 * Pix manual de um pedido (dados mostrados ao cliente).
		 *
		 * @param array|null $pix
		 * @param array      $order
		 */
		$pix = apply_filters( 'drope_delivery_static_pix', $pix, $order );

		return is_array( $pix ) ? $pix : null;
	}

	/**
	 * Pix da chave da loja para um valor qualquer (PDV, simulações).
	 *
	 * @return array{type:string, payload:string, key:string, key_type:string, beneficiary:string, city:string, amount:int, txid:string}|null
	 */
	public static function forAmount( int $amountCents, string $txid = '***' ): ?array {
		$store = self::store();
		if ( null === $store ) {
			return null;
		}

		$payload = self::payload( $store['key'], $store['key_type'], $store['beneficiary'], $store['city'], max( 0, $amountCents ), $txid );
		if ( null === $payload ) {
			return null;
		}

		return array(
			'type'        => 'pix_manual',
			'payload'     => $payload,
			'key'         => $store['key'],
			'key_type'    => $store['key_type'],
			'beneficiary' => $store['beneficiary_display'],
			'city'        => $store['city'],
			'amount'      => max( 0, $amountCents ),
			'txid'        => self::cleanTxid( $txid ),
		);
	}

	/**
	 * Chave e favorecido cadastrados (Configurações > Formas de pagamento).
	 *
	 * @return array{key:string, key_type:string, beneficiary:string, beneficiary_display:string, city:string}|null
	 */
	public static function store(): ?array {
		$type = (string) Settings::get( 'pix_key_type', 'random' );
		$key  = self::normalizeKey( Settings::secret( 'pix_key' ), $type );
		if ( null === $key ) {
			return null;
		}

		$beneficiary = trim( Settings::string( 'pix_beneficiary' ) );
		if ( '' === $beneficiary ) {
			$beneficiary = Settings::storeName();
		}

		$city = trim( Settings::string( 'pix_city' ) );
		if ( '' === $city ) {
			$city = trim( Settings::string( 'city' ) );
		}

		return array(
			'key'                 => $key['value'],
			'key_type'            => $key['type'],
			'beneficiary'         => self::ascii( $beneficiary, 25 ),
			'beneficiary_display' => $beneficiary,
			'city'                => '' !== self::ascii( $city, 15 ) ? self::ascii( $city, 15 ) : 'BRASIL',
		);
	}

	/**
	 * Monta o BR Code (copia e cola). Devolve null se a chave não cabe ou não é válida.
	 *
	 * @param int    $amountCents 0 = sem valor (o cliente digita no banco).
	 * @param string $txid        até 25 letras e números ("***" = sem identificador).
	 */
	public static function payload( string $key, string $keyType, string $beneficiary, string $city, int $amountCents = 0, string $txid = '***' ): ?string {
		$normalized = self::normalizeKey( $key, $keyType );
		if ( null === $normalized ) {
			return null;
		}

		$name = self::ascii( $beneficiary, 25 );
		$city = self::ascii( $city, 15 );
		$name = '' !== $name ? $name : 'LOJA';
		$city = '' !== $city ? $city : 'BRASIL';

		$account = self::field( '00', 'br.gov.bcb.pix' ) . self::field( '01', $normalized['value'] );
		if ( strlen( $account ) > 99 ) {
			return null;
		}

		$payload  = self::field( '00', '01' );                 // formato do payload
		$payload .= self::field( '01', '12' );                 // código para um pagamento só
		$payload .= self::field( '26', $account );             // conta Pix (GUI + chave)
		$payload .= self::field( '52', '0000' );               // categoria (não informada)
		$payload .= self::field( '53', '986' );                // moeda: real
		if ( $amountCents > 0 ) {
			$payload .= self::field( '54', number_format( $amountCents / 100, 2, '.', '' ) );
		}
		$payload .= self::field( '58', 'BR' );
		$payload .= self::field( '59', $name );
		$payload .= self::field( '60', $city );
		$payload .= self::field( '62', self::field( '05', self::cleanTxid( $txid ) ) );
		$payload .= '6304';

		return $payload . strtoupper( str_pad( dechex( self::crc16( $payload ) ), 4, '0', STR_PAD_LEFT ) );
	}

	/**
	 * Chave no formato do Pix. Tipo desconhecido (ou "aleatória" que não é
	 * aleatória) é deduzido pelo formato.
	 *
	 * @return array{value:string, type:string}|null
	 */
	public static function normalizeKey( ?string $key, ?string $type = null ): ?array {
		$key  = trim( (string) $key );
		$type = in_array( $type, self::KEY_TYPES, true ) ? $type : null;
		if ( '' === $key || ! preg_match( '/^[\x20-\x7E]+$/', $key ) ) {
			return null; // só ASCII imprimível.
		}

		$uuid = (bool) preg_match( '/^[0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}$/i', $key );
		if ( null === $type || ( 'random' === $type && ! $uuid ) ) {
			$type = self::guessType( $key );
		}

		$digits = preg_replace( '/\D+/', '', $key );
		switch ( $type ) {
			case 'email':
				$value = strtolower( $key );
				if ( ! is_email( $value ) || strlen( $value ) > 77 ) {
					return null;
				}
				break;
			case 'cpf':
				if ( 11 !== strlen( $digits ) ) {
					return null;
				}
				$value = $digits;
				break;
			case 'cnpj':
				if ( 14 !== strlen( $digits ) ) {
					return null;
				}
				$value = $digits;
				break;
			case 'phone':
				if ( str_starts_with( $key, '+' ) ) {
					$value = '+' . $digits; // já veio com o país.
				} elseif ( in_array( strlen( $digits ), array( 10, 11 ), true ) ) {
					$value = '+55' . $digits;
				} elseif ( in_array( strlen( $digits ), array( 12, 13 ), true ) && str_starts_with( $digits, '55' ) ) {
					$value = '+' . $digits;
				} else {
					return null;
				}
				if ( strlen( $value ) < 12 || strlen( $value ) > 16 ) {
					return null;
				}
				break;
			case 'random':
				$hex = strtolower( preg_replace( '/[^0-9a-f]/i', '', $key ) );
				if ( 32 !== strlen( $hex ) ) {
					return null;
				}
				$value = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
				break;
			default:
				return null;
		}

		return array(
			'value' => $value,
			'type'  => $type,
		);
	}

	private static function guessType( string $key ): ?string {
		if ( str_contains( $key, '@' ) ) {
			return 'email';
		}
		if ( preg_match( '/^[0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}$/i', $key ) ) {
			return 'random';
		}
		if ( str_starts_with( $key, '+' ) || preg_match( '/^\(\d{2}\)/', $key ) ) {
			return 'phone';
		}
		$digits = preg_replace( '/\D+/', '', $key );
		if ( 14 === strlen( $digits ) ) {
			return 'cnpj';
		}
		if ( 11 === strlen( $digits ) ) {
			// 11 dígitos podem ser CPF ou celular com DDD: o dígito verificador decide.
			return self::validCpf( $digits ) ? 'cpf' : 'phone';
		}
		if ( 10 === strlen( $digits ) || 13 === strlen( $digits ) ) {
			return 'phone';
		}
		return null;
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

	private static function field( string $id, string $value ): string {
		return $id . str_pad( (string) strlen( $value ), 2, '0', STR_PAD_LEFT ) . $value;
	}

	/** Só letras sem acento, números e espaço, em maiúsculas (exigência do BR Code). */
	private static function ascii( string $text, int $max ): string {
		$text = remove_accents( $text );
		$text = (string) preg_replace( '/[^A-Za-z0-9 ]/', '', $text );
		$text = (string) preg_replace( '/\s+/', ' ', $text );
		return strtoupper( trim( substr( trim( $text ), 0, $max ) ) );
	}

	private static function cleanTxid( string $txid ): string {
		if ( '***' === $txid ) {
			return '***';
		}
		$txid = substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', remove_accents( $txid ) ), 0, 25 );
		return '' !== $txid ? strtoupper( $txid ) : '***';
	}

	/** CRC-16/CCITT-FALSE (polinômio 0x1021, início 0xFFFF). */
	public static function crc16( string $payload ): int {
		$crc = 0xFFFF;
		$len = strlen( $payload );
		for ( $i = 0; $i < $len; $i++ ) {
			$crc ^= ( ord( $payload[ $i ] ) << 8 );
			for ( $j = 0; $j < 8; $j++ ) {
				$crc = ( $crc & 0x8000 ) ? ( ( $crc << 1 ) ^ 0x1021 ) : ( $crc << 1 );
				$crc &= 0xFFFF;
			}
		}
		return $crc;
	}
}
