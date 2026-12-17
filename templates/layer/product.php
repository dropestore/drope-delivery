<?php
/**
 * Folha do produto (#/produto/{id}): foto, selos, descrição, adicionais e
 * sabores, observação, quantidade e "Adicionar". No celular sobe de baixo;
 * no computador abre no centro.
 *
 * Lugares de extensão (Storefront\Slots): product_sheet_badges (junto dos
 * selos da foto, em linha), product_sheet_price (abaixo do preço) e
 * product_sheet_actions (logo acima de quantidade/Adicionar). O HTML é um só
 * para todos os produtos: use o escopo do Alpine (product, qty...).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Slots;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-modal dd-modal--sheet" dd-data="ddProduct" dd-show="open" dd-dialog="open" role="dialog" aria-modal="true" aria-labelledby="dd-product-title">
	<div class="dd-modal__backdrop" dd-on:click="close()"></div>
	<div class="dd-modal__panel dd-pd" role="document">
		<template dd-if="product">
			<div class="dd-pd__inner">
				<div class="dd-pd__hero">
					<img class="dd-pd__img" dd-show="product.image" dd-bind:src="product.image || ''" dd-bind:alt="product.name" width="600" height="240" decoding="async">
					<span class="dd-img-empty dd-pd__empty" dd-show="!product.image" aria-hidden="true"><?php Icons::e( 'utensils', '', 1.5 ); ?></span>
					<button type="button" class="dd-pd__close" dd-on:click="close()" aria-label="Fechar"><?php Icons::e( 'close', '', 2.5 ); ?></button>
					<span class="dd-product__badges dd-pd__badges">
						<span class="dd-badge dd-badge--fire" dd-show="product.badge === 'best_seller'"><?php Icons::e( 'fire' ); ?>Mais vendido</span>
						<span class="dd-badge dd-badge--new" dd-show="product.badge === 'new'">Novo</span>
						<span class="dd-badge dd-badge--featured" dd-show="product.badge === 'featured'"><?php Icons::e( 'star' ); ?>Destaque</span>
						<?php Slots::render( 'product_sheet_badges', array(), 'span' ); ?>
					</span>
				</div>

				<div class="dd-pd__scroll" dd-ref="scroll">
					<div class="dd-pd__info">
						<h2 class="dd-pd__name" id="dd-product-title" dd-text="product.name"></h2>
						<p class="dd-pd__desc" dd-show="product.description" dd-text="product.description"></p>
						<p class="dd-pd__details" dd-show="product.details" dd-text="product.details"></p>
						<p class="dd-diets" dd-show="product.diets.length">
							<template dd-for="diet in product.diets" dd-bind:key="diet"><span class="dd-diet" dd-text="diet"></span></template>
						</p>
						<p class="dd-schedule" dd-show="product.schedule" dd-bind:class="product.off_hours ? 'is-off-hours' : ''"><?php Icons::e( 'clock' ); ?><span dd-text="(product.off_hours ? 'Fora do horário agora. ' : '') + product.schedule"></span></p>
						<p class="dd-pd__price" dd-show="product.pricing === 'show' || product.pricing === 'from'" dd-text="$store.dd.priceLabel(product)"></p>
						<p class="dd-pd__promo" dd-show="product.discount &gt; 0 && product.compare_at_price">
							De <s class="dd-price-old" dd-text="$store.dd.money(product.compare_at_price)"></s>
							por <span dd-text="$store.dd.money(product.price)"></span>
							<span class="dd-badge dd-badge--discount" dd-text="'-' + product.discount + '%'"></span>
						</p>
						<p class="dd-pd__consult" dd-show="product.pricing === 'consultation'">Sob consulta</p>
						<p class="dd-pd__stock" dd-show="product.stock !== null && product.stock &gt; 0 && product.stock &lt;= 5"><?php Icons::e( 'warning' ); ?><span dd-text="'Restam apenas ' + product.stock + (product.stock === 1 ? ' unidade' : ' unidades')"></span></p>
						<p class="dd-pd__stock" dd-show="product.sold_out">Produto esgotado</p>
						<?php Slots::render( 'product_sheet_price' ); ?>
					</div>

					<template dd-for="group in product.groups" dd-bind:key="group.id">
						<section class="dd-group" dd-bind:id="'dd-group-' + group.id" dd-bind:class="missing.includes(group.id) && tried ? 'is-missing' : ''">
							<div class="dd-group__head">
								<div class="dd-group__titles">
									<h3 class="dd-group__title" dd-text="group.title"></h3>
									<p class="dd-group__rule" dd-bind:class="atLimit(group) ? 'is-limit' : ''" dd-text="ruleText(group)" aria-live="polite"></p>
								</div>
								<span class="dd-req" dd-show="group.required" dd-bind:class="groupDone(group) ? 'is-done' : ''"><?php Icons::e( 'check', '', 3 ); ?><span dd-text="groupDone(group) ? 'Pronto' : 'Obrigatório'"></span></span>
								<span class="dd-opt" dd-show="!group.required">Opcional</span>
							</div>
							<p class="dd-group__desc" dd-show="group.description" dd-text="group.description"></p>
							<div class="dd-group__options" dd-bind:role="group.max === 1 ? 'radiogroup' : 'group'" dd-bind:aria-label="group.title">
								<template dd-for="option in group.options" dd-bind:key="option.id">
									<div class="dd-option" dd-bind:class="optionClass(group, option)" dd-bind:data-dd-opt="option.id"
										dd-bind:role="group.max === 1 ? 'radio' : null"
										dd-bind:aria-checked="group.max === 1 ? (qtyOf(group, option) &gt; 0 ? 'true' : 'false') : null"
										dd-bind:aria-disabled="!option.available ? 'true' : null"
										dd-bind:tabindex="group.max === 1 && option.available ? (tabStop(group, option) ? 0 : -1) : null"
										dd-on:click="group.max === 1 && toggle(group, option)"
										dd-on:keydown.enter.self.prevent="group.max === 1 && toggle(group, option)"
										dd-on:keydown.space.self.prevent="group.max === 1 && toggle(group, option)"
										dd-on:keydown.down.self="radioMove($event, group, option, 1)"
										dd-on:keydown.right.self="radioMove($event, group, option, 1)"
										dd-on:keydown.up.self="radioMove($event, group, option, -1)"
										dd-on:keydown.left.self="radioMove($event, group, option, -1)">
										<img class="dd-option__img" dd-show="option.image" dd-bind:src="option.image || ''" alt="" width="44" height="44" loading="lazy" decoding="async">
										<div class="dd-option__text">
											<p class="dd-option__name"><span dd-text="option.name"></span><span class="dd-badge dd-badge--unavailable" dd-show="!option.available">Indisponível</span></p>
											<p class="dd-option__desc" dd-show="option.description" dd-text="option.description"></p>
											<p class="dd-option__price" dd-show="option.price &gt; 0" dd-text="optionPrice(group, option)"></p>
										</div>
										<span class="dd-choice__mark is-round dd-option__mark" dd-show="group.max === 1" aria-hidden="true"></span>
										<div class="dd-stepper dd-stepper--sm" dd-show="group.max !== 1">
											<button type="button" class="dd-stepper__btn" dd-on:click.stop="dec(group, option)" dd-bind:disabled="qtyOf(group, option) === 0" dd-bind:aria-label="'Diminuir ' + option.name"><?php Icons::e( 'minus', '', 2.5 ); ?></button>
											<span class="dd-stepper__value" dd-text="qtyOf(group, option)" aria-live="polite"></span>
											<button type="button" class="dd-stepper__btn is-plus" dd-on:click.stop="inc(group, option)" dd-bind:disabled="!canInc(group, option)" dd-bind:aria-label="'Aumentar ' + option.name"><?php Icons::e( 'plus', '', 2.5 ); ?></button>
										</div>
									</div>
								</template>
							</div>
						</section>
					</template>

					<div class="dd-field dd-pd__obs">
						<label class="dd-label" for="dd-product-obs">Observações <span class="dd-muted">(opcional)</span></label>
						<textarea class="dd-input dd-textarea" id="dd-product-obs" rows="2" maxlength="500" dd-model="obs" placeholder="Ex: tirar cebola, maionese à parte..."></textarea>
					</div>
				</div>

				<?php Slots::render( 'product_sheet_actions' ); ?>
				<div class="dd-pd__foot">
					<div class="dd-qty" role="group" aria-label="Quantidade">
						<button type="button" class="dd-qty__btn" dd-on:click="qty = Math.max(1, qty - 1)" dd-bind:disabled="qty &lt;= 1" aria-label="Diminuir quantidade"><?php Icons::e( 'minus', '', 2.5 ); ?></button>
						<span class="dd-qty__value" dd-text="qty" aria-live="polite"></span>
						<button type="button" class="dd-qty__btn is-plus" dd-on:click="qty = Math.min(maxQty, qty + 1)" dd-bind:disabled="qty &gt;= maxQty" aria-label="Aumentar quantidade"><?php Icons::e( 'plus', '', 2.5 ); ?></button>
					</div>
					<button type="button" class="dd-btn dd-btn--primary dd-btn--lg dd-pd__add" dd-on:click="add()" dd-bind:class="blocked || !canAdd ? 'is-disabled' : ''" dd-bind:aria-disabled="blocked ? 'true' : null">
						<span dd-text="addLabel"></span>
					</button>
				</div>
			</div>
		</template>
	</div>
</div>
