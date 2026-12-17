<?php
/**
 * Perfil da loja (#/perfil), no desenho do SaaS: barra "Perfil da loja",
 * topo com capa, logo, nome, destaques, redes sociais, a situação agora e as
 * ações (Ver cardápio, WhatsApp, Como chegar); depois os cartões Fidelidade e
 * prêmios (encaixe), Horários, Pedidos e pagamento, Endereço (mapa só com um
 * toque) e Contato. No computador: cartão central de 1080px, com o quadro
 * "pedir" à direita, e duas colunas embaixo.
 *
 * Variáveis: $config, $cover (StoreConfig::cover(): SVG ou foto, desenhado aqui no servidor).
 *
 * Lugares de extensão (Storefront\Slots): profile (logo depois dos contatos do topo),
 * dentro do cartão "Fidelidade e prêmios" (que só aparece com alguém no encaixe);
 * profile_main (cartões inteiros da extensão, na coluna do meio, depois daquele);
 * profile_facts (antes dos destaques do topo: tempo de entrega e pedido mínimo).
 *
 * @package DropeDelivery
 */

use DropeDelivery\Storefront\Icons;
use DropeDelivery\Storefront\PoweredBy;
use DropeDelivery\Storefront\Slots;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- modelo incluído dentro de Templates::part() (uma função): as variáveis $dd_* são locais, não globais.

$dd_allowed_svg = array(
	'svg'            => array(
		'class'               => true,
		'viewbox'             => true,
		'xmlns'               => true,
		'preserveaspectratio' => true,
		'aria-hidden'         => true,
		'focusable'           => true,
		'width'               => true,
		'height'              => true,
		'role'                => true,
	),
	'defs'           => array(),
	'g'              => array(
		'fill'      => true,
		'opacity'   => true,
		'transform' => true,
		'stroke'    => true,
	),
	'path'           => array(
		'd'               => true,
		'fill'            => true,
		'opacity'         => true,
		'stroke'          => true,
		'stroke-width'    => true,
		'stroke-linecap'  => true,
		'stroke-linejoin' => true,
		'transform'       => true,
		'fill-rule'       => true,
	),
	'circle'         => array(
		'cx'           => true,
		'cy'           => true,
		'r'            => true,
		'fill'         => true,
		'opacity'      => true,
		'stroke'       => true,
		'stroke-width' => true,
	),
	'ellipse'        => array(
		'cx'        => true,
		'cy'        => true,
		'rx'        => true,
		'ry'        => true,
		'fill'      => true,
		'opacity'   => true,
		'transform' => true,
	),
	'rect'           => array(
		'x'         => true,
		'y'         => true,
		'width'     => true,
		'height'    => true,
		'rx'        => true,
		'ry'        => true,
		'fill'      => true,
		'opacity'   => true,
		'transform' => true,
	),
	'polygon'        => array(
		'points'  => true,
		'fill'    => true,
		'opacity' => true,
	),
	'lineargradient' => array(
		'id'                => true,
		'x1'                => true,
		'y1'                => true,
		'x2'                => true,
		'y2'                => true,
		'gradientunits'     => true,
		'gradienttransform' => true,
	),
	'radialgradient' => array(
		'id'                => true,
		'cx'                => true,
		'cy'                => true,
		'r'                 => true,
		'fx'                => true,
		'fy'                => true,
		'gradientunits'     => true,
		'gradienttransform' => true,
	),
	'stop'           => array(
		'offset'       => true,
		'stop-color'   => true,
		'stop-opacity' => true,
	),
	'pattern'        => array(
		'id'               => true,
		'x'                => true,
		'y'                => true,
		'width'            => true,
		'height'           => true,
		'patternunits'     => true,
		'patterntransform' => true,
	),
	'clippath'       => array( 'id' => true ),
);

