<?php
/**
 * Avisos rápidos ("Adicionado à sacola", "Cupom copiado"...).
 *
 * @package DropeDelivery
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-toasts" role="status" aria-live="polite">
	<template dd-for="t in $store.dd.toasts" dd-bind:key="t.id">
		<p class="dd-toast" dd-bind:class="'is-' + t.kind" dd-text="t.text"></p>
	</template>
</div>
