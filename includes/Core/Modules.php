<?php
/**
 * Recursos (módulos) do DROPE Delivery e quem libera cada um.
 *
 *  core   vem no plugin grátis e está sempre ligado.
 *  pro    vem no DROPE Delivery PRO (liga quando o PRO está ativo e licenciado).
 *  addon  vem numa extensão própria (Roleta, Cashback, App, KDS, Mesas, WooCommerce...).
 *
 * Estratégia (o que é grátis, PRO ou extensão, e por quê): docs/produtos.md.
 *
 * O grátis mostra todos os recursos no menu: os que o site ainda não tem
 * abrem a tela "Liberar recurso" com o que ele faz e onde conseguir. O código
 * dos recursos pagos NÃO está aqui: fica no PRO e nos addons.
 *
 * PRO e addons ligam os seus recursos com Modules::enable(['kds']) quando a
 * licença do site estiver válida. Addons de terceiros também podem registrar
 * recursos novos com Modules::register(): a tela "Liberar recurso" deles fala
 * da extensão que os traz (third_party), sem oferta da DROPE.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

defined( 'ABSPATH' ) || exit;

final class Modules {

	/** Onde comprar (página do produto na DROPE). */
	public const STORE_URL = 'https://dropestore.com/drope-delivery/';

	/** @var array<string, array<string, mixed>> */
	private static array $catalog = array();

	/** @var array<string, bool> */
	private static array $enabled = array();

	/** @var array<string, true> recursos que não estão no catálogo do núcleo (register() de terceiros) */
	private static array $custom = array();

	private static bool $loaded = false;

	/** Pacote com o PRO e todas as extensões ("DROPE Delivery Completo"). */
	public const BUNDLE_URL = 'https://dropestore.com/drope-delivery/#completo';

	/**
	 * O Completo já está à venda? Enquanto não houver o produto no servidor de licenças (e uma chave que libere tudo,
	 * docs/produtos.md §3), o painel não mostra a oferta.
	 */
	public const BUNDLE_RELEASED = false;

	/** Grupos das extensões na tela de Extensões. */
	public const CATEGORIES = array(
		'fidelizacao' => 'Fidelização e jogos',
		'vendas'      => 'Vendas e marketing',
		'operacao'    => 'Operação',
		'integracoes' => 'Integrações',
	);

	/**
	 * Produtos que liberam recursos: o grátis, o PRO e as extensões pagas.
	 *
	 * released: false = ainda não está à venda (a tela mostra "Em breve" em vez de "Comprar"). As 16 extensões saem à
	 * venda no lançamento da 3.0 (decisão do dono em 2026-12-17).
	 * Estratégia e catálogo completo: docs/produtos.md.
	 */
	public static function products(): array {
		$addon = static fn ( string $slug, string $name, string $anchor, string $category, string $description, bool $released = true ): array => array(
			'name'        => $name,
			'url'         => self::STORE_URL . '#' . $anchor,
			'plugin'      => $slug . '/' . $slug . '.php',
			'category'    => $category,
			'description' => $description,
			'released'    => $released,
		);

		return array(
			'core'                             => array(
				'name' => 'DROPE Delivery',
				'url'  => self::STORE_URL,
			),
			'pro'                              => array(
				'name'        => 'DROPE Delivery PRO',
				'url'         => self::STORE_URL . '#pro',
				'plugin'      => 'drope-delivery-pro/drope-delivery-pro.php',
				'description' => 'Para vender mais e operar sem aperto: pagamento online, pedidos agendados, estoque, atacado e pack, ofertas no carrinho, entregadores, equipe, taxa por distância, WhatsApp automático, relatórios, impressão automática e assistentes de IA (MCP).',
				'released'    => true,
			),

			// ── Fidelização e jogos ─────────────────────────────────────────
			'drope-delivery-roleta-addon'      => $addon( 'drope-delivery-roleta-addon', 'DROPE Delivery Roleta', 'roleta', 'fidelizacao', 'Roleta de prêmios para o cliente girar na loja e depois do pedido: cupom de desconto, frete grátis ou crédito na carteira, com as chances que você define.' ),
			'drope-delivery-raspadinha-addon'  => $addon( 'drope-delivery-raspadinha-addon', 'DROPE Delivery Raspadinha', 'raspadinha', 'fidelizacao', 'Raspadinha virtual: a cada pedido, o cliente raspa com o dedo e descobre o prêmio.' ),
			'drope-delivery-fidelidade-addon'  => $addon( 'drope-delivery-fidelidade-addon', 'DROPE Delivery Fidelidade', 'fidelidade', 'fidelizacao', 'Cartão fidelidade digital: a cada pedido um selo e, ao completar, um prêmio. O cliente acompanha pelo celular.' ),
			'drope-delivery-cashback-addon'    => $addon( 'drope-delivery-cashback-addon', 'DROPE Delivery Cashback', 'cashback', 'fidelizacao', 'Parte de cada compra volta como saldo para o próximo pedido, com validade e uso automático no checkout.' ),
			'drope-delivery-indicacao-addon'   => $addon( 'drope-delivery-indicacao-addon', 'DROPE Delivery Indicação', 'indicacao', 'fidelizacao', 'Indique e ganhe: cada cliente tem um código para indicar amigos; o amigo ganha desconto no primeiro pedido e quem indicou ganha crédito na carteira.' ),
			'drope-delivery-vip-addon'         => $addon( 'drope-delivery-vip-addon', 'DROPE Delivery VIP', 'vip', 'fidelizacao', 'Níveis VIP (Bronze, Prata, Ouro): quem compra mais sobe de nível e ganha um cupom de prêmio a cada nível novo e, com o Cashback, mais cashback em cada pedido.' ),

			// ── Vendas e marketing ──────────────────────────────────────────
			'drope-delivery-app-addon'         => $addon( 'drope-delivery-app-addon', 'DROPE Delivery App', 'app', 'vendas', 'Notificações no celular do cliente (andamento do pedido e promoções), convite para instalar o app da loja e o app da equipe, com PDV, pedidos e aviso de pedido novo.' ),
			'drope-delivery-recuperacao-addon' => $addon( 'drope-delivery-recuperacao-addon', 'DROPE Delivery Recuperação', 'recuperacao', 'vendas', 'Recupere pedidos abandonados: veja quem largou a sacola e chame de volta pelo WhatsApp, com um clique ou sozinho.' ),
			'drope-delivery-campanhas-addon'   => $addon( 'drope-delivery-campanhas-addon', 'DROPE Delivery Campanhas', 'campanhas', 'vendas', 'Campanhas no WhatsApp para públicos prontos: quem sumiu, quem mais compra, aniversariantes. Com o resultado de cada envio.' ),
			'drope-delivery-avaliacoes-addon'  => $addon( 'drope-delivery-avaliacoes-addon', 'DROPE Delivery Avaliações', 'avaliacoes', 'vendas', 'Peça avaliação depois de cada entrega, mostre as estrelas na loja e leve os clientes felizes para o Google.' ),
			'drope-delivery-ia-addon'          => $addon( 'drope-delivery-ia-addon', 'DROPE Delivery Atendente IA', 'ia', 'vendas', 'Um atendente com IA no WhatsApp: responde 24 horas, conhece o cardápio, manda o link e passa para um humano quando precisa. Exige o DROPE Delivery PRO.' ),

			// ── Operação ────────────────────────────────────────────────────
			'drope-delivery-kds-addon'         => $addon( 'drope-delivery-kds-addon', 'DROPE Delivery KDS', 'kds', 'operacao', 'Tela da cozinha: pedidos chegam na TV ou tablet, com tempo de preparo, alerta sonoro e toque para avançar.' ),
			'drope-delivery-mesas-addon'       => $addon( 'drope-delivery-mesas-addon', 'DROPE Delivery Mesas', 'mesas', 'operacao', 'Mesas e comandas com QR Code: o cliente pede pelo celular na mesa e a conta fecha no caixa.' ),

			// ── Integrações ─────────────────────────────────────────────────
			'drope-delivery-woocommerce-addon' => $addon( 'drope-delivery-woocommerce-addon', 'DROPE Delivery WooCommerce', 'woocommerce', 'integracoes', 'Use no checkout do DROPE Delivery os gateways de pagamento do WooCommerce (Mercado Pago, Stripe, PagBank, PayPal, Asaas e outros), sem mudar o visual nem o fluxo.' ),
			'drope-delivery-webhook-addon'     => $addon( 'drope-delivery-webhook-addon', 'DROPE Delivery Webhook', 'webhooks', 'integracoes', 'Avise outros sistemas (ERP, n8n, Zapier, Make) a cada pedido, pagamento ou mudança de etapa, com assinatura e reenvio automático.' ),
			'drope-delivery-api-addon'         => $addon( 'drope-delivery-api-addon', 'DROPE Delivery API', 'api', 'integracoes', 'API REST para integrar a sua loja com ERP, BI, planilhas, n8n e Make: pedidos, produtos, clientes e cupons.' ),
		);
	}

	private static function load(): void {
		if ( self::$loaded ) {
			return;
		}
		self::$loaded = true;

		foreach ( self::defaults() as $key => $module ) {
			self::$catalog[ $key ] = $module;
			if ( 'core' === $module['product'] ) {
				self::$enabled[ $key ] = true;
			}
		}

		/**
		 * Addons de terceiros registram recursos novos aqui.
		 *
		 * @param array $catalog
		 */
		$extra = apply_filters( 'drope_delivery_modules', array() );
		foreach ( (array) $extra as $key => $module ) {
			self::register( (string) $key, (array) $module );
		}
	}

	/**
	 * Registra um recurso (addons de terceiros).
	 *
	 * @param array{title:string, description?:string, product?:string, icon?:string, bullets?:string[]} $module
	 */
	public static function register( string $key, array $module ): void {
		self::load();
		if ( ! isset( self::$catalog[ $key ] ) ) {
			self::$custom[ $key ] = true;
		}
		self::$catalog[ $key ] = array_merge(
			array(
				'title'       => $key,
				'description' => '',
				'product'     => 'core',
				'icon'        => 'Puzzle',
				'bullets'     => array(),
			),
			self::$catalog[ $key ] ?? array(),
			$module
		);
	}

	/** Liga recursos (chamado pelo PRO e addons com licença válida). */
	public static function enable( array $keys ): void {
		self::load();
		foreach ( $keys as $key ) {
			self::$enabled[ (string) $key ] = true;
		}
	}

	public static function disable( array $keys ): void {
		self::load();
		foreach ( $keys as $key ) {
			unset( self::$enabled[ (string) $key ] );
		}
	}

	public static function active( string $key ): bool {
		self::load();
		if ( '' === $key ) {
			return true;
		}
		/**
		 * Permite ligar/desligar um recurso por código.
		 *
		 * @param bool   $active
		 * @param string $key
		 */
		return (bool) apply_filters( 'drope_delivery_module_active', ! empty( self::$enabled[ $key ] ), $key );
	}

	/** Dados de um recurso para a tela "Liberar recurso". */
	public static function info( string $key ): array {
		self::load();
		$module = self::$catalog[ $key ] ?? array( 'title' => 'Este recurso', 'product' => 'pro' );
		if ( isset( self::$custom[ $key ] ) ) {
			$thirdParty = self::thirdParty( $key, $module );
			if ( null !== $thirdParty ) {
				return $thirdParty;
			}
		}
		$products = self::products();
		$product  = $products[ $module['product'] ] ?? $products['pro'];

		$installed = ! empty( $product['plugin'] ) && file_exists( WP_PLUGIN_DIR . '/' . $product['plugin'] );
		$active    = ! empty( $product['plugin'] ) && function_exists( 'is_plugin_active' ) && is_plugin_active( $product['plugin'] );

		return array_merge(
			$module,
			array(
				'key'               => $key,
				'product_name'      => $product['name'],
				'product_url'       => $product['url'],
				'product_installed' => $installed,
				'product_active'    => $active,
				// Extensão que ainda não está à venda: "Em breve" em vez de "Comprar".
				'product_released'  => (bool) ( $product['released'] ?? true ),
				'active'            => self::active( $key ),
			)
		);
	}

	/**
	 * Recurso de uma extensão de outro desenvolvedor: a extensão que o traz (o
	 * id dela em "product", ou o recurso em "modules" do Extensions::register).
	 * null = é do PRO ou de uma extensão da DROPE (a tela de sempre).
	 */
	private static function thirdParty( string $key, array $module ): ?array {
		$product  = (string) ( $module['product'] ?? '' );
		$products = self::products();
		if ( 'core' !== $product && isset( $products[ $product ] ) ) {
			return null;
		}

		$ext = null;
		foreach ( Extensions::all() as $id => $candidate ) {
			if ( (string) $id === $product || in_array( $key, array_map( 'strval', (array) ( $candidate['modules'] ?? array() ) ), true ) ) {
				$ext = $candidate;
				break;
			}
		}
		if ( null !== $ext && ( ! empty( $ext['official'] ) || isset( $products[ (string) $ext['id'] ] ) ) ) {
			return null;
		}

		return array_merge(
			$module,
			array(
				'key'               => $key,
				'product'           => null !== $ext ? (string) $ext['id'] : $product,
				'product_name'      => null !== $ext ? (string) $ext['name'] : '',
				'product_url'       => null !== $ext ? (string) $ext['url'] : '',
				'product_author'    => null !== $ext ? (string) $ext['author'] : '',
				'product_installed' => null !== $ext,
				'product_active'    => null !== $ext,
				'product_released'  => true,
				'third_party'       => true,
				'active'            => self::active( $key ),
			)
		);
	}

	/** Mapa { recurso: ligado? } para o painel. */
	public static function map(): array {
		self::load();
		$out = array();
		foreach ( array_keys( self::$catalog ) as $key ) {
			$out[ $key ] = self::active( $key );
		}
		return $out;
	}

	/** Catálogo completo (para a tela de Extensões). */
	public static function all(): array {
		self::load();
		$out = array();
		foreach ( array_keys( self::$catalog ) as $key ) {
			$out[ $key ] = self::info( $key );
		}
		return $out;
	}

	/** PRO licenciado ou algum recurso PRO ligado? (mostra "PRO" no painel). */
	public static function isPro(): bool {
		self::load();
		if ( Extensions::has( 'drope-delivery-pro' ) && Extensions::licensed( 'drope-delivery-pro' ) ) {
			return true;
		}
		foreach ( self::$catalog as $key => $module ) {
			if ( 'pro' === $module['product'] && self::active( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * O catálogo. Os textos aparecem na tela de upgrade, então falam a língua
	 * do lojista: o que o recurso resolve, em frases curtas.
	 *
	 * A ordem dentro de cada produto é a ordem de importância (é a ordem da vitrine).
	 */
	private static function defaults(): array {
		$m = static fn ( string $product, string $title, string $icon, string $description, array $bullets ): array => array(
			'product'     => $product,
			'title'       => $title,
			'icon'        => $icon,
			'description' => $description,
			'bullets'     => $bullets,
		);

		return array(
			// ── Grátis ──────────────────────────────────────────────────────
			'dashboard'      => array( 'product' => 'core', 'title' => 'Início', 'icon' => 'LayoutDashboard' ),
			'orders'         => array( 'product' => 'core', 'title' => 'Gestor de pedidos', 'icon' => 'ClipboardList' ),
			'pos'            => array( 'product' => 'core', 'title' => 'PDV (Balcão)', 'icon' => 'ShoppingCart' ),
			'catalog'        => array( 'product' => 'core', 'title' => 'Cardápio', 'icon' => 'Package' ),
			'storefront'     => array( 'product' => 'core', 'title' => 'Loja online com o seu link', 'icon' => 'Store' ),
			'payments'       => array( 'product' => 'core', 'title' => 'Pix e pagamento na entrega', 'icon' => 'QrCode' ),
			'customers'      => array( 'product' => 'core', 'title' => 'Clientes', 'icon' => 'Users' ),
			'coupons'        => array( 'product' => 'core', 'title' => 'Cupons de desconto', 'icon' => 'Ticket' ),
			'crm'            => array( 'product' => 'core', 'title' => 'WhatsApp com o Drope CRM', 'icon' => 'MessageCircle' ),
			'welcome'        => array( 'product' => 'core', 'title' => 'Boas-vindas', 'icon' => 'Sparkles' ),

			// ── PRO ─────────────────────────────────────────────────────────
			'gateways'       => $m( 'pro', 'Pagamento online', 'CreditCard', 'Pix com confirmação automática e cartão de crédito na loja, cobrados na sua conta do Mercado Pago. O pedido só entra na cozinha depois de pago.', array( 'Pix automático e cartão de crédito', 'O dinheiro cai direto na sua conta', 'Estorno pelo painel' ) ),
			'scheduling'     => $m( 'pro', 'Pedidos agendados', 'CalendarClock', 'Aceite pedidos para mais tarde ou outro dia, inclusive com a loja fechada, e receba na hora certa.', array( 'Horários disponíveis por dia', 'Limite de pedidos por horário', 'Lembrete antes da hora' ) ),
			'stock'          => $m( 'pro', 'Controle de estoque', 'Boxes', 'Estoque por produto, com baixa automática a cada pedido e pausa sozinha quando acaba. Nunca vende mais do que tem.', array( 'Baixa automática no pedido', 'Estoque baixo em destaque', 'Entradas, perdas e histórico' ) ),
			'labels'         => $m( 'pro', 'Etiquetas nos produtos', 'Tags', 'Destaque produtos com etiquetas prontas, como Novo, Mais pedido ou Vegano, ou com o texto e a cor que quiser. Promoção e Últimas unidades aparecem e somem sozinhas.', array( 'Etiquetas prontas e personalizadas', 'Promoção e Últimas unidades automáticas', 'Cores do seu jeito' ) ),
			'wholesale'      => $m( 'pro', 'Preço de atacado', 'Warehouse', 'Preço menor a partir de uma quantidade: o cliente vê a economia e o carrinho aplica sozinho.', array( 'Preço por unidade a partir de X itens', 'Aviso de economia no carrinho', 'Vale na loja e no PDV' ) ),
			'packs'          => $m( 'pro', 'Venda por pack', 'Package', 'Venda em pacotes ou caixas fechadas (6 latas, caixa com 12) com preço próprio, junto com a unidade.', array( 'Pack com preço especial', 'Unidade e pack no mesmo produto', 'O carrinho calcula o melhor preço' ) ),
			'order_bumps'    => $m( 'pro', 'Ofertas no carrinho', 'Zap', 'Sugira um item a mais antes de fechar o pedido (a batata, o refri, a sobremesa) e aumente o ticket médio.', array( 'Ofertas por produto, categoria ou valor do carrinho', 'Desconto especial na oferta', 'Relatório de quanto as ofertas venderam' ) ),
			'drivers'        => $m( 'pro', 'Entregadores', 'Truck', 'Cadastre os motoboys, distribua as entregas e acompanhe quem levou cada pedido e quanto recebe.', array( 'Entregador em cada pedido', 'Rota no Google Maps e Waze', 'Fechamento por entregador' ) ),
			'employees'      => $m( 'pro', 'Funcionários', 'UserCog', 'Dê acesso à sua equipe com o que cada um pode ver: atendente, caixa, cozinha e gerente.', array( 'Acessos por cargo', 'Atendente, caixa, cozinha e gerente', 'Histórico de quem fez o quê' ) ),
			'delivery_zones' => $m( 'pro', 'Taxa por distância e área', 'Map', 'Cobre a entrega pela distância (km) ou por áreas desenhadas no mapa, com pedido mínimo e tempo por região.', array( 'Faixas de km com preço', 'Áreas no mapa', 'Pedido mínimo e prazo por região' ) ),
			'reports'        => $m( 'pro', 'Relatórios completos', 'BarChart3', 'Faturamento, ticket médio, horários de pico, produtos campeões, clientes e formas de pagamento, com comparação de períodos.', array( 'Vendas por dia, hora e dia da semana', 'Ranking de produtos e categorias', 'Exportação em planilha' ) ),
			'printing'       => $m( 'pro', 'Impressão automática', 'Printer', 'Imprima o pedido sozinho na impressora térmica assim que ele chega ou é confirmado.', array( 'Impressoras de 58 e 80 mm', 'Vias para cozinha e balcão', 'Layout do cupom personalizável' ) ),
			'order_statuses' => $m( 'pro', 'Etapas do pedido', 'ListOrdered', 'Crie as suas etapas (recebido, em preparo, saiu para entrega...) com cores e mensagens próprias.', array( 'Etapas e cores do seu jeito', 'Mensagem ao cliente em cada etapa', 'Ordem do fluxo arrastando' ) ),
			'whatsapp'       => $m( 'pro', 'WhatsApp automático', 'MessageCircle', 'Mensagens do seu jeito em cada etapa do pedido, respostas automáticas (fora do horário, status do pedido) e modelos da API oficial do WhatsApp.', array( 'Mensagens personalizadas por etapa', 'Respostas automáticas', 'API oficial da Meta' ) ),
			'banners'        => $m( 'pro', 'Banners e vitrine', 'GalleryHorizontal', 'Banners rotativos no topo da loja levando para produtos, categorias ou promoções.', array( 'Carrossel no topo', 'Agendamento de banners', 'Link para produto ou categoria' ) ),
			'pixels'         => $m( 'pro', 'Pixels e conversões', 'Radar', 'Meta (Facebook/Instagram) com API de Conversões, Google Ads, GA4 e TikTok, para anunciar sabendo o que vende.', array( 'Compra registrada no servidor (sem perder venda)', 'Eventos do funil completo', 'Vários pixels por loja' ) ),
			'audit'          => $m( 'pro', 'Histórico de alterações', 'FileClock', 'Saiba o que mudou na loja, quem mudou, quando e de onde.', array( 'Preços, produtos e configurações', 'Quem cancelou ou editou pedidos', 'Filtros por pessoa e período' ) ),
			'mcp'            => $m( 'pro', 'Assistentes de IA (MCP)', 'Sparkles', 'Use a sua loja numa conversa com o ChatGPT, o Claude e outros assistentes de IA: consulte pedidos e relatórios, mude o cardápio e os preços e crie cupons.', array( 'Conecta com login no ChatGPT e no Claude', 'Só consultar ou consultar e alterar', 'Apagar e cancelar só com confirmação' ) ),

			// ── Extensões: fidelização e jogos ──────────────────────────────
			'wheel'          => $m( 'drope-delivery-roleta-addon', 'Roleta de prêmios', 'FerrisWheel', 'O cliente gira a roleta depois do pedido (ou ao entrar na loja) e ganha cupom de desconto, frete grátis ou crédito na carteira, com as chances que você define.', array( 'Prêmios e chances do seu jeito', 'Limite de giros por cliente', 'Prêmio vira cupom na hora' ) ),
			'scratch'        => $m( 'drope-delivery-raspadinha-addon', 'Raspadinha', 'TicketPercent', 'Uma raspadinha virtual que o cliente ganha a cada pedido e raspa com o dedo para descobrir o prêmio.', array( 'Raspar com o dedo, no celular', 'Prêmios com quantidade e validade', 'Uma raspadinha a cada pedido' ) ),
			'loyalty'        => $m( 'drope-delivery-fidelidade-addon', 'Cartão fidelidade', 'Stamp', 'Cartão de selos digital: a cada pedido o cliente ganha um selo e, ao completar, troca por um prêmio.', array( 'Selos por pedido ou por valor', 'Prêmio ao completar o cartão', 'Cliente acompanha pelo celular' ) ),
			'cashback'       => $m( 'drope-delivery-cashback-addon', 'Cashback', 'Coins', 'Devolva uma parte de cada compra como saldo para o próximo pedido e faça o cliente voltar.', array( 'Percentual por compra', 'Saldo com validade', 'Uso automático no checkout' ) ),
			'referral'       => $m( 'drope-delivery-indicacao-addon', 'Indique e ganhe', 'UserPlus', 'Cada cliente ganha um código e um link para indicar amigos: o amigo ganha desconto no primeiro pedido e quem indicou ganha crédito na carteira quando o pedido é concluído.', array( 'Código e link por cliente', 'Desconto para o amigo, crédito para quem indicou', 'Proteção contra fraude' ) ),
			'vip'            => $m( 'drope-delivery-vip-addon', 'Níveis VIP', 'Crown', 'Bronze, Prata, Ouro: quem compra mais sobe de nível, ganha um cupom de prêmio a cada nível novo e, com o Cashback, mais cashback em cada pedido.', array( 'Níveis por gasto ou por pedidos', 'Cashback extra e prêmio ao subir', 'O cliente vê o próprio nível' ) ),

			// ── Extensões: vendas e marketing ───────────────────────────────
			'app'            => $m( 'drope-delivery-app-addon', 'App e notificações', 'Smartphone', 'A loja já pode ser instalada no celular (grátis). Com a extensão, o cliente recebe notificações do pedido e das suas promoções, e a equipe ganha o app do PDV e dos pedidos, com aviso de pedido novo.', array( 'Notificações do pedido e de promoções', 'App da equipe: PDV e pedidos', 'Convite para instalar o app' ) ),
			'abandoned'      => $m( 'drope-delivery-recuperacao-addon', 'Pedidos abandonados', 'ShoppingBag', 'Veja quem começou um pedido e não terminou, e chame de volta pelo WhatsApp com um clique ou automaticamente.', array( 'Lista com o que ficou na sacola', 'Lembrete automático no celular ou no WhatsApp', 'Quanto foi recuperado' ) ),
			'campaigns'      => $m( 'drope-delivery-campanhas-addon', 'Campanhas no WhatsApp', 'Megaphone', 'Envie promoções para os seus clientes pelo WhatsApp, com público filtrado (quem sumiu, quem mais compra, aniversariantes).', array( 'Públicos prontos e filtros', 'Mensagens com foto e botão', 'Resultado de cada campanha' ) ),
			'reviews'        => $m( 'drope-delivery-avaliacoes-addon', 'Avaliações', 'Star', 'Peça avaliação depois da entrega, responda os clientes e mostre as estrelas na loja.', array( 'Convite automático depois da entrega', 'Notas na loja', 'Clientes felizes vão para o Google' ) ),
			'ai_agent'       => $m( 'drope-delivery-ia-addon', 'Atendente com IA', 'Bot', 'Um atendente com IA que responde os clientes no WhatsApp, tira dúvidas do cardápio e manda o link da loja. Exige o DROPE Delivery PRO.', array( 'Responde 24 horas', 'Conhece o seu cardápio', 'Passa para um humano quando precisa' ) ),

			// ── Extensões: operação ─────────────────────────────────────────
			'kds'            => $m( 'drope-delivery-kds-addon', 'Cozinha (KDS)', 'ChefHat', 'A tela da cozinha: os pedidos aparecem na TV ou tablet com tempo de preparo, alerta e toque para avançar.', array( 'Modo tela cheia para TV', 'Cronômetro e alerta de atraso', 'Toque para avançar a etapa' ) ),
			'tables'         => $m( 'drope-delivery-mesas-addon', 'Mesas e comandas', 'LayoutGrid', 'Atenda no salão com QR Code em cada mesa: o cliente pede pelo celular e a comanda fecha no caixa.', array( 'QR Code por mesa, pronto para imprimir', 'Comandas abertas e fechamento de conta', 'Juntar e transferir mesas' ) ),

			// ── Extensões: integrações ──────────────────────────────────────
			'woocommerce'    => $m( 'drope-delivery-woocommerce-addon', 'Gateways do WooCommerce', 'ShoppingCart', 'Os gateways de pagamento do WooCommerce (Mercado Pago, Stripe, PagBank, PayPal, Asaas e outros) no checkout do DROPE Delivery, com o mesmo visual e o mesmo fluxo.', array( 'Qualquer gateway compatível com WooCommerce', 'Checkout do DROPE intacto', 'Pagamento confirmado sozinho no pedido' ) ),
			'webhooks'       => $m( 'drope-delivery-webhook-addon', 'Webhooks', 'Webhook', 'Avise outros sistemas (ERP, n8n, Zapier, Make) a cada pedido, pagamento ou mudança de etapa.', array( 'Eventos de pedido e pagamento', 'Assinatura HMAC e reenvio automático', 'Registro de cada envio' ) ),
			'api'            => $m( 'drope-delivery-api-addon', 'API REST', 'Key', 'Chaves de API para integrar a loja com ERP, BI, planilhas, n8n e Make: pedidos, produtos, clientes e cupons.', array( 'Pedidos, produtos, clientes e cupons', 'Chaves só de leitura ou de leitura e escrita', 'Teste cada endereço no painel' ) ),
		);
	}
}
