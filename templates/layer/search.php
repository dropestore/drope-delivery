<?php
/**
 * Busca (#/busca): procura no cardápio enquanto digita (sem acento, todas
 * as palavras). Desenho do SaaS: página branca com o campo na barra, a dica
 * antes de digitar e uma linha por produto achado, com a palavra em destaque.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-modal dd-modal--screen dd-search" dd-data="ddSearch" dd-show="open" dd-dialog="open" role="dialog" aria-modal="true" aria-label="Buscar no cardápio">
	<div class="dd-modal__backdrop" dd-on:click="close()"></div>
	<div class="dd-modal__panel" role="document">
		<div class="dd-screen__bar dd-search__bar">
			<button type="button" class="dd-search__btn" dd-on:click="close()" aria-label="Voltar"><?php Icons::e( 'back' ); ?></button>
			<label class="dd-search__field">
				<span class="dd-sr">Buscar produtos</span>
				<input class="dd-search__input" type="search" dd-model="q" dd-ref="input" data-dd-focus placeholder="Buscar produtos..." autocomplete="off" autocorrect="off" spellcheck="false" enterkeyhint="search" maxlength="80" dd-on:keydown.enter.prevent="$event.target.blur()">
			</label>
			<button type="button" class="dd-search__btn dd-search__clear" dd-show="q" dd-on:click="clear()" aria-label="Limpar busca"><?php Icons::e( 'close' ); ?></button>
		</div>

		<div class="dd-screen__body dd-search__body">
			<div class="dd-search__note" dd-show="!q.trim()">
				<?php Icons::e( 'search', 'dd-search__note-icon', 1.5 ); ?>
				<p>Busque pelo nome do produto ou por um ingrediente</p>
			</div>

			<p class="dd-sr" aria-live="polite" dd-text="q.trim() ? (results.length ? countText : 'Nenhum produto encontrado') : ''"></p>

			<div dd-show="q.trim()">
				<p class="dd-search__count" dd-show="results.length" dd-text="countText"></p>
				<div class="dd-search__list" dd-show="results.length">
					<template dd-for="p in results" dd-bind:key="p.id">
						<?php Templates::part( 'layer/row-card.php' ); ?>
					</template>
				</div>
				<div class="dd-search__note" dd-show="!results.length">
					<?php Icons::e( 'search', 'dd-search__note-icon', 1.5 ); ?>
					<p>Nenhum produto encontrado para</p>
					<p class="dd-search__query" dd-text="'&quot;' + q.trim() + '&quot;'"></p>
				</div>
			</div>
		</div>
	</div>
</div>
