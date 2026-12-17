<?php
/**
 * Uma categoria do cardápio com os produtos.
 *
 * Variáveis: $category, $mode ('grid'|'cards'), $columns (1–4), $first, $last, $eager.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Html;
use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_products = array_values( array_filter( (array) ( $category['products'] ?? array() ), 'is_array' ) );
$dd_anchor   = 'categoria-' . ( '' !== (string) ( $category['slug'] ?? '' ) ? $category['slug'] : $category['id'] );
$dd_title_id = 'dd-cat-title-' . (int) $category['id'];

// A categoria pode ter o próprio jeito de mostrar; sem ele, vale o da loja.
$dd_display = (string) ( $category['display_mode'] ?? '' );
if ( 'carousel' === $dd_display ) {
	$dd_layout = 'carousel';
} elseif ( in_array( $dd_display, array( 'cards', 'list' ), true ) ) {
	$dd_layout = 'row';
} elseif ( 'grid' === $dd_display ) {
	$dd_layout = 'grid';
} else {
	$dd_layout = 'cards' === $mode ? 'row' : 'grid';
}
$dd_cols = max( 1, min( 4, (int) $columns ) );

if ( 'row' === $dd_layout ) {
	$dd_list_class = 'dd-list';
	$dd_sizes      = '104px';
} elseif ( 'carousel' === $dd_layout ) {
	$dd_list_class = 'dd-carousel__track dd-carousel__track--section';
	$dd_sizes      = '180px';
} else {
	$dd_list_class = 'dd-grid dd-grid--' . $dd_cols;
	$dd_sizes      = 1 === $dd_cols ? '(max-width: 768px) 100vw, 640px' : '(max-width: 480px) ' . (int) round( 96 / min( 2, $dd_cols ) ) . 'vw, (max-width: 1024px) 33vw, 260px';
}
?>
<section class="dd-section<?php echo $first ? ' is-first' : ''; ?>" id="<?php echo esc_attr( $dd_anchor ); ?>" data-cat="<?php echo (int) $category['id']; ?>" aria-labelledby="<?php echo esc_attr( $dd_title_id ); ?>">
	<div class="dd-section__head">
		<h2 class="dd-section-title" id="<?php echo esc_attr( $dd_title_id ); ?>"><?php echo esc_html( (string) $category['name'] ); ?></h2>
		<span class="dd-count"><?php echo esc_html( Html::items( count( $dd_products ) ) ); ?></span>
	</div>
	<?php if ( ! empty( $category['description'] ) ) : ?>
		<p class="dd-section__desc"><?php echo esc_html( (string) $category['description'] ); ?></p>
	<?php endif; ?>
	<?php if ( ! empty( $category['schedule_note'] ) ) : ?>
		<p class="dd-schedule dd-schedule--category"><?php Icons::e( 'clock' ); ?><span><?php echo esc_html( (string) $category['schedule_note'] ); ?></span></p>
	<?php endif; ?>
	<div class="<?php echo esc_attr( $dd_list_class ); ?>">
		<?php foreach ( $dd_products as $dd_i => $dd_product ) : ?>
			<?php if ( 'carousel' === $dd_layout ) : ?>
				<div class="dd-carousel__item">
			<?php endif; ?>
			<?php
			Templates::part(
				'parts/product-card.php',
				array(
					'product' => $dd_product,
					'layout'  => 'row' === $dd_layout ? 'row' : 'grid',
					'eager'   => ! empty( $eager ) && $dd_i < 4,
					'sizes'   => $dd_sizes,
				)
			);
			?>
			<?php if ( 'carousel' === $dd_layout ) : ?>
				</div>
			<?php endif; ?>
		<?php endforeach; ?>
	</div>
</section>
<?php if ( empty( $last ) ) : ?>
	<hr class="dd-section-sep">
<?php endif; ?>
