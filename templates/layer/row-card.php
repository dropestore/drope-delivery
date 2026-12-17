<?php
/**
 * Linha de produto desenhada no navegador (resultado da busca), como no SaaS:
 * foto pequena, nome e descrição com a palavra achada em destaque, preço e a
 * seta. Usado dentro de <template dd-for="p in ..."> (p = produto do cardápio)
 * de um componente com nameHtml(p) e descHtml(p) (ddSearch).
 * Classes estáveis: .dd-product, .dd-product--row, .dd-product__name,
 * .dd-product__link (o cartão do servidor é parts/product-card.php).
 * Encaixe product_row_price (abaixo do preço): HTML do Alpine com p (e p.ext).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Slots;

defined( 'ABSPATH' ) || exit;
?>
<article class="dd-product dd-product--row dd-product--hit" dd-bind:class="{ 'is-off': p.sold_out || p.off_hours }">
	<div class="dd-product__media dd-product__media--hit">
		<img class="dd-product__img" dd-show="p.thumb" dd-bind:src="p.thumb || ''" alt="" width="56" height="56" loading="lazy" decoding="async">
		<span class="dd-img-empty" dd-show="!p.thumb" aria-hidden="true"><?php Icons::e( 'utensils', '', 1.5 ); ?></span>
	</div>
	<div class="dd-product__body">
		<h3 class="dd-product__name">
			<a class="dd-product__link" dd-bind:href="'#/produto/' + p.id" dd-html="nameHtml(p)"></a>
		</h3>
		<p class="dd-product__desc" dd-show="p.description" dd-html="descHtml(p)"></p>
		<p class="dd-product__price dd-product__price--hit" dd-show="p.pricing !== 'hide'" dd-text="$store.dd.priceLabel(p)"></p>
		<?php Slots::render( 'product_row_price' ); ?>
		<p class="dd-product__low" dd-show="p.sold_out">Esgotado</p>
		<p class="dd-product__low" dd-show="!p.sold_out && p.off_hours">Fora do horário</p>
	</div>
	<?php Icons::e( 'next', 'dd-product__go' ); ?>
</article>