// Ações do quadro "pedir" e linhas de contato: decididas aqui (a grade conta quantas são).
$dd_wa      = '' !== trim( (string) ( $config['whatsapp'] ?? '' ) );
$dd_phone   = '' !== trim( (string) ( $config['phone'] ?? '' ) );
$dd_email   = sanitize_email( (string) ( $config['email'] ?? '' ) );
$dd_addr    = is_array( $config['address'] ?? null ) ? $config['address'] : array();
$dd_has_map = '' !== trim( (string) ( $dd_addr['line'] ?? '' ) . (string) ( $dd_addr['city'] ?? '' ) );
$dd_actions = 1 + ( $dd_wa ? 1 : 0 ) + ( $dd_has_map ? 1 : 0 );
$dd_cover   = is_array( $cover ) ? (string) ( $cover['kind'] ?? '' ) : '';
$dd_games   = Slots::capture( 'profile' );
$dd_main    = Slots::capture( 'profile_main' );
?>
<div class="dd-modal dd-modal--screen dd-profile" dd-data="ddProfile" dd-show="open" dd-dialog="open" role="dialog" aria-modal="true" aria-labelledby="dd-profile-title">
	<div class="dd-modal__backdrop" dd-on:click="$store.dd.back()"></div>
	<div class="dd-modal__panel" role="document">
		<div class="dd-screen__bar dd-pf__bar">
			<button type="button" class="dd-icon-btn dd-icon-btn--plain" dd-on:click="$store.dd.back()" aria-label="Voltar"><?php Icons::e( 'back', '', 2.5 ); ?></button>
			<p class="dd-screen__title">Perfil da loja</p>
			<button type="button" class="dd-icon-btn dd-icon-btn--plain" dd-on:click="$store.dd.share()" aria-label="Compartilhar a loja"><?php Icons::e( 'share' ); ?></button>
		</div>

		<div class="dd-screen__body dd-pf">
			<?php /* Topo da loja: capa, logo, nome, destaques, situação agora e ações. No computador vira um cartão com o quadro "pedir" à direita. */ ?>
			<section class="dd-pf__hero" aria-labelledby="dd-profile-title">
				<div class="dd-pf__hero-card">
					<div class="dd-pf__cover<?php echo '' === $dd_cover ? ' is-plain' : ''; ?>" aria-hidden="true">
						<?php if ( 'template' === $dd_cover && ! empty( $cover['svg'] ) ) : ?>
							<?php echo wp_kses( (string) $cover['svg'], $dd_allowed_svg ); ?>
						<?php elseif ( 'photo' === $dd_cover && ! empty( $cover['src'] ) ) : ?>
							<img class="dd-cover__photo" src="<?php echo esc_url( (string) $cover['src'] ); ?>"<?php echo ! empty( $cover['srcset'] ) ? ' srcset="' . esc_attr( (string) $cover['srcset'] ) . '" sizes="(min-width: 1024px) 1016px, 100vw"' : ''; ?> alt="" loading="lazy" decoding="async" style="object-position: 50% <?php echo (int) ( $cover['position'] ?? 50 ); ?>%">
						<?php endif; ?>
					</div>

					<div class="dd-pf__head">
						<?php if ( ! empty( $config['logo'] ) ) : ?>
							<span class="dd-pf__logo"><img src="<?php echo esc_url( (string) $config['logo'] ); ?>" alt="" width="112" height="112" loading="lazy" decoding="async"></span>
						<?php else : ?>
							<span class="dd-pf__logo is-letter" aria-hidden="true"><?php echo esc_html( (string) ( $config['initial'] ?? '' ) ); ?></span>
						<?php endif; ?>

						<div class="dd-pf__info">
							<h2 class="dd-pf__name" id="dd-profile-title" dd-text="c.name"><?php echo esc_html( (string) ( $config['name'] ?? '' ) ); ?></h2>
							<p class="dd-pf__desc" dd-show="c.description" dd-text="c.description"></p>
							<p class="dd-pf__welcome" dd-show="c.welcome_message" dd-text="c.welcome_message"></p>

							<?php Slots::render( 'profile_facts' ); ?>
							<ul class="dd-pf__facts" dd-show="deliveryMinutes || c.order.minimum &gt; 0" aria-label="Destaques da loja">
								<li class="dd-pf__fact dd-pf__fact--time" dd-show="deliveryMinutes"><?php Icons::e( 'clock' ); ?><small>Entrega</small> <span dd-text="deliveryMinutes + ' min'"></span></li>
								<li class="dd-pf__fact dd-pf__fact--min" dd-show="c.order.minimum &gt; 0"><?php Icons::e( 'bag' ); ?><small>Mínimo</small> <span dd-text="$store.dd.money(c.order.minimum)"></span></li>
							</ul>

							<nav class="dd-pf__social" dd-show="c.social.length" aria-label="Redes sociais da loja">
								<template dd-for="s in c.social" dd-bind:key="s.key">
									<a dd-bind:href="s.url" target="_blank" rel="noopener noreferrer" dd-bind:style="{ backgroundColor: s.color, outlineColor: s.color }" dd-bind:aria-label="s.label + (s.handle ? ' ' + s.handle : '')" dd-bind:title="s.label + (s.handle ? ' ' + s.handle : '')">
										<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><template dd-for="(d, i) in s.icon" dd-bind:key="i"><path dd-bind:d="d"></path></template></svg>
									</a>
								</template>
							</nav>
						</div>

						<div class="dd-pf__cta">
							<div class="dd-pf__status">
								<span class="dd-pf__pill" dd-bind:class="$store.dd.isOpen ? 'is-open' : 'is-closed'" dd-text="$store.dd.isOpen ? 'Aberta agora' : 'Fechada'">Aberta agora</span>
								<span class="dd-pf__note" dd-show="statusNote" dd-text="statusNote"></span>
								<span class="dd-pf__tag" dd-show="!$store.dd.isOpen && $store.dd.canOrder">Aceita pedido agendado</span>
							</div>
							<div class="dd-pf__actions" style="--n: <?php echo (int) $dd_actions; ?>">
								<a class="dd-pf__action dd-pf__action--menu" href="#/"><?php Icons::e( 'book' ); ?>Ver cardápio</a>
								<?php if ( $dd_wa ) : ?>
									<a class="dd-pf__action dd-pf__action--wa" dd-bind:href="whatsappUrl" target="_blank" rel="noopener noreferrer"><?php Icons::e( 'whatsapp' ); ?>WhatsApp</a>
								<?php endif; ?>
								<?php if ( $dd_has_map ) : ?>
									<a class="dd-pf__action dd-pf__action--map" dd-bind:href="directionsUrl" target="_blank" rel="noopener noreferrer"><?php Icons::e( 'navigation' ); ?>Como chegar</a>
								<?php endif; ?>
							</div>
						</div>
					</div>
				</div>
			</section>

			<?php /* Cartões por assunto: no celular um embaixo do outro; no computador, prêmios no meio e as informações na lateral. */ ?>
			<div class="dd-pf__wrap">
				<div class="dd-pf__body<?php echo '' === $dd_games . $dd_main ? ' dd-pf__body--nomain' : ''; ?>">
					<?php if ( '' !== $dd_games . $dd_main ) : ?>
						<div class="dd-pf__col dd-pf__col--main">
							<?php if ( '' !== $dd_games ) : ?>
								<?php /* Encaixe "profile" (fidelidade, indicação, VIP...): logo depois dos contatos, num cartão "Fidelidade e prêmios" como no SaaS. */ ?>
								<section class="dd-pf__card dd-pf__card--games" aria-labelledby="dd-pf-games-title">
									<div class="dd-pf__card-head">
										<span class="dd-pf__ico dd-pf__ico--violet" aria-hidden="true"><?php Icons::e( 'gift' ); ?></span>
										<h3 class="dd-pf__card-title" id="dd-pf-games-title">Fidelidade e prêmios</h3>
									</div>
									<div class="dd-pf__games">
										<?php echo $dd_games; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::capture: HTML de quem ouve o encaixe (cada um escapa o seu). ?>
									</div>
								</section>
							<?php endif; ?>
							<?php /* Encaixe "profile_main" (avaliações...): cartões inteiros da extensão, na coluna do meio. */ ?>
							<?php echo $dd_main; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::capture: HTML de quem ouve o encaixe (cada um escapa o seu). ?>
						</div>
					<?php endif; ?>

					<div class="dd-pf__col dd-pf__col--side">
						<section class="dd-pf__card dd-pf__card--hours" aria-labelledby="dd-pf-hours-title">
							<div class="dd-pf__card-head">
								<span class="dd-pf__ico dd-pf__ico--amber" aria-hidden="true"><?php Icons::e( 'clock' ); ?></span>
								<h3 class="dd-pf__card-title" id="dd-pf-hours-title">Horários</h3>
							</div>
							<p class="dd-pf__text" dd-show="!hasHours">Aberta todos os dias.</p>
							<table class="dd-hours dd-pf__hours" dd-show="hasHours">
								<caption class="dd-sr">Horários de funcionamento</caption>
								<tbody>
									<template dd-for="d in c.hours" dd-bind:key="d.day">
										<tr dd-bind:class="{ 'is-today': d.today }">
											<th scope="row"><span dd-text="d.label"></span><span class="dd-pf__today" dd-show="d.today">Hoje</span></th>
											<td dd-bind:class="{ 'is-off': !d.slots.length }">
												<template dd-if="!d.slots.length"><span>Fechado</span></template>
												<template dd-for="(slot, i) in d.slots" dd-bind:key="i"><span dd-text="slot"></span></template>
											</td>
										</tr>
									</template>
								</tbody>
							</table>
						</section>

						<section class="dd-pf__card dd-pf__card--orders" dd-show="modeChips.length || payChips.length" aria-labelledby="dd-pf-orders-title">
							<div class="dd-pf__card-head">
								<span class="dd-pf__ico dd-pf__ico--blue" aria-hidden="true"><?php Icons::e( 'bag' ); ?></span>
								<h3 class="dd-pf__card-title" id="dd-pf-orders-title">Pedidos e pagamento</h3>
							</div>
							<div class="dd-pf__group" dd-show="modeChips.length">
								<p class="dd-pf__group-label">Como pedir</p>
								<ul class="dd-pf__chips">
									<template dd-for="m in modeChips" dd-bind:key="m.key">
										<li class="dd-pf__chip" dd-bind:class="'dd-pf__chip--' + m.tone">
											<span dd-show="m.key === 'delivery'"><?php Icons::e( 'truck' ); ?></span><span dd-show="m.key === 'pickup'"><?php Icons::e( 'store' ); ?></span><span dd-show="m.key === 'dine_in'"><?php Icons::e( 'utensils' ); ?></span>
											<span dd-text="m.label"></span>
										</li>
									</template>
								</ul>
								<p class="dd-pf__fine" dd-show="deliveryText" dd-text="deliveryText"></p>
							</div>
							<div class="dd-pf__group" dd-show="payChips.length">
								<p class="dd-pf__group-label">Formas de pagamento</p>
								<ul class="dd-pf__chips">
									<template dd-for="m in payChips" dd-bind:key="m.key">
										<li class="dd-pf__chip" dd-bind:class="'dd-pf__chip--' + m.tone">
											<span dd-show="m.icon === 'pix'"><?php Icons::e( 'pix' ); ?></span><span dd-show="m.icon === 'money'"><?php Icons::e( 'money' ); ?></span><span dd-show="m.icon === 'card'"><?php Icons::e( 'card' ); ?></span><span dd-show="m.icon === 'ticket'"><?php Icons::e( 'ticket' ); ?></span>
											<span dd-text="m.label"></span>
										</li>
									</template>
								</ul>
							</div>
						</section>

						<?php if ( $dd_has_map ) : ?>
							<section class="dd-pf__card dd-pf__card--address" aria-labelledby="dd-pf-address-title">
								<div class="dd-pf__card-head">
									<span class="dd-pf__ico dd-pf__ico--rose" aria-hidden="true"><?php Icons::e( 'pin' ); ?></span>
									<h3 class="dd-pf__card-title" id="dd-pf-address-title">Endereço</h3>
								</div>
								<div class="dd-pf__address">
									<p dd-text="addressText"></p>
									<button type="button" class="dd-pf__link-btn" dd-on:click="copyAddress()"><?php Icons::e( 'copy' ); ?>Copiar</button>
								</div>
								<div class="dd-pf__map">
									<template dd-if="mapOn">
										<iframe dd-bind:src="mapEmbedUrl" title="Mapa com o endereço da loja" loading="lazy" allowfullscreen referrerpolicy="no-referrer-when-downgrade"></iframe>
									</template>
									<button type="button" class="dd-pf__map-btn" dd-show="!mapOn" dd-on:click="mapOn = true">
										<span class="dd-pf__map-pin" aria-hidden="true"><?php Icons::e( 'pin' ); ?></span>
										<span>Ver no mapa</span>
									</button>
								</div>
							</section>
						<?php endif; ?>

						<?php if ( $dd_wa || $dd_phone || '' !== $dd_email ) : ?>
							<section class="dd-pf__card dd-pf__card--contact" aria-labelledby="dd-pf-contact-title">
								<div class="dd-pf__card-head">
									<span class="dd-pf__ico dd-pf__ico--green" aria-hidden="true"><?php Icons::e( 'chat' ); ?></span>
									<h3 class="dd-pf__card-title" id="dd-pf-contact-title">Contato</h3>
								</div>
								<div class="dd-pf__contact">
									<?php if ( $dd_wa ) : ?>
										<a dd-bind:href="whatsappUrl" target="_blank" rel="noopener noreferrer">
											<span class="dd-pf__ico dd-pf__ico--green" aria-hidden="true"><?php Icons::e( 'whatsapp' ); ?></span>
											<span class="dd-pf__contact-text"><span class="dd-pf__contact-label">WhatsApp</span><span class="dd-pf__contact-value" dd-text="whatsappText"></span></span>
											<span class="dd-pf__contact-go" aria-hidden="true"><?php Icons::e( 'next', '', 2.25 ); ?></span>
										</a>
									<?php endif; ?>
									<?php if ( $dd_phone ) : ?>
										<a dd-bind:href="phoneUrl">
											<span class="dd-pf__ico dd-pf__ico--amber" aria-hidden="true"><?php Icons::e( 'phone' ); ?></span>
											<span class="dd-pf__contact-text"><span class="dd-pf__contact-label">Telefone</span><span class="dd-pf__contact-value" dd-text="phoneText"></span></span>
											<span class="dd-pf__contact-go" aria-hidden="true"><?php Icons::e( 'next', '', 2.25 ); ?></span>
										</a>
									<?php endif; ?>
									<?php if ( '' !== $dd_email ) : ?>
										<a href="mailto:<?php echo esc_attr( $dd_email ); ?>">
											<span class="dd-pf__ico dd-pf__ico--blue" aria-hidden="true"><?php Icons::e( 'mail' ); ?></span>
											<span class="dd-pf__contact-text"><span class="dd-pf__contact-label">E-mail</span><span class="dd-pf__contact-value"><?php echo esc_html( $dd_email ); ?></span></span>
											<span class="dd-pf__contact-go" aria-hidden="true"><?php Icons::e( 'next', '', 2.25 ); ?></span>
										</a>
									<?php endif; ?>
								</div>
							</section>
						<?php endif; ?>
					</div>
				</div>
			</div>

			<?php PoweredBy::render( 'perfil' ); ?>
		</div>
	</div>
</div>
