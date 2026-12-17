/**
 * Menu do painel.
 *
 * O menu vem do servidor (prop compartilhada "nav"), já filtrado pelo que o
 * usuário pode acessar. Recursos que o site ainda não tem vêm marcados com
 * "locked" e abrem a tela de upgrade. Em PHP, o filtro
 * "drope_delivery_admin_nav" permite a qualquer extensão mexer no menu.
 */
import type { LucideIcon } from 'lucide-react';
import { getIcon } from '@/app/icons';

export interface NavItem {
    label: string;
    href: string;
    icon: LucideIcon;
    /** Explicação curta mostrada na busca (Ctrl+K). */
    description?: string;
    /** Sinônimos para a busca encontrar ("preço", "taxa"...). */
    keywords?: string;
    /**
     * Contador do item: 'active_orders' (pedidos em andamento) ou a chave de um contador do
     * servidor (status.badges, filtro drope_delivery_nav_badges; ex.: 'reviews_pending').
     */
    badge?: string | null;
    /** Recurso que o site ainda não tem: 'pro' ou 'addon' (abre a tela de upgrade). */
    locked?: 'pro' | 'addon' | null;
    /** Abre fora do painel (WordPress, loja). */
    external?: boolean;
    /** Equipe: só o dono vê (ex.: voltar ao painel da loja). */
    ownerOnly?: boolean;
    /** Equipe: só gerente (e o dono) vê. */
    manager?: boolean;
}

export interface NavGroup {
    label: string;
    items: NavItem[];
}

/** Formato que o servidor manda (o ícone vem pelo nome). */
export interface ServerNavItem extends Omit<NavItem, 'icon'> {
    icon?: string;
}
export interface ServerNavGroup {
    label: string;
    items: ServerNavItem[];
}

export function toNavGroups(groups: ServerNavGroup[] | null | undefined): NavGroup[] {
    return (groups ?? []).map((g) => ({
        label: g.label,
        items: (g.items ?? []).map((it) => ({ ...it, icon: getIcon(it.icon) })),
    }));
}

/** Encontra o item ativo pelo prefixo mais longo (evita /dashboard/store casar com /dashboard/stores). */
export function findActive(groups: NavGroup[], path: string): { group: NavGroup; item: NavItem } | null {
    // "/dashboard/store#online" e "/dashboard/store?x=1" são a tela /dashboard/store.
    const clean = path.split('#')[0].split('?')[0];
    let best: { group: NavGroup; item: NavItem } | null = null;
    let bestLen = -1;
    for (const group of groups) {
        for (const item of group.items) {
            if (item.external) continue;
            // O Início ("/dashboard") só vale exato: telas fora do menu (ex.: /dashboard/boas-vindas) não acendem o Início.
            const root = item.href.split('/').filter(Boolean).length <= 1;
            const match = clean === item.href || (!root && clean.startsWith(item.href + '/'));
            if (match && item.href.length > bestLen) {
                best = { group, item };
                bestLen = item.href.length;
            }
        }
    }
    return best;
}
