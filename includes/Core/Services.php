<?php
/**
 * Liga as partes do DROPE Delivery (cada área tem o seu "Provider").
 *
 * Um Provider é uma classe com o método estático register(), onde a área
 * pendura os seus ganchos: rotas do painel, rotas públicas, tarefas da fila,
 * telas, shortcodes etc. Áreas que ainda não existem nesta versão são
 * puladas (class_exists), então a lista pode crescer sem quebrar nada.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

defined( 'ABSPATH' ) || exit;

final class Services {

	/** Ordem importa pouco: cada provider só registra ganchos. */
	private const PROVIDERS = array(
		\DropeDelivery\Admin\Provider::class,
		\DropeDelivery\Store\Provider::class,
		\DropeDelivery\Delivery\Provider::class,
		\DropeDelivery\Catalog\Provider::class,
		\DropeDelivery\Orders\Provider::class,
		\DropeDelivery\Customers\Provider::class,
		\DropeDelivery\Coupons\Provider::class,
		\DropeDelivery\Wallet\Provider::class,
		\DropeDelivery\Payments\Provider::class,
		\DropeDelivery\Crm\Provider::class,
		\DropeDelivery\Storefront\Provider::class,
		\DropeDelivery\Integrations\Provider::class,
		\DropeDelivery\Import\Provider::class,
	);

	public static function register(): void {
		Settings::hooks();

		foreach ( self::PROVIDERS as $provider ) {
			if ( class_exists( $provider ) ) {
				$provider::register();
			}
		}
	}
}
