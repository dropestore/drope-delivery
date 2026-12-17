/**
 * Textos e regras de exibição dos cupons (lista e formulário).
 * Arquivo .ts (não .tsx) para não ser registrado como página pelo Inertia.
 */
import { money, parseISODate } from '@/lib/format';

export type CouponType = 'delivery' | 'order' | 'total';
export type CouponFormat = 'value' | 'percentage';

export interface CouponLike {
    type: CouponType;
    format: CouponFormat;
    /** Centavos (valor fixo) ou porcentagem inteira. */
    amount: number;
    valid_from?: string | null;
    valid_until?: string | null;
    usage_limit?: number | null;
    usage_limit_per_customer?: number | null;
    usage_count?: number;
    min_order_value?: number | null;
    min_order_scope?: string | null;
    is_active?: boolean;
    category_name?: string | null;
    excluded_count?: number;
}

/** Onde o desconto é aplicado, em linguagem simples. */
export const TYPE_INFO: Record<CouponType, { title: string; phrase: string; description: string }> = {
    order: { title: 'Nos produtos', phrase: 'nos produtos', description: 'Desconta do valor dos produtos (sem a entrega).' },
    delivery: { title: 'Na entrega', phrase: 'na taxa de entrega', description: 'Desconta só da taxa de entrega.' },
    total: { title: 'No total', phrase: 'no total do pedido', description: 'Desconta de tudo: produtos + entrega.' },
};

export const MIN_SCOPE_LABEL: Record<string, string> = {
    products: 'em produtos',
    delivery: 'de taxa de entrega',
    total: 'no total (produtos + entrega)',
};

/** "2026-12-30" ou "2026-12-30T03:00:00.000000Z" → Date local do dia certo. */
export function couponDate(value: string | null | undefined): Date | null {
    if (!value) return null;
    const d = parseISODate(String(value).slice(0, 10));
    return isNaN(d.getTime()) ? null : d;
}

export function shortBR(value: string | null | undefined, withYear = false): string {
    const d = couponDate(value);
    if (!d) return '';
    return d.toLocaleDateString('pt-BR', withYear ? { day: '2-digit', month: '2-digit', year: 'numeric' } : { day: '2-digit', month: '2-digit' });
}

function todayStart(): Date {
    const t = new Date();
    return new Date(t.getFullYear(), t.getMonth(), t.getDate());
}

/** Dias até o fim da validade (0 = vence hoje, negativo = vencido). null = sem prazo. */
export function daysLeft(validUntil: string | null | undefined): number | null {
    const d = couponDate(validUntil);
    if (!d) return null;
    return Math.round((d.getTime() - todayStart().getTime()) / 86_400_000);
}

/** "10%" · "R$ 5,00" · "Grátis" */
export function discountValue(format: CouponFormat, amount: number, type?: CouponType): string {
    if (format === 'percentage') {
        if (type === 'delivery' && amount >= 100) return 'Grátis';
        return `${amount || 0}%`;
    }
    return money(amount || 0).replace(',00', '');
}

/** "10% de desconto nos produtos" · "Entrega grátis" */
export function discountPhrase(c: Pick<CouponLike, 'format' | 'amount' | 'type'>): string {
    if (c.format === 'percentage' && c.type === 'delivery' && c.amount >= 100) return 'Entrega grátis';
    const value = c.format === 'percentage' ? `${c.amount || 0}%` : money(c.amount || 0);
    return `${value} de desconto ${TYPE_INFO[c.type].phrase}`;
}

/** Frase completa: "10% de desconto nos produtos, em pedidos a partir de R$ 50,00 em produtos, válido até 30/12, 1 uso por cliente." */
export function couponSentence(c: CouponLike): string {
    const parts: string[] = [discountPhrase(c)];
    if (c.min_order_value && c.min_order_value > 0) {
        parts.push(`em pedidos a partir de ${money(c.min_order_value)} ${MIN_SCOPE_LABEL[c.min_order_scope ?? 'products'] ?? ''}`.trim());
    }
    if (c.category_name) parts.push(`com pelo menos um item de "${c.category_name}"`);
    const from = couponDate(c.valid_from);
    const fromFuture = from && from.getTime() > todayStart().getTime();
    if (fromFuture && c.valid_until) parts.push(`válido de ${shortBR(c.valid_from)} a ${shortBR(c.valid_until)}`);
    else if (fromFuture) parts.push(`a partir de ${shortBR(c.valid_from)}`);
    else if (c.valid_until) parts.push(`válido até ${shortBR(c.valid_until)}`);
    else parts.push('sem data para acabar');
    if (c.usage_limit_per_customer) parts.push(c.usage_limit_per_customer === 1 ? '1 uso por cliente' : `${c.usage_limit_per_customer} usos por cliente`);
    if (c.usage_limit) parts.push(`limite de ${c.usage_limit} ${c.usage_limit === 1 ? 'uso' : 'usos'} no total`);
    if (c.excluded_count && c.excluded_count > 0) parts.push(`${c.excluded_count} ${c.excluded_count === 1 ? 'produto fora' : 'produtos fora'} da promoção`);
    return parts.join(', ') + '.';
}

export type CouponStatusKey = 'active' | 'paused' | 'expired' | 'soldout' | 'scheduled';

export const STATUS_INFO: Record<CouponStatusKey, { label: string; variant: 'success' | 'secondary' | 'danger' | 'warning' | 'info' }> = {
    active: { label: 'Ativo', variant: 'success' },
    paused: { label: 'Pausado', variant: 'secondary' },
    expired: { label: 'Vencido', variant: 'danger' },
    soldout: { label: 'Esgotado', variant: 'warning' },
    scheduled: { label: 'Agendado', variant: 'info' },
};

/** Situação real do cupom para o cliente (não só o liga/desliga). */
export function couponStatus(c: CouponLike): CouponStatusKey {
    if (!c.is_active) return 'paused';
    const left = daysLeft(c.valid_until);
    if (left !== null && left < 0) return 'expired';
    if (c.usage_limit && (c.usage_count ?? 0) >= c.usage_limit) return 'soldout';
    const from = couponDate(c.valid_from);
    if (from && from.getTime() > todayStart().getTime()) return 'scheduled';
    return 'active';
}

/** Converte o que o lojista digita ("10,50", "1.234,50", "10.5") em centavos. null = vazio/ inválido. */
export function reaisToCents(input: string): number | null {
    const s = input.trim();
    if (!s) return null;
    const normalized = s.includes(',') ? s.replace(/\./g, '').replace(',', '.') : s;
    const n = parseFloat(normalized);
    return isNaN(n) ? null : Math.round(n * 100);
}

/** 1050 → "10,50" (para preencher o campo). */
export function centsToInput(cents: number | string | null | undefined): string {
    const n = Number(cents);
    if (!cents || isNaN(n)) return '';
    return (n / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
