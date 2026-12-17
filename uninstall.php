<?php
/**
 * Excluir o DROPE Delivery pelo WordPress (Plugins → Excluir).
 *
 * Os dados da loja FICAM no banco: pedidos, cardápio, clientes, cupons e configurações. Excluir o plugin por engano,
 * ou para reinstalar, não pode apagar a loja. Só saem a agenda de tarefas e os caches.
 *
 * Para apagar tudo, ponha esta linha no wp-config.php ANTES de excluir o plugin:
 *
 *     define( 'DROPE_DELIVERY_REMOVE_ALL_DATA', true );
 *
 * O que sai em cada caso: includes/Core/Uninstaller.php.
 *
 * @package DropeDelivery
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Num PHP antigo o plugin nunca rodou (nada foi gravado) e o código dele nem abriria.
if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	return;
}

require_once __DIR__ . '/includes/autoload.php';

\DropeDelivery\Core\Uninstaller::run( \DropeDelivery\Core\Uninstaller::removeAll() );
