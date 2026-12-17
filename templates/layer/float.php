<?php
/**
 * Botões flutuantes das extensões (encaixe float), no canto de baixo à
 * direita, como o botão da roleta do SaaS. Só no cardápio, em Promoções, em
 * Pedidos e no Perfil (nunca na sacola, no checkout ou no pedido). Fica
 * acima da barra de baixo, sobe quando a barra "Ver sacola" aparece e desce
 * no Perfil (que não tem a barra de baixo).
 *
 * Sem extensão no encaixe, nada sai.
 *
 * Variáveis: $config.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Slots;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_float = Slots::capture( 'float', array( 'config' => $config ) );
if ( '' === $dd_float ) {
	return;
}
?>
<div class="dd-float" dd-show="$store.dd.app &amp;&amp; ['home', 'promos', 'pedidos', 'perfil'].includes($store.dd.route.name)" dd-bind:class="{ 'is-raised': $store.dd.route.name === 'home' &amp;&amp; $store.cart.count &gt; 0, 'is-low': $store.dd.route.name === 'perfil' }">
	<?php echo $dd_float; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML da extensão (Slots). ?>
</div>
