<?php
/**
 * Botão da sacola: quantidade e total; abre a sacola da loja.
 *
 * Variáveis: $atts {label}, $uid, $static.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_label = '' !== (string) ( $atts['label'] ?? '' ) ? (string) $atts['label'] : 'Sacola';
?>
<div class="dd-sf dd-sf--cart_button dd-sf--cart-button" id="<?php echo esc_attr( $uid ); ?>" data-dd-view="cart_button"<?php echo $static ? '' : ' dd-data'; ?>>
	<a class="dd-btn dd-btn--primary dd-cartbtn" href="#/sacola" dd-bind:aria-label="'<?php echo esc_js( $dd_label ); ?>: ' + $store.cart.count + ($store.cart.count === 1 ? ' item' : ' itens')">
		<span class="dd-cartbtn__icon"><?php Icons::e( 'bag' ); ?><span class="dd-cartbtn__count" dd-show="$store.cart.count &gt; 0" dd-text="$store.cart.count &gt; 99 ? '99+' : $store.cart.count" dd-cloak></span></span>
		<span class="dd-cartbtn__label"><?php echo esc_html( $dd_label ); ?></span>
		<span class="dd-cartbtn__total" dd-show="$store.cart.count &gt; 0" dd-text="$store.dd.money($store.cart.subtotal)" dd-cloak></span>
	</a>
</div>
