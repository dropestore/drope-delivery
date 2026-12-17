import type { ProfileCoverType } from '@/lib/profile-cover';
import type { PageProps } from '@/types';
import { EMPTY_SOCIAL_LINKS, type SocialLinksForm } from './social';

/**
 * Configurações da loja como a tela recebe (Store\Controllers\StoreController::props).
 * Segredos nunca vêm aqui: só em `secrets` ({ set, hint }).
 * Extensões somam campos pelo filtro "drope_delivery_store_settings_props".
 */
export interface StoreSettings {
    // Sua loja
    name: string;
    description: string;
    whatsapp: string;
    email: string;
    address: string;
    cep: string;
    city: string;
    state: string;
    logo: string | null;
    favicon: string | null;
    /** Endereço público da loja (página do cardápio). */
    store_url: string;
    /** Página do WordPress com o cardápio (null = ainda não criada). */
    store_page: { id: number; title: string; edit_url: string | null } | null;

    // Aparência
    primary_color: string;
    secondary_color: string;
    product_columns: number;
    menu_display_mode: string;
    show_powered_by: boolean;
    /** Grátis: o selo "Feito com DROPE Delivery" fica sempre na loja (a opção aparece travada). */
    powered_by_required?: boolean;
    profile_cover: ProfileCoverSettings | null;

    // Pedidos
    operation_modes: string[];
    minimum_order_value: number;
    disposable_items_prompt: boolean;
    uses_tables: boolean;

    // Entrega
    delivery_pricing_mode: string;
    delivery_fee_fixed: number;
    free_delivery_above: number;
    estimated_delivery_minutes: number;
    estimated_pickup_minutes: number;

    // Formas de pagamento
    payment_methods: string[];
    card_brands: string[];
    pix_key_type: string;
    pix_beneficiary: string;
    pix_city: string;
    card_surcharge_type: string;
    /** Valor fixo em centavos ou porcentagem em centésimos (350 = 3,50%). */
    card_surcharge_value: number;

    // Pagamento online (os gateways são do PRO: campo "gateways" e gateways_status vêm dele)
    /** Pix e cartão online podem ser ligados agora (conta de pagamento conectada). */
    online_ready: { pix: boolean; credit_card: boolean };
    /** Pedidos esperando um Pix ou cartão de um gateway que não está mais ativo (ex.: licença do PRO vencida). */
    online_orphans?: { count: number; orders: number[] };

    // Impressão
    printer_settings: PrinterSettings;

    // Google e redes sociais
    social_links: Partial<SocialLinksForm> | null;
    seo_title: string;
    seo_description: string;
    seo_keywords: string;
    seo_og_image: string | null;

    // Aplicativo (PWA)
    pwa_enabled: boolean;
    pwa_name: string;
    pwa_short_name: string;
    pwa_description: string;
    pwa_theme_color: string;
    pwa_background_color: string;
    pwa_icon_192: string | null;
    pwa_icon_512: string | null;
    pwa_display: string;
    pwa_orientation: string;
    pwa_categories: string;

    /** Campos somados por extensões (PRO). */
    [key: string]: unknown;
}

/** Capa do perfil como está gravada (Store\ProfileCover::settings). */
export interface ProfileCoverSettings {
    type: ProfileCoverType;
    template: string | null;
    photo_id: number | null;
    /** Endereço da foto (fica guardada mesmo quando a loja troca para um modelo). */
    photo: string | null;
    photo_width: number | null;
    photo_sm: string | null;
    photo_sm_width: number | null;
    /** Enquadramento vertical da foto: 0 (topo) a 100 (base). */
    position: number;
}

/** O que a tela envia da capa (a foto vai à parte, em profile_cover_photo). */
export interface ProfileCoverForm {
    type: ProfileCoverType;
    template: string;
    position: number;
}

export interface PrinterSettings {
    paper_width: number;
    font_size: number;
    show_service_fee: boolean;
}

/** Segredo salvo: só se existe e o final mascarado ("••••1234"). */
export interface SecretHint {
    set: boolean;
    hint?: string | null;
}

export interface StoreOptions {
    card_brands: string[];
    /** Modos de taxa de entrega aceitos (fixed, bairro, cep e os de extensões). */
    delivery_modes: string[];
    /** Maior arquivo aceito pelo servidor, em bytes. */
    max_upload: number;
    timezone: string;
}

/** Zona de entrega (Delivery\Zones::present). Taxa e mínimo em centavos. */
export interface DeliveryZone {
    id?: number;
    name: string;
    mode: string;
    bairro: string | null;
    cep_min: string | null;
    cep_max: string | null;
    min_km: number | null;
    max_km: number | null;
    fee: number;
    min_order_value: number | null;
    estimated_minutes: number | null;
    sort_order?: number;
    is_active: boolean;
    // Só da tela (nunca enviados)
    _key?: string;
    _dirty?: boolean;
    _deleting?: boolean;
    _toggling?: boolean;
    _errors?: Record<string, string>;
}

