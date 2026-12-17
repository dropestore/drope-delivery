import type { LucideIcon } from 'lucide-react';
import { CalendarClock, ChartLine, CreditCard, Palette, Printer, Search, ShoppingBag, Smartphone, Store, Truck, Wallet } from 'lucide-react';

export type SectionId =
    'loja' | 'aparencia' | 'pedidos' | 'agendamento' | 'entrega' | 'pagamentos' | 'online' | 'google' | 'aplicativo' | 'rastreamento' | 'impressao';

export interface SectionDef {
    id: SectionId;
    label: string;
    /** Rótulo curto (abas do celular). */
    short?: string;
    /** Explicação de uma linha mostrada no menu. */
    hint: string;
    icon: LucideIcon;
    group: string;
    /** Recurso pago que a seção inteira precisa (mostra "PRO" no menu enquanto não estiver liberado). */
    module?: string;
}

export const SECTIONS: SectionDef[] = [
    { id: 'loja', label: 'Dados da loja', short: 'Loja', hint: 'Nome, logo, contato e endereço', icon: Store, group: 'Sua loja' },
    { id: 'aparencia', label: 'Aparência', hint: 'Cores, capa e cardápio', icon: Palette, group: 'Sua loja' },
    { id: 'pedidos', label: 'Pedidos', hint: 'Entrega, retirada e pedido mínimo', icon: ShoppingBag, group: 'Sua loja' },
    {
        id: 'agendamento',
        label: 'Agendamento de pedidos',
        short: 'Agendamento',
        hint: 'Cliente escolhe dia e horário',
        icon: CalendarClock,
        group: 'Sua loja',
        module: 'scheduling',
    },
    { id: 'entrega', label: 'Entrega', hint: 'Taxas, bairros e tempo', icon: Truck, group: 'Vendas' },
    { id: 'pagamentos', label: 'Formas de pagamento', short: 'Pagamento', hint: 'Dinheiro, cartão e Pix', icon: Wallet, group: 'Vendas' },
    {
        id: 'online',
        label: 'Pagamento online',
        short: 'Online',
        hint: 'Pix automático e cartão na loja',
        icon: CreditCard,
        group: 'Vendas',
        module: 'gateways',
    },
    {
        id: 'google',
        label: 'Google e redes sociais',
        short: 'Google e redes',
        hint: 'Buscas, Instagram, TikTok e outras',
        icon: Search,
        group: 'Divulgação',
    },
    { id: 'aplicativo', label: 'Aplicativo', short: 'App', hint: 'Instalar a loja no celular', icon: Smartphone, group: 'Divulgação' },
    {
        id: 'rastreamento',
        label: 'Pixels e rastreamento',
        short: 'Pixels',
        hint: 'Google, Meta, TikTok e outros',
        icon: ChartLine,
        group: 'Divulgação',
        module: 'pixels',
    },
    { id: 'impressao', label: 'Impressão', hint: 'Impressora e cupom do pedido', icon: Printer, group: 'Ferramentas' },
];

/** Outros nomes de seção que continuam funcionando em links (#delivery, #pagamento…). */
export const LEGACY_SECTION_IDS: Record<string, SectionId> = {
    identity: 'loja',
    dados: 'loja',
    operation: 'pedidos',
    catalog: 'aparencia',
    appearance: 'aparencia',
    delivery: 'entrega',
    payments: 'pagamentos',
    pagamento: 'pagamentos',
    gateways: 'online',
    mercadopago: 'online',
    printer: 'impressao',
    seo: 'google',
    integrations: 'rastreamento',
    pixels: 'rastreamento',
    scheduling: 'agendamento',
    app: 'aplicativo',
    pwa: 'aplicativo',
};

/** Em qual seção cada campo aparece (para marcar erros e alterações no menu). */
export const SECTION_FIELDS: Record<SectionId, string[]> = {
    loja: [
        'name',
        'description',
        'whatsapp',
        'email',
        'address',
        'cep',
        'city',
        'state',
        'remove_logo',
        'remove_favicon',
        'logo_file',
        'favicon_file',
    ],
    aparencia: [
        'primary_color',
        'secondary_color',
        'profile_cover',
        'profile_cover_photo',
        'product_columns',
        'menu_display_mode',
        'show_powered_by',
    ],
    pedidos: ['operation_modes', 'minimum_order_value', 'disposable_items_prompt', 'uses_tables'],
    agendamento: ['scheduling'],
    entrega: ['delivery_pricing_mode', 'delivery_fee_fixed', 'free_delivery_above', 'estimated_delivery_minutes', 'estimated_pickup_minutes'],
    pagamentos: [
        'payment_methods',
        'card_brands',
        'pix_key_type',
        'pix_key',
        'remove_pix_key',
        'pix_beneficiary',
        'pix_city',
        'card_surcharge_type',
        'card_surcharge_value',
    ],
    // Os gateways são do PRO: um campo só, com a escolha e as contas ({pix, card, mercadopago: {...}}).
    online: ['gateways'],
    google: ['social_links', 'seo_title', 'seo_description', 'seo_keywords', 'remove_seo_og_image', 'seo_og_image_file'],
    aplicativo: [
        'pwa_enabled',
        'pwa_name',
        'pwa_short_name',
        'pwa_description',
        'pwa_theme_color',
        'pwa_background_color',
        'pwa_display',
        'pwa_orientation',
        'pwa_categories',
        'remove_pwa_icon_192',
        'remove_pwa_icon_512',
        'pwa_icon_192_file',
        'pwa_icon_512_file',
    ],
    rastreamento: ['tracking'],
    // "printing" = impressão automática do PRO (modo, vias, layout do cupom).
    impressao: ['printer_settings', 'printing'],
};

const FIELD_TO_SECTION: Record<string, SectionId> = Object.fromEntries(
    (Object.entries(SECTION_FIELDS) as [SectionId, string[]][]).flatMap(([section, fields]) => fields.map((f) => [f, section])),
);

/** "printer_settings.font_size" → "impressao"; "social_links.instagram" → "google". */
export function sectionOfField(field: string): SectionId | null {
    return FIELD_TO_SECTION[field] ?? FIELD_TO_SECTION[field.split('.')[0]] ?? null;
}
