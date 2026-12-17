<?php
/**
 * Grade de produtos (bloco/widget/shortcode). Tocar num produto abre a
 * mesma folha do produto e a sacola da loja, nesta página mesmo.
 *
 * Variáveis: $atts {category, featured, limit, columns}, $products, $columns, $config, $uid, $static, $settings.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_row = 'cards' === ( $settings['mode'] ?? 'cards' ) && 0 === (int) ( $atts['columns'] ?? 0 );
?>
<div class="dd-sf dd-sf--products" id="<?php echo esc_attr( $uid ); ?>" data-dd-view="products"<?php echo $static ? '' : ' dd-data'; ?>>
	<div class="dd-cq">
		<?php if ( array() === $products ) : ?>
			<p class="dd-muted dd-center">Nenhum produto para mostrar aqui.</p>
		<?php else : ?>
			<div class="<?php echo esc_attr( $dd_row ? 'dd-list' : 'dd-grid dd-grid--' . (int) $columns ); ?>">
				<?php foreach ( $products as $dd_product ) : ?>
					<?php
					Templates::part(
						'parts/product-card.php',
						array(
							'product' => $dd_product,
							'layout'  => $dd_row ? 'row' : 'grid',
							'eager'   => false,
							'sizes'   => 1 === (int) $columns ? '(max-width: 768px) 100vw, 640px' : '(max-width: 480px) 48vw, (max-width: 1024px) 33vw, 260px',
						)
					);
					?>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</div>
</div>
