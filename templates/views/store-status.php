<?php
/**
 * Aberta/fechada agora (atualiza sozinho mesmo com a página em cache).
 *
 * Variáveis: $config, $uid, $static.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-sf dd-sf--store_status dd-sf--store-status" id="<?php echo esc_attr( $uid ); ?>" data-dd-view="store_status"<?php echo $static ? '' : ' dd-data'; ?>>
	<?php Templates::part( 'parts/status-strip.php', array( 'config' => $config ) ); ?>
</div>
