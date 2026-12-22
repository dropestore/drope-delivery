<?php
/**
 * Plugin Name:       DROPE Delivery
 * Plugin URI:        https://dropestore.com/downloads/drope-delivery/
 * Description:       Delivery completo no seu WordPress: loja online com o seu link, gestor de pedidos e PDV, Pix com a sua chave, pagamento na entrega, cupons de desconto e integração com o Drope CRM.
 * Version:           3.0.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            DROPE
 * Author URI:        https://dropestore.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       drope-delivery
 * Update URI:        https://dropestore.com/updates/drope-delivery
 *
 * @package DropeDelivery
 */

defined( 'ABSPATH' ) || exit;

define( 'DROPE_DELIVERY_VERSION', '3.0.1' );
define( 'DROPE_DELIVERY_FILE', __FILE__ );
define( 'DROPE_DELIVERY_DIR', plugin_dir_path( __FILE__ ) );
define( 'DROPE_DELIVERY_URL', plugin_dir_url( __FILE__ ) );
define( 'DROPE_DELIVERY_MIN_PHP', '8.1' );

// Este arquivo precisa abrir até em PHP antigo para mostrar o aviso em vez de quebrar o site.
if ( version_compare( PHP_VERSION, DROPE_DELIVERY_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p><strong>DROPE Delivery</strong>: ';
			echo esc_html( sprintf( 'precisa do PHP %1$s ou mais novo (este servidor usa o %2$s). Peça à sua hospedagem para atualizar o PHP.', DROPE_DELIVERY_MIN_PHP, PHP_VERSION ) );
			echo '</p></div>';
		}
	);
	return;
}

require_once DROPE_DELIVERY_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( \DropeDelivery\Core\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \DropeDelivery\Core\Installer::class, 'deactivate' ) );

\DropeDelivery\Core\Plugin::boot();

/**
 * Atalho para extensões: \drope_delivery() devolve a instância do plugin.
 */
function drope_delivery(): \DropeDelivery\Core\Plugin {
	return \DropeDelivery\Core\Plugin::instance();
}
