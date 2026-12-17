<?php
/**
 * Boas-vindas (Storefront\Welcome): cupom do primeiro pedido para quem nunca
 * pediu neste aparelho. Componente ddWelcome (src/storefront/components/welcome.ts).
 *
 * O texto vem de $store.dd.config.welcome e é montado no navegador: o HTML da
 * página é o mesmo para todos (cache de página) e o aviso começa escondido.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
?>
<section class="dd-welcome" dd-data="ddWelcome" dd-show="show" dd-cloak dd-transition.opacity.duration.200ms aria-label="Cupom de boas-vindas">
	<div class="dd-welcome__body">
		<span class="dd-welcome__icon" aria-hidden="true"><?php Icons::e( 'party' ); ?></span>
		<div class="dd-welcome__text">
			<p class="dd-welcome__title" dd-text="w ? w.title : ''"></p>
			<p class="dd-welcome__msg"><template dd-for="(p, i) in (w ? w.parts : [])" dd-bind:key="i"><span dd-bind:class="p.strong ? 'dd-welcome__strong' : ''" dd-text="p.text"></span></template></p>
		</div>
	</div>
	<div class="dd-welcome__foot">
		<button type="button" class="dd-welcome__code" dd-on:click="copy()" dd-bind:aria-label="w ? 'Copiar o cupom ' + w.code : 'Copiar o cupom'">
			<span class="dd-welcome__code-text" dd-text="w ? w.code : ''"></span>
			<?php Icons::e( 'copy' ); ?>
		</button>
		<button type="button" class="dd-welcome__use" dd-show="!saved" dd-on:click="use()">Usar agora</button>
		<span class="dd-welcome__saved" dd-show="saved"><?php Icons::e( 'check', '', 2.5 ); ?>Guardado</span>
	</div>
	<button type="button" class="dd-welcome__close" dd-on:click="close()" aria-label="Fechar o aviso de boas-vindas"><?php Icons::e( 'close', '', 2.5 ); ?></button>
</section>
