<?php
/**
 * Shortcodes: as partes da loja em qualquer página, tema ou construtor.
 *
 *   [drope_delivery_categories]
 *   [drope_delivery_products category="lanches" featured="sim" limit="8" columns="4"]
 *   [drope_delivery_cart label="Ver sacola"]
 *   [drope_delivery_status]
 *   [drope_delivery_hours]
 *
 * [drope_delivery] e [drope_delivery_tracking] são da área Loja online; aqui
 * só entra um substituto se eles não existirem.
 *
 * Os do DROPE Delivery 2.x continuam funcionando (sites que atualizaram):
 * [drope-delivery-products], [drope-delivery-track-order] e [drope-delivery-orders].
 * [status_store] e [produtos_destaque] (sem prefixo) só em site que veio do 2.x
 * (Import\Source::found()): o importador troca pelos novos no conteúdo dos posts
 * (Import\LegacyShortcodes); o registro cobre o que ele não alcança (widgets, construtores).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

use DropeDelivery\Admin\AppPage;
use DropeDelivery\Core\Capabilities;
use DropeDelivery\Import\Source;

defined( 'ABSPATH' ) || exit;

final class Shortcodes {

	/** Novos (desta área): shortcode => view. */
	public const SHORTCODES = array(
		'drope_delivery_categories' => 'categories',
		'drope_delivery_products'   => 'products',
		'drope_delivery_cart'       => 'cart_button',
		'drope_delivery_status'     => 'store_status',
		'drope_delivery_hours'      => 'hours',
	);

	/** Da área Loja online (aqui só como substituto). */
	public const MAIN = array(
		'drope_delivery'          => 'app',
		'drope_delivery_tracking' => 'tracking',
	);

	/** Do 2.x. */
	public const LEGACY = array(
		'drope-delivery-products',
		'drope-delivery-track-order',
		'drope-delivery-orders',
		'status_store',
		'produtos_destaque',
	);

	public static function hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 20 );
		add_action( 'init', array( self::class, 'fallbacks' ), 99 );
	}

	public static function register(): void {
		foreach ( self::SHORTCODES as $tag => $view ) {
			add_shortcode(
				$tag,
				static function ( $atts = array() ) use ( $view ): string {
					$atts = self::atts( $atts );
					$html = View::render( $view, $atts );
					return 'products' === $view ? self::columns( $html, $atts ) : $html;
				}
			);
		}

		add_shortcode( 'drope-delivery-products', array( self::class, 'legacyProducts' ) );
		add_shortcode( 'drope-delivery-track-order', array( self::class, 'legacyTracking' ) );
		add_shortcode( 'drope-delivery-orders', array( self::class, 'legacyOrders' ) );

		self::registerUnprefixed();
	}

	/**
	 * Nomes genéricos do 2.x, só em site que veio dele. Se outro plugin já usa o mesmo nome, fica o dele.
	 */
	public static function registerUnprefixed(): void {
		if ( ! Source::found() ) {
			return;
		}
		if ( ! shortcode_exists( 'status_store' ) ) {
			add_shortcode( 'status_store', array( self::class, 'legacyStatus' ) );
		}
		if ( ! shortcode_exists( 'produtos_destaque' ) ) {
			add_shortcode( 'produtos_destaque', array( self::class, 'legacyFeatured' ) );
		}
	}

	/** [drope_delivery] e [drope_delivery_tracking] sem a Loja online: mostra o aviso amigável. */
	public static function fallbacks(): void {
		foreach ( self::MAIN as $tag => $view ) {
			if ( shortcode_exists( $tag ) ) {
				continue;
			}
			add_shortcode(
				$tag,
				static function ( $atts = array() ) use ( $view ): string {
					return View::render( $view, self::atts( $atts ) );
				}
			);
		}
	}

	// ── 2.x ────────────────────────────────────────────────────────────────

	/** [drope-delivery-products]: era a loja inteira. */
	public static function legacyProducts( $atts = array() ): string {
		return View::render( 'app', self::atts( $atts ) );
	}

	/**
	 * [drope-delivery-track-order]: links antigos chegam com ?hash= (só a
	 * etapa, sem dados pessoais); a ponte (View) lê o hash da URL.
	 */
	public static function legacyTracking( $atts = array() ): string {
		return View::render( 'tracking', self::atts( $atts ) );
	}

	/** [status_store] */
	public static function legacyStatus(): string {
		return View::render( 'store_status' );
	}

	/** [produtos_destaque]: até 12 produtos em destaque. */
	public static function legacyFeatured(): string {
		return View::render(
			'products',
			array(
				'featured' => true,
				'limit'    => 12,
			)
		);
	}

	/**
	 * [drope-delivery-orders]: o painel de pedidos da página saiu do site e foi
	 * para o painel do DROPE Delivery. A equipe ganha um atalho; o resto, nada.
	 */
	public static function legacyOrders(): string {
		if ( ! is_user_logged_in() || ! current_user_can( Capabilities::ORDERS ) ) {
			return self::box( '', 'Você não tem acesso a esta página.' );
		}

		$slug = class_exists( AppPage::class ) ? AppPage::SLUG : 'drope-delivery';
		$url  = admin_url( 'admin.php?page=' . $slug . '#/dashboard/gerenciar-pedidos' );

		return self::box(
			'Os pedidos agora ficam no painel do DROPE Delivery',
			'O gestor novo atualiza sozinho, toca um alerta a cada pedido e imprime a comanda.',
			array( 'Abrir o gestor de pedidos', $url )
		);
	}

	// ── Apoio ──────────────────────────────────────────────────────────────

	/**
	 * Atributos do shortcode (o WordPress manda '' quando não há nenhum).
	 *
	 * @param mixed $atts
	 */
	public static function atts( $atts ): array {
		return is_array( $atts ) ? $atts : array();
	}

	/** [drope_delivery_products columns="N"]: N colunas no computador (ver View::columnsClass()). */
	private static function columns( string $html, array $atts ): string {
		$class = View::columnsClass( $atts['columns'] ?? 0 );
		if ( '' === $class || '' === trim( $html ) ) {
			return $html;
		}
		Assets::enqueueEmbeds();
		return '<div class="' . esc_attr( $class ) . '">' . $html . '</div>';
	}

	/**
	 * Caixa simples de aviso (sem depender do CSS da loja).
	 *
	 * @param array{0:string,1:string}|null $link texto e endereço do botão
	 */
	private static function box( string $title, string $text, ?array $link = null ): string {
		$html  = '<div class="dd-embed-notice" role="note" style="box-sizing:border-box;width:100%;padding:20px;border:1px solid #e3e7ec;border-radius:14px;background:#fafbfc;color:#57606a;font:inherit;line-height:1.5;text-align:center">';
		$html .= '' !== $title ? '<strong style="display:block;font-size:1.05em;color:#1f2328;margin-bottom:4px">' . esc_html( $title ) . '</strong>' : '';
		$html .= '<span>' . esc_html( $text ) . '</span>';
		if ( null !== $link ) {
			$html .= '<br><a href="' . esc_url( $link[1] ) . '" style="display:inline-block;margin-top:12px;padding:10px 18px;border-radius:999px;background:#1f2328;color:#fff;text-decoration:none;font-weight:600">' . esc_html( $link[0] ) . '</a>';
		}
		return $html . '</div>';
	}
}
