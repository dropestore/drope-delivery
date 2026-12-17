<?php
/**
 * Camada global da loja (uma por página, no rodapé): tudo o que abre por
 * cima da página. Cada tela abre por um endereço (#/produto/12, #/busca,
 * #/sacola, #/checkout, #/pagamento, #/pedido/<token>, #/acompanhar/<token>,
 * #/pedidos, #/promos, #/perfil): o botão Voltar do celular fecha.
 *
 * Variáveis: $config, $cover.
 *
 * Lugares de extensão (Storefront\Slots): float (botões flutuantes, em
 * layer/float.php) e layer (no fim da camada, para telas e janelas das
 * extensões).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Slots;
use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_vars = array(
	'config' => $config,
	'cover'  => $cover,
);
?>
<div class="dd-sf dd-layer" id="dd-layer" dd-data="ddLayer" dd-cloak>
	<?php
	Templates::part( 'layer/cart-bar.php', $dd_vars );
	Templates::part( 'layer/bottom-nav.php', $dd_vars );
	Templates::part( 'layer/float.php', $dd_vars );
	Templates::part( 'layer/product.php', $dd_vars );
	Templates::part( 'layer/search.php', $dd_vars );
	Templates::part( 'layer/checkout.php', $dd_vars );
	Templates::part( 'layer/tracking.php', $dd_vars );
	Templates::part( 'layer/orders.php', $dd_vars );
	Templates::part( 'layer/promos.php', $dd_vars );
	Templates::part( 'layer/profile.php', $dd_vars );
	Templates::part( 'layer/ios-install.php', $dd_vars );
	Templates::part( 'layer/toasts.php', $dd_vars );
	Slots::render( 'layer', array( 'config' => $config ) );
	?>
</div>
