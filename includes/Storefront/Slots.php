<?php
/**
 * Encaixes (slots) com nome nos modelos da loja: o PRO e as extensões põem
 * ali o seu HTML, com diretivas dd-* (o Alpine da loja).
 *
 *   Slots::add( 'product_card_badges', function ( array $ctx ) {
 *       echo '<span class="dd-badge">Vegano</span>';
 *   } );
 *
 * É uma ação do WordPress: drope_delivery_storefront_slot_<nome> ($ctx).
 * Sem ninguém ouvindo, o encaixe não custa nada e não deixa HTML nenhum.
 * Com saída, ela vai dentro de <div class="dd-slot" data-dd-slot="<nome>">
 * (ou <span>, nos encaixes em linha), com display:contents.
 *
 * Cache de página: o HTML da loja é o mesmo para todos. Nada pessoal no que
 * sai daqui; dado do cliente vem pelo JS/REST (api da loja, docs §7.2).
 *
 * Encaixes da camada (folha do produto, sacola, checkout, pedido, telas) ficam
 * dentro dos componentes do Alpine: o HTML usa as variáveis de lá (product,
 * co, order...). Os da página (store_top, product_card_*) são HTML do
 * servidor, iguais para todos.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Hook;

defined( 'ABSPATH' ) || exit;

final class Slots {

	public const HOOK_PREFIX = 'drope_delivery_storefront_slot_';

	/**
	 * Encaixes do núcleo: nome => onde fica (e o que o $ctx e o Alpine têm ali).
	 * Um modelo trocado pelo tema (Templates::locate) pode não ter o encaixe.
	 */
	public const NAMES = array(
		'store_top'             => 'Página da loja, no topo (depois da situação, dos avisos e dos atalhos). $ctx: config, static (true no editor: sem Alpine).',
		'product_card_badges'   => 'Cartão do produto, junto dos selos da foto (em linha). $ctx: product (Catalog\\Menu), layout grid|row.',
		'product_card_price'    => 'Cartão do produto, abaixo do preço. $ctx: product, layout.',
		'product_row_price'     => 'Cartão em linha desenhado no navegador (busca, "Peça também"), abaixo do preço. Alpine: p (produto, com p.ext).',
		'product_sheet_badges'  => 'Folha do produto (#/produto), junto dos selos da foto (em linha). Alpine: product (com product.ext).',
		'product_sheet_price'   => 'Folha do produto (#/produto), abaixo do preço. Alpine: product (com product.ext), qty.',
		'product_sheet_actions' => 'Folha do produto, acima da quantidade e do botão Adicionar. Alpine: product, qty, canAdd.',
		'cart'                  => 'Sacola (#/sacola), abaixo dos itens. Alpine: co ($store.checkout), $store.cart.',
		'checkout_schedule'     => 'Checkout (#/checkout), logo depois do "Tipo de pedido": o "Quando?" (agora ou agendar). Alpine: co.',
		'checkout_payment'      => 'Pagamento (#/pagamento), abaixo das formas de pagamento. Alpine: co.',
		'order_confirmation'    => 'Pedido recém-feito, abaixo do "Pedido realizado!" (só na hora do pedido). $ctx: page. Alpine: order, fresh.',
		'tracking'              => 'Acompanhamento do pedido, abaixo das ações. $ctx: page (página própria ou tela por cima). Alpine: order, scene, finished.',
		'orders'                => '"Meus pedidos" (#/pedidos), depois da lista. Alpine: $store.orders.',
		'orders_item'           => '"Meus pedidos" (#/pedidos), em cada pedido, depois dos botões "Detalhes" e "Repetir pedido". Alpine: o (o pedido salvo: token, number, status{done, cancelled}, merged_into), $store.orders.',
		'promos'                => 'Promoções (#/promos), no topo. Alpine: list (cupons públicos).',
		'profile'               => 'Perfil da loja (#/perfil), logo depois dos contatos. Alpine: c (config).',
		'profile_main'          => 'Perfil da loja (#/perfil), na coluna do meio, depois do cartão "Fidelidade e prêmios": cartões inteiros (.dd-pf__card). No celular os cartões seguem a propriedade order (Fidelidade 1, Horários 2...). Alpine: c (config).',
		'profile_facts'         => 'Perfil da loja (#/perfil), no topo, antes dos destaques (tempo de entrega e pedido mínimo): uma lista .dd-pf__facts. Alpine: c (config).',
		'float'                 => 'Botões flutuantes no canto de baixo à direita (só no cardápio, em Promoções, Pedidos e no Perfil; nunca na sacola, no checkout ou no pedido). O núcleo põe acima da barra de baixo e da barra "Ver sacola". Um botão redondo de 56px por extensão. $ctx: config. Alpine: $store.dd, $store.cart.',
		'layer'                 => 'Fim da camada global (#dd-layer): telas e janelas inteiras de extensões (use routes.add). $ctx: config.',
	);

	/** Alguém ouve este encaixe? */
	public static function has( string $name ): bool {
		return false !== has_action( self::HOOK_PREFIX . $name );
	}

	/**
	 * Põe uma função no encaixe (atalho do add_action).
	 *
	 * @param callable $callback recebe array $ctx e imprime o HTML.
	 */
	public static function add( string $name, callable $callback, int $priority = 10 ): void {
		add_action( self::HOOK_PREFIX . $name, $callback, $priority, 1 );
	}

	/**
	 * HTML do encaixe ('' quando ninguém ouve ou ninguém imprimiu nada).
	 *
	 * @param string $tag div (bloco) ou span (em linha, dentro de texto ou selos).
	 */
	public static function capture( string $name, array $ctx = array(), string $tag = 'div' ): string {
		$hook = self::HOOK_PREFIX . $name;
		if ( false === has_action( $hook ) ) {
			return '';
		}

		$depth = Hook::depth();
		ob_start();
		try {
			/**
			 * Encaixe da loja: imprima o HTML (diretivas dd-* valem dentro dos componentes).
			 *
			 * @param array $ctx dados do servidor naquele ponto (ex.: product).
			 */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $hook = HOOK_PREFIX (drope_delivery_storefront_slot_) + nome do encaixe.
			do_action( $hook, $ctx );
		} catch ( \Throwable $e ) {
			ob_end_clean();
			Hook::failed( $hook, $e, $depth );
			return '';
		}
		$html = trim( (string) ob_get_clean() );
		if ( '' === $html ) {
			return '';
		}

		$tag = 'span' === $tag ? 'span' : 'div';
		return '<' . $tag . ' class="dd-slot" data-dd-slot="' . esc_attr( $name ) . '">' . $html . '</' . $tag . '>';
	}

	/** Imprime o encaixe (nada quando ninguém ouve). */
	public static function render( string $name, array $ctx = array(), string $tag = 'div' ): void {
		echo self::capture( $name, $ctx, $tag ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML de quem ouve o encaixe (cada um escapa o seu).
	}
}
