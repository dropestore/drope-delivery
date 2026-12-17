<?php
/**
 * Página de acompanhamento do pedido.
 *
 * O pedido vem do link (?pedido=<token>) e é lido no navegador pela REST
 * (GET /store/orders/{token}): o HTML desta página é o mesmo para todos, então
 * pode ficar em cache sem expor pedido nenhum. Link antigo do 2.2.1
 * (?hash=): só número, data e etapa ($legacy).
 *
 * Variáveis: $atts {token, legacy_hash}, $legacy, $store_url, $config, $uid, $static.
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\Templates;

defined( 'ABSPATH' ) || exit;
?>
<div class="dd-sf dd-sf--tracking" id="<?php echo esc_attr( $uid ); ?>" data-dd-view="tracking">
	<?php if ( null !== $legacy ) : ?>
		<div class="dd-page">
			<?php if ( ! empty( $legacy['found'] ) ) : ?>
				<div class="dd-panel dd-legacy">
					<p class="dd-legacy__number">Pedido #<?php echo (int) $legacy['number']; ?></p>
					<?php if ( ! empty( $legacy['created_at'] ) ) : ?>
						<p class="dd-muted"><?php echo esc_html( wp_date( 'd/m/Y \à\s H:i', strtotime( (string) $legacy['created_at'] ) ) ); ?></p>
					<?php endif; ?>
					<p class="dd-legacy__status" style="--dd-status:<?php echo esc_attr( (string) $legacy['color'] ); ?>">
						<span class="dd-legacy__dot" aria-hidden="true"></span>
						<?php echo esc_html( '' !== (string) $legacy['status'] ? (string) $legacy['status'] : 'Recebido' ); ?>
					</p>
					<p class="dd-muted dd-small">Para ver todos os detalhes, abra o link de acompanhamento mais recente que a loja enviou.</p>
				</div>
			<?php elseif ( ! empty( $legacy['limited'] ) ) : ?>
				<div class="dd-panel dd-center">
					<p class="dd-panel__title">Muitas consultas seguidas</p>
					<p class="dd-muted">Aguarde um minuto e abra o link de novo.</p>
				</div>
			<?php else : ?>
				<div class="dd-panel dd-center">
					<span class="dd-empty__icon" aria-hidden="true"><?php Icons::e( 'orders', '', 1.5 ); ?></span>
					<p class="dd-panel__title">Pedido não encontrado</p>
					<p class="dd-muted">Confira o link que a loja enviou para você.</p>
				</div>
			<?php endif; ?>
			<p class="dd-center"><a class="dd-btn dd-btn--ghost" href="<?php echo esc_url( $store_url ); ?>">Voltar à loja</a></p>
		</div>
	<?php else : ?>
		<div class="dd-page" <?php echo $static ? '' : 'dd-data="ddTracking({ page: true, token: \'' . esc_attr( (string) $atts['token'] ) . '\' })"'; ?>>
			<?php Templates::part( 'parts/tracking-screen.php', array( 'config' => $config, 'page' => true ) ); ?>
		</div>
	<?php endif; ?>
</div>
