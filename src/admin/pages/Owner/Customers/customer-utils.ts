/**
 * Utilidades compartilhadas pelas telas de Clientes (lista e ficha).
 * Arquivo .ts (não .tsx) para não ser registrado como página pelo Inertia.
 */
import { Crown, Moon, Repeat, Sparkles, type LucideIcon } from 'lucide-react';
import type { Tone } from '@/components/panel';

/** Datas do MySQL chegam como "2026-12-11 10:30:00" — o Safari não entende o espaço. */
export function parseDate(value: string | null | undefined): Date | null {
    if (!value) return null;
    const d = new Date(value.includes('T') ? value : value.replace(' ', 'T'));
    return isNaN(d.getTime()) ? null : d;
}

/** Dias corridos (por data, ignorando o horário) entre hoje e a data informada. Positivo = passado. */
export function daysSince(value: string | null | undefined): number {
    const d = parseDate(value);
    if (!d) return 0;
    const today = new Date();
    const a = new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
    const b = new Date(today.getFullYear(), today.getMonth(), today.getDate()).getTime();
    return Math.round((b - a) / 86_400_000);
}

/** "Hoje", "Ontem", "há 5 dias", "há 2 meses"… */
export function relativeDays(value: string | null | undefined): string {
    const days = daysSince(value);
    if (days <= 0) return 'Hoje';
    if (days === 1) return 'Ontem';
    if (days < 30) return `há ${days} dias`;
    const months = Math.floor(days / 30);
    if (months < 12) return months === 1 ? 'há 1 mês' : `há ${months} meses`;
    const years = Math.floor(days / 365);
    return years <= 1 ? 'há 1 ano' : `há ${years} anos`;
}

export function formatDateBR(value: string | null | undefined, withTime = false): string {
    const d = parseDate(value);
    if (!d) return '-';
    const date = d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric' });
    return withTime ? `${date} às ${d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}` : date;
}

/** Telefone brasileiro legível: (82) 99999-9999. Mantém o original se não reconhecer. */
export function formatPhone(phone: string | null | undefined): string {
    if (!phone) return '';
    let digits = phone.replace(/\D/g, '');
    if ((digits.length === 12 || digits.length === 13) && digits.startsWith('55')) digits = digits.slice(2);
    if (digits.length === 11) return `(${digits.slice(0, 2)}) ${digits.slice(2, 7)}-${digits.slice(7)}`;
    if (digits.length === 10) return `(${digits.slice(0, 2)}) ${digits.slice(2, 6)}-${digits.slice(6)}`;
    return phone;
}

/** Link para abrir conversa no WhatsApp (adiciona o 55 quando faltar). */
export function whatsappUrl(phone: string | null | undefined): string | null {
    if (!phone) return null;
    let digits = phone.replace(/\D/g, '');
    if (digits.length < 10) return null;
    if (digits.length <= 11) digits = `55${digits}`;
    return `https://wa.me/${digits}`;
}

export function firstName(name: string | null | undefined): string {
    return (name ?? '').trim().split(/\s+/)[0] || 'Este cliente';
}

// ─── Etiquetas de cliente (calculadas só com o que a tela já recebe) ─────────

export type SegmentKey = 'vip' | 'frequent' | 'new' | 'away';

export interface Segment {
    key: SegmentKey;
    label: string;
    tone: Tone;
    icon: LucideIcon;
    /** Explicação curta para o lojista. */
    hint: string;
}

export const SEGMENTS: Record<SegmentKey, Segment> = {
    vip: { key: 'vip', label: 'VIP', tone: 'violet', icon: Crown, hint: '10 pedidos ou mais. Seus clientes mais fiéis.' },
    frequent: { key: 'frequent', label: 'Frequente', tone: 'success', icon: Repeat, hint: 'Entre 4 e 9 pedidos. Já é de casa.' },
    new: { key: 'new', label: 'Novo', tone: 'info', icon: Sparkles, hint: 'Fez o primeiro pedido nos últimos 30 dias.' },
    away: { key: 'away', label: 'Sumido', tone: 'warning', icon: Moon, hint: 'Não pede há mais de 30 dias. Hora de chamar de volta!' },
};

export const AWAY_AFTER_DAYS = 30;

export function customerSegments(c: { total_orders: number; first_order_at: string | null; last_order_at: string | null }): Segment[] {
    const list: Segment[] = [];
    if (c.total_orders >= 10) list.push(SEGMENTS.vip);
    else if (c.total_orders >= 4) list.push(SEGMENTS.frequent);
    else if (c.total_orders === 1 && daysSince(c.first_order_at) <= AWAY_AFTER_DAYS) list.push(SEGMENTS.new);
    if (daysSince(c.last_order_at) > AWAY_AFTER_DAYS) list.push(SEGMENTS.away);
    return list;
}

/** Recursos ligados na loja (prop compartilhada `modules`: {coupons: true, campaigns: false…}). */
export function planFeatures(props: Record<string, unknown>): Record<string, boolean> {
    const modules = props.modules as Record<string, boolean> | undefined;
    if (modules && typeof modules === 'object') return modules;
    const pf = props.plan_features as { features?: Record<string, boolean> } | undefined;
    return pf?.features ?? {};
}

/** Situação do pagamento de um pedido, como o lojista entende. */
export const PAYMENT_STATUS: Record<string, { label: string; variant: 'success' | 'warning' | 'danger' | 'secondary' | 'info' }> = {
    paid: { label: 'Pago', variant: 'success' },
    pending: { label: 'Pendente', variant: 'warning' },
    refunded: { label: 'Devolvido', variant: 'info' },
    failed: { label: 'Recusado', variant: 'danger' },
    expired: { label: 'Expirado', variant: 'secondary' },
};
