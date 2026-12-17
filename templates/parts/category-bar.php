<?php
/**
 * Barra fixa de categorias (marca a categoria que está na tela).
 *
 * Variáveis: $categories.
 *
 * @package DropeDelivery
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.
?>
<nav class="dd-catbar" aria-label="Categorias do cardápio" data-dd-catbar>
	<div class="dd-catbar__track dd-wrap" data-dd-cattrack>
		<?php foreach ( $categories as $dd_category ) : ?>
			<?php $dd_anchor = 'categoria-' . ( '' !== (string) ( $dd_category['slug'] ?? '' ) ? $dd_category['slug'] : $dd_category['id'] ); ?>
			<a class="dd-pill" href="#<?php echo esc_attr( $dd_anchor ); ?>" data-cat="<?php echo (int) $dd_category['id']; ?>"
				dd-bind:class="active === <?php echo (int) $dd_category['id']; ?> ? 'is-active' : ''"
				dd-bind:aria-current="active === <?php echo (int) $dd_category['id']; ?> ? 'true' : null"
				dd-on:click.prevent="scrollTo(<?php echo (int) $dd_category['id']; ?>)"><?php echo esc_html( $dd_category['name'] ); ?></a>
		<?php endforeach; ?>
	</div>
</nav>
