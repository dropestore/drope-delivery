<?php
/**
 * Cabeçalho fixo da loja: logo, nome, aberta/fechada, perfil, busca e compartilhar.
 *
 * Variáveis: $config, $search (bool), $heading ('h1'|'h2'), $static (bool: editor de
 * blocos/Elementor, sem o JavaScript da loja).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_status = $config['status'] ?? array();
$dd_open   = ! empty( $dd_status['is_open'] );
$dd_label  = $dd_open ? 'Aberta agora' : 'Fechada' . ( ! empty( $dd_status['opens_label'] ) ? ' · abre ' . $dd_status['opens_label'] : '' );
$dd_tag    = 'h1' === ( $heading ?? 'h2' ) ? 'h1' : 'h2';
?>
<header class="dd-header" data-dd-header>
	<div class="dd-header__inner dd-wrap">
		<div class="dd-header__brand">
			<?php if ( ! empty( $config['logo'] ) ) : ?>
				<img class="dd-header__logo" src="<?php echo esc_url( $config['logo'] ); ?>" alt="" width="44" height="44" decoding="async" fetchpriority="high">
			<?php else : ?>
				<span class="dd-header__logo dd-header__logo--initial" aria-hidden="true"><?php echo esc_html( $config['initial'] ?? '' ); ?></span>
			<?php endif; ?>
			<div class="dd-header__text">
				<<?php echo esc_html( $dd_tag ); ?> class="dd-header__name"><?php echo esc_html( $config['name'] ?? '' ); ?></<?php echo esc_html( $dd_tag ); ?>>
				<div class="dd-header__meta">
					<span class="dd-open-pill<?php echo $dd_open ? '' : ' is-closed'; ?>" dd-bind:class="{ 'is-closed': !$store.dd.isOpen }" dd-text="$store.dd.openPill"><?php echo esc_html( $dd_label ); ?></span>
					<a class="dd-header__profile" href="#/perfil">Ver perfil</a>
				</div>
			</div>
		</div>
		<div class="dd-header__actions">
			<?php if ( ! empty( $search ) ) : ?>
				<a class="dd-icon-btn" href="#/busca" aria-label="Buscar produtos"><?php Icons::e( 'search' ); ?></a>
			<?php endif; ?>
			<?php if ( ! empty( $static ) ) : ?>
				<span class="dd-icon-btn" aria-hidden="true"><?php Icons::e( 'share' ); ?></span>
			<?php else : ?>
				<button type="button" class="dd-icon-btn" aria-label="Compartilhar loja" dd-on:click="$store.dd.share()" dd-cloak><?php Icons::e( 'share' ); ?></button>
			<?php endif; ?>
		</div>
	</div>
</header>
