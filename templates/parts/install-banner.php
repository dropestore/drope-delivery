<?php
/**
 * Convite para instalar o aplicativo da loja (PWA). Só aparece quando o
 * navegador permite instalar (ou no iPhone, com o passo a passo).
 *
 * Variáveis: $config.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_icon = (string) ( $config['pwa']['icon'] ?? '' );
?>
<div class="dd-install" dd-data="ddInstall" dd-show="show" dd-cloak dd-transition.opacity.duration.200ms>
	<?php if ( '' !== $dd_icon ) : ?>
		<img class="dd-install__icon" src="<?php echo esc_url( $dd_icon ); ?>" alt="" width="36" height="36" loading="lazy" decoding="async">
	<?php else : ?>
		<span class="dd-install__icon dd-install__icon--empty" aria-hidden="true"><?php Icons::e( 'device' ); ?></span>
	<?php endif; ?>
	<p class="dd-install__text">Instale nosso <strong>aplicativo</strong> e receba ofertas incríveis</p>
	<button type="button" class="dd-install__btn" dd-on:click="install()">Instalar</button>
	<button type="button" class="dd-install__close" dd-on:click="dismiss()" aria-label="Fechar convite"><?php Icons::e( 'close', '', 2.5 ); ?></button>
</div>
