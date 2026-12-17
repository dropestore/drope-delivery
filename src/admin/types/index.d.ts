export interface User {
    id: number;
    name: string;
    email: string | null;
    /**
     * Cargo no painel (Capabilities::panelRole): owner | manager | attendant | kitchen | driver | none.
     * 'admin' | 'employee' | 'customer' ficam só para as telas portadas do SaaS que ainda os comparam.
     */
    role: 'owner' | 'manager' | 'attendant' | 'kitchen' | 'driver' | 'none' | 'admin' | 'employee' | 'customer';
    tenant_id: string | null;
    /** Equipe: gerente (vê relatórios e dá desconto). O servidor confere de novo. */
    is_manager?: boolean;
    avatar?: string;
    /** O que o usuário pode no painel (o servidor confere de novo em cada rota). */
    can?: { manage: boolean; orders: boolean; catalog: boolean; reports: boolean; kitchen: boolean; options: boolean };
}

export interface StoreOption {
    id: string;
    name: string;
}

export interface PageProps extends Record<string, unknown> {
    auth: {
        user: User;
    };
    flash?: {
        success?: string;
        error?: string;
        warning?: string;
        /** Telas de senha e confirmação de e-mail (ex.: 'verification-link-sent'). */
        status?: string | null;
    };
    stores?: StoreOption[];
    active_store_id?: string | null;
    cron_alert?: {
        active: boolean;
        message: string;
        type: 'critical' | 'warning';
    } | null;
    impersonating?: boolean;
    /** Opções de acesso (login, cadastro, senha). Compartilhado em todas as páginas. */
    auth_options?: AuthOptions;
    /** Aviso global da plataforma (definido pelo admin). */
    announcement?: PlatformAnnouncement | null;
    /** Canais de suporte da plataforma (definidos pelo admin). */
    support?: PlatformSupport | null;
    /** Marca da plataforma (white label). Compartilhado em todas as páginas. */
    brand?: PlatformBrand;
}

export interface PlatformBrand {
    /** Nome da plataforma (APP_NAME ou o "Título do site" do admin). */
    name: string;
    /** Logo enviada no admin (Identidade); null = a bag com o nome. */
    logo_url: string | null;
    /** Ícone enviado no admin (Identidade); null = o ícone da bag. */
    favicon_url: string | null;
    /** Nome do CRM do WhatsApp mostrado às lojas. */
    crm_name: string;
}

export interface PasswordRules {
    min: number;
    mixed_case: boolean;
    numbers: boolean;
    symbols: boolean;
}

export interface AuthOptions {
    /** Entrar com Google: ligado no admin E com credenciais configuradas. */
    google: boolean;
    /** Entrar com WhatsApp: ligado no admin E com o número da plataforma configurado. */
    whatsapp: boolean;
    /** Novos cadastros de lojistas abertos. */
    registration: boolean;
    /** "Esqueci minha senha" disponível. */
    password_reset: boolean;
    /** Confirmação de e-mail exigida para novas contas. */
    email_verification: boolean;
    /** Chave pública do Cloudflare Turnstile quando o anti-robô está ligado; senão null. */
    turnstile_site_key: string | null;
    password_rules: PasswordRules;
}

export interface PlatformAnnouncement {
    /** Identificador estável do texto atual (para lembrar que o usuário dispensou). */
    id: string;
    text: string;
    tone: 'info' | 'success' | 'warning' | 'danger';
    link_label: string | null;
    link_url: string | null;
    dismissible: boolean;
}

export interface PlatformSupport {
    email: string | null;
    /** Só dígitos, com DDI (ex.: 5511999999999). */
    whatsapp: string | null;
    url: string | null;
}

// System Services Health
export interface ServiceHealth {
    id: string;
    name: string;
    status: 'healthy' | 'warning' | 'critical' | 'unknown';
    message: string;
    last_checked: string;
    details: Record<string, any> | null;
    troubleshooting: string | null;
    applicable: boolean;
}

export interface EnvironmentSummary {
    profile: { name: string; key: string };
    drivers: {
        session: string;
        cache: string;
        queue: string;
        broadcasting: string;
    };
}
