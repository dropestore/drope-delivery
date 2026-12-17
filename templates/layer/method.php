<?php
/**
 * Botão de uma forma de pagamento (dentro de <template dd-for="m in ...">).
 * Nome, dica e ícone podem vir de uma extensão (api.payments.register).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
?>
<button type="button" role="radio" class="dd-method" dd-bind:class="{ 'is-on': co.payment === m.key }" dd-bind:aria-checked="co.payment === m.key ? 'true' : 'false'" dd-on:click="co.pickMethod(m.key)">
	<span class="dd-method__icon" aria-hidden="true">
		<span dd-show="co.methodIcon(m.key) === 'pix'"><?php Icons::e( 'pix' ); ?></span>
		<span dd-show="co.methodIcon(m.key) === 'card'"><?php Icons::e( 'card' ); ?></span>
		<span dd-show="co.methodIcon(m.key) === 'money'"><?php Icons::e( 'money' ); ?></span>
		<img class="dd-method__img" dd-show="co.methodImage(m.key)" dd-bind:src="co.methodImage(m.key) || null" alt="" width="22" height="22" decoding="async">
	</span>
	<span class="dd-method__label" dd-text="co.methodLabel(m.key)"></span>
	<span class="dd-method__hint" dd-show="co.methodHint(m)" dd-text="co.methodHint(m)"></span>
</button>
