<?php
/**
 * Acompanhamento por cima da loja: #/pedido/<token> (logo depois de pedir:
 * a confirmação) e #/acompanhar/<token> (de "Meus pedidos", do botão
 * "Acompanhar pedido" ou do link ?pedido=).
 *
 * Barra como a do SaaS: o voltar e, à direita dele, "Pedido #123" com o nome
 * da loja embaixo (na confirmação, só o nome da loja). No computador, alinhada
 * com a coluna de 512px do conteúdo.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-modal dd-modal--screen dd-track-screen" dd-data="ddTracking()" dd-show="open" dd-dialog="open" role="dialog" aria-modal="true" aria-label="Acompanhar pedido">
	<div class="dd-modal__backdrop" dd-on:click="$store.dd.back()"></div>
	<div class="dd-modal__panel" role="document">
		<div class="dd-screen__bar dd-trk-bar">
			<button type="button" class="dd-icon-btn dd-icon-btn--plain" dd-on:click="$store.dd.back()" aria-label="Voltar"><?php Icons::e( 'back' ); ?></button>
			<div class="dd-trk-bar__text">
				<p class="dd-trk-bar__title" dd-text="order &amp;&amp; !fresh ? 'Pedido #' + order.order_number : $store.dd.config.name">Acompanhar pedido</p>
				<p class="dd-trk-bar__sub" dd-show="order &amp;&amp; !fresh" dd-text="$store.dd.config.name"></p>
			</div>
		</div>
		<div class="dd-screen__body">
			<?php Templates::part( 'parts/tracking-screen.php', array( 'page' => false ) ); ?>
		</div>
	</div>
</div>
