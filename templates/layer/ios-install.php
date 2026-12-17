<?php
/**
 * iPhone/iPad: como instalar o aplicativo da loja (o Safari não tem botão).
 * Os textos são os do SaaS.
 *
 * Variáveis: $config.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_app = (string) ( $config['pwa']['short_name'] ?? '' );
?>
<div class="dd-modal dd-modal--sheet dd-ios" dd-show="$store.dd.iosSheet" dd-dialog="$store.dd.iosSheet" dd-on:dd-escape.prevent="$store.dd.iosSheet = false" role="dialog" aria-modal="true" aria-labelledby="dd-ios-title">
	<div class="dd-modal__backdrop" dd-on:click="$store.dd.iosSheet = false"></div>
	<div class="dd-modal__panel dd-ios__panel" role="document">
		<h2 class="dd-ios__title" id="dd-ios-title"><?php echo esc_html( '' !== $dd_app ? 'Instalar ' . $dd_app : 'Instalar o aplicativo' ); ?></h2>
		<p class="dd-muted">Adicione nosso app à sua tela inicial em 2 passos simples</p>
		<ol class="dd-ios__steps">
			<li><span class="dd-ios__num">1</span><span><strong>Toque no botão compartilhar</strong><span class="dd-ios__hint">Na barra inferior do Safari, toque em</span><span class="dd-ios__pill"><span class="dd-ios__glyph"><?php Icons::e( 'ios-share' ); ?></span>Compartilhar</span></span></li>
			<li><span class="dd-ios__num">2</span><span><strong>Adicionar à Tela de Início</strong><span class="dd-ios__hint">Role as opções e toque em</span><span class="dd-ios__pill"><span class="dd-ios__glyph"><?php Icons::e( 'add-square' ); ?></span>Tela de Início</span></span></li>
		</ol>
		<button type="button" class="dd-btn dd-btn--primary dd-btn--block" data-dd-focus dd-on:click="$store.dd.iosSheet = false">Entendi</button>
	</div>
</div>
