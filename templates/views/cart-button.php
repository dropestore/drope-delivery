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
// Texto dentro de uma expressão do Alpine: o navegador decodifica as entidades do atributo antes de o Alpine ler, então
// o esc_js não basta (&#92; vira uma barra e fecha a string). Em JSON com \uXXXX não sobra entidade nem aspas.
$dd_label_js = (string) wp_json_encode( html_entity_decode( $dd_label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . ': ', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
?>
<div class="dd-sf dd-sf--cart_button dd-sf--cart-button" id="<?php echo esc_attr( $uid ); ?>" data-dd-view="cart_button"<?php echo $static ? '' : ' dd-data'; ?>>
	<a class="dd-btn dd-btn--primary dd-cartbtn" href="#/sacola" dd-bind:aria-label="<?php echo esc_attr( $dd_label_js ); ?> + $store.cart.count + ($store.cart.count === 1 ? ' item' : ' itens')">
		<span class="dd-cartbtn__icon"><?php Icons::e( 'bag' ); ?><span class="dd-cartbtn__count" dd-show="$store.cart.count &gt; 0" dd-text="$store.cart.count &gt; 99 ? '99+' : $store.cart.count" dd-cloak></span></span>
		<span class="dd-cartbtn__label"><?php echo esc_html( $dd_label ); ?></span>
		<span class="dd-cartbtn__total" dd-show="$store.cart.count &gt; 0" dd-text="$store.dd.money($store.cart.subtotal)" dd-cloak></span>
	</a>
</div>
