<?php
/**
 * "Resumo do pedido" (checkout e pagamento). Valores do servidor (cotação);
 * enquanto ele não responde, a prévia do aparelho.
 *
 * "Usar meu saldo" só aparece para quem o servidor reconheceu (pedido concluído
 * com este telefone neste aparelho: Wallet\Identity). Incluído duas vezes: sem id.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
?>
<section class="dd-co__section dd-co__summary" aria-label="Resumo do pedido">
	<h3 class="dd-block-title">Resumo do pedido</h3>
	<dl class="dd-summary" dd-bind:class="{ 'is-loading': co.quoting }">
		<div class="dd-summary__row" dd-show="co.scheduledLabel">
			<dt>Agendado para</dt>
			<dd dd-text="co.scheduledLabel"></dd>
		</div>
		<div class="dd-summary__row">
			<dt>Subtotal</dt>
			<dd dd-text="$store.dd.money(co.subtotal)"></dd>
		</div>
		<div class="dd-summary__row" dd-show="co.orderType === 'delivery'">
			<dt>Entrega</dt>
			<dd dd-bind:class="{ 'is-free': co.deliveryFee === 0 }" dd-text="co.deliveryFee === null ? 'A calcular' : (co.deliveryFee &gt; 0 ? $store.dd.money(co.deliveryFee) : 'Grátis')"></dd>
		</div>
		<div class="dd-summary__row" dd-show="co.surcharge &gt; 0">
			<dt>Taxa do cartão</dt>
			<dd dd-text="$store.dd.money(co.surcharge)"></dd>
		</div>
		<div class="dd-summary__row is-discount" dd-show="co.couponDiscount &gt; 0">
			<dt dd-text="'Cupom' + (co.quote && co.quote.coupon ? ' ' + co.quote.coupon.code : '')"></dt>
			<dd dd-text="'− ' + $store.dd.money(co.couponDiscount)"></dd>
		</div>
		<div class="dd-summary__row is-discount" dd-show="co.otherDiscount &gt; 0">
			<dt>Desconto</dt>
			<dd dd-text="'− ' + $store.dd.money(co.otherDiscount)"></dd>
		</div>
		<div class="dd-summary__row is-discount" dd-show="co.walletDiscount &gt; 0">
			<dt>Saldo usado</dt>
			<dd dd-text="'− ' + $store.dd.money(co.walletDiscount)"></dd>
		</div>
		<div class="dd-summary__row dd-summary__total">
			<dt>Total</dt>
			<dd dd-text="$store.dd.money(co.total)"></dd>
		</div>
	</dl>
	<button type="button" class="dd-wallet" role="switch" dd-show="co.walletAvailable" dd-bind:class="{ 'is-on': co.useWallet }" dd-bind:aria-checked="co.useWallet ? 'true' : 'false'" dd-on:click="co.toggleWallet()">
		<span class="dd-wallet__icon" aria-hidden="true"><?php Icons::e( 'gift' ); ?></span>
		<span class="dd-wallet__text">
			<strong dd-text="'Usar meu saldo (' + $store.dd.money(co.wallet.balance) + ')'">Usar meu saldo</strong>
			<span dd-text="co.walletApplied && co.walletDiscount &gt; 0 ? (co.walletCoversAll ? 'O saldo paga o pedido todo.' : 'Usando ' + $store.dd.money(co.walletDiscount) + ' neste pedido.') : (co.walletExpiry || 'Desconta do total deste pedido.')"></span>
		</span>
		<span class="dd-switch" aria-hidden="true"><span class="dd-switch__knob"></span></span>
	</button>
	<p class="dd-alert dd-alert--error dd-small" dd-show="co.quoteFailed && !co.quoting" dd-text="co.quoteFailed"></p>
</section>
