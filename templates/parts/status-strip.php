<?php
/**
 * Faixa aberta/fechada (verde ou âmbar). Atualiza sozinha (GET /store/config).
 *
 * Variáveis: $config.
 *
 * @package DropeDelivery
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_status = $config['status'] ?? array();
$dd_open   = ! empty( $dd_status['is_open'] );
$dd_modes  = (array) ( $config['order']['modes'] ?? array() );

if ( $dd_open ) {
	$dd_text = in_array( 'delivery', $dd_modes, true ) ? 'Aberta agora, fazemos entregas!' : 'Aberta agora, faça seu pedido!';
} else {
	$dd_text = 'Loja fechada' . ( ! empty( $dd_status['opens_label'] ) ? ' · Abre ' . $dd_status['opens_label'] : '' );
	if ( ! empty( $dd_status['closed_message'] ) ) {
		$dd_text .= '. ' . $dd_status['closed_message'];
	}
	// Fechada aceitando pedido (agendado): o mesmo texto do dd.statusText.
	if ( ! empty( $dd_status['closed_hint'] ) ) {
		$dd_text .= ( preg_match( '/[.!?]$/u', $dd_text ) ? '' : '.' ) . ' ' . $dd_status['closed_hint'];
	}
}
?>
<div class="dd-status-strip <?php echo $dd_open ? 'is-open' : 'is-closed'; ?>" role="status" dd-bind:class="{ 'is-open': $store.dd.isOpen, 'is-closed': !$store.dd.isOpen }">
	<span class="dd-status-strip__dot" aria-hidden="true"></span>
	<span dd-text="$store.dd.statusText"><?php echo esc_html( $dd_text ); ?></span>
</div>
