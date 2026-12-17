<?php
/**
 * O que sai do banco quando o plugin é excluído (chamado pelo uninstall.php).
 *
 * Sem DROPE_DELIVERY_REMOVE_ALL_DATA: só a agenda de tarefas e os caches. Os dados da loja ficam (excluir por engano,
 * ou para reinstalar, não pode apagar a loja).
 *
 * Com `define( 'DROPE_DELIVERY_REMOVE_ALL_DATA', true );` no wp-config.php: também as tabelas do núcleo, as opções,
 * os cargos da equipe, as páginas criadas pelo plugin (para a lixeira) e a pasta drope-delivery em uploads, em cada
 * site da rede. Não toca: licenças e tabelas do PRO e das extensões, biblioteca de mídia, usuários e dados do 2.x.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

use DropeDelivery\Database\Schema;
use DropeDelivery\Jobs\Queue;

defined( 'ABSPATH' ) || exit;

final class Uninstaller {

	/** Constante do wp-config.php que pede para apagar tudo. */
	public const REMOVE_ALL = 'DROPE_DELIVERY_REMOVE_ALL_DATA';

	public static function removeAll(): bool {
		return defined( self::REMOVE_ALL ) && true === constant( self::REMOVE_ALL );
	}

	/** Todos os sites (em rede, o plugin pode ter sido usado em qualquer um, ativado na rede ou não). */
	public static function run( bool $everything ): void {
		if ( ! is_multisite() ) {
			self::site( $everything );
			return;
		}
		$ids = get_sites(
			array(
				'fields'                 => 'ids',
				'number'                 => 0,
				'update_site_meta_cache' => false,
			)
		);
		foreach ( $ids as $id ) {
			switch_to_blog( (int) $id );
			self::site( $everything );
			restore_current_blog();
		}
	}

	/** Limpa o site atual. */
	public static function site( bool $everything ): void {
		global $wpdb;

		// Agenda de tarefas (a desativação já tira; aqui é para quem exclui sem desativar antes).
		wp_clear_scheduled_hook( Queue::CRON_MINUTE );
		wp_clear_scheduled_hook( Queue::CRON_DAILY );

		// Caches temporários (CEP, telas, limites): o plugin refaz se voltar.
		$transients = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( '_transient_drope_' ) . '%'
			)
		);
		foreach ( (array) $transients as $name ) {
			delete_transient( substr( (string) $name, strlen( '_transient_' ) ) ); // leva o _transient_timeout_ junto.
		}

		if ( ! $everything ) {
			return;
		}

		self::restoreFrontPage();
		self::trashPages();
		self::dropTables();
		self::deleteOptions();
		Capabilities::uninstall();
		self::deleteUploads();
		wp_cache_delete( 'alloptions', 'options' );
	}

	/** Páginas criadas pelo plugin (ids nas configurações). @return int[] */
	private static function pageIds(): array {
		$settings = get_option( Settings::OPTION, array() );
		$pages    = is_array( $settings ) && isset( $settings['pages'] ) && is_array( $settings['pages'] ) ? $settings['pages'] : array();
		return array_values( array_filter( array_map( 'intval', $pages ), static fn ( int $id ) => $id > 0 ) );
	}

	/** A loja era a página inicial: volta a de antes (ou os posts), como o "desfazer" do painel. */
	private static function restoreFrontPage(): void {
		$settings = get_option( Settings::OPTION, array() );
		$storeId  = is_array( $settings ) ? (int) ( $settings['pages']['store'] ?? 0 ) : 0;
		if ( $storeId <= 0 || 'page' !== get_option( 'show_on_front' ) || (int) get_option( 'page_on_front', 0 ) !== $storeId ) {
			return;
		}
		$backup   = get_option( 'drope_delivery_front_page_backup' );
		$prevMode = is_array( $backup ) ? (string) ( $backup['show_on_front'] ?? 'posts' ) : 'posts';
		$prevPage = is_array( $backup ) ? (int) ( $backup['page_on_front'] ?? 0 ) : 0;
		$valid    = $prevPage > 0 && $prevPage !== $storeId && 'publish' === get_post_status( $prevPage );
		update_option( 'page_on_front', $valid ? $prevPage : 0 );
		update_option( 'show_on_front', 'page' === $prevMode && $valid ? 'page' : 'posts' );
	}

	/** Para a lixeira (dá para recuperar por 30 dias), nunca apagadas de vez. */
	private static function trashPages(): void {
		foreach ( self::pageIds() as $id ) {
			if ( 'page' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
				wp_trash_post( $id );
			}
		}
	}

	/** Tabelas do núcleo: a lista vem do Schema, para não ficar velha. */
	private static function dropTables(): void {
		global $wpdb;
		foreach ( Schema::tableNames() as $table ) {
			if ( ! preg_match( '/^[a-z0-9_]+$/', (string) $table ) ) {
				continue;
			}
			$name = $wpdb->prefix . 'drope_' . $table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- desinstalar com DROPE_DELIVERY_REMOVE_ALL_DATA: prefixo do site + lista fixa do Schema.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $name ) );
		}
	}

	/** Configurações, segredos, conta do Drope CRM, versão do banco... (as licenças usam drope_licensing_ e ficam). */
	private static function deleteOptions(): void {
		global $wpdb;
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'drope_delivery_' ) . '%'
			)
		);
		foreach ( (array) $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/** Pasta do plugin em uploads (exportações e arquivos privados). As imagens da biblioteca de mídia ficam. */
	private static function deleteUploads(): void {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return;
		}
		$dir = trailingslashit( (string) $uploads['basedir'] ) . 'drope-delivery';
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$wp_filesystem->delete( $dir, true, 'd' );
		}
	}
}
