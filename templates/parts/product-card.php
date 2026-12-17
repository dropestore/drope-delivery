<?php
/**
 * Card do produto. Grade (foto em cima) ou linha (texto à esquerda e foto
 * quadrada à direita). O card inteiro abre a folha do produto (#/produto/{id}).
 *
 * Variáveis: $product (formato de Catalog\Menu), $layout ('grid'|'row'),
 * $eager (bool: foto já no primeiro desenho da página), $sizes (string, grade).
 *
 * Classes estáveis: .dd-product, .dd-product--row, .dd-product__media,
 * .dd-product__name, .dd-product__desc, .dd-product__price.
 *
 * Lugares de extensão (Storefront\Slots, contexto {product, layout}):
 * product_card_badges (junto dos selos da foto) e product_card_price (logo
 * depois do preço).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Html;
use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Slots;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_p        = $product;
$dd_row      = 'row' === ( $layout ?? 'grid' );
$dd_name     = (string) $dd_p['name'];
$dd_sold     = ! empty( $dd_p['sold_out'] );
$dd_off      = ! $dd_sold && ! empty( $dd_p['off_hours'] );
$dd_ok       = ! $dd_sold && ! $dd_off;
$dd_price    = Html::priceLabel( $dd_p );
$dd_discount = (int) ( $dd_p['discount_percent'] ?? 0 );
$dd_compare  = (int) ( $dd_p['compare_at_price'] ?? 0 );
$dd_promo    = '' !== $dd_price && $dd_discount > 0 && $dd_compare > 0;
$dd_spoken   = $dd_promo ? 'de ' . Html::money( $dd_compare ) . ' por ' . $dd_price : $dd_price;
$dd_aria     = $dd_name . ( '' !== $dd_spoken ? ', ' . $dd_spoken : '' ) . ( $dd_off ? ', fora do horário' : ( $dd_sold ? ', indisponível' : '' ) );
$dd_stock    = ! empty( $dd_p['manage_stock'] ) ? (int) ( $dd_p['stock_quantity'] ?? 0 ) : null;
$dd_low      = $dd_ok && null !== $dd_stock && $dd_stock > 0 && $dd_stock <= 5;
$dd_diets    = array_values( (array) ( $dd_p['diets'] ?? array() ) );
$dd_badge    = (string) ( $dd_p['badge'] ?? '' );
$dd_eager    = ! empty( $eager );

$dd_img_attrs = array(
	'class'   => 'dd-product__img',
	'loading' => $dd_eager ? 'eager' : 'lazy',
);
if ( $dd_eager ) {
	$dd_img_attrs['fetchpriority'] = 'high';
}

if ( $dd_row ) {
	$dd_img_attrs['sizes'] = '104px';
	$dd_img = Html::image( isset( $dd_p['image_id'] ) ? (int) $dd_p['image_id'] : null, $dd_p['image_url'] ?? null, $dd_name, array( 150, 150 ), $dd_img_attrs, 'thumbnail' );
} else {
	$dd_img_attrs['sizes'] = $sizes ?? '(max-width: 480px) 48vw, (max-width: 1024px) 33vw, 260px';
	$dd_img = Html::image( isset( $dd_p['image_id'] ) ? (int) $dd_p['image_id'] : null, $dd_p['image_url'] ?? null, $dd_name, array( 400, 300 ), $dd_img_attrs, 'medium_large' );
}

// Extensões (selos e preço): nada é montado quando ninguém escuta.
$dd_slot_ctx    = array(
	'product' => $dd_p,
	'layout'  => $dd_row ? 'row' : 'grid',
);
$dd_slot_badges = Slots::capture( 'product_card_badges', $dd_slot_ctx, 'span' );
$dd_slot_price  = Slots::capture( 'product_card_price', $dd_slot_ctx );

$dd_badges = array(
	'best_seller' => array( 'dd-badge--fire', 'fire', 'Mais vendido' ),
	'new'         => array( 'dd-badge--new', '', 'Novo' ),
	'featured'    => array( 'dd-badge--featured', 'star', 'Destaque' ),
);
?>
<article class="dd-product dd-card<?php echo $dd_row ? ' dd-product--row' : ''; ?><?php echo $dd_ok ? '' : ' is-off'; ?>" data-product="<?php echo (int) $dd_p['id']; ?>">
	<?php if ( ! $dd_row ) : ?>
	<div class="dd-product__media">
		<?php echo $dd_img ?: '<span class="dd-img-empty" aria-hidden="true">' . Icons::svg( 'utensils', '', 1.75 ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado em Html::image/Icons::svg. ?>
		<?php if ( isset( $dd_badges[ $dd_badge ] ) || '' !== $dd_slot_badges ) : ?>
			<span class="dd-product__badges">
				<?php if ( isset( $dd_badges[ $dd_badge ] ) ) : ?>
					<span class="dd-badge <?php echo esc_attr( $dd_badges[ $dd_badge ][0] ); ?>"><?php echo '' !== $dd_badges[ $dd_badge ][1] ? Icons::svg( $dd_badges[ $dd_badge ][1] ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo esc_html( $dd_badges[ $dd_badge ][2] ); ?></span>
				<?php endif; ?>
				<?php echo $dd_slot_badges; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML da extensão (Slots). ?>
			</span>
		<?php endif; ?>
		<?php if ( $dd_promo ) : ?>
			<span class="dd-badge dd-badge--discount dd-product__discount">-<?php echo (int) $dd_discount; ?>%</span>
		<?php endif; ?>
		<?php if ( $dd_low ) : ?>
			<span class="dd-badge dd-badge--stock dd-product__stock"><?php echo esc_html( 1 === $dd_stock ? 'Última unidade' : 'Restam ' . $dd_stock ); ?></span>
		<?php endif; ?>
		<?php if ( ! $dd_ok ) : ?>
			<span class="dd-product__off"><span class="dd-badge <?php echo $dd_off ? 'dd-badge--off-hours' : 'dd-badge--unavailable'; ?>"><?php echo esc_html( $dd_off ? 'Fora do horário' : 'Indisponível' ); ?></span></span>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<div class="dd-product__body">
		<h3 class="dd-product__name">
			<?php if ( $dd_ok ) : ?>
				<a class="dd-product__link" href="#/produto/<?php echo (int) $dd_p['id']; ?>" aria-label="<?php echo esc_attr( $dd_aria ); ?>"><?php echo esc_html( $dd_name ); ?></a>
			<?php else : ?>
				<span aria-label="<?php echo esc_attr( $dd_aria ); ?>"><?php echo esc_html( $dd_name ); ?></span>
			<?php endif; ?>
		</h3>
		<?php if ( ! empty( $dd_p['description'] ) ) : ?>
			<p class="dd-product__desc"><?php echo esc_html( (string) $dd_p['description'] ); ?></p>
		<?php endif; ?>
		<?php if ( array() !== $dd_diets ) : ?>
			<p class="dd-diets">
				<?php foreach ( array_slice( $dd_diets, 0, 2 ) as $dd_diet ) : ?>
					<span class="dd-diet"><?php echo esc_html( (string) $dd_diet ); ?></span>
				<?php endforeach; ?>
				<?php if ( count( $dd_diets ) > 2 ) : ?>
					<span class="dd-diet" title="<?php echo esc_attr( implode( ', ', array_slice( $dd_diets, 2 ) ) ); ?>">+<?php echo count( $dd_diets ) - 2; ?></span>
				<?php endif; ?>
			</p>
		<?php endif; ?>
		<?php if ( $dd_off && ! empty( $dd_p['schedule_note'] ) ) : ?>
			<p class="dd-schedule"><?php echo esc_html( (string) $dd_p['schedule_note'] ); ?></p>
		<?php endif; ?>

		<?php if ( $dd_row ) : ?>
			<?php if ( $dd_promo ) : ?>
				<p class="dd-product__prices dd-product__prices--row">
					<s class="dd-price-old"><?php echo esc_html( Html::money( $dd_compare ) ); ?></s>
					<span class="dd-product__price"><?php echo esc_html( $dd_price ); ?></span>
					<span class="dd-badge dd-badge--discount">-<?php echo (int) $dd_discount; ?>%</span>
				</p>
			<?php elseif ( '' !== $dd_price ) : ?>
				<p class="dd-product__price dd-product__price--row"><?php echo esc_html( $dd_price ); ?></p>
			<?php endif; ?>
			<?php echo $dd_slot_price; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML da extensão (Slots). ?>
			<?php if ( $dd_low ) : ?>
				<p class="dd-product__low"><span class="dd-badge dd-badge--stock"><?php echo esc_html( 1 === $dd_stock ? 'Última unidade' : 'Restam ' . $dd_stock ); ?></span></p>
			<?php endif; ?>
		<?php else : ?>
			<div class="dd-product__foot">
				<?php if ( $dd_promo ) : ?>
					<span class="dd-product__prices">
						<s class="dd-price-old"><?php echo esc_html( Html::money( $dd_compare ) ); ?></s>
						<span class="dd-product__price"><?php echo esc_html( $dd_price ); ?></span>
					</span>
				<?php elseif ( '' !== $dd_price ) : ?>
					<span class="dd-product__price"><?php echo esc_html( $dd_price ); ?></span>
				<?php else : ?>
					<span></span>
				<?php endif; ?>
				<?php if ( $dd_ok ) : ?>
					<span class="dd-product__add" aria-hidden="true"><?php Icons::e( 'plus', '', 2.75 ); ?></span>
				<?php endif; ?>
			</div>
			<?php echo $dd_slot_price; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML da extensão (Slots). ?>
		<?php endif; ?>
	</div>

	<?php if ( $dd_row ) : ?>
	<div class="dd-product__media">
		<?php echo $dd_img ?: '<span class="dd-img-empty" aria-hidden="true">' . Icons::svg( 'utensils', '', 1.75 ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado em Html::image/Icons::svg. ?>
		<?php if ( isset( $dd_badges[ $dd_badge ] ) || '' !== $dd_slot_badges ) : ?>
			<span class="dd-product__badges"><?php if ( isset( $dd_badges[ $dd_badge ] ) ) : ?><span class="dd-badge <?php echo esc_attr( $dd_badges[ $dd_badge ][0] ); ?>"><?php echo esc_html( $dd_badges[ $dd_badge ][2] ); ?></span><?php endif; ?><?php echo $dd_slot_badges; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML da extensão (Slots). ?></span>
		<?php endif; ?>
		<?php if ( ! $dd_ok ) : ?>
			<span class="dd-product__off"><span class="dd-badge <?php echo $dd_off ? 'dd-badge--off-hours' : 'dd-badge--unavailable'; ?>"><?php echo esc_html( $dd_off ? 'Fora do horário' : 'Indisponível' ); ?></span></span>
		<?php else : ?>
			<span class="dd-product__add dd-product__add--row" aria-hidden="true"><?php Icons::e( 'plus', '', 2.75 ); ?></span>
		<?php endif; ?>
	</div>
	<?php endif; ?>
</article>
