<?php
/**
 * Barra flutuante "Ver sacola" (aparece com item na sacola, fora das outras telas).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-cartbar" dd-bind:class="$store.dd.app ? 'has-nav' : ''" dd-show="$store.cart.count &gt; 0 && $store.dd.route.name === 'home'">
	<a class="dd-cartbar__btn dd-btn dd-btn--primary" href="#/sacola">
		<span class="dd-cartbar__left"><?php Icons::e( 'cart' ); ?><span class="dd-cartbar__count" dd-text="$store.cart.count"></span></span>
		<span class="dd-cartbar__label">Ver sacola</span>
		<span class="dd-cartbar__total" dd-text="$store.dd.money($store.cart.subtotal)"></span>
	</a>
</div>
