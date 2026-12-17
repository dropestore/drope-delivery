<?php
/**
 * Blocos do editor do WordPress (categoria "DROPE Delivery").
 *
 * Cada bloco é desenhado no servidor pelo Renderer da loja (mesmo conteúdo do
 * shortcode e do widget do Elementor). No editor aparece uma prévia (HTML
 * estático, sem interação). Os arquivos ficam em drope-delivery/blocks: um
 * block.json por bloco e um script único para o editor (sem compilação).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

defined( 'ABSPATH' ) || exit;

final class Blocks {

	public const CATEGORY      = 'drope-delivery';
	public const EDITOR_SCRIPT = 'drope-delivery-blocks';
	public const EDITOR_STYLE  = 'drope-delivery-blocks-editor';

	/** Pasta do bloco => view do Renderer. */
	public const BLOCKS = array(
		'store'        => 'app',
		'tracking'     => 'tracking',
		'categories'   => 'categories',
		'products'     => 'products',
		'cart-button'  => 'cart_button',
		'store-status' => 'store_status',
		'hours'        => 'hours',
	);

	public static function hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
		add_filter( 'block_categories_all', array( self::class, 'category' ), 10, 1 );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editorData' ) );
		add_action( 'enqueue_block_assets', array( self::class, 'editorCanvasStyles' ) );
	}

	public static function register(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			self::EDITOR_SCRIPT,
			DROPE_DELIVERY_URL . 'blocks/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n', 'wp-data' ),
			self::version( 'blocks/editor.js' ),
			true
		);
		wp_register_style( self::EDITOR_STYLE, DROPE_DELIVERY_URL . 'blocks/editor.css', array(), self::version( 'blocks/editor.css' ) );

		foreach ( self::BLOCKS as $dir => $view ) {
			register_block_type(
				DROPE_DELIVERY_DIR . 'blocks/' . $dir,
				array(
					'render_callback' => static function ( $attributes, $content = '', $block = null ) use ( $view ): string {
						return self::render( $view, is_array( $attributes ) ? $attributes : array() );
					},
				)
			);
		}
	}

	/**
	 * Categoria "DROPE Delivery" no topo da lista de blocos.
	 *
	 * @param array $categories
	 */
	public static function category( $categories ): array {
		$categories = is_array( $categories ) ? $categories : array();
		foreach ( $categories as $category ) {
			if ( isset( $category['slug'] ) && self::CATEGORY === $category['slug'] ) {
				return $categories;
			}
		}
		array_unshift(
			$categories,
			array(
				'slug'  => self::CATEGORY,
				'title' => 'DROPE Delivery',
				'icon'  => null,
			)
		);
		return $categories;
	}

	/** Dados para os controles do editor (categorias do cardápio, links). */
	public static function editorData(): void {
		$data = array(
			'categories' => View::categoryOptions(),
			'pagesUrl'   => admin_url( 'admin.php?page=drope-delivery#/dashboard/paginas' ),
			'menuUrl'    => admin_url( 'admin.php?page=drope-delivery#/dashboard/categories' ),
			'limitMax'   => View::PRODUCTS_LIMIT_MAX,
			'columnsMax' => View::COLUMNS_MAX,
			'renderer'   => View::rendererAvailable(),
		);
		wp_add_inline_script( self::EDITOR_SCRIPT, 'window.DropeDeliveryBlocks = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/** Dentro do editor (iframe): cores da loja para a prévia ficar igual à loja. */
	public static function editorCanvasStyles(): void {
		if ( ! is_admin() ) {
			return;
		}
		wp_add_inline_style( self::EDITOR_STYLE, Assets::rootVars() );
	}

	/**
	 * Desenha o bloco: wrapper com as opções do bloco (cores, espaçamento,
	 * alinhamento) + a parte da loja.
	 */
	public static function render( string $view, array $attributes ): string {
		$editor = self::isEditorPreview();
		$html   = View::render( $view, self::atts( $view, $attributes ), $editor ? 'block-editor' : 'block' );
		if ( '' === $html || $editor ) {
			// Na prévia o editor já desenha o wrapper (useBlockProps) com as mesmas opções.
			return $html;
		}

		$extra = array( 'class' => 'dd-embed dd-embed--' . str_replace( '_', '-', $view ) );
		$align = (string) ( $attributes['textAlign'] ?? '' );
		if ( in_array( $align, array( 'left', 'center', 'right' ), true ) ) {
			$extra['class'] .= ' has-text-align-' . $align;
		}
		if ( ! empty( $attributes['inheritFont'] ) ) {
			$extra['class'] .= ' ' . Assets::THEME_FONT_CLASS;
		}
		if ( 'products' === $view ) {
			$columns = View::columnsClass( $attributes['columns'] ?? 0 );
			$extra['class'] .= '' !== $columns ? ' ' . $columns : '';
		}
		// Regras de fonte e cor dos blocos (inline, poucos bytes). Num bloco fora do
		// conteúdo da página (widget, template), o WordPress imprime no rodapé.
		Assets::enqueueEmbeds();
		$vars = Assets::styleVars(
			array(
				'accent' => $attributes['accentColor'] ?? '',
				'radius' => $attributes['radius'] ?? null,
			)
		);
		if ( '' !== $vars ) {
			$extra['style'] = $vars;
		}

		return sprintf( '<div %s>%s</div>', get_block_wrapper_attributes( $extra ), $html );
	}

	/** Atributos do bloco → atributos da view. */
	private static function atts( string $view, array $attributes ): array {
		switch ( $view ) {
			case 'app':
				return array(
					'category'   => $attributes['category'] ?? '',
					'search'     => $attributes['search'] ?? true,
					'categories' => $attributes['showCategories'] ?? true,
				);
			case 'products':
				return array(
					'category' => $attributes['category'] ?? '',
					'featured' => $attributes['featured'] ?? false,
					'limit'    => $attributes['limit'] ?? View::PRODUCTS_LIMIT_DEFAULT,
					'columns'  => $attributes['columns'] ?? 0,
				);
			case 'cart_button':
				return array( 'label' => $attributes['label'] ?? '' );
			default:
				return array();
		}
	}

	/** A prévia do editor (ServerSideRender) chama a REST com context=edit. */
	private static function isEditorPreview(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só decide o tipo de prévia.
		return defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['context'] ) && 'edit' === $_GET['context'];
	}

	private static function version( string $relative ): string {
		$file = DROPE_DELIVERY_DIR . $relative;
		return DROPE_DELIVERY_VERSION . ( is_file( $file ) ? '.' . filemtime( $file ) : '' );
	}
}
