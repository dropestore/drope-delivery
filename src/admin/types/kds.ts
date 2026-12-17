export interface KdsOrder {
    id: number;
    order_number: number;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    total: number;          // cents
    source: 'online' | 'pos';
    status: string;
    status_id: number;
    is_terminal: boolean;
    customer_name?: string | null;
    items: Array<{
        product_id?: number;
        name: string;
        /** O items_snapshot do backend usa `product_name`; `name` fica por compatibilidade. */
        product_name?: string;
        quantity: number;
        price: number;
        pricing_kind?: string;
        pack_units?: number | null;
        kind_label?: string | null;
        extras_snapshot?: Array<{ name: string; price: number; quantity?: number }>;
        observations?: string | null;
    }>;
    created_at: string;     // ISO 8601
    /** Pedido agendado: dia e hora que o cliente escolheu (ISO 8601). */
    scheduled_for?: string | null;
}

export interface KdsStatus {
    id: number;
    name: string;
    sort_order: number;
    is_terminal: boolean;
    is_default: boolean;
    is_cancellation: boolean;
    is_system?: boolean;
    color: string;
}

export interface OrderCreatedEvent {
    order_id: number;
    order_number: number;
    order_token: string;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    total: number;
    status: string;
    status_id: number;
    source: 'online' | 'pos';
    customer_name?: string | null;
    customer_phone?: string | null;
    payment_method?: string;
    payment_status?: string;
    items: KdsOrder['items'];
    observations?: string | null;
    customer_order_number?: number | null;
    /** Pedido feito pelo atendente IA no WhatsApp. */
    created_by_ai?: boolean;
    /** Pedido lançado pelo lojista num assistente via MCP: "openai" = ChatGPT, "claude" = Claude. */
    created_via_mcp?: { brand: 'openai' | 'claude' | null; label: string } | null;
    created_at: string;
    /** Pedido agendado (ISO 8601). Com released_at vazio ainda não vai para a cozinha. */
    scheduled_for?: string | null;
    released_at?: string | null;
}

/** Pedido agendado chegou na hora de preparar (canal da loja, ".order.released"). */
export interface OrderReleasedEvent {
    order_id: number;
    order_number: number;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    status_id: number;
    customer_name?: string | null;
    scheduled_for: string | null;
    released_at: string | null;
    /** A loja mexeu no pedido antes da hora (mudou a etapa ou "Preparar agora"). */
    manual?: boolean;
}

export interface OrderStatusChangedEvent {
    order_id: number;
    status: string;
    status_id: number;
    is_terminal: boolean;
    is_cancellation?: boolean;
    changed_at: string;
}
