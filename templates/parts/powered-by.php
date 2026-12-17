<?php
/**
 * Selo "Feito com DROPE Delivery" (fim do cardápio, do perfil e do acompanhamento).
 * Quem decide se aparece é Storefront\PoweredBy::render().
 *
 * Variáveis: $url (link para o site da DROPE), $mark (ícone da marca).
 *
 * @package DropeDelivery
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-powered">
	<a class="dd-powered__pill" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener sponsored">
		<img class="dd-powered__mark" src="<?php echo esc_url( $mark ); ?>" alt="" width="16" height="16" loading="lazy" decoding="async">
		<span>Feito com <strong>DROPE Delivery</strong></span>
	</a>
	<p class="dd-powered__line">Gostou desta loja? <a class="dd-powered__cta" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener sponsored">Criar minha loja grátis</a></p>
</div>
