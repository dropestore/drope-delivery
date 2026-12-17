<?php
/**
 * Promoções (#/promos): cupons públicos da loja.
 *
 * Desenho do SaaS (storefront/promos.blade.php): "Cupons de desconto" com os
 * cartões de borda tracejada na cor da loja (tipo, valor OFF, descrição,
 * validade, o código com "Copiar" e os usos que restam), em duas colunas a
 * partir do tablet. Aqui também tem "Usar cupom", que já guarda o cupom para
 * o checkout.
 *
 * Lugar de extensão (Storefront\Slots): promos (no alto da tela).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Slots;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-modal dd-modal--screen dd-modal--tab dd-promos" dd-data="ddPromos" dd-show="open" dd-dialog="open" role="dialog" aria-modal="true" aria-labelledby="dd-promos-title">
	<div class="dd-modal__panel" role="document">
		<div class="dd-screen__bar dd-screen__bar--page">
			<button type="button" class="dd-icon-btn dd-icon-btn--plain" dd-on:click="$store.dd.back()" aria-label="Voltar"><?php Icons::e( 'back' ); ?></button>
			<h2 class="dd-screen__title" id="dd-promos-title">Promoções</h2>
		</div>
		<div class="dd-screen__body">
			<div class="dd-pagecol dd-promos__page">
				<?php Slots::render( 'promos' ); ?>

				<section class="dd-promos__coupons" aria-labelledby="dd-promos-coupons">
					<h3 class="dd-promos__title" id="dd-promos-coupons">Cupons de desconto</h3>

					<div class="dd-promos__empty" dd-show="!list.length">
						<span class="dd-promos__empty-icon" aria-hidden="true"><?php Icons::e( 'ticket' ); ?></span>
						<p>Nenhuma promoção ativa no momento.</p>
					</div>

					<ul class="dd-promos__list" dd-show="list.length">
						<template dd-for="p in list" dd-bind:key="p.code">
							<li class="dd-coupon" dd-bind:class="{ 'is-out': p.remaining === 0 }">
								<p class="dd-coupon__type" dd-text="typeLabel(p)"></p>
								<p class="dd-coupon__value" dd-text="offText(p)"></p>
								<p class="dd-coupon__desc" dd-show="p.summary" dd-text="p.summary"></p>
								<p class="dd-coupon__until" dd-show="p.valid_until" dd-text="until(p)"></p>
								<div class="dd-coupon__code-row">
									<code class="dd-coupon__code" dd-text="p.code"></code>
									<button type="button" class="dd-coupon__copy" dd-on:click="copy(p.code)" dd-bind:aria-label="'Copiar o cupom ' + p.code" dd-text="copied === p.code ? 'Copiado!' : 'Copiar'">Copiar</button>
								</div>
								<div class="dd-coupon__foot">
									<p class="dd-coupon__left" dd-show="left(p)" dd-text="left(p)"></p>
									<button type="button" class="dd-coupon__use" dd-on:click="use(p.code)" dd-bind:disabled="p.remaining === 0" dd-bind:aria-label="'Usar o cupom ' + p.code + ' no pedido'">Usar cupom<?php Icons::e( 'next' ); ?></button>
								</div>
							</li>
						</template>
					</ul>
				</section>
			</div>
		</div>
	</div>
</div>
