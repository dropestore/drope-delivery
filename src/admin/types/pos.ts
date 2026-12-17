// ─── Extras ──────────────────────────────────────────────────────────────────

export interface PosExtraOption {
    id: number;
    name: string;
    price: number; // cents
    availability: 'available' | string;
}

export interface PosExtraGroup {
    id: number;
    title: string;
    description?: string | null;
    min_selections: number;
    max_selections: number;
    is_required: boolean;
    type: 'addon' | 'flavor' | string;
    pricing_mode?: 'sum' | 'highest' | 'average' | null;
    options: PosExtraOption[];
}

// ─── Product / Category ───────────────────────────────────────────────────────

export interface PosProduct {
    id: number;
    name: string;
    price: number; // cents
    image_url: string | null;
    manage_stock: boolean;
    stock_quantity: number;
    is_available: boolean;
    extra_groups: PosExtraGroup[];
    /** Dados de extensões (ext.<id> do cardápio; ex.: formas de venda do PRO). */
    ext?: Record<string, unknown>;
    /** "Disponível de seg a sex, 7h às 10h30" (null = sempre). */
    schedule_note?: string | null;
    /** Fora do horário de venda agora: o PDV pode vender, mas avisa. */
    off_hours?: boolean;
}

export interface PosCategory {
    id: number;
    name: string;
    products: PosProduct[];
}

// ─── Cart ─────────────────────────────────────────────────────────────────────

export interface CartItemExtra {
    option_id: number;
    group_id: number;
    name: string;
    price: number; // cents, preço de 1 unidade da opção
    /** Quantas vezes a opção entra em cada item (ex.: 2x bacon). */
    quantity: number;
    /** Sabor no modo "maior"/"média": o preço já entra no preço do item, então NÃO é somado de novo. */
    replaces_price?: boolean;
}

export interface CartItem {
    product_id: number;
    name: string;
    price: number; // cents, preço base (já com o sabor no modo maior/média)
    quantity: number;
    extras: CartItemExtra[];
    observations: string;
    extras_total: number; // adicionais por unidade (centavos)
    /** Dados de extensões do produto (para a prévia do preço: lib/pricing). */
    ext?: Record<string, unknown>;
}

// ─── Pricing Breakdown ────────────────────────────────────────────────────────

export type PricingKind = 'unit' | 'wholesale' | 'pack';

export interface PricingLine {
    kind: PricingKind;
    quantity: number;
    unit_price: number; // cents
    pack_units: number | null;
    label: string;
    subtotal: number; // cents
}

// ─── Hold Cart ────────────────────────────────────────────────────────────────

export type PosOrderType = 'dine_in' | 'pickup' | 'delivery';

export interface HeldCart {
    id: string; // uuid gerado na tela
    label: string; // ex.: "Mesa 3" ou o nome do cliente
    items: CartItem[];
    customer_name: string;
    customer_phone: string;
    created_at: number; // Date.now()
    order_type?: PosOrderType;
    table_id?: number | null;
    order_notes?: string;
    discount_type?: 'fixed' | 'percent';
    discount_value?: number;
    coupon_code?: string;
}

// ─── Dados da página (PDV do dono e da equipe) ────────────────────────────────

export interface PosDeliveryZone {
    id: number;
    name: string;
    mode: 'bairro' | 'cep_range' | 'distance' | string;
    bairro: string | null;
    fee: number;
}

export interface PosTable {
    id: number;
    number: string;
    name: string | null;
    open_orders_count: number;
}

export interface PosStore {
    id: string;
    name: string;
    logo_url: string | null;
    card_surcharge_type: 'none' | 'fixed' | 'percent' | string;
    card_surcharge_value: number;
    /** Já filtradas pela regra do balcão (a mesma que o servidor confere). */
    payment_methods: string[];
    uses_tables: boolean;
}

/** O que a pessoa pode fazer (o servidor confere de novo). */
export interface PosPermissions {
    is_manager: boolean;
    discount: boolean;
    reports: boolean;
    change_type: boolean;
    assign_driver: boolean;
}

export interface PosPageProps {
    categories: PosCategory[];
    store: PosStore;
    delivery_zones: PosDeliveryZone[];
    tables: PosTable[];
    permissions: PosPermissions;
}

// ─── Prévia do servidor (POST .../quote) ──────────────────────────────────────

export interface PosQuoteError {
    code: string;
    message: string;
    field: string | null;
    item: number | null;
}

export interface PosQuote {
    valid: boolean;
    order_type: PosOrderType;
    payment_method: string | null;
    subtotal: number;
    delivery_fee: number;
    card_surcharge: number;
    coupon: { id: number; code: string; discount: number } | null;
    coupon_discount: number;
    manual_discount: number;
    discount: number;
    total: number;
    errors: PosQuoteError[];
    warnings: Array<{ code?: string; message: string }>;
}
