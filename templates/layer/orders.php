<?php
/**
 * "Meus pedidos" (#/pedidos): os pedidos feitos neste aparelho. Nada é
 * buscado pelo telefone: só o que o próprio cliente pediu aqui. Pedido que a
 * loja juntou a outro leva ao pedido de destino.
 *
 * Desenho do SaaS (storefront/orders.blade.php): cartões com o número, a data,
 * a situação em pílula colorida, até 3 itens num quadro cinza, o total e os
 * botões "Detalhes do pedido" e "Repetir pedido". Sem pedidos: o círculo com a
 * prancheta e "Seus pedidos aparecem aqui". No computador, a coluna central
 * das páginas do SaaS.
 *
 * Lugares de extensão (Storefront\Slots): orders (depois da lista) e orders_item
 * (em cada pedido, depois dos botões; Alpine: o).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Slots;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-modal dd-modal--screen dd-modal--tab dd-myorders" dd-data="ddMyOrders" dd-show="open" dd-dialog="open" role="dialog" aria-modal="true" aria-labelledby="dd-myorders-title">
	<div class="dd-modal__panel" role="document">
		<div class="dd-screen__bar dd-screen__bar--page">
			<button type="button" class="dd-icon-btn dd-icon-btn--plain" dd-on:click="$store.dd.back()" aria-label="Voltar"><?php Icons::e( 'back' ); ?></button>
			<h2 class="dd-screen__title" id="dd-myorders-title">Meus pedidos</h2>
			<span class="dd-spinner" dd-show="$store.orders.refreshing" aria-hidden="true"></span>
		</div>
		<div class="dd-screen__body">
			<div class="dd-pagecol">
				<div class="dd-orders-empty" dd-show="!$store.orders.list.length">
					<span class="dd-orders-empty__icon" aria-hidden="true"><?php Icons::e( 'orders', '', 1.5 ); ?></span>
					<p class="dd-orders-empty__title">Seus pedidos aparecem aqui</p>
					<p class="dd-orders-empty__text">Faça seu pedido normalmente, sem cadastro e sem senha. Ele fica salvo neste aparelho.</p>
					<a class="dd-orders-empty__btn" href="#/">Ver cardápio</a>
				</div>

				<ul class="dd-orders" dd-show="$store.orders.list.length">
					<template dd-for="o in $store.orders.list" dd-bind:key="o.token">
						<li class="dd-order">
							<div class="dd-order__head">
								<div class="dd-order__titles">
									<p class="dd-order__number" dd-text="'Pedido #' + o.number"></p>
									<p class="dd-order__when" dd-text="stamp(o) + ' · ' + typeText(o)"></p>
								</div>
								<span class="dd-order__status" dd-bind:style="{ '--dd-status': o.status.color || '#6B7280' }"><span class="dd-order__dot" aria-hidden="true"></span><span dd-text="o.status.name"></span></span>
							</div>
							<div class="dd-order__items" dd-show="o.items.length">
								<template dd-for="(line, i) in firstItems(o)" dd-bind:key="i"><p dd-text="line"></p></template>
								<p class="dd-order__more" dd-show="moreItems(o)" dd-text="moreItems(o)"></p>
							</div>
							<p class="dd-order__total" dd-text="$store.dd.money(o.total)"></p>
							<div class="dd-order__actions">
								<a class="dd-order__btn" dd-show="!o.merged_into || o.merged_into.token" dd-bind:href="'#/acompanhar/' + (o.merged_into ? o.merged_into.token : o.token)" dd-text="o.merged_into ? 'Ver pedido nº ' + o.merged_into.number : (o.status.done ? 'Detalhes do pedido' : 'Acompanhar pedido')"></a>
								<button type="button" class="dd-order__btn is-primary" dd-show="canReorder(o)" dd-on:click="reorder(o)">Repetir pedido</button>
								<?php Slots::render( 'orders_item' ); ?>
							</div>
						</li>
					</template>
				</ul>
				<?php Slots::render( 'orders' ); ?>
				<p class="dd-orders-note" dd-show="$store.orders.list.length">
					<span>Os pedidos ficam salvos só neste aparelho.</span>
					<button type="button" class="dd-link" dd-on:click="clearAll()">Limpar lista</button>
				</p>
			</div>
		</div>
	</div>
</div>
