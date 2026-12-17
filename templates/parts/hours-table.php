<?php
/**
 * Tabela de horários (perfil da loja e view "hours").
 *
 * Variáveis: $hours list<{day, label, today, slots}>.
 *
 * @package DropeDelivery
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_any = false;
foreach ( $hours as $dd_day ) {
	if ( ! empty( $dd_day['slots'] ) ) {
		$dd_any = true;
		break;
	}
}
?>
<?php if ( ! $dd_any ) : ?>
	<p class="dd-muted">Aberta todos os dias.</p>
<?php else : ?>
	<table class="dd-hours">
		<caption class="dd-sr">Horários de funcionamento</caption>
		<tbody>
			<?php foreach ( $hours as $dd_day ) : ?>
				<tr class="<?php echo ! empty( $dd_day['today'] ) ? 'is-today' : ''; ?>">
					<th scope="row"><?php echo esc_html( (string) $dd_day['label'] ); ?><?php echo ! empty( $dd_day['today'] ) ? ' <span class="dd-hours__today">hoje</span>' : ''; ?></th>
					<td><?php echo esc_html( array() !== $dd_day['slots'] ? implode( ' · ', $dd_day['slots'] ) : 'Fechado' ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>
