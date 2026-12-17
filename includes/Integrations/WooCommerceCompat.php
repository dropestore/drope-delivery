<?php
/**
 * Compatibilidade com o WooCommerce: lojas com os dois plugins ativos, com ou
 * sem a extensão DROPE Delivery WooCommerce.
 *
 * O WooCommerce manda para "Minha conta" quem abre o wp-admin sem edit_posts,
 * manage_woocommerce ou view_admin_dashboard (woocommerce_prevent_admin_access)
 * e esconde a barra de administração dessas pessoas no site
 * (woocommerce_disable_admin_bar). A equipe do DROPE Delivery (atendente,
 * cozinha, entregador: cargos sem edit_posts) perderia o painel, que mora no
 * wp-admin. Aqui:
 *
 *   - quem pode abrir o painel (Capabilities::canAccessPanel) continua entrando
 *     no wp-admin e vendo a barra, como sem o WooCommerce;
 *   - o login pelo formulário do WooCommerce ("Minha conta") leva essas pessoas
 *     ao painel quando o destino seria a própria "Minha conta"
 *     (woocommerce_login_redirect). Um destino pedido (a página de pagamento,
 *     o carrinho) é mantido.
 *
 * Clientes da loja WooCommerce (sem capacidade do DROPE Delivery) seguem a regra
 * do WooCommerce. Sem o WooCommerce, nada disto roda: os filtros nunca são chamados.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

use DropeDelivery\Admin\AppPage;
use DropeDelivery\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

final class WooCommerceCompat {

	public static function hooks(): void {
		add_filter( 'woocommerce_prevent_admin_access', array( self::class, 'adminAccess' ), 20 );
		add_filter( 'woocommerce_disable_admin_bar', array( self::class, 'adminBar' ), 20 );
		add_filter( 'woocommerce_login_redirect', array( self::class, 'loginRedirect' ), 20, 2 );
	}

	/**
	 * woocommerce_prevent_admin_access: a equipe do painel entra no wp-admin.
	 *
	 * @param mixed $prevent
	 * @return mixed
	 */
	public static function adminAccess( $prevent ) {
		return $prevent && Capabilities::canAccessPanel() ? false : $prevent;
	}

	/**
	 * woocommerce_disable_admin_bar: a equipe do painel continua com a barra
	 * de administração (o WooCommerce também usa este filtro antes de barrar
	 * o wp-admin).
	 *
	 * @param mixed $disable
	 * @return mixed
	 */
	public static function adminBar( $disable ) {
		return $disable && Capabilities::canAccessPanel() ? false : $disable;
	}

	/**
	 * woocommerce_login_redirect: a equipe vai para o painel em vez de "Minha conta".
	 *
	 * @param mixed $redirect
	 * @param mixed $user
	 * @return mixed
	 */
	public static function loginRedirect( $redirect, $user ) {
		if ( ! $user instanceof \WP_User || ! Capabilities::canAccessPanel( (int) $user->ID ) ) {
			return $redirect;
		}
		if ( ! self::isDefaultTarget( is_string( $redirect ) ? $redirect : '' ) ) {
			return $redirect;
		}
		return admin_url( 'admin.php?page=' . AppPage::SLUG );
	}

	/** O destino padrão do WooCommerce ("Minha conta", vazio ou o wp-admin)? */
	private static function isDefaultTarget( string $url ): bool {
		$path = self::path( $url );
		if ( '' === trim( $url ) || self::path( admin_url() ) === $path ) {
			return true;
		}
		$account = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : '';
		if ( '' === $account ) {
			return false;
		}
		$accountPath = self::path( $account );
		return '/' !== $accountPath && ( $path === $accountPath || str_starts_with( $path . '/', $accountPath . '/' ) );
	}

	private static function path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '/' . trim( $path, '/' );
	}
}
