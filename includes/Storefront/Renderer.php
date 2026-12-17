<?php
/**
 * Telas da loja online — API estável para shortcodes, blocos do Gutenberg
 * e widgets do Elementor (área Integrações). Não mude sem avisar.
 *
 *   Renderer::render( string $view, array $atts = array() ): string
 *
 * Views e atributos (limpos aqui; valor inválido volta ao padrão):
 *
 *   'app'          a loja completa (cardápio, sacola, checkout, pedido, acompanhamento,
 *                  meus pedidos, promoções e perfil)
 *                    category   slug ou id: só esta categoria ('' = todas)
 *                    search     bool, botão de busca (padrão true)
 *                    categories bool, barra de categorias (padrão true)
 *   'tracking'     acompanhamento do pedido
 *                    token       opcional (padrão: ?pedido= da URL)
 *                    legacy_hash ?hash= dos links do 2.2.1: mostra só número e etapa
 *                                (o importador responde o filtro drope_delivery_tracking_legacy_hash)
 *   'products'     grade de produtos (abre a mesma folha do produto e a sacola da loja)
 *                    category slug ou id ('' = todas), featured bool (só destaques),
 *                    limit 1–48 (padrão 12), columns 0–4 (0 = o da loja)
 *   'categories'   atalhos para as categorias do cardápio
 *   'cart_button'  botão da sacola (quantidade e total) · label opcional
 *   'store_status' aberta/fechada agora (atualiza sozinho)
 *   'hours'        horários da semana
 *
 *   Em todas: context = 'shortcode' | 'block' | 'elementor' | 'elementor-editor' | 'block-editor'.
 *   Nos editores (*-editor) o HTML sai estático: sem JavaScript, sem sacola.
 *
 *   Renderer::assets( string $view ): array{styles: string[], scripts: string[]}
 *     handles para declarar como dependência (editor, enqueue_block_assets...).
 *
 * CSS: tudo com escopo na raiz .dd-sf.dd-sf--{view}. Variáveis lidas com
 * fallback (declaradas no :root; um wrapper pode sobrepor):
 *   --dd-accent, --dd-accent-contrast, --dd-accent-text, --dd-accent-light,
 *   --dd-accent-soft, --dd-accent-dark, --dd-font e --dd-radius (canto dos
 *   cartões; botões, campos e fotos seguem na mesma proporção).
 * Colunas por @container dd no miolo .dd-cq (app, products, categories); a raiz
 * não é contêiner, para ocupar a linha toda dentro de flex/grid/float.
 * Classes estáveis: .dd-product (em linha: .dd-product--row), .dd-product__name,
 * .dd-product__desc, .dd-product__price, .dd-product__media, .dd-btn.dd-btn--primary, .dd-pill.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Hook;
use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	public const VIEWS = array( 'app', 'tracking', 'categories', 'products', 'cart_button', 'store_status', 'hours' );

	public const CONTEXTS = array( 'shortcode', 'block', 'elementor', 'elementor-editor', 'block-editor' );

	private static int $instance = 0;

	public static function render( string $view, array $atts = array() ): string {
		if ( ! in_array( $view, self::VIEWS, true ) ) {
			return '';
		}

		$context = in_array( $atts['context'] ?? '', self::CONTEXTS, true ) ? (string) $atts['context'] : 'shortcode';
		$static  = in_array( $context, array( 'elementor-editor', 'block-editor' ), true );
		$atts    = self::atts( $view, $atts );

		$prefix = '';
		if ( ! $static ) {
			$prefix = Assets::enqueue();
			Layer::need();
			if ( 'app' === $view ) {
				Layer::hasApp();
			}
			if ( did_action( 'wp' ) && ! wp_doing_ajax() && ! wp_is_json_request() ) {
				PageCache::remember();
			}
		}

		++self::$instance;
		$vars = array(
			'atts'     => $atts,
			'context'  => $context,
			'static'   => $static,
			'uid'      => 'dd' . self::$instance,
			'config'   => StoreConfig::get(),
			'settings' => array(
				'mode'    => StoreConfig::get()['display']['mode'] ?? 'cards',
				'columns' => StoreConfig::get()['display']['columns'] ?? 2,
			),
		);

		$method = 'vars' . str_replace( ' ', '', ucwords( str_replace( '_', ' ', $view ) ) );
		if ( method_exists( self::class, $method ) ) {
			$vars = self::$method( $vars );
		}

		$html = Templates::render( 'views/' . str_replace( '_', '-', $view ) . '.php', $vars );

		/**
		 * HTML de uma tela da loja.
		 *
		 * @param string $html
		 * @param string $view
		 * @param array  $atts
		 */
		return $prefix . (string) Hook::filter( 'drope_delivery_storefront_render', $html, $view, $atts );
	}

	/** @return array{styles: string[], scripts: string[]} */
	public static function assets( string $view = 'app' ): array {
		unset( $view ); // As telas dividem os mesmos arquivos.
		return array(
			'styles'  => array( Assets::HANDLE ),
			'scripts' => array( Assets::HANDLE ),
		);
	}

	/** Atributos limpos por tela. */
	public static function atts( string $view, array $atts ): array {
		$bool = static function ( $value, bool $default ): bool {
			if ( null === $value || '' === $value ) {
				return $default;
			}
			if ( is_bool( $value ) ) {
				return $value;
			}
			return ! in_array( strtolower( (string) $value ), array( '0', 'false', 'no', 'nao', 'não', 'off' ), true );
		};
		$ref  = static function ( $value ): string {
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			return preg_match( '/^[a-z0-9_-]{1,190}$/i', $value ) ? $value : '';
		};

		switch ( $view ) {
			case 'app':
				return array(
					'category'   => $ref( $atts['category'] ?? '' ),
					'search'     => $bool( $atts['search'] ?? null, true ),
					'categories' => $bool( $atts['categories'] ?? null, true ),
				);
			case 'tracking':
				$token = is_string( $atts['token'] ?? null ) ? strtolower( trim( $atts['token'] ) ) : '';
				$hash  = is_string( $atts['legacy_hash'] ?? null ) ? trim( $atts['legacy_hash'] ) : '';
				return array(
					'token'       => preg_match( '/^[0-9a-f-]{36}$/', $token ) ? $token : '',
					'legacy_hash' => preg_match( '/^[A-Za-z0-9+\/=_-]{1,64}$/', $hash ) ? $hash : '',
				);
			case 'products':
				$limit   = isset( $atts['limit'] ) && is_numeric( $atts['limit'] ) ? (int) $atts['limit'] : 12;
				$columns = isset( $atts['columns'] ) && is_numeric( $atts['columns'] ) ? (int) $atts['columns'] : 0;
				return array(
					'category' => $ref( $atts['category'] ?? '' ),
					'featured' => $bool( $atts['featured'] ?? null, false ),
					'limit'    => max( 1, min( 48, $limit ) ),
					'columns'  => max( 0, min( 4, $columns ) ),
				);
			case 'cart_button':
				return array(
					'label' => isset( $atts['label'] ) && is_scalar( $atts['label'] ) ? mb_substr( sanitize_text_field( (string) $atts['label'] ), 0, 60 ) : '',
				);
			default:
				return array();
		}
	}

	// ── Dados de cada tela ─────────────────────────────────────────────────

	private static function varsApp( array $vars ): array {
		$menu     = MenuData::get();
		$category = '' !== $vars['atts']['category'] ? MenuData::category( $vars['atts']['category'] ) : null;

		$categories = null !== $category ? array( $category ) : $menu['categories'];
		$featured   = null === $category ? MenuData::products( $menu['featured'] ) : array();
		$mostOrder  = null === $category ? MenuData::products( $menu['most_ordered'] ) : array();

		$all = array();
		foreach ( $categories as $c ) {
			foreach ( (array) ( $c['products'] ?? array() ) as $p ) {
				$all[] = $p;
			}
		}
		MenuData::primeImages( $all );

		return $vars + array(
			'categories'   => $categories,
			'featured'     => $featured,
			'most_ordered' => $mostOrder,
			'cover'        => StoreConfig::cover(),
		);
	}

	private static function varsProducts( array $vars ): array {
		$atts     = $vars['atts'];
		$category = '' !== $atts['category'] ? MenuData::category( $atts['category'] ) : null;

		if ( null !== $category ) {
			$products = (array) ( $category['products'] ?? array() );
		} elseif ( '' !== $atts['category'] ) {
			$products = array(); // Categoria que não existe (ou sem produto à venda).
		} else {
			$products = MenuData::all();
		}
		if ( $atts['featured'] ) {
			$products = array_values( array_filter( $products, static fn ( $p ): bool => ! empty( $p['is_featured'] ) ) );
		}
		$products = array_slice( $products, 0, $atts['limit'] );
		MenuData::primeImages( $products );

		$columns = $atts['columns'] > 0 ? $atts['columns'] : (int) $vars['settings']['columns'];

		return $vars + array(
			'products' => $products,
			'columns'  => max( 1, min( 4, $columns ) ),
		);
	}

	private static function varsCategories( array $vars ): array {
		$menu = MenuData::get();
		return $vars + array(
			'categories' => $menu['categories'],
			'store_url'  => Urls::store(),
		);
	}

	private static function varsTracking( array $vars ): array {
		$legacy = null;
		if ( '' !== $vars['atts']['legacy_hash'] && '' === $vars['atts']['token'] ) {
			$legacy = Legacy::status( $vars['atts']['legacy_hash'] );
		}
		return $vars + array(
			'legacy'    => $legacy,
			'store_url' => Urls::store(),
		);
	}

	private static function varsHours( array $vars ): array {
		return $vars + array(
			'hours' => $vars['config']['hours'] ?? array(),
		);
	}

	/** Nome da loja para textos alternativos. */
	public static function storeName(): string {
		return Settings::storeName();
	}
}
