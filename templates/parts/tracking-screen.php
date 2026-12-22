<?php
/**
 * Conteúdo do acompanhamento do pedido (dentro de um componente ddTracking).
 * Usado na página de acompanhamento e na tela por cima da loja.
 *
 * Desenho do SaaS:
 *   - logo depois de pedir (fresh, #/pedido/<token>): a confirmação
 *     (storefront/order-confirmation.blade.php): faixa na cor da loja com o
 *     check animado, "Pedido realizado!", o número, a previsão e a etapa;
 *     depois o pagamento pendente, os jogos, o "Resumo do pedido" e os botões
 *     (enviar no WhatsApp, acompanhar, voltar à loja);
 *   - depois (#/acompanhar/<token> e a página): o acompanhamento
 *     (order-tracking.blade.php): o cartão com o mascote na cena da etapa, o
 *     tipo, a previsão, a etapa e a barrinha de andamento; o "Histórico do
 *     pedido", o pagamento, o falar com a loja, as extensões e os "Detalhes
 *     do pedido".
 * No computador, uma coluna central de 512px (como o SaaS). Entre os blocos,
 * 16px.
 *
 * Variáveis: $page (bool).
 *
 * Pedido juntado a outro pela loja (errorKind "merged"): mostra o número do
 * pedido de destino e leva até ele. Pagamento de extensão pendente
 * (api.payments.register → pending) desenha no dd-ref="payext".
 *
 * Lugares de extensão (Storefront\Slots): order_confirmation (abaixo do
 * "Pedido realizado!", só na hora do pedido) e tracking (abaixo das ações).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Mascot;
use DropeDelivery\Storefront\PoweredBy;
use DropeDelivery\Storefront\Slots;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_heading = ! empty( $page ) ? 'h1' : 'h2';
$dd_sfx     = ! empty( $page ) ? '-page' : ''; // ids únicos se a página e a tela estiverem juntas
$dd_confirm = Slots::capture( 'order_confirmation', array( 'page' => ! empty( $page ) ) );

/**
 * Cartão com os itens, os valores e (no acompanhamento) onde e para quem:
 * "Resumo do pedido" na confirmação (antes dos botões, como o SaaS) e
 * "Detalhes do pedido" no acompanhamento (depois das extensões).
 */
