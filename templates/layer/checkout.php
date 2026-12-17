<?php
/**
 * Sacola → Checkout → Pagamento (#/sacola, #/checkout, #/pagamento) e a
 * confirmação do pedido. O estado é do $store.checkout ("co").
 *
 * Desenho do SaaS: a sacola é a página "Minha Sacola" (barra com voltar,
 * itens, resumo e "Ir para o checkout"); o checkout e o pagamento têm as
 * abas Sacola / Checkout / Pagamento em cima e o botão largo embaixo. No
 * computador é página inteira, não janela.
 *
 * Lugares de extensão (Storefront\Slots): cart (na sacola, depois dos itens),
 * checkout_schedule (no checkout, depois do tipo de pedido) e checkout_payment
 * (no pagamento, depois das formas de pagamento). Formas de pagamento de
 * extensões (api.payments.register) desenham no dd-ref="payext".
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Slots;
use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-modal dd-modal--screen dd-co" dd-data="ddCheckout" dd-show="open" dd-dialog="open" dd-bind:class="{ 'is-bag': step === 'sacola', 'is-empty': !$store.cart.items.length }" role="dialog" aria-modal="true" aria-labelledby="dd-co-title">
	<div class="dd-modal__backdrop" dd-on:click="close()"></div>
	<div class="dd-modal__panel" role="document" dd-ref="panel" tabindex="-1">
		<?php /* Sacola: barra da página "Minha Sacola". */ ?>
		<div class="dd-screen__bar" dd-show="step === 'sacola'">
			<button type="button" class="dd-icon-btn dd-icon-btn--plain" dd-on:click="$store.dd.back()" aria-label="Voltar"><?php Icons::e( 'back', '', 2.5 ); ?></button>
			<h2 class="dd-screen__title" id="dd-co-title" dd-text="step === 'checkout' ? 'Checkout' : (step === 'pagamento' ? 'Pagamento' : 'Minha Sacola')">Minha Sacola</h2>
			<span class="dd-screen__meta" dd-show="$store.cart.count" dd-text="$store.cart.count + ($store.cart.count === 1 ? ' item' : ' itens')"></span>
		</div>

		<?php /* Checkout e Pagamento: as abas do SaaS. */ ?>
		<nav class="dd-co__tabs" dd-show="step !== 'sacola'" aria-label="Etapas do pedido">
			<button type="button" class="dd-co__tab" dd-bind:class="{ 'is-done': stepIndex &gt; 0 }" dd-on:click="tab('sacola')"><?php Icons::e( 'cart' ); ?><span>Sacola</span></button>
			<button type="button" class="dd-co__tab" dd-bind:class="{ 'is-active': step === 'checkout', 'is-done': stepIndex &gt; 1 }" dd-bind:aria-current="step === 'checkout' ? 'step' : null" dd-bind:disabled="!$store.cart.items.length" dd-on:click="tab('checkout')"><?php Icons::e( 'orders' ); ?><span>Checkout</span></button>
			<button type="button" class="dd-co__tab" dd-bind:class="{ 'is-active': step === 'pagamento' }" dd-bind:aria-current="step === 'pagamento' ? 'step' : null" dd-bind:disabled="!$store.cart.items.length" dd-on:click="tab('pagamento')"><?php Icons::e( 'card' ); ?><span>Pagamento</span></button>
			<button type="button" class="dd-co__close" dd-on:click="close()" aria-label="Fechar"><?php Icons::e( 'close' ); ?></button>
		</nav>

		<div class="dd-screen__body dd-co__body" dd-ref="body">
			<div class="dd-co__alerts" dd-show="!$store.dd.isOpen || co.topError">
				<p class="dd-alert dd-alert--warn" role="status" dd-show="!$store.dd.isOpen"><?php Icons::e( 'clock' ); ?><span dd-text="$store.dd.statusText"></span></p>
				<p class="dd-alert dd-alert--error" role="alert" data-dd-error dd-show="co.topError" dd-text="co.topError"></p>
			</div>

			<?php /* ── 1. Sacola ("Minha Sacola") ─────────────────────────────── */ ?>
			<div class="dd-co__step dd-bag" dd-show="step === 'sacola'">
				<div class="dd-bag__empty" dd-show="!$store.cart.items.length">
					<span class="dd-bag__empty-icon" aria-hidden="true"><?php Icons::e( 'cart', '', 1.5 ); ?></span>
					<p class="dd-bag__empty-title">Sacola vazia</p>
					<p class="dd-bag__empty-text">Adicione produtos do cardápio para começar seu pedido</p>
					<button type="button" class="dd-btn dd-btn--primary dd-bag__empty-btn" dd-on:click="close()">Ver cardápio</button>
				</div>

				<div dd-show="$store.cart.items.length">
					<ul class="dd-cart" aria-label="Itens da sacola">
						<template dd-for="(item, index) in $store.cart.items" dd-bind:key="item.key">
							<li class="dd-cart__item" dd-bind:class="{ 'has-error': co.itemError(index) }">
								<img class="dd-cart__img" dd-show="thumb(item)" dd-bind:src="thumb(item)" alt="" width="72" height="72" loading="lazy" decoding="async">
								<span class="dd-img-empty dd-cart__img" dd-show="!thumb(item)" aria-hidden="true"><?php Icons::e( 'utensils', '', 1.75 ); ?></span>
								<div class="dd-cart__info">
									<p class="dd-cart__name" dd-text="item.name"></p>
									<p class="dd-cart__opts" dd-show="item.options.length" dd-text="$store.cart.optionsText(item)"></p>
									<p class="dd-cart__obs" dd-show="item.observation" dd-text="'Obs: ' + item.observation"></p>
									<p class="dd-cart__price" dd-text="$store.dd.money($store.cart.lineTotal(item))"></p>
									<p class="dd-field-error" data-dd-error dd-show="co.itemError(index)" dd-text="co.itemError(index)"></p>
								</div>
								<div class="dd-cart__side">
									<div class="dd-stepper" role="group" dd-bind:aria-label="'Quantidade de ' + item.name">
										<button type="button" class="dd-stepper__btn" dd-on:click="$store.cart.dec(item.key)" dd-bind:aria-label="item.quantity &gt; 1 ? 'Diminuir' : 'Remover ' + item.name"><?php Icons::e( 'minus', '', 2.5 ); ?></button>
										<span class="dd-stepper__value" dd-text="item.quantity" aria-live="polite"></span>
										<button type="button" class="dd-stepper__btn is-plus" dd-on:click="$store.cart.inc(item.key)" aria-label="Aumentar"><?php Icons::e( 'plus', '', 2.5 ); ?></button>
									</div>
									<button type="button" class="dd-cart__remove" dd-on:click="$store.cart.remove(item.key)" dd-bind:aria-label="'Remover ' + item.name">Remover</button>
								</div>
							</li>
						</template>
					</ul>

					<div class="dd-bag__notes">
						<div class="dd-alert dd-alert--warn dd-minimum" dd-show="co.missingForMinimum &gt; 0">
							<?php Icons::e( 'info' ); ?>
							<span dd-text="'Pedido mínimo: ' + $store.dd.money(co.minimum) + '. Faltam ' + $store.dd.money(co.missingForMinimum) + '.'"></span>
						</div>
						<template dd-for="message in co.sacolaErrors" dd-bind:key="message">
							<p class="dd-alert dd-alert--error" data-dd-error dd-text="message"></p>
						</template>
						<?php Slots::render( 'cart' ); ?>
					</div>

					<section class="dd-upsell" dd-show="suggestions.length" aria-labelledby="dd-upsell-title">
						<h3 class="dd-upsell__title" id="dd-upsell-title">Peça também</h3>
						<div class="dd-upsell__track">
							<template dd-for="p in suggestions" dd-bind:key="p.id">
								<div class="dd-upsell__item">
									<span class="dd-upsell__media">
										<img dd-show="p.thumb" dd-bind:src="p.thumb || ''" alt="" width="128" height="96" loading="lazy" decoding="async">
										<span class="dd-img-empty" dd-show="!p.thumb" aria-hidden="true"><?php Icons::e( 'utensils', '', 1.5 ); ?></span>
									</span>
									<span class="dd-upsell__body">
										<span class="dd-upsell__name" dd-text="p.name"></span>
										<span class="dd-upsell__price" dd-text="$store.dd.priceLabel(p)"></span>
										<button type="button" class="dd-upsell__add" dd-on:click="quickAdd(p)" dd-bind:aria-label="'Adicionar ' + p.name">Adicionar</button>
									</span>
								</div>
							</template>
						</div>
					</section>

					<section class="dd-bag__summary" aria-labelledby="dd-bag-summary">
						<h3 class="dd-bag__summary-title" id="dd-bag-summary">Resumo do pedido</h3>
						<dl>
							<div class="dd-bag__row"><dt>Subtotal</dt><dd dd-text="$store.dd.money(co.bagSubtotal)"></dd></div>
							<div class="dd-bag__row is-soft" dd-show="co.modes.includes('delivery')"><dt>Taxa de entrega</dt><dd>Calculada no checkout</dd></div>
							<div class="dd-bag__row is-total"><dt>Total</dt><dd dd-text="$store.dd.money(co.bagSubtotal)"></dd></div>
						</dl>
					</section>

					<div class="dd-bag__links">
						<button type="button" class="dd-bag__more" dd-on:click="close()"><?php Icons::e( 'plus', '', 2.5 ); ?>Adicionar mais itens</button>
						<button type="button" class="dd-bag__clear" dd-on:click="$store.cart.clear()">Esvaziar sacola</button>
					</div>
				</div>
			</div>

			<?php /* ── 2. Checkout ───────────────────────────────────────────── */ ?>
			<div class="dd-co__step dd-co__cards" dd-show="step === 'checkout'">
				<section class="dd-co__section" aria-labelledby="dd-co-type">
					<h3 class="dd-co__title" id="dd-co-type">Tipo de pedido</h3>
					<div class="dd-segment" role="radiogroup" aria-labelledby="dd-co-type" dd-show="co.modes.length &gt; 1">
						<template dd-for="mode in co.modes" dd-bind:key="mode">
							<button type="button" role="radio" class="dd-segment__item" dd-bind:class="{ 'is-on': co.orderType === mode }" dd-bind:aria-checked="co.orderType === mode ? 'true' : 'false'" dd-on:click="co.orderType = mode">
								<span dd-show="mode === 'delivery'"><?php Icons::e( 'pin' ); ?></span>
								<span dd-show="mode === 'pickup'"><?php Icons::e( 'bag' ); ?></span>
								<span dd-show="mode === 'dine_in'"><?php Icons::e( 'home' ); ?></span>
								<span dd-text="co.typeLabel(mode)"></span>
							</button>
						</template>
					</div>
					<p class="dd-co__note" dd-show="co.modes.length === 1" dd-text="co.table ? 'Mesa ' + co.table.number + ': o pedido vai para a comanda da mesa.' : co.orderType === 'delivery' ? 'Esta loja faz só entregas.' : co.orderType === 'dine_in' ? 'Pedido para consumir na loja.' : 'Esta loja não faz entregas: retire seu pedido na loja.'"></p>
					<p class="dd-co__eta" dd-show="co.estimate && !co.scheduledLabel"><?php Icons::e( 'clock' ); ?><span dd-text="(co.orderType === 'delivery' ? 'Entrega em cerca de ' : 'Pronto em cerca de ') + co.estimate"></span></p>
				</section>

				<?php /* "Quando?" (agora ou agendar): encaixe do PRO (api.field('scheduled_for')). */ ?>
				<?php Slots::render( 'checkout_schedule' ); ?>

				<section class="dd-co__section" aria-labelledby="dd-co-you">
					<h3 class="dd-co__title" id="dd-co-you">Seus dados</h3>
					<div class="dd-field">
						<label class="dd-label" for="dd-co-name">Nome</label>
						<input class="dd-input" id="dd-co-name" type="text" autocomplete="name" maxlength="120" placeholder="Seu nome completo" dd-model="co.customer.name" dd-bind:class="{ 'is-invalid': co.fieldError('customer.name') }" dd-bind:aria-invalid="co.fieldError('customer.name') ? 'true' : null">
						<p class="dd-field-error" data-dd-error dd-show="co.fieldError('customer.name')" dd-text="co.fieldError('customer.name')"></p>
					</div>
					<div class="dd-field">
						<label class="dd-label" for="dd-co-phone">Telefone / WhatsApp</label>
						<input class="dd-input" id="dd-co-phone" type="tel" inputmode="tel" autocomplete="tel-national" maxlength="16" placeholder="(82) 99999-9999" dd-model="co.customer.phone" dd-on:input="co.onPhone()" dd-bind:class="{ 'is-invalid': co.fieldError('customer.phone') }" dd-bind:aria-invalid="co.fieldError('customer.phone') ? 'true' : null">
						<p class="dd-field-error" data-dd-error dd-show="co.fieldError('customer.phone')" dd-text="co.fieldError('customer.phone')"></p>
					</div>
					<div class="dd-field" dd-show="$store.dd.config.order.require_email">
						<label class="dd-label" for="dd-co-email">E-mail</label>
						<input class="dd-input" id="dd-co-email" type="email" inputmode="email" autocomplete="email" maxlength="190" placeholder="voce@email.com" dd-model="co.customer.email" dd-bind:class="{ 'is-invalid': co.fieldError('customer.email') }">
						<p class="dd-field-error" data-dd-error dd-show="co.fieldError('customer.email')" dd-text="co.fieldError('customer.email')"></p>
					</div>
					<p class="dd-hint">Seus dados ficam salvos só neste aparelho, para o próximo pedido.</p>
				</section>

				<section class="dd-co__section" aria-labelledby="dd-co-address" dd-show="co.orderType === 'delivery'">
					<h3 class="dd-co__title" id="dd-co-address">Endereço de entrega</h3>

					<div class="dd-addresses" dd-show="co.addresses.length && !co.formOpen">
						<div role="radiogroup" aria-labelledby="dd-co-address">
							<template dd-for="a in co.addresses" dd-bind:key="a.id">
								<div class="dd-address" dd-bind:class="{ 'is-on': co.addressId === a.id }">
									<button type="button" role="radio" class="dd-address__pick" dd-bind:aria-checked="co.addressId === a.id ? 'true' : 'false'" dd-on:click="co.pickAddress(a.id)">
										<span class="dd-choice__mark is-round" aria-hidden="true"></span>
										<span class="dd-address__text">
											<span class="dd-address__line" dd-text="[a.street, a.number].filter(Boolean).join(', ')"></span>
											<span class="dd-address__sub" dd-text="[a.complement, a.bairro, a.city].filter(Boolean).join(' · ')"></span>
										</span>
									</button>
									<span class="dd-address__actions">
										<button type="button" class="dd-link" dd-on:click="co.editAddress(a.id)">Editar</button>
										<button type="button" class="dd-link dd-link--danger" dd-on:click="co.removeAddress(a.id)">Excluir</button>
									</span>
								</div>
							</template>
						</div>
						<button type="button" class="dd-btn dd-btn--ghost dd-btn--block" dd-on:click="co.newAddress()"><?php Icons::e( 'plus' ); ?>Novo endereço</button>
					</div>

					<div class="dd-address-form" dd-show="co.formOpen || !co.addresses.length">
						<div class="dd-field" dd-show="co.byBairro">
							<label class="dd-label" for="dd-co-zone">Bairro</label>
							<select class="dd-input dd-select" id="dd-co-zone" dd-on:change="co.pickZone($event.target.value)" dd-bind:class="{ 'is-invalid': co.fieldError('address') && !co.zoneId }">
								<option value="" dd-bind:selected="!co.zoneId">Selecione seu bairro...</option>
								<template dd-for="z in co.zones" dd-bind:key="z.id">
									<option dd-bind:value="z.id" dd-bind:selected="co.zoneId === z.id" dd-text="co.zoneLabel(z)"></option>
								</template>
							</select>
						</div>
						<div class="dd-field" dd-show="!co.byBairro">
							<label class="dd-label" for="dd-co-cep">CEP <span class="dd-muted" dd-show="!co.needsCep">(opcional)</span></label>
							<div class="dd-input-wrap">
								<input class="dd-input" id="dd-co-cep" type="text" inputmode="numeric" autocomplete="postal-code" maxlength="9" placeholder="00000-000" dd-model="co.form.cep" dd-on:input="co.onCep()">
								<span class="dd-spinner dd-input-wrap__end" dd-show="co.cepLoading" aria-hidden="true"></span>
							</div>
							<p class="dd-field-note" dd-show="co.cepMessage" dd-text="co.cepMessage"></p>
						</div>
						<div class="dd-field">
							<label class="dd-label" for="dd-co-street">Rua / Av.</label>
							<input class="dd-input" id="dd-co-street" type="text" autocomplete="address-line1" maxlength="200" placeholder="Nome da rua" dd-model="co.form.street">
						</div>
						<div class="dd-row">
							<div class="dd-field dd-field--number">
								<label class="dd-label" for="dd-co-number">Número</label>
								<input class="dd-input" id="dd-co-number" type="text" inputmode="text" maxlength="20" placeholder="123" dd-model="co.form.number">
							</div>
							<div class="dd-field">
								<label class="dd-label" for="dd-co-complement">Complemento <span class="dd-muted">(opcional)</span></label>
								<input class="dd-input" id="dd-co-complement" type="text" autocomplete="address-line2" maxlength="100" placeholder="Apto, bloco, casa" dd-model="co.form.complement">
							</div>
						</div>
						<div class="dd-field" dd-show="!co.byBairro">
							<label class="dd-label" for="dd-co-bairro">Bairro</label>
							<input class="dd-input" id="dd-co-bairro" type="text" maxlength="100" dd-model="co.form.bairro">
						</div>
						<div class="dd-row" dd-show="!co.byBairro">
							<div class="dd-field">
								<label class="dd-label" for="dd-co-city">Cidade</label>
								<input class="dd-input" id="dd-co-city" type="text" autocomplete="address-level2" maxlength="100" dd-model="co.form.city">
							</div>
							<div class="dd-field dd-field--uf">
								<label class="dd-label" for="dd-co-uf">UF</label>
								<input class="dd-input" id="dd-co-uf" type="text" autocomplete="address-level1" maxlength="2" dd-model="co.form.state" dd-on:input="co.form.state = co.form.state.toUpperCase()">
							</div>
						</div>
						<div class="dd-field">
							<label class="dd-label" for="dd-co-ref">Ponto de referência <span class="dd-muted">(opcional)</span></label>
							<input class="dd-input" id="dd-co-ref" type="text" maxlength="200" placeholder="Ex: próximo ao mercado" dd-model="co.form.reference">
						</div>
						<p class="dd-co__zonefee" dd-show="co.byBairro && co.zone">
							<span>Frete para este bairro</span>
							<strong dd-text="co.zone ? (co.zone.fee &gt; 0 ? $store.dd.money(co.zone.fee) : 'Grátis') : ''"></strong>
						</p>
						<label class="dd-check-row">
							<input type="checkbox" dd-model="co.saveAddress">
							<span>Salvar este endereço para próximos pedidos</span>
						</label>
						<button type="button" class="dd-link" dd-show="co.addresses.length" dd-on:click="co.cancelForm()">Usar um endereço salvo</button>
					</div>
					<p class="dd-alert dd-alert--error" data-dd-error dd-show="co.fieldError('address') || co.fieldError('delivery_zone_id')" dd-text="co.fieldError('address') || co.fieldError('delivery_zone_id')"></p>
				</section>

				<section class="dd-co__section" dd-show="co.orderType !== 'delivery'" aria-labelledby="dd-co-pickup">
					<h3 class="dd-co__title" id="dd-co-pickup" dd-text="co.orderType === 'pickup' ? 'Retirar na loja' : 'Consumo na loja'">Retirar na loja</h3>
					<div class="dd-store-card">
						<span class="dd-store-card__icon" aria-hidden="true"><?php Icons::e( 'store' ); ?></span>
						<span class="dd-store-card__text">
							<strong dd-text="$store.dd.config.name"></strong>
							<span dd-text="[$store.dd.config.address.line, $store.dd.config.address.city].filter(Boolean).join(' · ') || 'Endereço combinado com a loja'"></span>
						</span>
					</div>
				</section>

				<section class="dd-co__section" aria-labelledby="dd-co-coupon">
					<h3 class="dd-co__title" id="dd-co-coupon">Cupom de desconto</h3>
					<div class="dd-coupon-applied" dd-show="co.quote && co.quote.coupon">
						<?php Icons::e( 'ticket' ); ?>
						<span class="dd-coupon-applied__text"><strong dd-text="co.quote && co.quote.coupon ? co.quote.coupon.code : ''"></strong> <span dd-text="co.couponDiscount &gt; 0 ? '− ' + $store.dd.money(co.couponDiscount) : ''"></span></span>
						<button type="button" class="dd-link dd-link--danger" dd-on:click="co.removeCoupon()">Remover</button>
					</div>
					<div class="dd-coupon-form" dd-show="!(co.quote && co.quote.coupon)">
						<label class="dd-sr" for="dd-co-couponcode">Código do cupom</label>
						<input class="dd-input" id="dd-co-couponcode" type="text" autocapitalize="characters" autocomplete="off" maxlength="60" placeholder="CÓDIGO" dd-model="co.couponInput" dd-on:keydown.enter.prevent="co.applyCoupon()" dd-bind:class="{ 'is-invalid': co.couponError }">
						<button type="button" class="dd-btn dd-btn--primary" dd-on:click="co.applyCoupon()" dd-bind:disabled="co.couponLoading">
							<span dd-show="!co.couponLoading">Aplicar</span><span class="dd-spinner" dd-show="co.couponLoading" aria-label="Aplicando"></span>
						</button>
					</div>
					<p class="dd-field-error" data-dd-error dd-show="co.couponError" dd-text="co.couponError"></p>
				</section>

				<section class="dd-co__section" dd-show="$store.dd.config.order.disposables" aria-labelledby="dd-co-disp">
					<h3 class="dd-co__title" id="dd-co-disp">Talheres e descartáveis</h3>
					<p class="dd-co__question">Deseja talheres, canudos e guardanapos?</p>
					<div class="dd-choices dd-choices--row" role="radiogroup" aria-labelledby="dd-co-disp">
						<button type="button" role="radio" class="dd-choice" dd-bind:class="{ 'is-on': co.disposables === true }" dd-bind:aria-checked="co.disposables === true ? 'true' : 'false'" dd-on:click="co.disposables = true; delete co.localErrors.disposables"><span class="dd-choice__mark is-round" aria-hidden="true"></span><span class="dd-choice__label">Sim</span></button>
						<button type="button" role="radio" class="dd-choice" dd-bind:class="{ 'is-on': co.disposables === false }" dd-bind:aria-checked="co.disposables === false ? 'true' : 'false'" dd-on:click="co.disposables = false; delete co.localErrors.disposables"><span class="dd-choice__mark is-round" aria-hidden="true"></span><span class="dd-choice__label">Não</span></button>
					</div>
					<p class="dd-field-error" data-dd-error dd-show="co.localErrors.disposables" dd-text="co.localErrors.disposables"></p>
				</section>

				<section class="dd-co__section" dd-show="$store.dd.config.order.observations">
					<label class="dd-co__title" for="dd-co-obs">Observações do pedido <span class="dd-muted">(opcional)</span></label>
					<textarea class="dd-input dd-textarea" id="dd-co-obs" rows="2" maxlength="500" placeholder="Ex: tocar o interfone, sem cebola em tudo..." dd-model="co.observations"></textarea>
				</section>
			</div>

			<?php /* ── 3. Pagamento ──────────────────────────────────────────── */ ?>
			<div class="dd-co__step dd-co__cards" dd-show="step === 'pagamento'">
				<?php Templates::part( 'layer/summary.php' ); ?>

				<section class="dd-co__section" aria-labelledby="dd-co-pay">
					<h3 class="dd-co__title" id="dd-co-pay">Forma de pagamento</h3>

					<div class="dd-payinfo dd-payinfo--wallet" dd-show="co.walletCoversAll">
						<span class="dd-payinfo__icon" aria-hidden="true"><?php Icons::e( 'gift' ); ?></span>
						<span>
							<strong>Pago com o seu saldo</strong>
							<span>O saldo cobre o pedido todo: não há nada a pagar.</span>
						</span>
					</div>

					<div class="dd-paygroup" dd-show="co.methodsNow.length && !co.walletCoversAll">
						<p class="dd-paygroup__title" id="dd-co-paynow">Pagar agora</p>
						<div class="dd-methods" role="radiogroup" aria-labelledby="dd-co-paynow">
							<template dd-for="m in co.methodsNow" dd-bind:key="m.key">
								<?php Templates::part( 'layer/method.php' ); ?>
							</template>
						</div>
					</div>
					<div class="dd-paygroup" dd-show="co.methodsLater.length && !co.walletCoversAll">
						<p class="dd-paygroup__title" dd-text="co.laterTitle"></p>
						<div class="dd-methods" role="radiogroup" dd-bind:aria-label="co.laterTitle">
							<template dd-for="m in co.methodsLater" dd-bind:key="m.key">
								<?php Templates::part( 'layer/method.php' ); ?>
							</template>
						</div>
					</div>
					<p class="dd-alert dd-alert--warn" dd-show="!co.methods.length && !co.walletCoversAll">Esta loja ainda não configurou as formas de pagamento. Fale com a loja.</p>
					<p class="dd-field-error" data-dd-error dd-show="co.fieldError('payment_method')" dd-text="co.fieldError('payment_method')"></p>
				</section>

				<div class="dd-payinfo dd-payinfo--pix" dd-show="co.payment === 'pix' && !co.extHandler">
					<span class="dd-payinfo__icon" aria-hidden="true"><?php Icons::e( 'check', '', 2.5 ); ?></span>
					<span>
						<strong>Pague com Pix</strong>
						<span dd-text="$store.dd.config.payments.pix_online ? 'Aprovação em segundos. O QR code aparece quando você confirmar o pedido.' : 'Depois de confirmar, você vê a chave Pix da loja para pagar.'"></span>
					</span>
				</div>

				<section class="dd-co__section dd-payinfo--form" dd-show="co.payment === 'cash'">
					<label class="dd-co__title" for="dd-co-troco">Troco para quanto?</label>
					<div class="dd-input-wrap dd-input-wrap--money">
						<span class="dd-input-wrap__start" aria-hidden="true">R$</span>
						<input class="dd-input" id="dd-co-troco" type="text" inputmode="decimal" autocomplete="off" placeholder="50,00" dd-model="co.troco" dd-on:input="co.onTroco()" dd-bind:disabled="co.noChange" dd-bind:class="{ 'is-invalid': co.fieldError('troco_amount') }">
					</div>
					<label class="dd-check-row">
						<input type="checkbox" dd-model="co.noChange" dd-on:change="co.noChange && (co.troco = '')">
						<span>Não preciso de troco</span>
					</label>
					<p class="dd-field-error" data-dd-error dd-show="co.fieldError('troco_amount')" dd-text="co.fieldError('troco_amount')"></p>
				</section>

				<?php /* Forma de pagamento de extensão (cartão do gateway, WooCommerce...): o formulário dela entra aqui. */ ?>
				<section class="dd-co__section dd-payinfo--form dd-payext" dd-show="co.extHasForm">
					<p class="dd-muted dd-small" dd-show="co.extLoading"><span class="dd-spinner"></span> Carregando o pagamento...</p>
					<div class="dd-payext__mount" dd-ref="payext"></div>
				</section>
				<p class="dd-field-error" data-dd-error dd-show="co.extError" dd-text="co.extError"></p>

				<div class="dd-payinfo" dd-show="co.payment === 'card_on_delivery' && $store.dd.config.payments.card_brands.length">
					<span class="dd-payinfo__icon" aria-hidden="true"><?php Icons::e( 'card' ); ?></span>
					<span><strong>Bandeiras aceitas</strong><span dd-text="$store.dd.config.payments.card_brands.join(', ')"></span></span>
				</div>
				<p class="dd-hint" dd-show="(co.payment === 'card_on_delivery' || co.isCardOnline) && co.surchargeNote" dd-text="co.surchargeNote"></p>

				<?php Slots::render( 'checkout_payment' ); ?>
			</div>
		</div>

		<div class="dd-screen__foot dd-co__foot" dd-show="$store.cart.items.length">
			<button type="button" class="dd-btn dd-btn--primary dd-co__go is-bar" dd-show="step === 'sacola'" dd-on:click="co.goCheckout()" dd-bind:disabled="!$store.dd.canOrder">
				<span dd-text="$store.dd.isOpen ? 'Ir para o checkout' : ($store.dd.canOrder ? 'Agendar pedido' : 'Loja fechada')">Ir para o checkout</span>
				<strong dd-text="$store.dd.money(co.bagSubtotal)"></strong>
			</button>
			<button type="button" class="dd-btn dd-btn--primary dd-co__go" dd-show="step === 'checkout'" dd-on:click="co.toPayment()" dd-bind:class="{ 'is-loading': co.quoting }">Próximo: Pagamento<?php Icons::e( 'next', '', 2.5 ); ?></button>
			<button type="button" class="dd-btn dd-btn--primary dd-co__go" dd-show="step === 'pagamento'" dd-on:click="co.finish()" dd-bind:disabled="co.placing || (!co.methods.length && !co.walletCoversAll)" dd-bind:class="{ 'is-loading': co.quoting, 'is-waiting': !co.payment && !co.walletCoversAll }">Finalizar Pedido</button>
		</div>
	</div>

	<div class="dd-modal dd-modal--dialog dd-confirm-modal" dd-show="co.confirmOpen" dd-dialog="co.confirmOpen" dd-on:dd-escape.prevent="co.placing || (co.confirmOpen = false)" role="dialog" aria-modal="true" aria-labelledby="dd-confirm-title">
		<div class="dd-modal__backdrop" dd-on:click="co.placing || (co.confirmOpen = false)"></div>
		<div class="dd-modal__panel dd-confirm" role="document">
			<?php /* No computador a confirmação é página: barra com o voltar e o cartão no meio (no celular sobe de baixo, como no SaaS). */ ?>
			<div class="dd-screen__bar dd-confirm__bar">
				<button type="button" class="dd-icon-btn dd-icon-btn--plain" dd-on:click="co.confirmOpen = false" dd-bind:disabled="co.placing" aria-label="Voltar ao pagamento"><?php Icons::e( 'back', '', 2.5 ); ?></button>
				<p class="dd-screen__title" aria-hidden="true">Confirmar pedido</p>
			</div>
			<div class="dd-confirm__body">
				<div class="dd-confirm__card">
					<h2 class="dd-confirm__title" id="dd-confirm-title">Confirmar pedido</h2>
					<ul class="dd-confirm__list">
						<li><span class="dd-confirm__icon" aria-hidden="true"><?php Icons::e( 'user' ); ?></span><span class="dd-confirm__text"><span>Nome</span><strong dd-text="co.customer.name || '-'"></strong></span></li>
						<li><span class="dd-confirm__icon" aria-hidden="true"><?php Icons::e( 'phone' ); ?></span><span class="dd-confirm__text"><span>Telefone</span><strong dd-text="co.customer.phone || '-'"></strong></span></li>
						<li dd-show="co.orderType === 'delivery'"><span class="dd-confirm__icon" aria-hidden="true"><?php Icons::e( 'pin' ); ?></span><span class="dd-confirm__text"><span>Endereço</span><strong dd-text="co.confirmAddress"></strong></span></li>
						<li dd-show="co.orderType !== 'delivery'"><span class="dd-confirm__icon" aria-hidden="true"><?php Icons::e( 'store' ); ?></span><span class="dd-confirm__text"><span dd-text="co.orderType === 'pickup' ? 'Retirada' : 'Consumo'"></span><strong dd-text="co.table ? 'Mesa ' + co.table.number : 'Na loja'">Na loja</strong></span></li>
						<li dd-show="co.scheduledLabel"><span class="dd-confirm__icon" aria-hidden="true"><?php Icons::e( 'calendar' ); ?></span><span class="dd-confirm__text"><span>Agendado para</span><strong dd-text="co.scheduledLabel"></strong></span></li>
						<li><span class="dd-confirm__icon" aria-hidden="true"><?php Icons::e( 'card' ); ?></span><span class="dd-confirm__text"><span>Pagamento</span><strong dd-text="co.confirmPayment"></strong></span></li>
						<li dd-show="co.walletDiscount &gt; 0"><span class="dd-confirm__icon" aria-hidden="true"><?php Icons::e( 'gift' ); ?></span><span class="dd-confirm__text"><span>Saldo usado</span><strong dd-text="'− ' + $store.dd.money(co.walletDiscount)"></strong></span></li>
					</ul>
					<p class="dd-confirm__total"><span>Total</span><strong dd-text="$store.dd.money(co.total)"></strong></p>
					<p class="dd-confirm__note">Valor atualizado com os preços e taxas atuais da loja.</p>
					<p class="dd-alert dd-alert--error" role="alert" dd-show="co.placeError" dd-text="co.placeError"></p>
					<div class="dd-confirm__actions">
						<button type="button" class="dd-btn dd-btn--ghost" dd-on:click="co.confirmOpen = false" dd-bind:disabled="co.placing">Voltar</button>
						<button type="button" class="dd-btn dd-btn--primary" data-dd-focus dd-on:click="co.place()" dd-bind:disabled="co.placing">
							<span dd-show="!co.placing">Confirmar pedido</span>
							<span class="dd-btn__busy" dd-show="co.placing"><span class="dd-spinner"></span>Enviando...</span>
						</button>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>
