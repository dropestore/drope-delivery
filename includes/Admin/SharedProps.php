<?php
/**
 * Props que toda tela do painel recebe (usuário, loja, menu, edição...).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Core\Extensions;
use DropeDelivery\Core\Hook;
use DropeDelivery\Core\Modules;
use DropeDelivery\Core\Settings;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Store\LiveStatus;

defined( 'ABSPATH' ) || exit;

final class SharedProps {

	public static function build( ?Request $request = null ): array {
		$user = wp_get_current_user();
		$role = Capabilities::panelRole( $user );

		$props = array(
			'auth'            => array(
				'user' => array(
					'id'         => (int) $user->ID,
					'name'       => (string) ( $user->display_name ?: $user->user_login ),
					'email'      => (string) $user->user_email,
					'role'       => $role,
					'is_manager' => in_array( $role, array( 'owner', 'manager' ), true ),
					'avatar'     => (string) get_avatar_url( $user->ID, array( 'size' => 96 ) ),
					'can'        => array(
						'manage'  => current_user_can( Capabilities::MANAGE ),
						'orders'  => current_user_can( Capabilities::ORDERS ),
						'catalog' => current_user_can( Capabilities::CATALOG ),
						'reports' => current_user_can( Capabilities::REPORTS ),
						'kitchen' => current_user_can( Capabilities::KITCHEN ),
						'options' => current_user_can( 'manage_options' ),
					),
				),
			),
			'tenant'          => self::tenant(),
			'store_status'    => LiveStatus::get(),
			'nav'             => Navigation::forCurrentUser(),
			'edition'         => self::edition(),
			'stores'          => self::stores(),
			'active_store_id' => (string) get_current_blog_id(),
			'brand'           => array(
				'name'        => 'DROPE Delivery',
				'logo_url'    => null,
				'favicon_url' => null,
				'crm_name'    => 'Drope CRM',
			),
			'support'         => self::support(),
			'announcement'    => null,
			'modules'         => Modules::map(),
		);

		/**
		 * Props compartilhadas do painel (extensões acrescentam as suas).
		 *
		 * @param array        $props
		 * @param Request|null $request
		 */
		return (array) Hook::filter( 'drope_delivery_shared_props', $props, $request );
	}

	public static function tenant(): array {
		return array(
			'id'            => (string) get_current_blog_id(),
			'name'          => Settings::storeName(),
			'slug'          => sanitize_title( Settings::storeName() ),
			'logo'          => Settings::string( 'logo_url' ) ?: null,
			'primary_color' => Settings::string( 'primary_color', '#FF7E01' ),
			'uses_tables'   => Modules::active( 'tables' ) && (bool) Settings::get( 'uses_tables', false ),
			'store_url'     => Settings::storeUrl(),
		);
	}

	public static function edition(): array {
		$pro       = Modules::isPro();
		$proActive = Extensions::has( 'drope-delivery-pro' );
		$products  = Modules::products();

		/**
		 * Aviso de licença mostrado no menu (o PRO preenche).
		 *
		 * @param array|null $notice { tone: warning|danger, text }
		 */
		$notice = apply_filters( 'drope_delivery_license_notice', null );

		return array(
			'pro'            => $pro,
			'pro_active'     => $proActive,
			'licensed'       => $proActive && Extensions::licensed( 'drope-delivery-pro' ),
			'label'          => $pro ? 'PRO' : 'Grátis',
			'upgrade_url'    => self::utm( (string) $products['pro']['url'], 'menu' ),
			'license_notice' => is_array( $notice ) ? $notice : null,
		);
	}

	/** Outras lojas da rede (multisite) onde a pessoa tem acesso. */
	public static function stores(): array {
		if ( ! is_multisite() ) {
			return array();
		}

		$userId = get_current_user_id();
		$key    = 'drope_delivery_stores_' . $userId;
		$cached = get_site_transient( $key );
		if ( is_array( $cached ) ) {
			return self::markCurrent( $cached );
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$network = is_plugin_active_for_network( plugin_basename( DROPE_DELIVERY_FILE ) );
		$base    = plugin_basename( DROPE_DELIVERY_FILE );
		$out     = array();

		foreach ( array_slice( (array) get_blogs_of_user( $userId ), 0, 30 ) as $blog ) {
			$blogId = (int) $blog->userblog_id;
			if ( ! $network ) {
				$active = (array) get_blog_option( $blogId, 'active_plugins', array() );
				if ( ! in_array( $base, $active, true ) ) {
					continue;
				}
			}
			$settings = get_blog_option( $blogId, Settings::OPTION, array() );
			$name     = is_array( $settings ) && ! empty( $settings['name'] ) ? (string) $settings['name'] : (string) $blog->blogname;
			$out[]    = array(
				'id'   => (string) $blogId,
				'name' => $name,
				'url'  => get_admin_url( $blogId, 'admin.php?page=' . AppPage::SLUG ),
			);
		}

		set_site_transient( $key, $out, 10 * MINUTE_IN_SECONDS );
		return self::markCurrent( $out );
	}

	/**
	 * A pessoa entrou ou saiu de uma loja da rede (funcionário novo, site apagado...): o
	 * seletor monta a lista de novo na próxima tela, sem esperar os 10 minutos.
	 *
	 * @param mixed $userId
	 */
	public static function forgetStores( $userId ): void {
		delete_site_transient( 'drope_delivery_stores_' . (int) $userId );
	}

	private static function markCurrent( array $stores ): array {
		$current = (string) get_current_blog_id();
		foreach ( $stores as $k => $store ) {
			$stores[ $k ]['current'] = $current === (string) $store['id'];
		}
		return count( $stores ) > 1 ? $stores : array();
	}

	public static function support(): array {
		/**
		 * Canais de suporte mostrados no painel ("Falar no WhatsApp" no menu do usuário).
		 * Suporte DROPE pelo WhatsApp para o grátis e o PRO (o grátis não está no wordpress.org).
		 *
		 * @param array $support { email, whatsapp (só dígitos, com o país), url }
		 */
		return (array) apply_filters(
			'drope_delivery_support',
			array(
				'email'    => null,
				'whatsapp' => '5582991732334',
				'url'      => null,
			)
		);
	}

	/** Link de compra com a origem (para saber de onde veio a venda). */
	public static function utm( string $url, string $campaign ): string {
		return add_query_arg(
			array(
				'utm_source'   => 'drope-delivery',
				'utm_medium'   => 'painel',
				'utm_campaign' => sanitize_key( $campaign ),
			),
			$url
		);
	}
}
