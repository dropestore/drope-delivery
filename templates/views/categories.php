<?php
/**
 * Atalhos para as categorias do cardápio (levam à seção na página da loja).
 *
 * Variáveis: $categories, $store_url, $uid, $static.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Html;
use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.
?>
<div class="dd-sf dd-sf--categories" id="<?php echo esc_attr( $uid ); ?>" data-dd-view="categories">
	<div class="dd-cq">
		<?php if ( array() === $categories ) : ?>
			<p class="dd-muted dd-center">O cardápio está sendo preparado.</p>
		<?php else : ?>
			<ul class="dd-cats">
				<?php foreach ( $categories as $dd_category ) : ?>
					<?php
					$dd_anchor = 'categoria-' . ( '' !== (string) ( $dd_category['slug'] ?? '' ) ? $dd_category['slug'] : $dd_category['id'] );
					$dd_count  = count( (array) ( $dd_category['products'] ?? array() ) );
					$dd_img    = Html::image( isset( $dd_category['image_id'] ) ? (int) $dd_category['image_id'] : null, $dd_category['image_url'] ?? null, '', array( 150, 150 ), array( 'class' => 'dd-cats__img', 'sizes' => '56px' ), 'thumbnail' );
					?>
					<li class="dd-cats__item">
						<a class="dd-cats__link dd-card" href="<?php echo esc_url( $store_url . '#' . $dd_anchor ); ?>" data-cat="<?php echo (int) $dd_category['id']; ?>">
							<span class="dd-cats__media"><?php echo $dd_img ?: Icons::svg( 'utensils', '', 1.75 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado em Html::image/Icons::svg. ?></span>
							<span class="dd-cats__text">
								<span class="dd-cats__name dd-pill-text"><?php echo esc_html( (string) $dd_category['name'] ); ?></span>
								<span class="dd-cats__count"><?php echo esc_html( Html::items( $dd_count ) ); ?></span>
							</span>
							<?php Icons::e( 'next', 'dd-cats__arrow' ); ?>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</div>
</div>
