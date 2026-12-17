<?php
/**
 * Cache de página: quando o cardápio, a loja ou as promoções mudam, limpa as
 * páginas da loja nos plugins de cache mais comuns (a página traz o
 * cardápio no HTML). O que muda com o relógio (aberta/fechada) o navegador
 * sempre busca na REST, então nunca fica velho.
 *
 * Páginas limpas: as da loja nas configurações + as últimas onde uma tela da
 * loja apareceu (lembradas na opção drope_delivery_store_pages).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class PageCache {

	private const OPTION = 'drope_delivery_store_pages';

	private const MAX_PAGES = 20;

	private static bool $scheduled = false;

	/** drope_delivery_cache_bumped */
	public static function bumped( string $group ): void {
		if ( self::$scheduled || ! in_array( $group, array( 'catalog', 'store', 'coupons' ), true ) ) {
			return;
		}
		self::$scheduled = true;
		add_action( 'shutdown', array( self::class, 'purge' ) );
	}

	/** Lembra a página atual (onde uma tela da loja foi desenhada). */
	public static function remember(): void {
		if ( is_admin() || ! is_singular() ) {
			return;
		}
		$id = (int) get_queried_object_id();
		if ( $id <= 0 ) {
			return;
		}
		$pages = array_map( 'intval', (array) get_option( self::OPTION, array() ) );
		if ( in_array( $id, $pages, true ) ) {
			return;
		}
		array_unshift( $pages, $id );
		update_option( self::OPTION, array_slice( $pages, 0, self::MAX_PAGES ), false );
	}

	/** Limpa as páginas da loja nos plugins de cache conhecidos. */
	public static function purge(): void {
		$ids = array_merge(
			array( (int) Settings::get( 'pages.store', 0 ), (int) Settings::get( 'pages.track', 0 ) ),
			array_map( 'intval', (array) get_option( self::OPTION, array() ) )
		);
		$ids = array_values( array_unique( array_filter( $ids ) ) );

		foreach ( $ids as $id ) {
			if ( 'publish' !== get_post_status( $id ) ) {
				continue;
			}
			$url = (string) get_permalink( $id );

			clean_post_cache( $id );
			if ( function_exists( 'rocket_clean_post' ) ) {
				rocket_clean_post( $id );
			}
			if ( function_exists( 'w3tc_flush_post' ) ) {
				w3tc_flush_post( $id );
			}
			if ( function_exists( 'wpsc_delete_post_cache' ) ) {
				wpsc_delete_post_cache( $id );
			}
			if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
				wpfc_clear_post_cache_by_id( $id );
			}
			if ( function_exists( 'sg_cachepress_purge_cache' ) && '' !== $url ) {
				sg_cachepress_purge_cache( $url );
			}
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- ganchos dos próprios plugins de cache (LiteSpeed Cache, Cache Enabler, Hummingbird): é assim que eles limpam a página.
			do_action( 'litespeed_purge_post', $id );
			do_action( 'cache_enabler_clear_page_cache_by_post', $id );
			do_action( 'wphb_clear_page_cache', $id );
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

			/**
			 * Uma página da loja precisa sair do cache (cardápio ou loja mudou).
			 *
			 * @param int    $id
			 * @param string $url
			 */
			do_action( 'drope_delivery_purge_page', $id, $url );
		}
	}
}
