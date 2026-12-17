/**
 * Formatos que vêm do PHP (Storefront\Layer::boot, /store/config, /store/menu)
 * e das rotas de pedido (Orders\Http\StoreController). Valores em centavos.
 */

export interface Option {
    id: number;
    name: string;
    description: string;
    price: number;
    image: string;
    available: boolean;
}

export interface Group {
    id: number;
    title: string;
    description: string;
    type: string; // 'addon' | 'flavor' | ...
    pricing_mode: 'sum' | 'highest' | 'average' | string;
    min: number;
    max: number; // 0 = sem limite
    required: boolean;
    options: Option[];
}

export interface Product {
    id: number;
    category_id: number | null;
    name: string;
    description: string;
    price: number;
    compare_at_price: number | null;
    image: string;
    thumb: string;
    pricing: 'show' | 'hide' | 'from' | 'consultation' | string;
    badge: 'best_seller' | 'new' | 'featured' | null;
    discount: number;
    details: string;
    diets: string[];
    schedule: string;
    off_hours: boolean;
    stock: number | null;
    sold_out: boolean;
    groups: Group[];
    /**
     * Dados de extensões (filtros drope_delivery_menu_product e drope_delivery_storefront_menu):
     * ext.<id>. ext.<id>.terms (lista de textos) entra na busca.
     */
    ext?: Record<string, unknown>;
}

export interface Category {
    id: number;
    name: string;
    slug: string;
    products: number[];
}

export interface Menu {
    categories: Category[];
    products: Product[];
    featured: number[];
    most_ordered: number[];
}

export interface PaymentMethod {
    key: string;
    label: string;
    group: 'now' | 'delivery';
    hint: string;
}

/** Saldo do cliente na loja (POST /store/wallet; só com a prova do aparelho). */
export interface WalletInfo {
    /** Telefone (só dígitos) a que o saldo se refere. */
    phone: string;
    /** Centavos que dá para usar agora. */
    balance: number;
    /** O próximo vencimento com saldo (soma o que vence no mesmo dia) ou null. */
    next_expiry: WalletExpiry | null;
}

export interface WalletExpiry {
    /** Centavos que vencem nesse dia. */
    amount: number;
    /** ISO 8601. */
    at: string;
}

export interface Zone {
    id: number;
    name: string;
    fee: number;
    minimum_order: number;
    estimated_minutes: number | null;
}

/** Uma etapa do pedido da loja (StoreConfig::stages). role: papel do sistema (novo, confirmado, aguardando-retirada, em-entrega, finalizado, cancelado) ou null. */
export interface StoreStage {
    slug: string;
    name: string;
    color: string;
    role: string | null;
    is_default: boolean;
    is_terminal: boolean;
    is_cancellation: boolean;
    is_in_delivery: boolean;
    /** Para que tipo de pedido a etapa serve (Statuses::orderTypeScope). */
    scope: 'delivery' | 'pickup' | 'any' | string;
}

export interface StoreConfig {
    name: string;
    description: string;
    url: string;
    logo: string | null;
    initial: string;
    whatsapp: string;
    phone: string;
    email: string;
    address: { line: string; city: string; state: string; cep: string };
    colors: { primary: string; contrast: string; text: string };
    display: { mode: 'grid' | 'cards'; columns: number };
    welcome_message: string;
    show_powered_by: boolean;
    status: {
        is_open: boolean;
        /** Aberta, ou fechada aceitando pedido (filtro drope_delivery_store_closed_orders: agendado do PRO). */
        accepts_orders?: boolean;
        /** Texto depois do "Loja fechada" quando ela aceita pedido (ex.: "Agende seu pedido!"). */
        closed_hint?: string | null;
        force_status: string | null;
        closes_at: string | null;
        opens_at: string | null;
        opens_label: string;
        always_open: boolean;
        closed_message: string;
    };
    hours: { day: string; label: string; today: boolean; slots: string[] }[];
    order: {
        modes: ('delivery' | 'pickup' | 'dine_in')[];
        minimum: number;
        delivery_minutes: number;
        pickup_minutes: number;
        observations: boolean;
        disposables: boolean;
        require_email: boolean;
    };
    /** As etapas do pedido da loja, na ordem do fluxo (StoreConfig::stages): o acompanhamento monta os passos com elas. */
    stages?: StoreStage[];
    payments: {
        methods: PaymentMethod[];
        card_brands: string[];
        card_surcharge: { type: 'none' | 'fixed' | 'percent'; value: number };
        pix_online: boolean;
        card_online: boolean;
        pix_manual: boolean;
        public_key: string | null;
        max_installments: number;
        sdk_url: string | null;
    };
    delivery: {
        mode: string;
        delivery_enabled: boolean;
        fixed_fee: number;
        free_above: number | null;
        minimum_order: number;
        estimated_minutes: number | null;
        pickup_estimated_minutes: number | null;
        bairros: Zone[];
        requires_cep: boolean;
        requires_bairro: boolean;
        cep_lookup: boolean;
    };
    promotions: Promotion[];
    social: { key: string; label: string; url: string; handle?: string; color: string; icon: string[] }[];
    pwa: { enabled: boolean; name: string; short_name: string; icon?: string | null };
    /** Boas-vindas: cupom de primeiro pedido (null = desligado ou cupom fora de validade). */
    welcome?: WelcomeNotice | null;
    /** Dados de extensões que mudam sem recarregar a página (filtro drope_delivery_storefront_config). */
    ext?: Record<string, unknown>;
}

