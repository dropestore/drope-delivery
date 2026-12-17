<?php
/**
 * Barra de navegação de baixo (só na página da loja completa): no cardápio,
 * em Pedidos, em Promos e na sacola vazia (como no SaaS). Na sacola ela fica
 * por cima da página (.is-over).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
?>
<nav class="dd-nav" aria-label="Navegação da loja" dd-bind:class="$store.dd.route.name === 'sacola' ? 'is-over' : ''" dd-show="$store.dd.app && (['home', 'pedidos', 'promos'].includes($store.dd.route.name) || ($store.dd.route.name === 'sacola' && !$store.cart.items.length))">
	<div class="dd-nav__inner">
		<a class="dd-nav__item" href="#/" dd-bind:class="$store.dd.route.name === 'home' ? 'is-active' : ''" dd-bind:aria-current="$store.dd.route.name === 'home' ? 'page' : null" dd-on:click="$store.dd.route.name === 'home' && $store.dd.toTop($event)">
			<?php Icons::e( 'home' ); ?><span>Início</span>
		</a>
		<a class="dd-nav__item" href="#/pedidos" dd-bind:class="$store.dd.route.name === 'pedidos' ? 'is-active' : ''" dd-bind:aria-current="$store.dd.route.name === 'pedidos' ? 'page' : null">
			<?php Icons::e( 'orders' ); ?><span>Pedidos</span>
		</a>
		<a class="dd-nav__item" href="#/promos" dd-bind:class="$store.dd.route.name === 'promos' ? 'is-active' : ''" dd-bind:aria-current="$store.dd.route.name === 'promos' ? 'page' : null">
			<?php Icons::e( 'gift' ); ?><span>Promos</span>
		</a>
		<a class="dd-nav__item" href="#/sacola" dd-bind:class="$store.dd.route.name === 'sacola' ? 'is-active' : ''" dd-bind:aria-current="$store.dd.route.name === 'sacola' ? 'page' : null">
			<span class="dd-nav__cart"><?php Icons::e( 'cart' ); ?><span class="dd-nav__badge" dd-show="$store.cart.count &gt; 0" dd-text="$store.cart.count &gt; 9 ? '9+' : $store.cart.count"></span></span><span>Carrinho</span>
		</a>
	</div>
</nav>
