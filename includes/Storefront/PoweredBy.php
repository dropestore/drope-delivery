<?php
/**
 * Selo "Feito com DROPE Delivery" no fim do cardápio, do perfil e do
 * acompanhamento do pedido (o mesmo do SaaS no plano grátis), com link para o
 * site da DROPE. É só um link: nada é carregado de fora.
 *
 * No grátis aparece sempre. Com o PRO, só se o lojista ligar
 * (Configurações › Aparência, opção show_powered_by).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Modules;
use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class PoweredBy {

	public const URL = 'https://dropestore.com/drope-delivery/';

	/** Lugares do selo (vão no utm_campaign do link). */
	public const PLACES = array( 'cardapio', 'perfil', 'pedido' );

	/** No grátis o selo é obrigatório (o painel mostra a opção travada). */
	public static function required(): bool {
		return ! Modules::isPro();
	}

	/** O selo aparece nesta loja? */
	public static function shows(): bool {
		return self::required() || Settings::bool( 'show_powered_by' );
	}

	/** Link do selo, com a origem marcada (cardapio, perfil ou pedido). */
	public static function url( string $place ): string {
		return add_query_arg(
			array(
				'utm_source'   => 'drope-delivery',
				'utm_medium'   => 'selo',
				'utm_campaign' => in_array( $place, self::PLACES, true ) ? $place : 'cardapio',
			),
			self::URL
		);
	}

	/** Escreve o selo no lugar pedido (nada quando a loja não mostra). */
	public static function render( string $place ): void {
		if ( ! self::shows() ) {
			return;
		}
		Templates::part(
			'parts/powered-by.php',
			array(
				'url'  => self::url( $place ),
				'mark' => DROPE_DELIVERY_URL . 'assets/brand/icon.svg',
			)
		);
	}
}
