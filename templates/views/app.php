<?php
/**
 * Loja completa: cabeçalho, situação, atalhos, categorias e cardápio.
 * A sacola, o checkout, o pedido e as outras telas ficam na camada global
 * (templates/layer), abertos por endereço (#/sacola, #/checkout...).
 *
 * Variáveis: $atts {category, search, categories}, $config (StoreConfig::get()),
 * $categories, $featured, $most_ordered, $cover, $uid, $static, $settings.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Canvas;
use DropeDelivery\Storefront\PoweredBy;
use DropeDelivery\Storefront\Slots;
use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_mode    = (string) ( $settings['mode'] ?? 'cards' );
$dd_columns = (int) ( $settings['columns'] ?? 2 );
$dd_heading = Canvas::active() ? 'h1' : 'h2';
?>
<div class="dd-sf dd-sf--app" id="<?php echo esc_attr( $uid ); ?>" data-dd-view="app"<?php echo $static ? '' : ' dd-data="ddApp"'; ?>>
	<div class="dd-cq">
		<?php
		Templates::part(
			'parts/header.php',
			array(
				'config'  => $config,
				'search'  => ! empty( $atts['search'] ),
				'heading' => $dd_heading,
				'static'  => $static,
			)
		);
		?>

		<div class="dd-wrap dd-top">
			<?php Templates::part( 'parts/status-strip.php', array( 'config' => $config ) ); ?>
			<?php if ( ! $static && ! empty( $config['pwa']['enabled'] ) ) : ?>
				<?php Templates::part( 'parts/install-banner.php', array( 'config' => $config ) ); ?>
			<?php endif; ?>
			<?php if ( ! $static ) : ?>
				<?php Templates::part( 'parts/welcome-banner.php' ); ?>
			<?php endif; ?>
			<?php Templates::part( 'parts/info-chips.php', array( 'config' => $config ) ); ?>
			<?php
			Slots::render(
				'store_top',
				array(
					'config' => $config,
					'static' => $static,
				)
			);
			?>
		</div>

		<?php if ( ! empty( $atts['categories'] ) && count( $categories ) > 1 ) : ?>
			<?php Templates::part( 'parts/category-bar.php', array( 'categories' => $categories ) ); ?>
		<?php endif; ?>

		<main class="dd-wrap dd-main">
			<?php if ( array() === $categories ) : ?>
				<?php Templates::part( 'parts/empty-menu.php' ); ?>
			<?php else : ?>
				<?php
				Templates::part(
					'parts/carousel.php',
					array(
						'title'    => 'Em destaque',
						'products' => $featured,
						'id'       => $uid . '-destaques',
					)
				);
				Templates::part(
					'parts/carousel.php',
					array(
						'title'    => 'Os mais pedidos',
						'products' => $most_ordered,
						'id'       => $uid . '-mais-pedidos',
					)
				);
				if ( array() !== $featured || array() !== $most_ordered ) {
					echo '<div class="dd-divider" role="presentation"></div>';
				}

				$dd_index = 0;
				foreach ( $categories as $dd_i => $dd_category ) {
					Templates::part(
						'parts/category-section.php',
						array(
							'category' => $dd_category,
							'mode'     => $dd_mode,
							'columns'  => $dd_columns,
							'first'    => 0 === $dd_i,
							'last'     => count( $categories ) - 1 === $dd_i,
							'eager'    => 0 === $dd_i,
						)
					);
				}
				?>
			<?php endif; ?>

			<?php PoweredBy::render( 'cardapio' ); ?>
		</main>
	</div>
</div>