export interface StorePageProps extends PageProps {
    store: StoreSettings;
    secrets: Record<string, SecretHint>;
    deliveryZones: DeliveryZone[];
    options: StoreOptions;
    /** Passos do "Primeiros passos" já conferidos. */
    reviewed?: { payments?: boolean; delivery?: boolean };
    modules?: Record<string, boolean>;
    errors?: Record<string, string>;
}

/** Campos do formulário (PATCH /dashboard/store). Os nomes são os que o servidor valida. */
export interface StoreForm {
    name: string;
    description: string;
    whatsapp: string;
    email: string;
    address: string;
    cep: string;
    city: string;
    state: string;
    remove_logo: boolean;
    remove_favicon: boolean;

    primary_color: string;
    secondary_color: string;
    product_columns: number;
    menu_display_mode: string;
    show_powered_by: boolean;
    profile_cover: ProfileCoverForm;

    operation_modes: string[];
    minimum_order_value: number;
    disposable_items_prompt: boolean;
    uses_tables: boolean;

    delivery_pricing_mode: string;
    delivery_fee_fixed: number;
    free_delivery_above: number;
    estimated_delivery_minutes: number;
    estimated_pickup_minutes: number;

    payment_methods: string[];
    card_brands: string[];
    pix_key_type: string;
    /** Segredo: em branco = manter a chave salva. */
    pix_key: string;
    remove_pix_key: boolean;
    pix_beneficiary: string;
    pix_city: string;
    card_surcharge_type: string;
    card_surcharge_value: number;

    printer_settings: PrinterSettings;

    social_links: SocialLinksForm;
    seo_title: string;
    seo_description: string;
    seo_keywords: string;
    remove_seo_og_image: boolean;

    pwa_enabled: boolean;
    pwa_name: string;
    pwa_short_name: string;
    pwa_description: string;
    pwa_theme_color: string;
    pwa_background_color: string;
    remove_pwa_icon_192: boolean;
    remove_pwa_icon_512: boolean;
    pwa_display: string;
    pwa_orientation: string;
    pwa_categories: string;
}

/** O formulário com os campos que extensões somam (vão no mesmo "Salvar"). */
export type StoreFormData = StoreForm & Record<string, unknown>;

/** Campos sensíveis: nunca vêm preenchidos e, em branco, mantêm o valor salvo. */
export const SECRET_FIELDS = ['pix_key'] as const satisfies ReadonlyArray<keyof StoreForm>;

/** Dados da tela que não são campos do formulário (nunca enviados). */
const DISPLAY_ONLY = new Set([
    'logo',
    'favicon',
    'store_url',
    'store_page',
    'online_ready',
    'online_orphans',
    // Situação dos gateways do PRO (o formulário deles é o campo "gateways").
    'gateways_status',
    'seo_og_image',
    'pwa_icon_192',
    'pwa_icon_512',
]);

const HEX = /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i;

function color(value: unknown, fallback: string): string {
    return typeof value === 'string' && HEX.test(value) ? value : fallback;
}

function text(value: unknown): string {
    return typeof value === 'string' ? value : value == null ? '' : String(value);
}

function int(value: unknown, fallback: number): number {
    const n = typeof value === 'number' ? value : parseInt(String(value ?? ''), 10);
    return Number.isFinite(n) ? n : fallback;
}

function list(value: unknown): string[] {
    return Array.isArray(value) ? value.map(String) : [];
}

/** Sempre todas as chaves, na mesma ordem (a comparação de "alterado" depende disso). */
export function profileCoverForm(value: ProfileCoverSettings | null | undefined): ProfileCoverForm {
    return {
        type: value?.type ?? 'none',
        template: value?.template ?? '',
        position: value?.position ?? 50,
    };
}

/** Todas as redes, na mesma ordem, com "" nas vazias. */
export function socialLinksForm(values: Partial<SocialLinksForm> | null | undefined): SocialLinksForm {
    const out = { ...EMPTY_SOCIAL_LINKS };
    for (const key of Object.keys(out) as (keyof SocialLinksForm)[]) {
        out[key] = values?.[key] ?? '';
    }
    return out;
}

/**
 * Formulário a partir do que está salvo. Campos de extensões (PRO) que vêm em `store`
 * entram como estão: o slot delas edita pelo mesmo setField e eles vão no mesmo "Salvar".
 */