$dd_details = static function ( bool $dd_fresh ) use ( $dd_sfx ): void {
	$dd_id = ( $dd_fresh ? 'dd-trk-summary' : 'dd-trk-details' ) . $dd_sfx;
	?>
				<section class="dd-trk-card" aria-labelledby="<?php echo esc_attr( $dd_id ); ?>">
					<h3 class="dd-trk-card__head" id="<?php echo esc_attr( $dd_id ); ?>"><?php echo esc_html( $dd_fresh ? 'Resumo do pedido' : 'Detalhes do pedido' ); ?></h3>
					<ul class="dd-trk-items">
						<template dd-for="(item, index) in products" dd-bind:key="index">
							<li class="dd-trk-item">
								<span class="dd-trk-item__text">
									<span class="dd-trk-item__name"><span class="dd-trk-item__kind" dd-show="item.kind_label &amp;&amp; item.pricing_kind &amp;&amp; item.pricing_kind !== 'unit'" dd-text="(item.kind_label || '') + ' '"></span><span dd-text="item.product_name"></span></span>
									<span class="dd-trk-item__extra" dd-show="item.extras &amp;&amp; item.extras.length" dd-text="extrasText(item)"></span>
									<span class="dd-trk-item__obs" dd-show="item.observations" dd-text="'Obs: ' + item.observations"></span>
								</span>
								<span class="dd-trk-item__right">
									<span class="dd-trk-item__qty" dd-text="'× ' + item.quantity"></span>
									<span class="dd-trk-item__price" dd-text="money(item.unit_price)"></span>
								</span>
							</li>
						</template>
						<template dd-for="(fee, index) in fees" dd-bind:key="'taxa' + index">
							<li class="dd-trk-item is-fee">
								<span class="dd-trk-item__text">
									<span class="dd-trk-item__name"><span dd-text="fee.product_name"></span> <span class="dd-trk-item__fee">Taxa</span></span>
								</span>
								<span class="dd-trk-item__price" dd-text="money(fee.total)"></span>
							</li>
						</template>
					</ul>
					<dl class="dd-trk-totals">
						<div><dt>Subtotal</dt><dd dd-text="money(order.subtotal)"></dd></div>
						<div dd-show="order.order_type === 'delivery'"><dt>Frete</dt><dd dd-text="order.delivery_fee &gt; 0 ? money(order.delivery_fee) : 'Grátis'"></dd></div>
						<div dd-show="order.card_surcharge &gt; 0"><dt>Taxa do cartão</dt><dd dd-text="money(order.card_surcharge)"></dd></div>
						<div class="is-discount" dd-show="order.coupon_discount &gt; 0"><dt dd-text="'Cupom' + (order.coupon_code ? ' ' + order.coupon_code : '')"></dt><dd dd-text="'- ' + money(order.coupon_discount)"></dd></div>
						<div class="is-discount" dd-show="otherDiscount &gt; 0"><dt>Desconto</dt><dd dd-text="'- ' + money(otherDiscount)"></dd></div>
						<div class="is-discount" dd-show="walletDiscount &gt; 0"><dt>Saldo usado</dt><dd dd-text="'- ' + money(walletDiscount)"></dd></div>
						<div class="is-total"><dt>Total</dt><dd dd-text="money(order.total)"></dd></div>
						<div class="is-pay"><dt>Pagamento</dt><dd><span dd-text="paymentLabel"></span><span class="dd-trk-totals__state" dd-show="!order.paid &amp;&amp; paymentState" dd-text="' · ' + paymentState"></span></dd></div>
						<div class="is-pay" dd-show="order.payment_method === 'cash' &amp;&amp; order.troco_amount"><dt>Troco para</dt><dd dd-text="money(order.troco_amount || 0)"></dd></div>
					</dl>
					<?php if ( ! $dd_fresh ) : ?>
					<div class="dd-trk-where">
						<div dd-show="order.order_type === 'delivery' &amp;&amp; address">
							<p class="dd-trk-where__label">Endereço de entrega</p>
							<p class="dd-trk-where__text" dd-text="address"></p>
							<p class="dd-trk-where__sub" dd-show="order.address &amp;&amp; order.address.reference" dd-text="order.address &amp;&amp; order.address.reference ? 'Ref.: ' + order.address.reference : ''"></p>
						</div>
						<div dd-show="order.order_type !== 'delivery'">
							<p class="dd-trk-where__label" dd-text="order.order_type === 'pickup' ? 'Retirada na loja' : 'Consumo no local'"></p>
							<p class="dd-trk-where__text" dd-text="storeAddress || order.store.name"></p>
						</div>
						<div dd-show="order.customer_name">
							<p class="dd-trk-where__label">Cliente</p>
							<p class="dd-trk-where__text" dd-text="order.customer_name + (order.customer_phone ? ' · ' + order.customer_phone : '')"></p>
						</div>
						<div dd-show="order.observations">
							<p class="dd-trk-where__label">Observações</p>
							<p class="dd-trk-where__text" dd-text="order.observations"></p>
						</div>
						<div dd-show="order.wants_disposables">
							<p class="dd-trk-where__label">Descartáveis</p>
							<p class="dd-trk-where__text">Talheres, canudos e guardanapos</p>
						</div>
					</div>
					<?php endif; ?>
				</section>

	<?php
};
?>
<div class="dd-track" aria-live="polite" aria-busy="false" dd-bind:aria-busy="loading ? 'true' : 'false'">
	<div class="dd-track__loading" dd-show="!order && !errorKind">
		<span class="dd-spinner dd-spinner--lg" aria-hidden="true"></span>
		<p class="dd-muted">Carregando seu pedido...</p>
	</div>

	<div class="dd-empty dd-track__merged" dd-show="errorKind === 'merged' && merged && !order">
		<span class="dd-empty__icon" aria-hidden="true"><?php Icons::e( 'orders', '', 1.75 ); ?></span>
		<p class="dd-empty__title" dd-text="merged ? 'Este pedido foi juntado ao pedido nº ' + merged.order_number : ''"></p>
		<p class="dd-muted" dd-text="merged && merged.token ? 'A loja juntou os seus pedidos em um só. Acompanhe tudo pelo pedido de destino.' : 'A loja juntou os pedidos em um só. Acompanhe pelo link do outro pedido ou fale com a loja.'"></p>
		<button type="button" class="dd-btn dd-btn--primary" dd-show="merged && merged.token" dd-on:click="openMerged()" dd-text="merged ? 'Ver pedido nº ' + merged.order_number : 'Ver pedido'">Ver pedido</button>
	</div>

	<div class="dd-empty" dd-show="errorKind && errorKind !== 'merged' && !order">
		<span class="dd-empty__icon" aria-hidden="true"><?php Icons::e( 'orders', '', 1.75 ); ?></span>
		<p class="dd-empty__title" dd-text="errorKind === 'not_found' ? 'Pedido não encontrado' : (errorKind === 'limited' ? 'Muitas consultas seguidas' : 'Sem conexão')"></p>
		<p class="dd-muted" dd-text="errorKind === 'not_found' ? 'Confira o link que a loja enviou para você.' : (errorKind === 'limited' ? 'Aguarde um minuto e tente de novo.' : 'Não foi possível carregar o pedido. Confira sua internet.')"></p>
		<button type="button" class="dd-btn dd-btn--ghost" dd-show="errorKind !== 'not_found'" dd-on:click="retry()">Tentar de novo</button>
		<button type="button" class="dd-btn dd-btn--ghost" dd-show="errorKind === 'not_found'" dd-on:click="newOrder()">Ver cardápio</button>
	</div>

	<template dd-if="order">
		<div class="dd-track__content" dd-bind:class="fresh ? 'is-fresh' : ''" dd-bind:style="{ '--trk-tone': tone || 'var(--dd-a)' }">
			<?php /* Confirmação (SaaS: order-confirmation): faixa na cor da loja. */ ?>
			<section class="dd-trk-done" dd-show="fresh" aria-labelledby="dd-trk-done-title<?php echo esc_attr( $dd_sfx ); ?>">
				<span class="dd-trk-done__check" aria-hidden="true">
					<svg viewBox="0 0 52 52" fill="none" focusable="false"><circle cx="26" cy="26" r="25" stroke-width="2" opacity="0.2"/><circle cx="26" cy="26" r="25" stroke-width="2"/><path class="dd-trk-done__mark" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" d="M14 27l8 8 16-16"/></svg>
				</span>
				<<?php echo esc_html( $dd_heading ); ?> class="dd-trk-done__title" id="dd-trk-done-title<?php echo esc_attr( $dd_sfx ); ?>">Pedido realizado!</<?php echo esc_html( $dd_heading ); ?>>
				<p class="dd-trk-done__number" dd-text="'#' + order.order_number"></p>
				<p class="dd-trk-done__eta" dd-show="etaValue"><?php Icons::e( 'clock' ); ?><span><span dd-text="etaLabel"></span> <strong dd-text="etaValue"></strong></span></p>
				<span class="dd-trk-done__status" dd-show="order.status" dd-bind:style="{ background: (order.status &amp;&amp; order.status.color) || '#6B7280' }" dd-text="order.status ? order.status.name : ''"></span>
			</section>

			<div class="dd-track__col">
				<p class="dd-alert" dd-show="flash" dd-bind:class="flash ? 'dd-alert--' + (flash.kind === 'ok' ? 'ok' : (flash.kind === 'error' ? 'error' : 'info')) : ''" dd-text="flash ? flash.text : ''" role="status"></p>

				<?php /* Acompanhamento (SaaS: order-tracking): o mascote na cena da etapa. */ ?>
				<section class="dd-trk-hero" dd-show="!fresh" aria-labelledby="dd-trk-status<?php echo esc_attr( $dd_sfx ); ?>">
					<?php echo Mascot::stage( 'stage', 'received' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG fixo (Mascot). ?>
					<div class="dd-trk-hero-body">
						<div class="dd-trk-hero-top">
							<span class="dd-trk-type">
								<span dd-show="order.order_type === 'delivery'"><?php Icons::e( 'truck' ); ?></span>
								<span dd-show="order.order_type === 'pickup'"><?php Icons::e( 'home' ); ?></span>
								<span dd-show="order.order_type !== 'delivery' &amp;&amp; order.order_type !== 'pickup'"><?php Icons::e( 'utensils' ); ?></span>
								<span dd-text="typeText"></span>
							</span>
							<span class="dd-trk-eta" dd-show="etaShort" dd-text="etaShort"></span>
						</div>
						<<?php echo esc_html( $dd_heading ); ?> class="dd-trk-status" id="dd-trk-status<?php echo esc_attr( $dd_sfx ); ?>" dd-text="heroTitle"></<?php echo esc_html( $dd_heading ); ?>>
						<p class="dd-trk-line" dd-text="sceneLine"></p>
						<div class="dd-trk-steps" dd-show="scene !== 'cancelled' &amp;&amp; steps.length &gt; 1" role="progressbar" aria-label="Andamento do pedido" aria-valuemin="0" dd-bind:aria-valuemax="steps.length" dd-bind:aria-valuenow="Math.min(stepIndex + 1, steps.length)" dd-bind:aria-valuetext="heroTitle">
							<template dd-for="(step, index) in steps" dd-bind:key="step.key">
								<span class="dd-trk-step" dd-bind:class="barClass(index)"></span>
							</template>
						</div>
						<p class="dd-trk-live" dd-show="live &amp;&amp; updatedAt"><span class="dd-live-dot" aria-hidden="true"></span><span dd-text="'Ao vivo · atualizado às ' + updatedAt"></span></p>
					</div>
				</section>

				<section class="dd-trk-card" dd-show="!fresh" aria-labelledby="dd-trk-history<?php echo esc_attr( $dd_sfx ); ?>">
					<h3 class="dd-trk-card__head" id="dd-trk-history<?php echo esc_attr( $dd_sfx ); ?>">Histórico do pedido</h3>
					<div class="dd-trk-card__pad">
						<p class="dd-trk-history__empty" dd-show="!historyRows.length">Nenhum histórico disponível.</p>
						<ol class="dd-trk-history" dd-show="historyRows.length">
							<template dd-for="(h, index) in historyRows" dd-bind:key="index">
								<li class="dd-trk-history__item" dd-bind:class="h.last ? 'is-last' : ''">
									<span class="dd-trk-history__dot" aria-hidden="true"></span>
									<span class="dd-trk-history__text">
										<span class="dd-trk-history__name" dd-text="h.name"></span>
										<span class="dd-trk-history__at" dd-text="h.at"></span>
									</span>
								</li>
							</template>
						</ol>
					</div>
				</section>

				<div class="dd-trk-paid" dd-show="order.paid &amp;&amp; scene !== 'cancelled'" role="status">
					<span class="dd-trk-paid__icon" aria-hidden="true"><?php Icons::e( 'check', '', 3 ); ?></span>
					<span>
						<span class="dd-trk-paid__title">Pagamento recebido</span>
						<span class="dd-trk-paid__text">O estabelecimento confirmou o pagamento do seu pedido.</span>
					</span>
				</div>

				<section class="dd-track__pay" dd-show="showPix">
					<div dd-ref="pix"></div>
				</section>

				<?php /* Pagamento pendente de extensão (o cartão online é do gateway, no PRO): o formulário dela entra aqui. */ ?>
				<section class="dd-track__pay dd-track__payext" dd-show="showExtPay">
					<div dd-ref="payext"></div>
				</section>

				<?php if ( '' !== $dd_confirm ) : ?>
					<div class="dd-track__ext" dd-show="fresh"><?php echo $dd_confirm; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML da extensão (Slots). ?></div>
				<?php endif; ?>

				<template dd-if="fresh"><?php $dd_details( true ); ?></template>

				<div class="dd-track__actions">
					<a class="dd-trk-btn dd-trk-btn--wa" dd-show="fresh &amp;&amp; storePhone" dd-bind:href="sendLink" target="_blank" rel="noopener"><?php Icons::e( 'whatsapp' ); ?>Enviar pedido no WhatsApp</a>
					<a class="dd-trk-btn dd-trk-btn--track" dd-show="fresh" dd-bind:href="'#/acompanhar/' + token"><?php Icons::e( 'orders' ); ?>Acompanhar pedido</a>
					<a class="dd-trk-btn dd-trk-btn--wa" dd-show="!fresh &amp;&amp; storePhone &amp;&amp; !finished" dd-bind:href="contactLink" target="_blank" rel="noopener"><?php Icons::e( 'whatsapp' ); ?>Falar com a loja no WhatsApp</a>
					<a class="dd-trk-btn dd-trk-btn--line" dd-show="!fresh &amp;&amp; storePhone &amp;&amp; finished" dd-bind:href="contactLink" target="_blank" rel="noopener"><?php Icons::e( 'whatsapp' ); ?>Falar com a loja</a>
				</div>

				<?php Slots::render( 'tracking', array( 'page' => ! empty( $page ) ) ); ?>

				<template dd-if="!fresh"><?php $dd_details( false ); ?></template>

				<div class="dd-track__footer">
					<button type="button" class="dd-trk-link" dd-on:click="newOrder()" dd-text="finished ? 'Fazer novo pedido' : 'Voltar à loja'">Voltar à loja</button>
					<button type="button" class="dd-trk-link dd-trk-link--copy" dd-on:click="copyLink()"><?php Icons::e( 'copy' ); ?>Copiar link do pedido</button>
				</div>

				<?php PoweredBy::render( 'pedido' ); ?>
			</div>
		</div>
	</template>
</div>
