<?php
/**
 * Horários de funcionamento da semana.
 *
 * Variáveis: $hours (StoreConfig::hours()), $config, $uid.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-sf dd-sf--hours" id="<?php echo esc_attr( $uid ); ?>" data-dd-view="hours">
	<?php Templates::part( 'parts/hours-table.php', array( 'hours' => $hours ) ); ?>
</div>
