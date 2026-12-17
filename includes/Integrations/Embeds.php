<?php
/**
 * Catálogo das partes da loja que dá para colocar em qualquer página.
 *
 * Cada parte tem o mesmo conteúdo nos três jeitos de montar página:
 * shortcode, bloco do editor e widget do Elementor. A tela "Páginas e
 * Elementor" mostra esta lista (com o código para copiar).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

use DropeDelivery\Import\Source;

defined( 'ABSPATH' ) || exit;

final class Embeds {

	/**
	 * Partes da loja, na ordem da tela.
	 *
	 * @return array<string, array{view:string, title:string, description:string, shortcode:string, example:string, block:string, widget:string, icon:string, attributes:list<array{name:string, description:string}>}>
	 */
	public static function all(): array {
		return array(
			'store'        => array(
				'view'        => 'app',
				'title'       => 'Loja completa',
				'description' => 'O cardápio com busca, categorias, sacola e finalização do pedido.',
				'shortcode'   => 'drope_delivery',
				'example'     => '[drope_delivery]',
				'block'       => 'drope-delivery/store',
				'widget'      => 'drope-delivery-store',
				'icon'        => 'Store',
				'attributes'  => array(
					array(
						'name'        => 'category',
						'description' => 'Mostra só uma categoria (nome, slug ou número).',
					),
					array(
						'name'        => 'search="nao"',
						'description' => 'Esconde a busca.',
					),
					array(
						'name'        => 'categories="nao"',
						'description' => 'Esconde a barra de categorias.',
					),
				),
			),
			'tracking'     => array(
				'view'        => 'tracking',
				'title'       => 'Acompanhar pedido',
				'description' => 'O cliente acompanha cada etapa do pedido em tempo real.',
				'shortcode'   => 'drope_delivery_tracking',
				'example'     => '[drope_delivery_tracking]',
				'block'       => 'drope-delivery/tracking',
				'widget'      => 'drope-delivery-tracking',
				'icon'        => 'MapPin',
				'attributes'  => array(),
			),
			'categories'   => array(
				'view'        => 'categories',
				'title'       => 'Categorias',
				'description' => 'As categorias do cardápio, cada uma levando à sua seção da loja.',
				'shortcode'   => 'drope_delivery_categories',
				'example'     => '[drope_delivery_categories]',
				'block'       => 'drope-delivery/categories',
				'widget'      => 'drope-delivery-categories',
				'icon'        => 'Tag',
				'attributes'  => array(),
			),
			'products'     => array(
				'view'        => 'products',
				'title'       => 'Produtos',
				'description' => 'Uma vitrine de produtos: todos, de uma categoria ou só os destaques.',
				'shortcode'   => 'drope_delivery_products',
				'example'     => '[drope_delivery_products category="lanches" featured="sim" limit="8" columns="4"]',
				'block'       => 'drope-delivery/products',
				'widget'      => 'drope-delivery-products',
				'icon'        => 'LayoutGrid',
				'attributes'  => array(
					array(
						'name'        => 'category',
						'description' => 'Categoria (nome, slug ou número). Sem ele, mostra todas.',
					),
					array(
						'name'        => 'featured="sim"',
						'description' => 'Só os produtos em destaque.',
					),
					array(
						'name'        => 'limit',
						'description' => 'Quantos produtos mostrar (1 a ' . View::PRODUCTS_LIMIT_MAX . '; padrão ' . View::PRODUCTS_LIMIT_DEFAULT . ').',
					),
					array(
						'name'        => 'columns',
						'description' => 'Colunas no computador (1 a ' . View::COLUMNS_MAX . '); no celular, até 2. Sem ele, usa o padrão da loja.',
					),
				),
			),
			'cart_button'  => array(
				'view'        => 'cart_button',
				'title'       => 'Botão da sacola',
				'description' => 'Mostra a sacola com a quantidade de itens e leva ao pedido.',
				'shortcode'   => 'drope_delivery_cart',
				'example'     => '[drope_delivery_cart label="Ver sacola"]',
				'block'       => 'drope-delivery/cart-button',
				'widget'      => 'drope-delivery-cart-button',
				'icon'        => 'ShoppingBag',
				'attributes'  => array(
					array(
						'name'        => 'label',
						'description' => 'Texto do botão.',
					),
				),
			),
			'store_status' => array(
				'view'        => 'store_status',
				'title'       => 'Aberta ou fechada',
				'description' => 'Diz se a loja está aberta agora, até que horas, ou quando abre.',
				'shortcode'   => 'drope_delivery_status',
				'example'     => '[drope_delivery_status]',
				'block'       => 'drope-delivery/store-status',
				'widget'      => 'drope-delivery-store-status',
				'icon'        => 'BadgeCheck',
				'attributes'  => array(),
			),
			'hours'        => array(
				'view'        => 'hours',
				'title'       => 'Horários',
				'description' => 'Os horários de funcionamento da semana, com o dia de hoje em destaque.',
				'shortcode'   => 'drope_delivery_hours',
				'example'     => '[drope_delivery_hours]',
				'block'       => 'drope-delivery/hours',
				'widget'      => 'drope-delivery-hours',
				'icon'        => 'Clock',
				'attributes'  => array(),
			),
		);
	}

	/** Uma parte pela view do Renderer. */
	public static function byView( string $view ): ?array {
		foreach ( self::all() as $key => $embed ) {
			if ( $embed['view'] === $view ) {
				return $embed + array( 'key' => $key );
			}
		}
		return null;
	}

	/**
	 * Shortcodes do DROPE Delivery 2.x: continuam funcionando, agora com a loja nova. Os sem prefixo
	 * ([status_store], [produtos_destaque]) só aparecem em site que veio do 2.x (ver Shortcodes::registerUnprefixed()).
	 *
	 * @return list<array{shortcode:string, example:string, equivalent:?string, description:string}>
	 */
	public static function legacy(): array {
		$all = self::legacyAll();
		if ( Source::found() ) {
			return $all;
		}
		return array_values(
			array_filter(
				$all,
				static function ( array $item ): bool {
					return str_starts_with( $item['shortcode'], 'drope-delivery-' );
				}
			)
		);
	}

	/** @return list<array{shortcode:string, example:string, equivalent:?string, description:string}> */
	private static function legacyAll(): array {
		return array(
			array(
				'shortcode'   => 'drope-delivery-products',
				'example'     => '[drope-delivery-products]',
				'equivalent'  => 'store',
				'description' => 'Mostra a loja completa.',
			),
			array(
				'shortcode'   => 'drope-delivery-track-order',
				'example'     => '[drope-delivery-track-order]',
				'equivalent'  => 'tracking',
				'description' => 'Mostra o acompanhamento do pedido. Links antigos (?hash=) mostram só a etapa do pedido.',
			),
			array(
				'shortcode'   => 'status_store',
				'example'     => '[status_store]',
				'equivalent'  => 'store_status',
				'description' => 'Mostra se a loja está aberta ou fechada.',
			),
			array(
				'shortcode'   => 'produtos_destaque',
				'example'     => '[produtos_destaque]',
				'equivalent'  => 'products',
				'description' => 'Mostra até 12 produtos em destaque.',
			),
			array(
				'shortcode'   => 'drope-delivery-orders',
				'example'     => '[drope-delivery-orders]',
				'equivalent'  => null,
				'description' => 'O painel de pedidos antigo. Agora mostra, só para a equipe, um atalho para o gestor de pedidos.',
			),
		);
	}

	/**
	 * Shortcode equivalente a uma view com atributos (o Elementor grava isso no
	 * conteúdo da página: se ele for desativado, a loja continua aparecendo).
	 */
	public static function shortcode( string $view, array $atts = array() ): string {
		$embed = self::byView( $view );
		if ( null === $embed ) {
			return '';
		}

		$atts  = View::clean( $view, $atts );
		$parts = array();

		foreach ( $atts as $name => $value ) {
			if ( in_array( $name, array( 'token', 'legacy_hash' ), true ) ) {
				continue; // dados da visita, não da página.
			}
			if ( is_bool( $value ) ) {
				$defaults = array(
					'search'     => true,
					'categories' => true,
					'featured'   => false,
				);
				if ( isset( $defaults[ $name ] ) && $defaults[ $name ] === $value ) {
					continue;
				}
				$value = $value ? 'sim' : 'nao';
			} elseif ( '' === $value || ( 'columns' === $name && 0 === $value ) || ( 'limit' === $name && View::PRODUCTS_LIMIT_DEFAULT === $value ) ) {
				continue;
			}
			$parts[] = sprintf( '%s="%s"', $name, str_replace( array( '"', '[', ']' ), '', (string) $value ) );
		}

		return '[' . $embed['shortcode'] . ( $parts ? ' ' . implode( ' ', $parts ) : '' ) . ']';
	}
}
