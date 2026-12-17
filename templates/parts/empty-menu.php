<?php
/**
 * Cardápio sem nenhum produto à venda.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-empty">
	<span class="dd-empty__icon" aria-hidden="true"><?php Icons::e( 'utensils', '', 1.5 ); ?></span>
	<p class="dd-empty__title">O cardápio está sendo preparado</p>
	<p class="dd-empty__text">Volte daqui a pouco para ver os produtos.</p>
	<?php if ( current_user_can( 'manage_options' ) ) : ?>
		<p class="dd-empty__text"><a class="dd-link" href="<?php echo esc_url( admin_url( 'admin.php?page=drope-delivery' ) ); ?>">Cadastre os produtos no painel do DROPE Delivery</a></p>
	<?php endif; ?>
</div>
