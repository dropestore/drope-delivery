export interface OrderStatus {
    id: number;
    name: string;
    color: string;
    is_terminal: boolean;
    is_cancellation: boolean;
    is_in_delivery?: boolean;
    order_type_scope?: 'delivery' | 'pickup' | 'any';
    is_default?: boolean;
    sort_order?: number;
}

/** Linha resumida de item usada nos cartões (relação `items` ou itens do evento em tempo real). */
export interface OrderListLine {
    product_name?: string | null;
    name?: string | null;
    quantity: number;
}

export interface OrderListItem {
    id: number;
    order_number: number;
    order_token: string;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    customer_name: string | null;
    customer_phone: string | null;
    total: number; // cents
    payment_method: string;
    /** Nome da forma para pessoas (servidor: PaymentMethods::label, com o das formas de extensões). */
    payment_method_label?: string;
    payment_status: string;
    source: 'online' | 'pos';
    status: OrderStatus | null;
    status_id?: number;
    /** Etapa do botão "Avançar" pelo tipo do pedido (servidor: Statuses::next). null: não avança; ausente: calcula na tela. */
    next_status_id?: number | null;
    driver_id?: number | null;
    items?: OrderListLine[];
    created_at: string;
    created_by?: { id: number; name: string; role: string } | null;
    table?: { id: number; number: string; name: string | null } | null;
    /** Observação do cliente para o pedido inteiro. */
    observations?: string | null;
    /** Posição do pedido entre os pedidos do cliente (1 = primeiro). Null sem telefone. */
    customer_order_number?: number | null;
    /** Pedido feito pelo atendente IA no WhatsApp. */
    created_by_ai?: boolean;
    /** Pedido lançado pelo lojista num assistente via MCP: "openai" = ChatGPT, "claude" = Claude. */
    created_via_mcp?: { brand: 'openai' | 'claude' | null; label: string } | null;
    /** Pedido agendado: quando o cliente quer receber/retirar (ISO 8601). */
    scheduled_for?: string | null;
    /** Quando o agendado foi para a cozinha. Vazio = ainda esperando a hora. */
    released_at?: string | null;
    /** Prazo do pagamento online (cartão/PIX na hora). Com pagamento "pending", ainda não foi pago. */
    payment_expires_at?: string | null;
}

export interface OrderItemExtra {
    id: number;
    name: string;
    price: number;
}

export interface OrderItem {
    id: number;
    quantity: number;
    price: number;
    pricing_kind?: 'unit' | 'wholesale' | 'pack';
    pack_units?: number | null;
    product_name?: string | null;
    extras_snapshot?: Array<{ id?: number; name: string; price: number; quantity?: number }>;
    subtotal?: number;
    /** Taxa extra (embalagem, serviço...): fica fora da lista de produtos e aparece como taxa. */
    is_extra_fee?: boolean;
    observations: string | null;
    product: { id: number; name: string; image: string | null } | null;
    extras: OrderItemExtra[];
}

export interface OrderEditHistoryEntry {
    id: number;
    action: string;
    description: string;
    created_at: string;
    user: { name: string } | null;
}

export interface OrderStatusHistoryEntry {
    id: number;
    status_id?: number | null;
    status_name: string;
    notes: string | null;
    created_at: string;
    /** O Laravel serializa a relação `changedBy` como `changed_by`. */
    changed_by?: { name: string } | null;
    changedBy?: { name: string } | null;
}

export interface OrderSnapshotLine {
    /** Linha do pedido (order_items.id) desta entrada do retrato. */
    order_item_id?: number;
    product_name?: string;
    name?: string;
    quantity: number;
    unit_price: number;
    subtotal: number;
    is_extra_fee?: boolean;
    extras_snapshot?: Array<{ name: string; price: number; quantity?: number }>;
    observations?: string;
}

export interface OrderWithDetail {
    id: number;
    order_number: number;
    order_token?: string;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    status: OrderStatus | null;
    status_id?: number;
    /** Etapa do botão "Avançar" pelo tipo do pedido (servidor: Statuses::next). null: não avança; ausente: calcula na tela. */
    next_status_id?: number | null;
    customer_name: string | null;
    customer_phone: string | null;
    customer: { name: string; phone: string } | null;
    subtotal: number;
    delivery_fee: number;
    /** Desconto todo do pedido: cupom + saldo usado + desconto do caixa. */
    discount: number;
    card_surcharge: number;
    coupon_discount: number;
    /** Parte do desconto paga com o saldo do cliente (cashback, prêmios, crédito da loja). */
    wallet_discount?: number;
    total: number;
    payment_method: string;
    /** Nome da forma para pessoas (servidor: PaymentMethods::label, com o das formas de extensões). */
    payment_method_label?: string;
    payment_status: string;
    troco_amount: number | null;
    observations: string | null;
    address_snapshot: {
        street?: string;
        number?: string;
        complement?: string;
        neighborhood?: string;
        bairro?: string;
        city?: string;
        reference?: string;
    } | null;
    items_snapshot: OrderSnapshotLine[];
    items: OrderItem[];
    /**
     * Históricos: o endpoint JSON (`/orders/{id}/detail`) devolve as relações em
     * snake_case (`status_history`, `edit_history`). As chaves camelCase ficam
     * como fallback para compatibilidade.
     */
    status_history?: OrderStatusHistoryEntry[];
    edit_history?: OrderEditHistoryEntry[];
    statusHistory?: OrderStatusHistoryEntry[];
    editHistory?: OrderEditHistoryEntry[];
    estimated_delivery_minutes: number | null;
    driver_id: number | null;
    driver: Driver | null;
    created_at: string;
    created_by?: { id: number; name: string; role: string } | null;
    table_id?: number | null;
    table?: { id: number; number: string; name: string | null } | null;
    source?: 'online' | 'pos';
    /** Histórico do cliente na loja (pelo telefone). Null quando não há telefone. */
    customer_history?: { number: number; first_at: string | null } | null;
    /** Pedido agendado: quando o cliente quer receber/retirar (ISO 8601). */
    scheduled_for?: string | null;
    /** Quando o agendado foi para a cozinha. Vazio = ainda esperando a hora. */
    released_at?: string | null;
}

export interface Driver {
    id: number;
    name: string;
    phone: string;
    status: string;
}

export interface ProductOption {
    id: number;
    name: string;
    price: number; // cents
}
