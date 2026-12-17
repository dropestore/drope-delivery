<?php
/**
 * Taxa de entrega (porte do DeliveryFeeService do SaaS, com as mesmas
 * mensagens para o cliente).
 *
 * Modos do plugin grátis (Settings "delivery_pricing_mode"):
 *  - fixed:  a mesma taxa para todos (delivery_fee_fixed);
 *  - bairro: cada bairro com a sua taxa (zonas de modo "bairro");
 *  - cep:    cada faixa de CEP com a sua taxa (zonas de modo "cep").
 * Por distância/mapa é do PRO (módulo delivery_zones): ele entra no cálculo
 * pelo filtro "drope_delivery_delivery_quote".
 *
 * Dinheiro sempre em centavos. Quem fecha o pedido (motor de pedidos) chama
 * quote() de novo no servidor: o valor do navegador nunca vale.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Delivery;

use DropeDelivery\Core\Cache;
use DropeDelivery\Core\Capabilities;
use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Fees {

	/** Modos do plugin grátis. */
	public const FREE_MODES = array( 'fixed', 'bairro', 'cep' );

	/** Nomes antigos (SaaS e plugin 2.x) → modo atual. */
	public const ALIASES = array(
		'bairro_flat'            => 'bairro',
		'per-neighborhood'       => 'bairro',
		'fixed-per-neighborhood' => 'bairro',
		'cep_flat'               => 'cep',
		'cep_range'              => 'cep',
		'per-cep-range'          => 'cep',
		'fixed-per-cep'          => 'cep',
		'per-distance'           => 'distance',
		'fixed_fee'              => 'fixed',
		'flat'                   => 'fixed',
	);

	/** Mensagens do SaaS (DeliveryFeeService). */
	public const MSG_SELECT_BAIRRO = 'Selecione o bairro de entrega.';
	public const MSG_OUTSIDE       = 'Endereço fora da área de entrega';
	public const MSG_INVALID_CEP   = 'Informe um CEP válido.';
	// Modo salvo que ninguém calcula (ex.: "distance" com o PRO desligado ou a licença vencida).
	public const MSG_NO_MODE       = 'A entrega ainda não está disponível nesta loja. Escolha retirar no local ou fale com a loja.';
	public const MSG_NO_DELIVERY   = 'Esta loja não faz entregas no momento.';

	/** Modo atual (sempre um dos nomes de hoje). */
	public static function mode(): string {
		return self::canonicalMode( Settings::string( 'delivery_pricing_mode', 'fixed' ) );
	}

	public static function canonicalMode( string $mode ): string {
		$mode = strtolower( trim( $mode ) );
		$mode = self::ALIASES[ $mode ] ?? $mode;
		return '' !== $mode ? $mode : 'fixed';
	}

	/**
	 * Modos que este site oferece (grátis + extensões).
	 *
	 * @return string[]
	 */
	public static function modes(): array {
		/**
		 * Modos de cálculo da taxa de entrega aceitos nas Configurações.
		 * O PRO soma "distance" (taxa por distância e área).
		 *
		 * @param string[] $modes
		 */
		$modes = (array) apply_filters( 'drope_delivery_delivery_modes', self::FREE_MODES );
		return array_values( array_unique( array_map( 'strval', $modes ) ) );
	}

	/** A loja faz entrega? (Pedidos › "Como o cliente recebe o pedido"). */
	public static function deliveryEnabled(): bool {
		$modes = (array) Settings::get( 'operation_modes', array() );
		return in_array( 'delivery', $modes, true );
	}

	/** Entrega grátis a partir deste subtotal (null = sem). */
	public static function freeAbove(): ?int {
		$value = Settings::int( 'free_delivery_above' );
		return $value > 0 ? $value : null;
	}

	/**
	 * Taxa para um endereço.
	 *
	 * $zoneId: no modo bairro é o bairro que o cliente escolheu na lista
	 * (publicConfig()['bairros']) e vence o nome digitado. Nos outros modos só
	 * vale para a equipe (PDV, com drope_orders): o cliente não escolhe faixa
	 * de CEP.
	 *
	 * @param array $address {cep, street, number, complement, bairro, city, state, reference, lat, lng}
	 * @param int   $subtotal subtotal dos produtos, em centavos (entrega grátis acima de X)
	 * @return array{available:bool, fee:int, zone_id:?int, zone_name:?string, minimum_order:int, estimated_minutes:?int, free_above:?int, message:?string, mode:string, free_delivery:bool}
	 */
	public static function quote( array $address, int $subtotal, ?int $zoneId = null ): array {
		$mode     = self::mode();
		$estimate = Settings::int( 'estimated_delivery_minutes', 45 );
		$result   = array(
			'available'         => false,
			'fee'               => 0,
			'zone_id'           => null,
			'zone_name'         => null,
			'minimum_order'     => max( 0, Settings::int( 'minimum_order_value' ) ),
			'estimated_minutes' => $estimate > 0 ? $estimate : null,
			'free_above'        => self::freeAbove(),
			'message'           => null,
			'mode'              => $mode,
			'free_delivery'     => false,
		);

		// Loja sem entrega: o cliente não consegue cotar (a equipe, no PDV, consegue).
		if ( ! self::deliveryEnabled() && ! current_user_can( Capabilities::ORDERS ) ) {
			$result['message'] = self::MSG_NO_DELIVERY;
			return self::finish( $result, $subtotal, $mode );
		}

		$zone = null;
		if ( null !== $zoneId && $zoneId > 0 && 'fixed' !== $mode ) {
			$zone = self::chosenZone( $zoneId, $mode );
		}

		switch ( $mode ) {
			case 'fixed':
				$result['available'] = true;
				$result['fee']       = max( 0, Settings::int( 'delivery_fee_fixed' ) );
				break;

			case 'bairro':
				if ( null === $zone ) {
					if ( null !== $zoneId && $zoneId > 0 ) {
						$result['message'] = self::MSG_SELECT_BAIRRO; // bairro da lista que não existe mais.
						break;
					}
					$bairro = trim( (string) ( $address['bairro'] ?? '' ) );
					if ( '' === $bairro ) {
						$result['message'] = self::MSG_SELECT_BAIRRO;
						break;
					}
					$zone = self::zoneByBairro( $bairro );
				}
				if ( null === $zone ) {
					$result['message'] = self::MSG_OUTSIDE;
					break;
				}
				$result = self::withZone( $result, $zone );
				break;

			case 'cep':
				if ( null === $zone ) {
					$cep = Zones::cleanCep( $address['cep'] ?? '' );
					if ( null === $cep ) {
						$result['message'] = self::MSG_INVALID_CEP;
						break;
					}
					$zone = self::zoneByCep( $cep );
				}
				if ( null === $zone ) {
					$result['message'] = self::MSG_OUTSIDE;
					break;
				}
				$result = self::withZone( $result, $zone );
				break;

			default:
				// Modo de extensão (PRO): o filtro abaixo calcula.
				$result['message'] = self::MSG_NO_MODE;
		}

		/**
		 * Resultado da taxa de entrega. Modos de extensão (ex.: distância do
		 * PRO) calculam aqui; também dá para mudar a taxa de um modo grátis.
		 *
		 * @param array    $result   {available, fee, zone_id, zone_name, minimum_order, estimated_minutes, free_above, message, mode, free_delivery}
		 * @param array    $address  endereço do cliente
		 * @param int      $subtotal centavos
		 * @param int|null $zoneId   zona escolhida (bairro da lista / PDV)
		 */
		$result = apply_filters( 'drope_delivery_delivery_quote', $result, $address, $subtotal, $zoneId );

		return self::finish( is_array( $result ) ? $result : array(), $subtotal, $mode );
	}

	/**
	 * O que a loja online precisa para o formulário de endereço.
	 *
	 * @return array{mode:string, delivery_enabled:bool, fixed_fee:int, free_above:?int, minimum_order:int, estimated_minutes:?int, pickup_estimated_minutes:?int, bairros:array, requires_cep:bool, requires_bairro:bool, cep_lookup:bool}
	 */
	public static function publicConfig(): array {
		$config = Cache::remember(
			'store',
			'delivery_public_config',
			DAY_IN_SECONDS,
			static function (): array {
				$mode     = self::mode();
				$minimum  = max( 0, Settings::int( 'minimum_order_value' ) );
				$delivery = Settings::int( 'estimated_delivery_minutes', 45 );
				$pickup   = Settings::int( 'estimated_pickup_minutes', 20 );

				$bairros = array();
				if ( 'bairro' === $mode ) {
					foreach ( Zones::active( 'bairro' ) as $zone ) {
						$bairros[] = array(
							'id'                => $zone['id'],
							'name'              => Zones::label( $zone ),
							'fee'               => max( 0, $zone['fee'] ),
							'minimum_order'     => null !== $zone['min_order_value'] ? max( 0, $zone['min_order_value'] ) : $minimum,
							'estimated_minutes' => null !== $zone['estimated_minutes'] && $zone['estimated_minutes'] > 0 ? $zone['estimated_minutes'] : ( $delivery > 0 ? $delivery : null ),
						);
					}
					// Ordem alfabética: é como o cliente procura o bairro dele.
					usort( $bairros, static fn ( $a, $b ) => strcmp( Zones::bairroKey( $a['name'] ), Zones::bairroKey( $b['name'] ) ) );
				}

				return array(
					'mode'                     => $mode,
					'delivery_enabled'         => self::deliveryEnabled(),
					'fixed_fee'                => 'fixed' === $mode ? max( 0, Settings::int( 'delivery_fee_fixed' ) ) : 0,
					'free_above'               => self::freeAbove(),
					'minimum_order'            => $minimum,
					'estimated_minutes'        => $delivery > 0 ? $delivery : null,
					'pickup_estimated_minutes' => $pickup > 0 ? $pickup : null,
					'bairros'                  => $bairros,
					'requires_cep'             => 'cep' === $mode,
					'requires_bairro'          => 'bairro' === $mode,
					'cep_lookup'               => true,
				);
			}
		);

		/**
		 * Configuração de entrega enviada à loja online (o PRO soma o que o
		 * modo por distância precisa).
		 *
		 * @param array $config
		 */
		return (array) apply_filters( 'drope_delivery_delivery_public_config', $config );
	}

	/** Zona pedida pelo id, se quem pede pode escolher essa zona. */
	private static function chosenZone( int $zoneId, string $mode ): ?array {
		$zone = Zones::findActive( $zoneId );
		if ( null === $zone ) {
			return null;
		}
		// O cliente escolhe o bairro numa lista; faixa de CEP ou distância, não.
		if ( 'bairro' === $mode && 'bairro' === $zone['mode'] ) {
			return $zone;
		}
		return current_user_can( Capabilities::ORDERS ) ? $zone : null;
	}

	/**
	 * Bairro pelo nome (sem diferença de acento e maiúscula). Zona sem bairro
	 * preenchido casa pelo nome, como no SaaS. Primeira cadastrada vence.
	 */
	private static function zoneByBairro( string $bairro ): ?array {
		$zones = Zones::active( 'bairro' );
		usort( $zones, static fn ( $a, $b ) => $a['id'] <=> $b['id'] );
		foreach ( $zones as $zone ) {
			$match = null !== $zone['bairro']
				? Zones::sameBairro( $zone['bairro'], $bairro )
				: Zones::sameBairro( $zone['name'], $bairro );
			if ( $match ) {
				return $zone;
			}
		}
		return null;
	}

	/**
	 * Faixa de CEP que contém o CEP (8 dígitos). Faixas sobrepostas: a mais
	 * estreita vence (uma rua com taxa própria dentro de uma faixa grande);
	 * empate, a primeira cadastrada.
	 */
	private static function zoneByCep( string $cep ): ?array {
		$best = null;
		foreach ( Zones::active( 'cep' ) as $zone ) {
			if ( null === $zone['cep_min'] || null === $zone['cep_max'] || $zone['cep_min'] > $cep || $cep > $zone['cep_max'] ) {
				continue;
			}
			$span = (int) $zone['cep_max'] - (int) $zone['cep_min'];
			if ( null === $best || $span < $best[0] || ( $span === $best[0] && $zone['id'] < $best[1]['id'] ) ) {
				$best = array( $span, $zone );
			}
		}
		return null !== $best ? $best[1] : null;
	}

	private static function withZone( array $result, array $zone ): array {
		$result['available'] = true;
		$result['fee']       = max( 0, (int) $zone['fee'] );
		$result['zone_id']   = (int) $zone['id'];
		$result['zone_name'] = Zones::label( $zone );
		if ( null !== $zone['min_order_value'] ) {
			$result['minimum_order'] = max( 0, (int) $zone['min_order_value'] );
		}
		if ( null !== $zone['estimated_minutes'] && $zone['estimated_minutes'] > 0 ) {
			$result['estimated_minutes'] = (int) $zone['estimated_minutes'];
		}
		return $result;
	}

	/** Tipos certos e entrega grátis acima de X. */
	private static function finish( array $r, int $subtotal, string $mode ): array {
		$available = ! empty( $r['available'] );
		$freeAbove = isset( $r['free_above'] ) && is_numeric( $r['free_above'] ) && (int) $r['free_above'] > 0 ? (int) $r['free_above'] : null;
		$fee       = $available ? max( 0, (int) ( $r['fee'] ?? 0 ) ) : 0;

		if ( $available && null !== $freeAbove && $subtotal >= $freeAbove ) {
			$fee = 0;
		}

		$message = isset( $r['message'] ) && is_string( $r['message'] ) && '' !== trim( $r['message'] ) ? trim( $r['message'] ) : null;
		if ( ! $available && null === $message ) {
			$message = self::MSG_OUTSIDE;
		}

		$out = array(
			'available'         => $available,
			'fee'               => $fee,
			'zone_id'           => isset( $r['zone_id'] ) && is_numeric( $r['zone_id'] ) && (int) $r['zone_id'] > 0 ? (int) $r['zone_id'] : null,
			'zone_name'         => isset( $r['zone_name'] ) && is_string( $r['zone_name'] ) && '' !== $r['zone_name'] ? $r['zone_name'] : null,
			'minimum_order'     => max( 0, (int) ( $r['minimum_order'] ?? 0 ) ),
			'estimated_minutes' => isset( $r['estimated_minutes'] ) && is_numeric( $r['estimated_minutes'] ) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : null,
			'free_above'        => $freeAbove,
			'message'           => $available ? null : $message,
			'mode'              => isset( $r['mode'] ) && is_string( $r['mode'] ) && '' !== $r['mode'] ? $r['mode'] : $mode,
			'free_delivery'     => $available && 0 === $fee,
		);

		// Chaves extras de extensões (ex.: distance_km do PRO) seguem junto.
		foreach ( $r as $key => $value ) {
			if ( ! array_key_exists( $key, $out ) ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}
}
