<?php
/**
 * Carrossel de produtos ("Em destaque", "Os mais pedidos").
 *
 * Variáveis: $title, $products, $id.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

if ( empty( $products ) ) {
	return;
}
?>
<section class="dd-carousel" aria-labelledby="<?php echo esc_attr( $id ); ?>">
	<h2 class="dd-section-title dd-carousel__title" id="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></h2>
	<div class="dd-carousel__track" role="list">
		<?php foreach ( $products as $dd_product ) : ?>
			<div class="dd-carousel__item" role="listitem">
				<?php
				Templates::part(
					'parts/product-card.php',
					array(
						'product' => $dd_product,
						'layout'  => 'grid',
						'eager'   => false,
						'sizes'   => '180px',
					)
				);
				?>
			</div>
		<?php endforeach; ?>
	</div>
</section>
