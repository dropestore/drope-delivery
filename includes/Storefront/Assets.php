<?php
/**
 * CSS e JS da loja online (gerados por build/vite.storefront.config.ts em
 * assets/storefront, com hash no nome e manifest.json).
 *
 * Handles fixos, registrados no init (prioridade 20):
 *   estilo  drope-delivery-storefront   (CSS com escopo .dd-sf + variáveis no :root)
 *   script  drope-delivery-storefront   (um arquivo só, defer, no rodapé)
 *
 * Só são enfileirados nas páginas que usam a loja: Renderer::render() pede,
 * e Page::isStore() adianta o CSS para o <head> quando já sabe de antemão.
 *
 * Variáveis CSS (declaradas no :root; um bloco/widget pode sobrepor num
 * elemento pai): --dd-accent, --dd-accent-contrast, --dd-accent-text,
 * --dd-accent-large (3:1, só para texto grande), --dd-radius, --dd-font.
 *
 * PRO e extensões: Assets::extension( $id, $dir, $url, $args ) registra o JS
 * e o CSS de loja delas (build/vite.storefront-plugin.config.ts), com os
 * handles drope-delivery-storefront-<id>, carregados só onde a loja carrega
 * e depois do núcleo (docs/contratos.md §7.2).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Assets {

	public const HANDLE = 'drope-delivery-storefront';

	/** Fontes do sistema (o mais perto do visual do SaaS sem baixar fonte de terceiros). */
	public const FONT_STACK = 'Nunito, ui-rounded, ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif';

	/**
	 * Transição entre páginas do WordPress 7.2 (o wp-admin liga a de todas as telas): a loja aceita a que
	 * chega (vai junto do CSS da loja). Sem isso, ao abrir a loja pelo wp-admin, o Chrome cancela a
	 * transição e mostra "InvalidStateError: Transition was aborted because of invalid state.
	 * ViewTransition opt-in disabled". Igual ao painel (Admin\AppPage).
	 */
	private const VIEW_TRANSITION_CSS = '@media (prefers-reduced-motion:no-preference){@view-transition{navigation:auto}}';

	/** Na saída a loja não começa transição nenhuma, como antes (nem entre duas páginas da loja). */
	private const LEAVE_NO_TRANSITION = 'addEventListener("pageswap",function(e){var v=e.viewTransition;if(v){v.ready.catch(function(){});v.skipTransition()}});';

	private static ?array $entry = null;

	/**
	 * Extensões com JS/CSS de loja: id => {js, css, args}.
	 *
	 * @var array<string, array{js:?string, css:?string, args:array}>
	 */
	private static array $extensions = array();

	public static function register(): void {
		$entry = self::entry();

		if ( null !== $entry['css'] && ! wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_register_style( self::HANDLE, $entry['css'], array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- nome com hash.
			wp_add_inline_style( self::HANDLE, self::cssVars() );
			wp_add_inline_style( self::HANDLE, self::VIEW_TRANSITION_CSS );
		}
		if ( null !== $entry['js'] && ! wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_register_script(
				self::HANDLE,
				$entry['js'],
				array(),
				null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- nome com hash.
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_add_inline_script( self::HANDLE, self::LEAVE_NO_TRANSITION, 'before' );
		}

		foreach ( array_keys( self::$extensions ) as $id ) {
			self::registerExtension( $id );
		}
	}

	/**
	 * JS e CSS de loja de uma extensão (ou do PRO), lidos do manifest.json do
	 * build (build/vite.storefront-plugin.config.ts gera em <plugin>/assets/storefront).
	 *
	 * Carregam só nas páginas que usam a loja, depois do núcleo: script com
	 * defer no rodapé e estilo com o mesmo escopo (.dd-sf). Handles:
	 * drope-delivery-storefront-<id>. No JS, registre-se com o mesmo id
	 * (onStore('<id>', ...)): a loja espera por ele antes de ligar o Alpine.
	 *
	 *   add_action( 'init', static function () {
	 *       \DropeDelivery\Storefront\Assets::extension(
	 *           'etiquetas',
	 *           __DIR__ . '/assets/storefront',
	 *           plugins_url( 'assets/storefront', __FILE__ ),
	 *           array( 'data' => static fn () => array( 'cores' => true ) ) // boot.ext.etiquetas
	 *       );
	 *   } );
	 *
	 * Args: data (array ou função que devolve array: vai em boot.ext.<id>; nada
	 * pessoal, a página fica em cache), deps (handles de script a mais),
	 * style_deps (handles de estilo a mais), when (função: false = não carrega
	 * nesta página).
	 *
	 * @param array{data?:array|callable, deps?:string[], style_deps?:string[], when?:callable} $args
	 * @return bool false se o id for inválido ou o build não existir
	 */
	public static function extension( string $id, string $dir, string $url, array $args = array() ): bool {
		if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,39}$/', $id ) ) {
			_doing_it_wrong( __METHOD__, esc_html( 'Id de extensão inválido: use letras minúsculas, números, - e _.' ), '3.0.0' );
			return false;
		}
		$entry = self::manifest( untrailingslashit( $dir ), untrailingslashit( $url ) );
		if ( null === $entry['js'] && null === $entry['css'] ) {
			return false;
		}

		self::$extensions[ $id ] = array(
			'js'   => $entry['js'],
			'css'  => $entry['css'],
			'args' => $args,
		);
		// Antes do init, Assets::register() (init 20) registra.
		if ( did_action( 'init' ) ) {
			self::registerExtension( $id );
		}
		return true;
	}

	/** Handle do JS/CSS de loja de uma extensão. */
	public static function extensionHandle( string $id ): string {
		return self::HANDLE . '-' . $id;
	}

	private static function registerExtension( string $id ): void {
		$ext    = self::$extensions[ $id ] ?? null;
		$handle = self::extensionHandle( $id );
		if ( null === $ext ) {
			return;
		}
		$args = $ext['args'];

		if ( null !== $ext['css'] && ! wp_style_is( $handle, 'registered' ) ) {
			$deps = array_merge( array( self::HANDLE ), array_map( 'strval', (array) ( $args['style_deps'] ?? array() ) ) );
			wp_register_style( $handle, $ext['css'], $deps, null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- nome com hash.
		}
		if ( null !== $ext['js'] && ! wp_script_is( $handle, 'registered' ) ) {
			$deps = array_merge( array( self::HANDLE ), array_map( 'strval', (array) ( $args['deps'] ?? array() ) ) );
			wp_register_script(
				$handle,
				$ext['js'],
				$deps,
				null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- nome com hash.
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
	}

	/** A extensão carrega nesta página? (args.when) */
	private static function wanted( string $id ): bool {
		$when = self::$extensions[ $id ]['args']['when'] ?? null;
		if ( ! is_callable( $when ) ) {
			return true;
		}
		try {
			return (bool) call_user_func( $when );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Enfileira o JS e/ou o CSS das extensões (junto com o da loja).
	 *
	 * @return string[] handles de estilo enfileirados agora
	 */
	public static function enqueueExtensions( bool $scripts = true, bool $styles = true ): array {
		$out = array();
		foreach ( self::$extensions as $id => $ext ) {
			if ( ! self::wanted( $id ) ) {
				continue;
			}
			self::registerExtension( $id );
			$handle = self::extensionHandle( $id );
			if ( $scripts && null !== $ext['js'] && wp_script_is( $handle, 'registered' ) ) {
				wp_enqueue_script( $handle );
			}
			if ( $styles && null !== $ext['css'] && wp_style_is( $handle, 'registered' ) && ! wp_style_is( $handle, 'done' ) ) {
				wp_enqueue_style( $handle );
				$out[] = $handle;
			}
		}
		return $out;
	}

	/**
	 * O que o boot leva das extensões: ids com JS nesta página (a loja espera
	 * por eles) e os dados de cada uma (boot.ext.<id>).
	 *
	 * @return array{ids: string[], data: array<string, array>}
	 */
	public static function extensionBoot(): array {
		$ids  = array();
		$data = array();
		foreach ( self::$extensions as $id => $ext ) {
			$handle = self::extensionHandle( $id );
			if ( null !== $ext['js'] && wp_script_is( $handle, 'enqueued' ) ) {
				$ids[] = $id;
			}
			if ( ! array_key_exists( 'data', $ext['args'] ) || ( ! wp_script_is( $handle, 'enqueued' ) && ! wp_style_is( $handle, 'enqueued' ) && ! wp_style_is( $handle, 'done' ) ) ) {
				continue;
			}
			$value = $ext['args']['data'];
			try {
				$value = is_callable( $value ) ? call_user_func( $value ) : $value;
			} catch ( \Throwable $e ) {
				$value = array();
			}
			if ( is_array( $value ) || is_object( $value ) ) {
				$data[ $id ] = (array) $value;
			}
		}
		return array(
			'ids'  => $ids,
			'data' => $data,
		);
	}

	/** O build da loja existe? */
	public static function built(): bool {
		$entry = self::entry();
		return null !== $entry['js'] && null !== $entry['css'];
	}

	/** Só o CSS (no <head>, quando a página já é da loja). */
	public static function enqueueStyle(): void {
		if ( wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_enqueue_style( self::HANDLE );
			self::enqueueExtensions( false, true );
		}
	}

	/**
	 * CSS + JS. Se o <head> já foi impresso e o CSS ainda não, devolve a tag
	 * do CSS para ir junto do HTML (evita a loja aparecer sem estilo).
	 */
	public static function enqueue(): string {
		if ( ! did_action( 'init' ) ) {
			return '';
		}
		if ( ! wp_style_is( self::HANDLE, 'registered' ) && ! wp_script_is( self::HANDLE, 'registered' ) ) {
			self::register();
		}
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_enqueue_script( self::HANDLE );
			self::enqueueExtensions( true, false );
		}
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			return '';
		}
		if ( did_action( 'wp_head' ) ) {
			// O <head> já saiu: o CSS (da loja e das extensões) vai junto do HTML.
			$late = array();
			if ( ! wp_style_is( self::HANDLE, 'done' ) ) {
				$late[] = self::HANDLE;
			}
			$late = array_merge( $late, self::enqueueExtensions( false, true ) );
			if ( array() === $late ) {
				return '';
			}
			ob_start();
			wp_print_styles( $late );
			return (string) ob_get_clean();
		}
		wp_enqueue_style( self::HANDLE );
		self::enqueueExtensions( false, true );
		return '';
	}

	/**
	 * Variáveis da loja no :root (cores da loja).
	 *
	 * Os tons claros (--dd-accent-light/-soft) e o escuro (--dd-accent-dark)
	 * saem prontos daqui: celular antigo não tem color-mix(). Navegador novo
	 * recalcula os tons a partir do --dd-accent do elemento (widget com outra cor).
	 */
	public static function cssVars(): string {
		$accent   = Color::hex( Settings::string( 'primary_color' ), '#FF7E01' );
		$contrast = Color::readableOn( $accent );
		$text     = Color::textOnWhite( $accent );
		$large    = Color::textOnWhite( $accent, 3.0 );

		/**
		 * Variáveis CSS da loja (nome sem "--" => valor).
		 *
		 * @param array<string,string> $vars
		 */
		$vars = (array) apply_filters(
			'drope_delivery_storefront_css_vars',
			array(
				'dd-accent'          => $accent,
				'dd-accent-contrast' => $contrast,
				'dd-accent-text'     => $text,
				'dd-accent-large'    => $large,
				'dd-accent-light'    => Color::mix( $accent, '#ffffff', 0.9 ),
				'dd-accent-soft'     => Color::mix( $accent, '#ffffff', 0.8 ),
				'dd-accent-dark'     => Color::mix( $accent, '#000000', 0.18 ),
				'dd-radius'          => '18px',
				'dd-font'            => self::FONT_STACK,
			)
		);

		$css = '';
		foreach ( $vars as $name => $value ) {
			$name  = preg_replace( '/[^a-z0-9-]/', '', strtolower( (string) $name ) );
			$value = str_replace( array( '<', '>', '{', '}', ';' ), '', (string) $value );
			if ( '' !== $name && '' !== trim( $value ) ) {
				$css .= '--' . $name . ':' . $value . ';';
			}
		}
		return ':root{' . $css . '}';
	}

	/**
	 * Arquivos do build pelo manifest.json.
	 *
	 * @return array{js:?string, css:?string}
	 */
	public static function entry(): array {
		if ( null === self::$entry ) {
			self::$entry = self::manifest( DROPE_DELIVERY_DIR . 'assets/storefront', DROPE_DELIVERY_URL . 'assets/storefront' );
		}
		return self::$entry;
	}

	/**
	 * JS e CSS de entrada de um build da loja (manifest.json do Vite).
	 *
	 * @return array{js:?string, css:?string}
	 */
	public static function manifest( string $dir, string $url ): array {
		$out  = array(
			'js'  => null,
			'css' => null,
		);
		$file = $dir . '/manifest.json';
		if ( is_readable( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$manifest = json_decode( (string) file_get_contents( $file ), true );
			foreach ( is_array( $manifest ) ? $manifest : array() as $chunk ) {
				if ( empty( $chunk['isEntry'] ) || empty( $chunk['file'] ) ) {
					continue;
				}
				$asset = $url . '/' . ltrim( (string) $chunk['file'], '/' );
				if ( str_ends_with( (string) $chunk['file'], '.css' ) ) {
					$out['css'] = $asset; // build só de CSS
					continue;
				}
				$out['js'] = $asset;
				if ( ! empty( $chunk['css'][0] ) ) {
					$out['css'] = $url . '/' . ltrim( (string) $chunk['css'][0], '/' );
				}
				break;
			}
			if ( null === $out['css'] && ! empty( $manifest['style.css']['file'] ) ) {
				$out['css'] = $url . '/' . ltrim( (string) $manifest['style.css']['file'], '/' );
			}
		}

		return $out;
	}
}
