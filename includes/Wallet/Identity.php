<?php
/**
 * Quem pode ver e usar o saldo de um telefone na loja online.
 *
 * O saldo nunca aparece para quem só digitou um telefone qualquer. O núcleo
 * não tem confirmação forte do número (o SaaS confirma por um código no
 * WhatsApp), então vale a prova mais segura que ele tem: este aparelho
 * (device_id da loja, guardado no navegador) já fez um pedido com este
 * telefone e a loja o FINALIZOU (etapa final, não cancelado, não excluído).
 * Sem a prova, a loja responde saldo 0, igual a quem não tem saldo: não dá
 * para descobrir se um número tem saldo.
 *
 * Risco que sobra: alguém que faça e receba de verdade um pedido com o
 * telefone de outra pessoa passa a ver o saldo dela neste aparelho (e o dono
 * do número recebe os avisos desse pedido no WhatsApp). Uma confirmação por
 * código no WhatsApp pode entrar pelo filtro drope_delivery_wallet_identity.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

use DropeDelivery\Database\DB;
use DropeDelivery\Orders\Statuses;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Identity {

	/** @var array<string, bool> memória da requisição */
	private static array $memo = array();

	/** device_id da loja limpo (o mesmo corte de Placement::normalizeContext) ou ''. */
	public static function device( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$clean = substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value ), 0, 64 );
		// O da loja é um uuid (36): menos que 16 caracteres não é um aparelho de verdade.
		return strlen( $clean ) >= 16 ? $clean : '';
	}

	/**
	 * Este aparelho provou ser do dono do telefone?
	 *
	 * @param string $phone    telefone em qualquer formato
	 * @param string $deviceId device_id da loja
	 */
	public static function proven( string $phone, string $deviceId ): bool {
		$normalized = Phone::normalize( $phone );
		$key        = Phone::key( $normalized );
		$device     = self::device( $deviceId );
		if ( strlen( $key ) < 10 || ! Phone::isValid( $normalized ) || '' === $device ) {
			return false;
		}

		$memo = $key . '|' . $device;
		if ( ! isset( self::$memo[ $memo ] ) ) {
			$done = array();
			foreach ( Statuses::all() as $id => $status ) {
				if ( $status['is_terminal'] && ! $status['is_cancellation'] ) {
					$done[] = (int) $id;
				}
			}
			$proven = ! empty( $done ) && DB::query( 'orders' )
				->where( 'customer_phone_key', $key )
				->where( 'device_id', $device )
				->whereIn( 'status_id', $done )
				->whereNull( 'cancelled_at' )
				->whereNull( 'deleted_at' )
				->whereNull( 'merged_into_id' )
				->exists();

			/**
			 * O aparelho pode ver e usar o saldo deste telefone? Para uma
			 * confirmação mais forte (código no WhatsApp, conta do cliente).
			 *
			 * @param bool   $proven   pedido finalizado com este telefone neste aparelho
			 * @param string $phoneKey Phone::key do telefone
			 * @param string $deviceId device_id da loja (já limpo)
			 */
			self::$memo[ $memo ] = (bool) apply_filters( 'drope_delivery_wallet_identity', $proven, $key, $device );
		}
		return self::$memo[ $memo ];
	}

	/** Esquece as respostas da requisição (testes). */
	public static function flush(): void {
		self::$memo = array();
	}
}
