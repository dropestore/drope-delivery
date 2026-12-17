import { usePage } from '@inertiajs/react';
import type { PageProps, PlatformBrand } from '@/types';

/**
 * Marca da plataforma (white label). O nome, a logo e o ícone vêm do admin
 * (Configurações > Identidade) e o nome do CRM do WhatsApp, da seção WhatsApp e IA.
 * Compartilhado pelo HandleInertiaRequests (prop "brand").
 */

/** Nome da plataforma escrito no <meta name="app-name"> da página. */
export function metaAppName(): string {
    if (typeof document === 'undefined') return '';
    return document.querySelector<HTMLMetaElement>('meta[name="app-name"]')?.content?.trim() ?? '';
}

export function useBrand(): PlatformBrand {
    const brand = usePage<PageProps>().props.brand;
    return {
        name: brand?.name?.trim() || metaAppName(),
        logo_url: brand?.logo_url || null,
        favicon_url: brand?.favicon_url || null,
        crm_name: brand?.crm_name?.trim() || 'CRM do WhatsApp',
    };
}

/** Nome do CRM do WhatsApp (ex.: "Drope CRM"), para os textos das telas de WhatsApp. */
export function useCrmName(): string {
    return useBrand().crm_name;
}

/** Nome do servidor MCP no app de IA, a partir do nome da plataforma (ex.: "drope-delivery"). */
export function mcpServerId(name: string): string {
    const slug = name
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
    return slug || 'delivery';
}
