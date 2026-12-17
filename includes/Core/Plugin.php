<?php
/**
 * Inicialização do DROPE Delivery.
 *
 * Ordem dos ganchos (para quem escreve extensões):
 *
 *   plugins_loaded (5)   o núcleo sobe: banco atualizado, permissões, serviços
 *   drope_delivery_loaded  o PRO e os addons se registram (Extensions::register)
 *   drope_delivery_init    tudo pronto: registre rotas, ganchos de pedido, etc.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

use DropeDelivery\Admin\AppPage;
use DropeDelivery\Database\Migrator;
use DropeDelivery\Http\Rest\RestApi;
use DropeDelivery\Jobs\Queue;
use DropeDelivery\Realtime\Pulse;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	private bool $initialized = false;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function boot(): void {
		$plugin = self::instance();

		Installer::hooks();
		Updater::hooks();
		add_action( 'plugins_loaded', array( $plugin, 'init' ), 5 );
		// Traduções: o WordPress carrega sozinho as do wordpress.org (sem load_plugin_textdomain, docs/wporg-revisao.md).
	}

	public function init(): void {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		Migrator::maybeUpgrade();
		Capabilities::hooks();

		/**
		 * O núcleo subiu. O PRO e os addons se registram aqui
		 * (\DropeDelivery\Core\Extensions::register()).
		 */
		do_action( 'drope_delivery_loaded', $this );

		Extensions::boot();

		Services::register();
		Queue::hooks();
		Pulse::hooks();
		RestApi::hooks();

		if ( is_admin() ) {
			AppPage::hooks();
		}

		/**
		 * Tudo pronto: serviços, recursos liberados e extensões carregadas.
		 */
		do_action( 'drope_delivery_init', $this );

		// Quem leu as configurações durante a subida ainda não tinha os padrões
		// das extensões (drope_delivery_settings_defaults): a próxima leitura refaz.
		Settings::flush();
	}

	public function version(): string {
		return DROPE_DELIVERY_VERSION;
	}

	public function path( string $relative = '' ): string {
		return DROPE_DELIVERY_DIR . ltrim( $relative, '/' );
	}

	public function url( string $relative = '' ): string {
		return DROPE_DELIVERY_URL . ltrim( $relative, '/' );
	}
}
