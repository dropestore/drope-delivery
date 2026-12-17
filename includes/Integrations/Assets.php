<?php
/**
 * CSS da loja nas páginas montadas com shortcode, bloco ou Elementor.
 *
 * O Renderer (Loja online) enfileira o próprio CSS quando desenha; aqui ele
 * é pedido antes, no <head>, quando a página já tem uma parte da loja (sem
 * "piscar" sem estilo). Também monta as variáveis CSS que os blocos e os
 * widgets usam para trocar cor e cantos (contrato da Loja online:
 * --dd-accent, --dd-accent-contrast e --dd-radius) e as regras de fonte do
 * tema e cor do texto dos blocos (embedsCss).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Assets {

	/** Handle do CSS (e do JS) da loja, registrado pela Loja online no init. */
	public const STOREFRONT = 'drope-delivery-storefront';

	/** CSS pequeno dos blocos (só regras inline, sem arquivo). */
	public const EMBEDS = 'drope-delivery-embeds';

	/**
	 * Classe do wrapper do bloco com "usar a fonte do tema". Uma variável
	 * (--dd-font: inherit) herdaria só a variável do :root, não a fonte do
	 * tema: por isso a regra põe font-family: inherit direto na raiz da loja,
	 * com o mesmo peso do CSS dela (:is(.dd-sf,#dd_#dd_)) mais a classe.
	 */
	public const THEME_FONT_CLASS = 'dd-embed--theme-font';

	public static function hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 20 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueueForContent' ), 20 );
	}

	public static function register(): void {
		wp_register_style( self::EMBEDS, false, array(), DROPE_DELIVERY_VERSION );
		wp_add_inline_style( self::EMBEDS, self::embedsCss() );
	}

	/**
	 * Regras dos blocos (as mesmas estão no editor, em blocks/editor.css).
	 *
	 * - Fonte do tema: font-family: inherit na raiz da loja.
	 * - Cor do texto (só no bloco Horários, que não tem cartões brancos): a
	 *   loja pinta o texto com --dd-ink*, então as variáveis passam a seguir
	 *   a cor escolhida (currentColor) e os tons de apoio ficam mais claros.
	 *   Sem color-mix(), o navegador usa a cor cheia.
	 * - Espaço entre blocos (só no site; o editor tem o dele): em temas que
	 *   imprimem o conteúdo sem o layout de blocos (Hello Elementor, Astra...),
	 *   blocos seguidos ficariam colados. Peso zero (:where), como os blocos do
	 *   WordPress: o espaçamento do tema de blocos e a margem do bloco vencem.
	 * - Colunas escolhidas no bloco ou shortcode de produtos (View::columnsClass()):
	 *   N colunas a partir de 768px de largura da loja; abaixo, até 2.
	 */
	public static function embedsCss(): string {
		$root  = ':is(.dd-sf,#dd_#dd_)';
		$hours = '.dd-embed--hours.has-text-color ' . $root;
		$grid  = ' ' . $root . ' .dd-grid{grid-template-columns:';
		// Num grupo flex do WordPress, o bloco cuja raiz é um @container da loja precisa de
		// largura definida: com a automática ele encolhe ou fica com a altura errada. Fora
		// do flex não: width:100% estragaria o "largura total" (margens negativas).
		return ':where(.dd-embed:not(:last-child)){margin-block-end:var(--wp--style--block-gap,24px)}'
			. '.is-layout-flex>.dd-embed:is(.dd-embed--app,.dd-embed--products,.dd-embed--categories){width:100%;align-self:stretch}'
			. '.' . self::THEME_FONT_CLASS . ' ' . $root . '{font-family:inherit}'
			. $hours . '{color:inherit;--dd-ink:currentColor;--dd-ink-2:currentColor;--dd-ink-3:color-mix(in srgb,currentColor 82%,transparent);--dd-muted:color-mix(in srgb,currentColor 72%,transparent)}'
			. $hours . ' .dd-hours :is(th,td){border-bottom-color:color-mix(in srgb,currentColor 16%,transparent)}'
			. '.dd-embed-cols-1' . $grid . 'minmax(0,1fr)}'
			. ':is(.dd-embed-cols-2,.dd-embed-cols-3,.dd-embed-cols-4)' . $grid . 'repeat(2,minmax(0,1fr))}'
			. '@container dd (min-width:768px){'
			. '.dd-embed-cols-3' . $grid . 'repeat(3,minmax(0,1fr))}'
			. '.dd-embed-cols-4' . $grid . 'repeat(4,minmax(0,1fr))}}';
	}

	/** Pede o CSS dos blocos (depois do <head>, o WordPress imprime no rodapé). */
	public static function enqueueEmbeds(): void {
		if ( ! wp_style_is( self::EMBEDS, 'registered' ) ) {
			self::register();
		}
		wp_enqueue_style( self::EMBEDS );
	}

	/** Página com shortcode ou bloco da loja: CSS da loja já no <head>. */
	public static function enqueueForContent(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$content = (string) $post->post_content;
		if ( ! self::contentHasEmbed( $content ) ) {
			return;
		}
		self::enqueueStyles();
		// Regras dos blocos e das colunas do shortcode de produtos (inline, poucos bytes).
		self::enqueueEmbeds();
	}

	/** O conteúdo tem um bloco ou shortcode da loja? */
	public static function contentHasEmbed( string $content ): bool {
		if ( '' === $content ) {
			return false;
		}
		if ( str_contains( $content, '<!-- wp:drope-delivery/' ) ) {
			return true;
		}
		if ( ! str_contains( $content, '[' ) ) {
			return false;
		}
		$tags = array_merge( array_keys( Shortcodes::SHORTCODES ), array_keys( Shortcodes::MAIN ), Shortcodes::LEGACY );
		foreach ( $tags as $tag ) {
			if ( str_contains( $content, '[' . $tag ) && has_shortcode( $content, $tag ) ) {
				return true;
			}
		}
		return false;
	}

	public static function enqueueStyles(): void {
		foreach ( self::styleHandles() as $handle ) {
			if ( wp_style_is( $handle, 'registered' ) ) {
				wp_enqueue_style( $handle );
			}
		}
	}

	/**
	 * Handles de CSS da loja.
	 *
	 * @return string[]
	 */
	public static function styleHandles(): array {
		$handles  = array( self::STOREFRONT );
		$renderer = '\\DropeDelivery\\Storefront\\Renderer';
		if ( class_exists( $renderer ) && method_exists( $renderer, 'assets' ) ) {
			try {
				$assets  = (array) $renderer::assets();
				$handles = array_merge( $handles, (array) ( $assets['styles'] ?? array() ) );
			} catch ( \Throwable $e ) {
				// Fica só o handle combinado.
				unset( $e );
			}
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $handles ) ) ) );
	}

	/**
	 * Variáveis CSS a partir das escolhas de um bloco (a loja lê por herança).
	 * A fonte do tema não é variável: veja THEME_FONT_CLASS.
	 *
	 * @param array{accent?:mixed, radius?:mixed} $opts
	 */
	public static function styleVars( array $opts ): string {
		$css = array();

		$accent = isset( $opts['accent'] ) ? self::hex( (string) $opts['accent'] ) : '';
		if ( '' !== $accent ) {
			$css[] = '--dd-accent:' . $accent;
			foreach ( self::accentVars( $accent ) as $name => $value ) {
				$css[] = $name . ':' . $value;
			}
		}
		if ( isset( $opts['radius'] ) && is_numeric( $opts['radius'] ) ) {
			$css[] = '--dd-radius:' . max( 0, min( 48, (int) $opts['radius'] ) ) . 'px';
		}

		return implode( ';', $css );
	}

	/**
	 * Tons que a loja tira da cor de destaque, com as mesmas contas do :root dela
	 * (Storefront\Assets::cssVars): texto sobre a cor, cor de preços e links e os
	 * tons claro, suave e escuro (celular antigo não tem color-mix()). Sem isso, um
	 * bloco ou widget com outra cor mudaria os botões, mas não os preços.
	 *
	 * @param bool $contrast false quando o texto sobre a cor foi escolhido à mão.
	 * @return array<string,string> nome da variável (com "--") => valor
	 */
	public static function accentVars( string $accent, bool $contrast = true ): array {
		$accent = self::hex( $accent );
		if ( '' === $accent ) {
			return array();
		}
		$vars  = array();
		$color = '\\DropeDelivery\\Storefront\\Color';
		if ( class_exists( $color ) ) {
			try {
				if ( $contrast ) {
					$vars['--dd-accent-contrast'] = $color::readableOn( $accent );
				}
				$vars['--dd-accent-text']  = $color::textOnWhite( $accent );
				$vars['--dd-accent-light'] = $color::mix( $accent, '#ffffff', 0.9 );
				$vars['--dd-accent-soft']  = $color::mix( $accent, '#ffffff', 0.8 );
				$vars['--dd-accent-dark']  = $color::mix( $accent, '#000000', 0.18 );
				return $vars;
			} catch ( \Throwable $e ) {
				unset( $e );
				$vars = array();
			}
		}
		if ( $contrast ) {
			$vars['--dd-accent-contrast'] = self::contrast( $accent );
		}
		$vars['--dd-accent-text'] = $accent;
		return $vars;
	}

	/**
	 * Cor em "#rrggbb": aceita #rgb, #rrggbb, #rrggbbaa (sem a transparência) e
	 * rgb()/rgba(), que o seletor de cor do Elementor também devolve. Outra coisa: ''.
	 */
	public static function hex( string $color ): string {
		$color = strtolower( trim( $color ) );
		if ( preg_match( '/^#([0-9a-f]{6})(?:[0-9a-f]{2})?$/', $color, $m ) ) {
			return '#' . $m[1];
		}
		if ( preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $color, $m ) ) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		if ( preg_match( '/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})/', $color, $m ) ) {
			return sprintf( '#%02x%02x%02x', min( 255, (int) $m[1] ), min( 255, (int) $m[2] ), min( 255, (int) $m[3] ) );
		}
		return '';
	}

	/**
	 * Texto legível sobre a cor: branco, ou quase preto só em cores claras (a
	 * mesma regra da loja, Storefront\Color::readableOn: branco a partir de 2,5:1).
	 */
	public static function contrast( string $hex ): string {
		$color = '\\DropeDelivery\\Storefront\\Color';
		if ( class_exists( $color ) && method_exists( $color, 'readableOn' ) ) {
			return (string) $color::readableOn( self::hex( $hex ) ?: '#ff7e01' );
		}
		$hex = ltrim( self::hex( $hex ), '#' );
		if ( 6 !== strlen( $hex ) ) {
			return '#ffffff';
		}

		$channel = static function ( string $pair ): float {
			$c = hexdec( $pair ) / 255;
			return $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		};
		$lum = 0.2126 * $channel( substr( $hex, 0, 2 ) ) + 0.7152 * $channel( substr( $hex, 2, 2 ) ) + 0.0722 * $channel( substr( $hex, 4, 2 ) );

		// Contraste do branco (WCAG): a partir de 2,5:1 fica branco, como na loja.
		return ( 1.05 / ( $lum + 0.05 ) ) >= 2.5 ? '#ffffff' : '#1a1a1a';
	}

	/**
	 * Variáveis da loja no :root, para os editores. Usa as da própria loja
	 * (Storefront\Assets::cssVars); sem ela, só as cores.
	 */
	public static function rootVars(): string {
		$store = '\\DropeDelivery\\Storefront\\Assets';
		if ( class_exists( $store ) && method_exists( $store, 'cssVars' ) ) {
			try {
				return (string) $store::cssVars();
			} catch ( \Throwable $e ) {
				unset( $e ); // Segue com as cores.
			}
		}
		$accent = self::hex( Settings::string( 'primary_color', '#FF7E01' ) ) ?: '#ff7e01';
		$vars   = array( '--dd-accent' => $accent ) + self::accentVars( $accent );
		$css    = '';
		foreach ( $vars as $name => $value ) {
			$css .= $name . ':' . $value . ';';
		}
		return ':root{' . $css . '}';
	}
}
