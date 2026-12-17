<?php
/**
 * Elementor: categoria "DROPE Delivery", widgets e tags dinâmicas.
 *
 * Só pendura ganchos "elementor/*": sem o Elementor ativo eles nunca rodam e
 * nenhuma classe que depende dele é carregada. Compatível com o Elementor
 * 3.5+ e 4.x (widgets clássicos, que o 4.x continua aceitando).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor;

use DropeDelivery\Integrations\Pages;

defined( 'ABSPATH' ) || exit;

final class Loader {

	public const CATEGORY  = 'drope-delivery';
	public const TAG_GROUP = 'drope-delivery';

	/** Widgets, na ordem do painel do Elementor. */
	public const WIDGETS = array(
		Widgets\Store::class,
		Widgets\Products::class,
		Widgets\Categories::class,
		Widgets\CartButton::class,
		Widgets\StoreStatus::class,
		Widgets\Hours::class,
		Widgets\Tracking::class,
		Widgets\LegacyDeliveryPage::class,
	);

	public const TAGS = array(
		Tags\StoreName::class,
		Tags\StoreStatus::class,
		Tags\TodayHours::class,
		Tags\WhatsappLink::class,
		Tags\StoreLink::class,
		Tags\MinimumOrder::class,
		Tags\DeliveryTime::class,
	);

	public static function hooks(): void {
		add_action( 'elementor/elements/categories_registered', array( self::class, 'category' ) );
		add_action( 'elementor/widgets/register', array( self::class, 'widgets' ) );
		add_action( 'elementor/dynamic_tags/register', array( self::class, 'tags' ) );
		add_action( 'elementor/preview/enqueue_styles', array( self::class, 'previewStyles' ) );
		add_action( 'init', array( self::class, 'registerCss' ), 21 ); // depois de Assets::register (20)
		add_filter( 'elementor/frontend/print_google_fonts', array( self::class, 'googleFonts' ) );
	}

	/**
	 * Fontes do Google do Elementor (as do kit, ex.: Roboto e Roboto Slab) na página da loja e na do
	 * acompanhamento: a loja usa a própria fonte, então essas folhas só atrasam a abertura e mandam
	 * o IP do cliente ao Google. Só tira em tela cheia (sem cabeçalho do tema) e quando a página tem
	 * apenas peças do DROPE sem fonte escolhida no Elementor; em qualquer outro caso, nada muda.
	 *
	 * @param mixed $print Valor do filtro elementor/frontend/print_google_fonts.
	 * @return mixed
	 */
	public static function googleFonts( $print ) {
		if ( ! $print || is_admin() || ! is_page() || self::isEditor() ) {
			return $print;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || ! in_array( (int) $post->ID, array( Pages::id( 'store' ), Pages::id( 'track' ) ), true ) ) {
			return $print;
		}
		if ( 'canvas' !== Pages::layoutOf( (string) get_page_template_slug( $post ) ) ) {
			return $print;
		}
		return self::onlyDrope( $post ) ? false : $print;
	}

	/** A página só tem peças do DROPE com a fonte da loja (widgets ou blocos sem outra fonte, ou o shortcode sozinho)? */
	private static function onlyDrope( \WP_Post $post ): bool {
		$builder = Pages::builderOf( $post );
		if ( 'elementor' === $builder ) {
			$data = (string) get_post_meta( $post->ID, '_elementor_data', true );
			if ( ! preg_match_all( '/"widgetType":"([^"]+)"/', $data, $m ) ) {
				return false;
			}
			foreach ( $m[1] as $type ) {
				if ( ! str_starts_with( $type, 'drope-delivery' ) ) {
					return false;
				}
			}
			// Fonte escolhida num widget (Tipografia), a fonte global do kit ou "Usar a fonte do site" (a
			// do site pode ser do Google, pelo kit): o Elementor precisa dela.
			return ! preg_match( '/_font_family":"[^"]|globals\\\\?\/typography|"dd_inherit_font":"yes"/', $data );
		}
		if ( 'blocks' === $builder ) {
			foreach ( parse_blocks( (string) $post->post_content ) as $block ) {
				$name = (string) ( $block['blockName'] ?? '' );
				if ( '' === $name ? '' !== trim( (string) ( $block['innerHTML'] ?? '' ) ) : ! str_starts_with( $name, 'drope-delivery/' ) ) {
					return false;
				}
				if ( ! empty( $block['attrs']['inheritFont'] ) ) {
					return false; // "Usar a fonte do site".
				}
			}
			return true;
		}
		return 'shortcode' === $builder && (bool) preg_match( '/^\s*\[[^\[\]]+\]\s*$/', (string) $post->post_content );
	}

	/**
	 * Cor global do Elementor ("globals/colors?id=primary") em hexadecimal, pelo kit
	 * ativo. '' se não achar.
	 */
	public static function globalColor( string $ref ): string {
		if ( ! self::active() || ! preg_match( '/[?&]id=([\w-]+)/', $ref, $m ) ) {
			return '';
		}
		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit_for_frontend();
			if ( ! is_object( $kit ) ) {
				return '';
			}
			foreach ( array( 'system_colors', 'custom_colors' ) as $group ) {
				foreach ( (array) $kit->get_settings_for_display( $group ) as $color ) {
					if ( is_array( $color ) && ( $color['_id'] ?? '' ) === $m[1] ) {
						return (string) ( $color['color'] ?? '' );
					}
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return '';
	}

	/** Regras dos widgets que dependem dos aparelhos do Elementor (no CSS pequeno dos blocos). */
	public static function registerCss(): void {
		if ( self::active() && wp_style_is( \DropeDelivery\Integrations\Assets::EMBEDS, 'registered' ) ) {
			wp_add_inline_style( \DropeDelivery\Integrations\Assets::EMBEDS, self::css() );
		}
	}

	/**
	 * "Produtos" com colunas escolhidas só para telas maiores: no tablet, 5 ou 6
	 * colunas viram 3; no celular, 3 ou mais viram 2. Quem escolhe no aparelho
	 * (classe dd-cols-tablet-* / dd-cols-mobile-*) fica com a própria escolha.
	 * Peso maior que o do CSS do controle, para valer dentro da media query.
	 */
	public static function css(): string {
		$mobile = 767;
		$tablet = 1024;
		try {
			$breakpoints = \Elementor\Plugin::$instance->breakpoints ?? null;
			if ( is_object( $breakpoints ) && method_exists( $breakpoints, 'get_breakpoints' ) ) {
				$found  = $breakpoints->get_breakpoints();
				$mobile = isset( $found['mobile'] ) ? (int) $found['mobile']->get_value() : $mobile;
				$tablet = isset( $found['tablet'] ) ? (int) $found['tablet']->get_value() : $tablet;
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Fica o padrão do Elementor (767 e 1024).
		}

		$widget = '.elementor .elementor-widget-drope-delivery-products';
		$grid   = ' :is(.dd-sf,#dd_#dd_) .dd-grid';
		$any    = static function ( string $prefix, array $numbers ): string {
			return ':is(' . implode( ',', array_map( static fn( int $n ): string => '.' . $prefix . $n, $numbers ) ) . ')';
		};

		// Largura definida nos widgets cuja raiz é um @container da loja (inline-size): num
		// contêiner do Elementor (flexbox) com largura automática, o navegador mede a altura
		// numa largura errada (o widget fica mais baixo que o conteúdo e o de baixo sobrepõe)
		// e, em linha, o widget encolhe. "Em linha" e "Personalizada" (aba Avançado) valem.
		$wide = '.elementor-widget:is(.elementor-widget-drope-delivery-store,.elementor-widget-drope-delivery-products,.elementor-widget-drope-delivery-categories,.elementor-widget-drope-delivery-page)'
			. ':not(.elementor-widget__width-auto):not(.elementor-widget__width-initial){width:100%}';

		return $wide . '@media (max-width:' . $tablet . 'px){'
			. $widget . ':not([class*="dd-cols-tablet-"])' . $any( 'dd-cols-', array( 5, 6 ) ) . $grid
			. '{grid-template-columns:repeat(3,minmax(0,1fr))}}'
			. '@media (max-width:' . $mobile . 'px){'
			. $widget . ':not([class*="dd-cols-mobile-"])' . $any( 'dd-cols-tablet-', array( 3, 4, 5, 6 ) ) . $grid . ','
			. $widget . ':not([class*="dd-cols-mobile-"]):not([class*="dd-cols-tablet-"])' . $any( 'dd-cols-', array( 3, 4, 5, 6 ) ) . $grid
			. '{grid-template-columns:repeat(2,minmax(0,1fr))}}';
	}

	/** O Elementor está ativo (e carregado) neste site? */
	public static function active(): bool {
		$active = did_action( 'elementor/loaded' ) > 0 && class_exists( '\Elementor\Plugin' );

		/**
		 * Força o Elementor como inativo/ativo para o DROPE Delivery (testes).
		 *
		 * @param bool $active
		 */
		return (bool) apply_filters( 'drope_delivery_elementor_active', $active );
	}

	public static function version(): ?string {
		return defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : null;
	}

	/**
	 * @param \Elementor\Elements_Manager $manager
	 */
	public static function category( $manager ): void {
		if ( ! self::active() || ! is_object( $manager ) || ! method_exists( $manager, 'add_category' ) ) {
			return;
		}
		$manager->add_category(
			self::CATEGORY,
			array(
				'title'  => 'DROPE Delivery',
				'icon'   => 'eicon-cart-medium',
				'active' => true,
			)
		);
	}

	/**
	 * @param \Elementor\Widgets_Manager $manager
	 */
	public static function widgets( $manager ): void {
		if ( ! self::active() || ! is_object( $manager ) || ! method_exists( $manager, 'register' ) ) {
			return;
		}
		foreach ( self::WIDGETS as $class ) {
			$manager->register( new $class() );
		}
	}

	/**
	 * @param \Elementor\Core\DynamicTags\Manager $manager
	 */
	public static function tags( $manager ): void {
		if ( ! self::active() || ! is_object( $manager ) || ! method_exists( $manager, 'register' ) ) {
			return;
		}
		$manager->register_group( self::TAG_GROUP, array( 'title' => 'DROPE Delivery' ) );
		foreach ( self::TAGS as $class ) {
			$manager->register( new $class() );
		}
	}

	/** Prévia do editor: CSS da loja já carregado (os widgets são redesenhados por AJAX). */
	public static function previewStyles(): void {
		\DropeDelivery\Integrations\Assets::enqueueStyles();
		\DropeDelivery\Integrations\Assets::enqueueEmbeds();
	}

	/** Dentro do editor do Elementor (ou da prévia dele)? */
	public static function isEditor(): bool {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return false;
		}
		try {
			$plugin = \Elementor\Plugin::$instance;
			if ( isset( $plugin->editor ) && $plugin->editor->is_edit_mode() ) {
				return true;
			}
			return isset( $plugin->preview ) && $plugin->preview->is_preview_mode();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Lista para o painel (tela "Páginas e Elementor"). */
	public static function catalog(): array {
		return array(
			'widgets' => array(
				array(
					'title'       => 'Loja completa',
					'description' => 'O cardápio inteiro, com sacola e pedido.',
				),
				array(
					'title'       => 'Produtos',
					'description' => 'Vitrine com filtro de categoria, destaques, quantidade e colunas.',
				),
				array(
					'title'       => 'Categorias',
					'description' => 'As categorias do cardápio.',
				),
				array(
					'title'       => 'Botão da sacola',
					'description' => 'Quantidade de itens e atalho para o pedido.',
				),
				array(
					'title'       => 'Aberta ou fechada',
					'description' => 'Situação da loja agora.',
				),
				array(
					'title'       => 'Horários',
					'description' => 'Horários de funcionamento da semana.',
				),
				array(
					'title'       => 'Acompanhar pedido',
					'description' => 'As etapas do pedido em tempo real.',
				),
			),
			'tags'    => array(
				'Nome da loja',
				'Loja aberta ou fechada',
				'Horário de hoje',
				'Link do WhatsApp',
				'Link da loja',
				'Pedido mínimo',
				'Tempo de entrega',
			),
		);
	}
}
