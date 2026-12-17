<?php
/**
 * Origens do saldo: quem deu o crédito (cashback, roleta, crédito da loja...).
 *
 * As origens conhecidas já vêm aqui; uma extensão com origem própria a
 * registra no filtro drope_delivery_wallet_origins. Uma origem pode depender
 * de um recurso (Core\Modules): o cashback só vale com a extensão Cashback
 * ligada (como no SaaS: cashback desligado não aparece nem paga pedido; os
 * prêmios, o crédito da loja e as devoluções continuam valendo).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

use DropeDelivery\Core\Modules;

defined( 'ABSPATH' ) || exit;

final class Origins {

	public const CASHBACK = 'cashback';
	public const MANUAL   = 'manual';
	public const REFUND   = 'refund';

	/** Chave de origem: letra minúscula + letras, números e _ (até 20). */
	public const PATTERN = '/^[a-z][a-z0-9_]{1,19}$/';

	/** @var array<string, array{label:string, module?:string}> */
	private const BUILTIN = array(
		'cashback' => array(
			'label'  => 'Cashback',
			'module' => 'cashback',
		),
		'wheel'    => array( 'label' => 'Roleta de prêmios' ),
		'scratch'  => array( 'label' => 'Raspadinha' ),
		'referral' => array( 'label' => 'Indique e ganhe' ),
		'vip'      => array( 'label' => 'Níveis VIP' ),
		'manual'   => array( 'label' => 'Crédito da loja' ),
		'refund'   => array( 'label' => 'Devolução' ),
	);

	/** @var array<string, array{label:string, module:?string}>|null */
	private static ?array $all = null;

	/** @var array<string, bool> */
	private static array $active = array();

	/**
	 * Todas as origens: chave → {label, module}.
	 *
	 * @return array<string, array{label:string, module:?string}>
	 */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}

		/**
		 * Origens do saldo. Uma extensão que dá saldo com origem própria se
		 * registra aqui: 'minha_origem' => ['label' => 'Meu prêmio', 'module' => 'meu_recurso'].
		 * Com 'module', o saldo dessa origem só vale com o recurso ligado.
		 *
		 * @param array $origins
		 */
		$list = (array) apply_filters( 'drope_delivery_wallet_origins', self::BUILTIN );

		$out = array();
		foreach ( $list as $key => $info ) {
			$key = (string) $key;
			if ( ! preg_match( self::PATTERN, $key ) ) {
				continue;
			}
			$info        = is_array( $info ) ? $info : array();
			$label       = trim( sanitize_text_field( (string) ( $info['label'] ?? '' ) ) );
			$module      = isset( $info['module'] ) && is_string( $info['module'] ) && '' !== $info['module'] ? sanitize_key( $info['module'] ) : null;
			$out[ $key ] = array(
				'label'  => '' !== $label ? mb_substr( $label, 0, 60 ) : ucfirst( str_replace( '_', ' ', $key ) ),
				'module' => $module,
			);
		}
		self::$all = $out;
		return $out;
	}

	public static function isValid( string $origin ): bool {
		return (bool) preg_match( self::PATTERN, $origin );
	}

	public static function label( string $origin ): string {
		$all = self::all();
		return $all[ $origin ]['label'] ?? ucfirst( str_replace( '_', ' ', $origin ) );
	}

	/**
	 * O saldo desta origem vale agora (aparece e paga pedido)?
	 * Origem desconhecida vale (crédito já dado é do cliente).
	 */
	public static function active( string $origin ): bool {
		if ( isset( self::$active[ $origin ] ) ) {
			return self::$active[ $origin ];
		}

		$module = self::all()[ $origin ]['module'] ?? null;
		$active = null === $module || Modules::active( $module );

		/**
		 * O saldo desta origem vale agora? A extensão Cashback responde false com
		 * o programa desligado (o saldo fica guardado e volta se ligar de novo).
		 *
		 * @param bool   $active
		 * @param string $origin
		 */
		self::$active[ $origin ] = (bool) apply_filters( 'drope_delivery_wallet_origin_active', $active, $origin );
		return self::$active[ $origin ];
	}

	/**
	 * Origens registradas que NÃO valem agora (ficam de fora do saldo e do uso).
	 *
	 * @return string[]
	 */
	public static function inactive(): array {
		$out = array();
		foreach ( array_keys( self::all() ) as $origin ) {
			if ( ! self::active( $origin ) ) {
				$out[] = $origin;
			}
		}
		return $out;
	}

	/** Esquece o que foi lido nesta requisição (testes, configuração salva). */
	public static function flush(): void {
		self::$all    = null;
		self::$active = array();
	}
}