export function buildInitialForm(store: StoreSettings): StoreFormData {
    const extras: Record<string, unknown> = {};
    for (const [key, value] of Object.entries(store)) {
        if (!DISPLAY_ONLY.has(key)) extras[key] = value;
    }

    const printer = store.printer_settings ?? { paper_width: 80, font_size: 12, show_service_fee: false };
    const form: StoreForm = {
        name: text(store.name),
        description: text(store.description),
        whatsapp: text(store.whatsapp),
        email: text(store.email),
        address: text(store.address),
        cep: text(store.cep),
        city: text(store.city),
        state: text(store.state),
        remove_logo: false,
        remove_favicon: false,

        primary_color: color(store.primary_color, '#ff7e01'),
        secondary_color: color(store.secondary_color, '#1a1a1a'),
        product_columns: int(store.product_columns, 2),
        menu_display_mode: store.menu_display_mode === 'cards' ? 'cards' : 'grid',
        show_powered_by: !!store.show_powered_by,
        profile_cover: profileCoverForm(store.profile_cover),

        operation_modes: list(store.operation_modes),
        minimum_order_value: int(store.minimum_order_value, 0),
        disposable_items_prompt: !!store.disposable_items_prompt,
        uses_tables: !!store.uses_tables,

        delivery_pricing_mode: text(store.delivery_pricing_mode) || 'fixed',
        delivery_fee_fixed: int(store.delivery_fee_fixed, 0),
        free_delivery_above: int(store.free_delivery_above, 0),
        estimated_delivery_minutes: int(store.estimated_delivery_minutes, 45),
        estimated_pickup_minutes: int(store.estimated_pickup_minutes, 20),

        payment_methods: list(store.payment_methods),
        card_brands: list(store.card_brands),
        pix_key_type: text(store.pix_key_type) || 'random',
        pix_key: '',
        remove_pix_key: false,
        pix_beneficiary: text(store.pix_beneficiary),
        pix_city: text(store.pix_city),
        card_surcharge_type: ['fixed', 'percent'].includes(store.card_surcharge_type) ? store.card_surcharge_type : 'none',
        card_surcharge_value: int(store.card_surcharge_value, 0),

        printer_settings: {
            paper_width: int(printer.paper_width, 80),
            font_size: int(printer.font_size, 12),
            show_service_fee: !!printer.show_service_fee,
        },

        social_links: socialLinksForm(store.social_links),
        seo_title: text(store.seo_title),
        seo_description: text(store.seo_description),
        seo_keywords: text(store.seo_keywords),
        remove_seo_og_image: false,

        pwa_enabled: !!store.pwa_enabled,
        pwa_name: text(store.pwa_name),
        pwa_short_name: text(store.pwa_short_name),
        pwa_description: text(store.pwa_description),
        pwa_theme_color: color(store.pwa_theme_color, color(store.primary_color, '#ff7e01')),
        pwa_background_color: color(store.pwa_background_color, '#ffffff'),
        remove_pwa_icon_192: false,
        remove_pwa_icon_512: false,
        pwa_display: text(store.pwa_display) || 'standalone',
        pwa_orientation: text(store.pwa_orientation) || 'any',
        pwa_categories: text(store.pwa_categories),
    };

    return { ...extras, ...form };
}

export type SetField = <K extends keyof StoreForm>(key: K, value: StoreForm[K]) => void;

export type FormErrors = Record<string, string | undefined>;

/** Imagens escolhidas e ainda não enviadas (vão junto no próximo "Salvar"). */
export interface PendingFiles {
    logo: File | null;
    favicon: File | null;
    ogImage: File | null;
    pwaIcon192: File | null;
    pwaIcon512: File | null;
    /** Foto da capa do perfil. */
    cover: File | null;
}

export type FileKind = keyof PendingFiles;

/** Campo do arquivo no servidor e campo "remover" de cada imagem. */
export const FILE_FIELDS: Record<FileKind, { field: string; remove: keyof StoreForm | null }> = {
    logo: { field: 'logo_file', remove: 'remove_logo' },
    favicon: { field: 'favicon_file', remove: 'remove_favicon' },
    ogImage: { field: 'seo_og_image_file', remove: 'remove_seo_og_image' },
    pwaIcon192: { field: 'pwa_icon_192_file', remove: 'remove_pwa_icon_192' },
    pwaIcon512: { field: 'pwa_icon_512_file', remove: 'remove_pwa_icon_512' },
    cover: { field: 'profile_cover_photo', remove: null },
};

export const NO_FILES: PendingFiles = { logo: null, favicon: null, ogImage: null, pwaIcon192: null, pwaIcon512: null, cover: null };

/** Imagem salva de cada tipo (o que aparece quando não há arquivo novo). */
export function savedImage(store: StoreSettings, kind: FileKind): string | null {
    switch (kind) {
        case 'logo':
            return store.logo;
        case 'favicon':
            return store.favicon;
        case 'ogImage':
            return store.seo_og_image;
        case 'pwaIcon192':
            return store.pwa_icon_192;
        case 'pwaIcon512':
            return store.pwa_icon_512;
        case 'cover':
            return store.profile_cover?.photo ?? null;
    }
}

/** 1250 → "R$ 12,50" */
export function money(cents: number): string {
    return ((cents || 0) / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}
