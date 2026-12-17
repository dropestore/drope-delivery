<?php
/**
 * Modelo de página "DROPE Delivery: tela cheia": desenha só o conteúdo da
 * página (the_content), sem o cabeçalho e o rodapé do tema, como um app.
 * O que o lojista puser na página (título, bloco da loja, shortcode) aparece.
 *
 * Escolha em Páginas › Editar › Modelo, ou grave _wp_page_template =
 * Urls::CANVAS_TEMPLATE ('drope-delivery-canvas').
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

defined( 'ABSPATH' ) || exit;

final class Canvas {

	/** Estilo sem arquivo (só o CSS em linha) da página tela cheia. */
	public const STYLE_HANDLE = 'drope-delivery-canvas';

	/** A página sem as margens do tema e com o fundo da loja. */
	public const CSS = 'html,body{margin:0!important;padding:0!important;background:#f9fafb}body.dd-canvas{--dd-page-bg:#f9fafb}body.dd-canvas .dd-canvas-content>*{max-width:none;margin-left:0;margin-right:0}';

	/**
	 * wp_enqueue_scripts (prioridade 999, depois dos estilos do tema): o CSS da
	 * tela cheia pelas funções do WordPress, só na página com o modelo. Sai no
	 * wp_head (modelo do plugin ou cópia dele no tema).
	 */
	public static function styles(): void {
		if ( ! self::active() ) {
			return;
		}
		wp_register_style( self::STYLE_HANDLE, false, array(), DROPE_DELIVERY_VERSION );
		wp_add_inline_style( self::STYLE_HANDLE, self::CSS );
		wp_enqueue_style( self::STYLE_HANDLE );
	}

	/** theme_page_templates: aparece na lista de modelos de página. */
	public static function register( $templates ): array {
		$templates                          = is_array( $templates ) ? $templates : array();
		$templates[ Urls::CANVAS_TEMPLATE ] = 'DROPE Delivery: tela cheia';
		return $templates;
	}

	/** template_include: usa o nosso arquivo quando a página escolheu o modelo. */
	public static function template( $template ) {
		if ( ! is_singular() || Urls::CANVAS_TEMPLATE !== get_page_template_slug() ) {
			return $template;
		}
		$file = Templates::locate( 'canvas.php' );
		return '' !== $file && is_readable( $file ) ? $file : $template;
	}

	/** A página atual usa o modelo tela cheia? */
	public static function active(): bool {
		return is_singular() && Urls::CANVAS_TEMPLATE === get_page_template_slug();
	}
}