export interface WelcomeNotice {
    title: string;
    /** Mensagem pronta ({codigo} e {desconto} já trocados). */
    message: string;
    /** A mesma mensagem em pedaços (strong = código ou desconto, em destaque). */
    parts: { text: string; strong: boolean }[];
    code: string;
    /** "10% de desconto", "R$ 5,00 de desconto", "frete grátis"... */
    discount: string;
    /** Último dia do cupom ("Y-m-d") ou null. */
    until?: string | null;
}

export interface Promotion {
    code: string;
    headline: string;
    summary: string;
    type: string;
    format: string;
    amount: number;
    min_order: number;
    valid_until: string | null;
    first_order: boolean;
    remaining: number | null;
    category: string | null;
}

export interface Boot {
    v: string;
    api: string;
    site: string;
    storeUrl: string;
    trackingUrl: string;
    app: boolean;
    config: StoreConfig;
    configHash: string;
    menu: Menu;
    menuHash: string;
    pwa: { sw: string; scope: string } | null;
    /** Extensões com JS nesta página (Storefront\Assets::extension): a loja espera por elas antes de ligar. */
    extensions?: string[];
    /** Dados de cada extensão (boot.ext.<id>). */
    ext?: Record<string, unknown>;
}

export interface Address {
    cep: string;
    street: string;
    number: string;
    complement: string;
    bairro: string;
    city: string;
    state: string;
    reference: string;
}

export interface QuoteError {
    code: string;
    message: string;
    field: string | null;
    item: number | null;
}

export interface Quote {
    valid: boolean;
    order_type: string;
    payment_method: string | null;
    items: {
        index: number;
        product_id: number;
        name: string;
        quantity: number;
        unit_price: number;
        options: { option_id: number; group_id: number; group_title: string; name: string; price: number; quantity: number }[];
        options_total: number;
        line_total: number;
        observation: string | null;
        /** Linha de oferta no carrinho (order bump, PRO) e a oferta dela. */
        is_bump?: boolean;
        bump_id?: number;
    }[];
    /** Ofertas que entraram no pedido (order_bump_ids aceitos). */
    bump_ids?: number[];
    subtotal: number;
    delivery_fee: number;
    card_surcharge: number;
    /** type: order (produtos), delivery (taxa de entrega) ou total. */
    coupon: { id: number; code: string; type?: 'order' | 'delivery' | 'total' | string; discount: number } | null;
    coupon_discount: number;
    /** Saldo do cliente usado (já dentro de discount). */
    wallet_discount?: number;
    /** Desconto do caixa (balcão). */
    manual_discount?: number;
    discount: number;
    total: number;
    minimum_order: number;
    delivery: { zone_id: number | null; zone_name: string | null; estimated_minutes: number | null; free_above: number | null } | null;
    estimated_minutes: number | null;
    /** Horário agendado aceito pelo servidor (ISO 8601) ou null. */
    scheduled_for?: string | null;
    payment_methods: string[];
    errors: QuoteError[];
    warnings?: unknown[];
}

export interface PublicOrder {
    token: string;
    order_number: number;
    created_at: string;
    status: { name: string; slug: string; color: string; is_terminal: boolean; is_cancellation: boolean; is_in_delivery: boolean } | null;
    history: { status_name: string; created_at: string }[];
    order_type: 'delivery' | 'pickup' | 'dine_in' | string;
    items: {
        product_name: string;
        quantity: number;
        kind_label: string | null;
        pricing_kind: string | null;
        unit_price: number;
        total: number;
        extras: { name: string; group_title: string; price: number; quantity: number }[];
        observations: string | null;
        /** Taxa extra (embalagem, serviço...): linha à parte, fora dos itens e da contagem. */
        is_extra_fee?: boolean;
    }[];
    subtotal: number;
    delivery_fee: number;
    discount: number;
    coupon_discount: number;
    coupon_code: string | null;
    /** Saldo do cliente usado (já dentro de discount). */
    wallet_discount?: number;
    card_surcharge: number;
    total: number;
    payment_method: string;
    /** Nome da forma, o mesmo do painel (filtro drope_delivery_payment_method_label). */
    payment_method_label?: string;
    payment_status: string;
    paid: boolean;
    awaiting_payment: boolean;
    payment_expires_at: string | null;
    troco_amount: number | null;
    wants_disposables: boolean;
    observations: string | null;
    address: Partial<Address> | null;
    estimated_minutes: number | null;
    scheduled_for: string | null;
    cancelled: boolean;
    cancel_reason: string | null;
    customer_name: string | null;
    customer_phone: string | null;
    pulse_url: string | null;
    store: { name: string; whatsapp: string; phone: string; url: string };
    pix?: Record<string, unknown> | null;
}

/** Item da sacola (salvo no aparelho). */
export interface CartOption {
    option_id: number;
    group_id: number;
    quantity: number;
    name: string;
    price: number;
}

export interface CartItem {
    key: string;
    product_id: number;
    name: string;
    image: string;
    quantity: number;
    options: CartOption[];
    observation: string;
    /** Preço de uma unidade quando foi adicionado (se o produto sumir do cardápio). */
    unit: number;
}

export type Selection = Record<number, Record<number, number>>;
