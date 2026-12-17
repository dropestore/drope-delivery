<?php
/**
 * Menu do painel (montado aqui e enviado ao React).
 *
 * Cada item tem a capacidade exigida e o recurso (módulo). Recurso que o site
 * ainda não tem aparece com a etiqueta PRO/Addon e abre a tela de upgrade
 * (só para quem administra a loja; a equipe não vê propaganda).
 *
 * Extensões mexem no menu pelo filtro "drope_delivery_admin_nav":
 *
 *   add_filter( 'drope_delivery_admin_nav', function ( array $groups ) {
 *       $groups['integracoes']['items'][] = array(
 *           'label' => 'Meu ERP', 'href' => '/dashboard/meu-erp', 'icon' => 'Plug',
 *           'can' => 'drope_manage', 'module' => 'meu_erp',
 *       );
 *       return $groups;
 *   } );
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Core\Hook;
use DropeDelivery\Core\Modules;

defined( 'ABSPATH' ) || exit;

final class Navigation {

	/** Definição completa (antes do filtro por permissão). */
	public static function definition(): array {
		$groups = array(
			'operacao'    => array(
				'label' => 'Operação',
				'items' => array(
					array( 'label' => 'Início', 'href' => '/dashboard', 'icon' => 'LayoutDashboard', 'can' => Capabilities::REPORTS, 'module' => 'dashboard', 'description' => 'Resumo do dia, pedidos ao vivo e próximos passos', 'keywords' => 'inicio home resumo painel vendas hoje' ),
					array( 'label' => 'Pedidos', 'href' => '/dashboard/gerenciar-pedidos', 'icon' => 'ClipboardList', 'can' => Capabilities::ORDERS, 'module' => 'orders', 'badge' => 'active_orders', 'description' => 'Gestor de pedidos em tempo real', 'keywords' => 'pedidos gestor kanban cozinha entrega novo' ),
					array( 'label' => 'PDV (Balcão)', 'href' => '/dashboard/pos', 'icon' => 'ShoppingCart', 'can' => Capabilities::ORDERS, 'module' => 'pos', 'description' => 'Lance pedidos do balcão, telefone e WhatsApp', 'keywords' => 'pdv caixa balcao venda telefone' ),
					array( 'label' => 'Cozinha (KDS)', 'href' => '/dashboard/kds', 'icon' => 'ChefHat', 'can' => Capabilities::KITCHEN, 'module' => 'kds', 'description' => 'Tela da cozinha para TV ou tablet', 'keywords' => 'kds cozinha tela preparo' ),
					array( 'label' => 'Mesas', 'href' => '/dashboard/tables', 'icon' => 'LayoutGrid', 'can' => Capabilities::ORDERS, 'module' => 'tables', 'description' => 'Mesas, comandas e QR Code', 'keywords' => 'mesas comanda qr salao' ),
				),
			),
			'cardapio'    => array(
				'label' => 'Cardápio',
				'items' => array(
					array( 'label' => 'Produtos', 'href' => '/dashboard/products', 'icon' => 'Package', 'can' => Capabilities::CATALOG, 'module' => 'catalog', 'description' => 'Produtos, preços e fotos', 'keywords' => 'produtos cardapio preco foto item' ),
					array( 'label' => 'Categorias', 'href' => '/dashboard/categories', 'icon' => 'Tag', 'can' => Capabilities::CATALOG, 'module' => 'catalog', 'description' => 'Organize o cardápio em categorias', 'keywords' => 'categorias secoes ordem' ),
					array( 'label' => 'Adicionais', 'href' => '/dashboard/global-extras', 'icon' => 'Layers', 'can' => Capabilities::CATALOG, 'module' => 'catalog', 'description' => 'Grupos de adicionais e opções', 'keywords' => 'adicionais extras opcoes complementos sabores' ),
					array( 'label' => 'Ofertas no carrinho', 'href' => '/dashboard/order-bumps', 'icon' => 'Zap', 'can' => Capabilities::CATALOG, 'module' => 'order_bumps', 'description' => 'Sugira itens antes de fechar o pedido', 'keywords' => 'order bump oferta upsell carrinho' ),
					array( 'label' => 'Estoque', 'href' => '/dashboard/estoque', 'icon' => 'Boxes', 'can' => Capabilities::CATALOG, 'module' => 'stock', 'description' => 'Controle de estoque', 'keywords' => 'estoque quantidade acabou' ),
				),
			),
			'vendas'      => array(
				'label' => 'Vendas',
				'items' => array(
					array( 'label' => 'Histórico', 'href' => '/dashboard/orders', 'icon' => 'History', 'can' => Capabilities::ORDERS, 'module' => 'orders', 'description' => 'Todos os pedidos, com filtros', 'keywords' => 'historico pedidos antigos busca' ),
					array( 'label' => 'Pedidos abandonados', 'href' => '/dashboard/pedidos-abandonados', 'icon' => 'ShoppingBag', 'can' => Capabilities::MANAGE, 'module' => 'abandoned', 'description' => 'Quem começou e não terminou o pedido', 'keywords' => 'abandonado carrinho recuperar' ),
					array( 'label' => 'Relatórios', 'href' => '/dashboard/reports', 'icon' => 'BarChart3', 'can' => Capabilities::REPORTS, 'module' => 'reports', 'description' => 'Faturamento, produtos e clientes', 'keywords' => 'relatorios faturamento graficos vendas' ),
					array( 'label' => 'Etapas do pedido', 'href' => '/dashboard/order-statuses', 'icon' => 'ListOrdered', 'can' => Capabilities::MANAGE, 'module' => 'order_statuses', 'description' => 'Etapas e cores do fluxo de pedidos', 'keywords' => 'etapas status fluxo' ),
				),
			),
			'clientes'    => array(
				'label' => 'Clientes e marketing',
				'items' => array(
					array( 'label' => 'Clientes', 'href' => '/dashboard/customers', 'icon' => 'Users', 'can' => Capabilities::MANAGE, 'module' => 'customers', 'description' => 'Quem compra, quanto e quando', 'keywords' => 'clientes contatos telefone' ),
					array( 'label' => 'Cupons', 'href' => '/dashboard/coupons', 'icon' => 'Ticket', 'can' => Capabilities::MANAGE, 'module' => 'coupons', 'description' => 'Cupons de desconto e frete grátis', 'keywords' => 'cupons desconto promocao frete gratis' ),
					array( 'label' => 'Fidelização', 'href' => '/dashboard/fidelidade', 'icon' => 'Gift', 'can' => Capabilities::MANAGE, 'module' => '', 'description' => 'Boas-vindas, roleta, raspadinha, fidelidade, cashback, indicação e VIP', 'keywords' => 'fidelidade fidelizacao roleta raspadinha cashback vip indicacao boas-vindas jogos premios' ),
					array( 'label' => 'Campanhas', 'href' => '/dashboard/campaigns', 'icon' => 'Megaphone', 'can' => Capabilities::MANAGE, 'module' => 'campaigns', 'description' => 'Promoções pelo WhatsApp', 'keywords' => 'campanhas disparo whatsapp marketing' ),
					array( 'label' => 'App e notificações', 'href' => '/dashboard/app', 'icon' => 'Smartphone', 'can' => Capabilities::MANAGE, 'module' => 'app', 'description' => 'Notificações para o cliente e app da equipe', 'keywords' => 'app pwa notificacoes push celular instalar equipe pdv' ),
					array( 'label' => 'Avaliações', 'href' => '/dashboard/reviews', 'icon' => 'Star', 'can' => Capabilities::MANAGE, 'module' => 'reviews', 'description' => 'Notas e comentários dos clientes', 'keywords' => 'avaliacoes estrelas google' ),
				),
			),
			'equipe'      => array(
				'label' => 'Equipe',
				'items' => array(
					array( 'label' => 'Funcionários', 'href' => '/dashboard/employees', 'icon' => 'UserCog', 'can' => 'manage_options', 'module' => 'employees', 'description' => 'Acessos da sua equipe', 'keywords' => 'funcionarios equipe acesso atendente gerente' ),
					array( 'label' => 'Entregadores', 'href' => '/dashboard/drivers', 'icon' => 'Truck', 'can' => Capabilities::MANAGE, 'module' => 'drivers', 'description' => 'Motoboys e entregas', 'keywords' => 'entregadores motoboy entregas' ),
				),
			),
			'integracoes' => array(
				'label' => 'Integrações',
				'items' => array(
					array( 'label' => 'WhatsApp e CRM', 'href' => '/dashboard/whatsapp', 'icon' => 'MessageCircle', 'can' => Capabilities::MANAGE, 'module' => 'crm', 'description' => 'Conecte o Drope CRM e avise pelo WhatsApp', 'keywords' => 'whatsapp crm drope mensagens' ),
					array( 'label' => 'Atendente IA', 'href' => '/dashboard/ai-agent', 'icon' => 'Bot', 'can' => Capabilities::MANAGE, 'module' => 'ai_agent', 'description' => 'Robô que atende no WhatsApp', 'keywords' => 'ia robo atendente inteligencia artificial' ),
					array( 'label' => 'Pixels', 'href' => '/dashboard/pixels', 'icon' => 'Radar', 'can' => Capabilities::MANAGE, 'module' => 'pixels', 'description' => 'Meta, Google e TikTok', 'keywords' => 'pixel meta facebook google tiktok conversoes' ),
					array( 'label' => 'API e IA (MCP)', 'href' => '/dashboard/api-tokens', 'icon' => 'Key', 'can' => 'manage_options', 'module' => 'mcp', 'description' => 'Integrações e assistentes de IA', 'keywords' => 'api token chave integracao mcp chatgpt claude ia' ),
					array( 'label' => 'Webhooks', 'href' => '/dashboard/webhooks', 'icon' => 'Webhook', 'can' => 'manage_options', 'module' => 'webhooks', 'description' => 'Avise outros sistemas a cada pedido', 'keywords' => 'webhooks n8n zapier make erp' ),
					array( 'label' => 'WooCommerce', 'href' => '/dashboard/woocommerce', 'icon' => 'ShoppingCart', 'can' => 'manage_options', 'module' => 'woocommerce', 'description' => 'Gateways de pagamento do WooCommerce no seu checkout', 'keywords' => 'woocommerce gateway pagamento stripe paypal pagbank asaas mercado pago cartao' ),
				),
			),
			'loja'        => array(
				'label' => 'Minha loja',
				'items' => array(
					array( 'label' => 'Configurações', 'href' => '/dashboard/store', 'icon' => 'Settings', 'can' => Capabilities::MANAGE, 'module' => '', 'description' => 'Dados, aparência, entrega e pagamentos', 'keywords' => 'configuracoes loja logo cores entrega pagamento pix' ),
					array( 'label' => 'Horários', 'href' => '/dashboard/store/hours', 'icon' => 'Clock', 'can' => Capabilities::MANAGE, 'module' => '', 'description' => 'Quando a loja abre e fecha', 'keywords' => 'horarios funcionamento abrir fechar' ),
					array( 'label' => 'Páginas e Elementor', 'href' => '/dashboard/paginas', 'icon' => 'LayoutTemplate', 'can' => 'manage_options', 'module' => '', 'description' => 'Páginas da loja, Elementor e blocos', 'keywords' => 'paginas elementor blocos shortcode tema' ),
					array( 'label' => 'Histórico de alterações', 'href' => '/dashboard/historico', 'icon' => 'FileClock', 'can' => 'manage_options', 'module' => 'audit', 'description' => 'Quem mudou o quê', 'keywords' => 'auditoria historico alteracoes log' ),
					array( 'label' => 'Extensões e licenças', 'href' => '/dashboard/extensoes', 'icon' => 'Puzzle', 'can' => 'manage_options', 'module' => '', 'description' => 'PRO, extensões e licenças deste site', 'keywords' => 'extensoes addons pro licenca ativar comprar completo' ),
				),
			),
		);

		/**
		 * Menu do painel. Itens: label, href, icon (nome do ícone lucide), can,
		 * module, description, keywords, badge ('active_orders' ou a chave de um
		 * contador do filtro drope_delivery_nav_badges, Store\LiveStatus::badges).
		 *
		 * @param array $groups
		 */
		return (array) Hook::filter( 'drope_delivery_admin_nav', $groups );
	}

	/** Menu do usuário atual, no formato do React. */
	public static function forCurrentUser(): array {
		$isOwner = current_user_can( 'manage_options' );
		$out     = array();

		foreach ( self::definition() as $group ) {
			$items = array();
			foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
				$can = (string) ( $item['can'] ?? Capabilities::MANAGE );
				if ( '' !== $can && ! current_user_can( $can ) ) {
					continue;
				}

				$module = (string) ( $item['module'] ?? '' );
				$locked = null;
				if ( '' !== $module && ! Modules::active( $module ) ) {
					if ( ! $isOwner ) {
						continue; // a equipe não vê o que a loja não tem.
					}
					$info   = Modules::info( $module );
					$locked = 'pro' === ( $info['product'] ?? 'pro' ) ? 'pro' : 'addon';
				}

				$items[] = array(
					'label'       => (string) $item['label'],
					'href'        => (string) $item['href'],
					'icon'        => (string) ( $item['icon'] ?? 'Circle' ),
					'description' => (string) ( $item['description'] ?? '' ),
					'keywords'    => (string) ( $item['keywords'] ?? '' ),
					'badge'       => $item['badge'] ?? null,
					'locked'      => $locked,
					'external'    => ! empty( $item['external'] ),
				);
			}
			if ( ! empty( $items ) ) {
				$out[] = array(
					'label' => (string) ( $group['label'] ?? '' ),
					'items' => $items,
				);
			}
		}

		return $out;
	}

	/**
	 * Primeira tela para o usuário. Cozinha: o KDS (sem a extensão, a tela
	 * travada explica, sem propaganda para a equipe). Entregador: as entregas.
	 * Quem não vê relatórios (atendente) começa nos pedidos: o Início mostra
	 * faturamento.
	 */
	public static function homePath(): string {
		$role = Capabilities::panelRole();
		if ( 'kitchen' === $role ) {
			return '/dashboard/kds';
		}
		if ( 'driver' === $role ) {
			return '/dashboard/entregas';
		}
		if ( ! current_user_can( Capabilities::REPORTS ) ) {
			return '/dashboard/gerenciar-pedidos';
		}
		return '/dashboard';
	}
}
