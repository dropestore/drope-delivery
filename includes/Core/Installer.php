<?php
/**
 * Ativação, desativação e rede (multisite).
 *
 * Multisite: cada site é uma loja, com tabelas, configurações e licenças
 * próprias. Ativado na rede, o plugin prepara os primeiros sites na hora e os
 * demais na primeira visita (sem travar redes grandes). Sites novos são
 * preparados ao serem criados, e as tabelas saem junto quando um site é
 * apagado.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

use DropeDelivery\Database\Migrator;
use DropeDelivery\Database\Schema;
use DropeDelivery\Jobs\Queue;

defined( 'ABSPATH' ) || exit;

final class Installer {

	/**
	 * Sites preparados na hora quando o plugin é ativado na rede. Cada site leva
	 * ~0,5 s (20 sites: 7,6 a 10 s no local); com 10, a ativação pela tela fica
	 * longe dos 30 s comuns do PHP mesmo numa hospedagem lenta. Os outros sites
	 * se preparam na primeira visita (preparedOnFirstVisit), com o mesmo resultado.
	 */
	private const NETWORK_BATCH = 10;

	public static function hooks(): void {
		add_action( 'wp_initialize_site', array( self::class, 'onNewSite' ), 200 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'dropTablesOnDelete' ), 10, 2 );
		add_action( 'drope_delivery_schema_upgraded', array( self::class, 'preparedOnFirstVisit' ) );
		// Seletor de lojas do painel: quem entra ou sai de um site da rede vê a lista nova na hora.
		add_action( 'add_user_to_blog', array( \DropeDelivery\Admin\SharedProps::class, 'forgetStores' ) );
		add_action( 'remove_user_from_blog', array( \DropeDelivery\Admin\SharedProps::class, 'forgetStores' ) );
		add_action( 'admin_init', array( self::class, 'activationRedirect' ) );
	}

	/**
	 * Banco criado na primeira visita (rede com mais sites que NETWORK_BATCH, ou plugin
	 * copiado sem ativar): completa o que a ativação faria. Os cargos já vêm com o banco e
	 * as tarefas agendadas voltam sozinhas no init.
	 *
	 * @param int $from versão anterior do banco (0 = site novo)
	 */
	public static function preparedOnFirstVisit( $from ): void {
		if ( 0 !== (int) $from ) {
			return;
		}
		self::protectUploads();
		if ( ! get_option( 'drope_delivery_installed_at' ) ) {
			add_option( 'drope_delivery_installed_at', time(), '', false );
		}
	}

	/**
	 * @param bool $network_wide ativado para a rede inteira?
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$sites = get_sites(
				array(
					'fields'   => 'ids',
					'number'   => self::NETWORK_BATCH,
					'archived' => 0,
					'deleted'  => 0,
					'spam'     => 0,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::installSite( false );
				restore_current_blog();
			}
			return;
		}

		self::installSite( true );
	}

	/** Prepara o site atual: banco, cargos, tarefas agendadas e pastas. */
	public static function installSite( bool $redirect = false ): void {
		Migrator::upgrade();
		Capabilities::install();
		Queue::schedule();
		self::protectUploads();

		if ( ! get_option( 'drope_delivery_installed_at' ) ) {
			add_option( 'drope_delivery_installed_at', time(), '', false );
		}

		if ( $redirect && ! wp_doing_ajax() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			set_transient( 'drope_delivery_activation_redirect', 1, 60 );
		}
	}

	public static function deactivate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 500,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				Queue::unschedule();
				restore_current_blog();
			}
			return;
		}
		Queue::unschedule();
	}

	/** Site novo na rede com o plugin ativo na rede: prepara na hora. */
	public static function onNewSite( $site ): void {
		if ( ! $site instanceof \WP_Site ) {
			return;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( DROPE_DELIVERY_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::installSite( false );
		restore_current_blog();
	}

	/**
	 * Site apagado na rede: as tabelas do DROPE vão junto.
	 *
	 * @param string[] $tables
	 * @param int      $site_id
	 */
	public static function dropTablesOnDelete( $tables, $site_id ) {
		global $wpdb;
		$tables = (array) $tables;
		$prefix = $wpdb->get_blog_prefix( (int) $site_id ) . \DropeDelivery\Database\DB::PREFIX;
		$names  = array();
		foreach ( Schema::tableNames() as $name ) {
			$names[] = $prefix . $name;
		}

		// PRO e extensões: tudo o que o site tem com "drope_", mesmo de plugin que não subiu
		// nesta requisição (quem apaga é o painel da rede, onde a licença e os recursos são de
		// outro site). O "_" escapado no LIKE impede que wp_2_ pegue as tabelas do wp_22_.
		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		foreach ( (array) $found as $table ) {
			$names[] = (string) $table;
		}

		/**
		 * Tabelas de extensões (sem prefixo do site nem "drope_"): ex. array('kds_screens').
		 *
		 * @param string[] $names
		 */
		foreach ( (array) apply_filters( 'drope_delivery_extension_tables', array() ) as $name ) {
			$names[] = $prefix . sanitize_key( (string) $name );
		}

		foreach ( $names as $table ) {
			if ( ! in_array( $table, $tables, true ) ) {
				$tables[] = $table;
			}
		}
		return $tables;
	}

	/** Depois de ativar (um plugin só, sem ser em massa), abre as boas-vindas. */
	public static function activationRedirect(): void {
		if ( ! get_transient( 'drope_delivery_activation_redirect' ) ) {
			return;
		}
		delete_transient( 'drope_delivery_activation_redirect' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_option( 'drope_delivery_setup_done' ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=drope-delivery#/dashboard/boas-vindas' ) );
		exit;
	}

	/** Pasta de arquivos do plugin em uploads, sem listagem e sem PHP. */
	public static function protectUploads(): void {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'drope-delivery';
		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}
		$files = array(
			'index.php' => "<?php\n// Silêncio.\n",
			'.htaccess' => "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar)$\">\n\tRequire all denied\n</FilesMatch>\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				@file_put_contents( $path, $content );
			}
		}
	}
}
