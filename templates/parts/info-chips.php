<?php
/**
 * Atalhos de informação: entrega, pedido mínimo, retirada e pagamento.
 *
 * Variáveis: $config.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Html;
use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_modes    = (array) ( $config['order']['modes'] ?? array() );
$dd_delivery = in_array( 'delivery', $dd_modes, true ) && ( ! isset( $config['delivery']['delivery_enabled'] ) || ! empty( $config['delivery']['delivery_enabled'] ) );
$dd_pickup   = in_array( 'pickup', $dd_modes, true );
$dd_minutes  = (int) ( $config['delivery']['estimated_minutes'] ?? 0 ) ?: (int) ( $config['order']['delivery_minutes'] ?? 45 );
$dd_minimum  = (int) ( $config['order']['minimum'] ?? 0 );

// Pix, Dinheiro e Cartão (sem repetir), nesta ordem.
$dd_pay = array();
foreach ( (array) ( $config['payments']['methods'] ?? array() ) as $dd_m ) {
	$dd_key   = (string) ( $dd_m['key'] ?? '' );
	$dd_label = str_starts_with( $dd_key, 'pix' ) ? 'Pix' : ( 'cash' === $dd_key ? 'Dinheiro' : 'Cartão' );
	$dd_pay[ $dd_label ] = true;
}
$dd_pay = array_values( array_intersect( array( 'Pix', 'Dinheiro', 'Cartão' ), array_keys( $dd_pay ) ) );
$dd_pay_value = array() === $dd_pay ? 'Ver loja' : implode( ' · ', array_slice( $dd_pay, 0, 2 ) ) . ( count( $dd_pay ) > 2 ? ' +' . ( count( $dd_pay ) - 2 ) : '' );

$dd_chips = array(
	array( $dd_delivery ? 'blue' : 'gray', 'truck', $dd_delivery ? $dd_minutes . ' min' : 'Indisponível', 'Entrega' ),
	array( 'green', 'money', $dd_minimum > 0 ? Html::money( $dd_minimum ) : 'Sem mínimo', 'Pedido mín.' ),
	array( $dd_pickup ? 'violet' : 'gray', 'store', $dd_pickup ? 'Disponível' : 'Indisponível', 'Retirada' ),
	array( 'amber', 'card', $dd_pay_value, 'Pagamento' ),
);
?>
<ul class="dd-chips" aria-label="Informações da loja">
	<?php foreach ( $dd_chips as $dd_chip ) : ?>
		<li class="dd-chip dd-chip--<?php echo esc_attr( $dd_chip[0] ); ?>">
			<span class="dd-chip__icon"><?php Icons::e( $dd_chip[1] ); ?></span>
			<span class="dd-chip__text">
				<span class="dd-chip__value"><?php echo esc_html( $dd_chip[2] ); ?></span>
				<span class="dd-chip__label"><?php echo esc_html( $dd_chip[3] ); ?></span>
			</span>
		</li>
	<?php endforeach; ?>
</ul>
