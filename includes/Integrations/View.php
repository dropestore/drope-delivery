<?php
/**
 * Ponte entre os construtores de página (shortcodes, blocos, Elementor) e a
 * loja online.
 *
 * Toda peça da loja colocada numa página passa por aqui: os atributos são
 * limpos e conferidos, e quem desenha é o \DropeDelivery\Storefront\Renderer
 * (área Loja online). Sem o Renderer (versão incompleta ou erro), aparece um
 * aviso amigável no lugar, nunca uma tela quebrada.
 *
 * Views: app (loja completa), tracking (acompanhar pedido), categories,
 * products, cart_button, store_status e hours.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

use DropeDelivery\Catalog\Categories;
use DropeDelivery\Core\Cache;
use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class View {

	public const VIEWS = array( 'app', 'tracking', 'categories', 'products', 'cart_button', 'store_status', 'hours' );

	/** De onde a peça é desenhada (o Renderer devolve HTML estático nos editores). */
	public const CONTEXTS = array( 'shortcode', 'block', 'elementor', 'elementor-editor', 'block-editor' );

	/** Limites da vitrine de produtos. */
	public const PRODUCTS_LIMIT_MAX     = 48;
	public const PRODUCTS_LIMIT_DEFAULT = 12;
	public const COLUMNS_MAX            = 4;

	private const RENDERER = '\\DropeDelivery\\Storefront\\Renderer';

	/**
	 * Desenha uma parte da loja.
	 *
	 * @param string $view    uma de self::VIEWS
	 * @param array  $atts    atributos crus (shortcode, bloco ou widget)
	 * @param string $context uma de self::CONTEXTS
	 */
	public static function render( string $view, array $atts = array(), string $context = 'shortcode' ): string {
		if ( ! in_array( $view, self::VIEWS, true ) ) {
			return '';
		}

		$atts            = self::clean( $view, $atts );
		$atts['context'] = in_array( $context, self::CONTEXTS, true ) ? $context : 'shortcode';

		// Links de acompanhamento do 2.2.1 (?hash=) continuam abrindo, em qualquer construtor.
		if ( 'tracking' === $view && ! self::isEditorContext( $context ) && empty( $atts['token'] ) && empty( $atts['legacy_hash'] ) ) {
			$hash = self::legacyHashFromUrl();
			if ( '' !== $hash ) {
				$atts['legacy_hash'] = $hash;
			}
		}

		/**
		 * Atributos de uma parte da loja colocada numa página (shortcode, bloco ou widget).
		 *
		 * @param array  $atts atributos já conferidos (+ context)
		 * @param string $view app, tracking, categories, products, cart_button, store_status ou hours
		 */
		$atts = (array) apply_filters( 'drope_delivery_embed_atts', $atts, $view );

		if ( self::rendererAvailable() ) {
			try {
				$renderer = self::RENDERER;
				$html     = (string) $renderer::render( $view, $atts );
			} catch ( \Throwable $e ) {
				self::log( $e );
				$html = self::notice( $view, (string) $atts['context'], 'error' );
			}
			// Nos editores, uma peça vazia some e não dá para clicar nela: mostra o motivo.
			if ( self::isEditorContext( (string) $atts['context'] ) && self::isBlank( $html ) ) {
				$html = self::notice( $view, (string) $atts['context'], 'empty' );
			}
		} else {
			$html = self::notice( $view, (string) $atts['context'], 'missing' );
		}

		/**
		 * HTML de uma parte da loja colocada numa página.
		 *
		 * @param string $html
		 * @param string $view
		 * @param array  $atts
		 */
		return (string) apply_filters( 'drope_delivery_embed_html', $html, $view, $atts );
	}

	/** Dentro de um editor (Elementor ou de blocos)? */
	public static function isEditorContext( string $context ): bool {
		return in_array( $context, array( 'elementor-editor', 'block-editor' ), true );
	}

	/**
	 * ?hash= dos links de acompanhamento do 2.2.1 (base64 do id do pedido).
	 * Ignorado quando o link já é novo (?pedido=<token>).
	 */
	private static function legacyHashFromUrl(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- link público de acompanhamento, só leitura.
		$param = class_exists( '\DropeDelivery\Storefront\Urls' ) ? \DropeDelivery\Storefront\Urls::TRACKING_PARAM : 'pedido';
		if ( ! isset( $_GET['hash'] ) || ! is_string( $_GET['hash'] ) || isset( $_GET[ $param ] ) ) {
			return '';
		}
		$hash = preg_replace( '/[^A-Za-z0-9+\/=_\-]/', '', sanitize_text_field( wp_unslash( $_GET['hash'] ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return substr( (string) $hash, 0, 64 );
	}

	/** HTML sem nada visível (nem texto, nem imagem, nem ícone)? */
	private static function isBlank( string $html ): bool {
		if ( '' !== trim( html_entity_decode( wp_strip_all_tags( $html, true ), ENT_QUOTES ) ) ) {
			return false;
		}
		return ! preg_match( '/<(img|svg|picture|video|iframe)\b/i', $html );
	}

	/** A loja online (Renderer) está disponível nesta instalação? */
	public static function rendererAvailable(): bool {
		$available = class_exists( self::RENDERER ) && method_exists( self::RENDERER, 'render' );

		/**
		 * Força o uso do aviso no lugar da loja (testes) ou o contrário.
		 *
		 * @param bool $available
		 */
		return (bool) apply_filters( 'drope_delivery_renderer_available', $available );
	}

	// ── Atributos ──────────────────────────────────────────────────────────

	/**
	 * Só os atributos que cada view aceita, já no formato certo.
	 */
	public static function clean( string $view, array $atts ): array {
		$atts = array_change_key_case( $atts, CASE_LOWER );
		$out  = array();

		switch ( $view ) {
			case 'app':
				$out['category']   = self::category( $atts['category'] ?? '' );
				$out['search']     = self::bool( $atts['search'] ?? true, true );
				$out['categories'] = self::bool( $atts['categories'] ?? true, true );
				break;

			case 'tracking':
				$token = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) ( $atts['token'] ?? '' ) );
				if ( '' !== $token ) {
					$out['token'] = substr( $token, 0, 64 );
				}
				$hash = preg_replace( '/[^A-Za-z0-9+\/=_\-]/', '', (string) ( $atts['legacy_hash'] ?? '' ) );
				if ( '' !== $hash ) {
					$out['legacy_hash'] = substr( $hash, 0, 64 );
				}
				break;

			case 'products':
				$out['category'] = self::category( $atts['category'] ?? '' );
				$out['featured'] = self::bool( $atts['featured'] ?? false, false );
				$out['limit']    = self::int( $atts['limit'] ?? self::PRODUCTS_LIMIT_DEFAULT, self::PRODUCTS_LIMIT_DEFAULT, 1, self::PRODUCTS_LIMIT_MAX );
				$out['columns']  = self::int( $atts['columns'] ?? 0, 0, 0, self::COLUMNS_MAX );
				break;

			case 'cart_button':
				$label = trim( sanitize_text_field( (string) ( $atts['label'] ?? '' ) ) );
				if ( '' !== $label ) {
					$out['label'] = mb_substr( $label, 0, 60 );
				}
				break;
		}

		return $out;
	}

	/**
	 * "sim", "yes", "1", "true", "on" → true; "não", "nao", "no", "0", "false", "off" → false.
	 *
	 * @param mixed $value
	 */
	public static function bool( $value, bool $default ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 != $value; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
		}
		$value = strtolower( trim( remove_accents( (string) $value ) ) );
		if ( in_array( $value, array( '1', 'true', 'yes', 'sim', 's', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( '0', 'false', 'no', 'nao', 'n', 'off' ), true ) ) {
			return false;
		}
		return $default;
	}

	/** @param mixed $value */
	/**
	 * Colunas escolhidas num bloco ou shortcode de produtos → classe no envoltório.
	 *
	 * Nas classes dd-grid--N da loja, N é densidade (dd-grid--2 mostra 3 colunas
	 * no computador). Com a classe, N vira o número de colunas a partir de 768px
	 * de largura; abaixo disso, até 2 (CSS em Assets::embedsCss()). Vazio = padrão
	 * da loja. O widget do Elementor tem colunas por aparelho e não usa isto.
	 *
	 * @param mixed $columns
	 */
	public static function columnsClass( $columns ): string {
		$n = self::int( $columns, 0, 0, self::COLUMNS_MAX );
		return $n > 0 ? 'dd-embed-cols-' . $n : '';
	}

	private static function int( $value, int $default, int $min, int $max ): int {
		if ( ! is_numeric( $value ) ) {
			return $default;
		}
		return max( $min, min( $max, (int) $value ) );
	}

	/**
	 * Categoria por id, slug ou nome → id (em texto). Não achou: o slug limpo
	 * (a loja mostra "nenhum produto" em vez de mostrar tudo). Vazio = todas.
	 *
	 * @param mixed $value
	 */
	public static function category( $value ): string {
		$value = trim( (string) $value );
		if ( '' === $value || in_array( strtolower( $value ), array( 'all', 'todas', 'todos', '0' ), true ) ) {
			return '';
		}

		if ( ctype_digit( $value ) ) {
			return (string) (int) $value;
		}

		$refs = self::categoryRefs();

		$slug = sanitize_title( $value );
		if ( isset( $refs['slugs'][ $slug ] ) ) {
			return (string) $refs['slugs'][ $slug ];
		}

		$name = self::nameKey( $value );
		if ( isset( $refs['names'][ $name ] ) ) {
			return (string) $refs['names'][ $name ];
		}

		return '' !== $slug ? $slug : '';
	}

	/** Categorias do cardápio (id, nome) para os seletores dos editores. */
	public static function categoryOptions(): array {
		if ( ! class_exists( Categories::class ) ) {
			return array();
		}
		try {
			return array_map(
				static fn ( array $c ): array => array(
					'id'   => (int) $c['id'],
					'name' => (string) $c['name'],
				),
				Categories::options()
			);
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * Mapa slug/nome → id das categorias (em cache até o cardápio mudar).
	 *
	 * @return array{slugs: array<string,int>, names: array<string,int>}
	 */
	private static function categoryRefs(): array {
		$empty = array(
			'slugs' => array(),
			'names' => array(),
		);

		try {
			return Cache::remember(
				'catalog',
				'embed_category_refs',
				DAY_IN_SECONDS,
				static function () use ( $empty ): array {
					$out = $empty;
					foreach ( DB::query( 'categories' )->select( 'id', 'slug', 'name' )->get() as $row ) {
						$id                                    = (int) $row['id'];
						$out['slugs'][ (string) $row['slug'] ] = $id;
						$out['names'][ self::nameKey( (string) $row['name'] ) ] = $id;
					}
					return $out;
				}
			);
		} catch ( \Throwable $e ) {
			return $empty;
		}
	}

	private static function nameKey( string $name ): string {
		return strtolower( trim( remove_accents( wp_strip_all_tags( $name ) ) ) );
	}

	// ── Aviso no lugar da loja ─────────────────────────────────────────────

	/**
	 * Aviso amigável quando a loja não pode ser desenhada.
	 *
	 * @param string $reason missing (sem Renderer), error (falhou agora) ou empty (nada a mostrar, só nos editores)
	 */
	public static function notice( string $view, string $context, string $reason ): string {
		$titles = array(
			'app'          => 'Cardápio online',
			'tracking'     => 'Acompanhar pedido',
			'categories'   => 'Categorias do cardápio',
			'products'     => 'Produtos',
			'cart_button'  => 'Sacola',
			'store_status' => 'Loja aberta ou fechada',
			'hours'        => 'Horários de funcionamento',
		);

		$empty = array(
			'app'          => 'O cardápio ainda não tem produtos à venda. Cadastre no painel do DROPE Delivery (Cardápio).',
			'categories'   => 'Nenhuma categoria ativa no cardápio ainda. Cadastre no painel do DROPE Delivery (Cardápio › Categorias).',
			'products'     => 'Nenhum produto com estes filtros. Confira a categoria escolhida e se há produtos à venda (ou em destaque).',
			'hours'        => 'Os horários aparecem aqui depois de cadastrados no painel do DROPE Delivery (Loja › Horários).',
			'tracking'     => 'Aqui o cliente acompanha o pedido, pelo link que recebe ao comprar.',
			'cart_button'  => 'O botão da sacola aparece aqui.',
			'store_status' => 'A situação da loja (aberta ou fechada) aparece aqui.',
		);

		$editor = self::isEditorContext( $context )
			|| ( is_user_logged_in() && current_user_can( 'edit_pages' ) );

		if ( 'error' === $reason ) {
			$message = 'Não foi possível carregar esta parte da loja agora. Atualize a página em instantes.';
		} elseif ( 'empty' === $reason ) {
			$message = $empty[ $view ] ?? 'Nada para mostrar aqui ainda.';
		} elseif ( $editor ) {
			$message = 'A loja online aparece aqui quando estiver disponível. Confira se o DROPE Delivery está atualizado.';
		} else {
			$message = 'A loja online está sendo preparada. Volte em instantes.';
		}

		return sprintf(
			'<div class="dd-embed-notice" role="note" style="%1$s"><strong style="display:block;font-size:1.05em;color:#1f2328;margin-bottom:4px">%2$s</strong><span>%3$s</span></div>',
			esc_attr( 'box-sizing:border-box;width:100%;padding:20px;border:1px dashed #cfd5dd;border-radius:14px;background:#fafbfc;color:#57606a;font:inherit;line-height:1.5;text-align:center' ),
			esc_html( $titles[ $view ] ?? 'DROPE Delivery' ),
			esc_html( $message )
		);
	}

	private static function log( \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DROPE Delivery] Falha ao desenhar a loja: ' . get_class( $e ) . ': ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() );
		}
	}
}
