/**
 * Formatadores pt-BR usados em todo o painel. Valores monetários chegam do
 * backend em CENTAVOS (inteiros).
 */

const brl = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
const brlNoCents = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', maximumFractionDigits: 0 });
const int = new Intl.NumberFormat('pt-BR');
const compact = new Intl.NumberFormat('pt-BR', { notation: 'compact', maximumFractionDigits: 1 });
const pct = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 });

/** 12345 → "R$ 123,45" */
export function money(cents: number | null | undefined): string {
    return brl.format((cents ?? 0) / 100);
}

/** 12345 → "R$ 123" (sem centavos — para eixos e números grandes) */
export function moneyRound(cents: number | null | undefined): string {
    return brlNoCents.format(Math.round((cents ?? 0) / 100));
}

/** 1234567 (centavos) → "R$ 12,3 mil" */
export function moneyCompact(cents: number | null | undefined): string {
    const reais = (cents ?? 0) / 100;
    if (Math.abs(reais) < 10_000) return brlNoCents.format(reais);
    return 'R$ ' + compact.format(reais);
}

export function number(n: number | null | undefined): string {
    return int.format(n ?? 0);
}

export function numberCompact(n: number | null | undefined): string {
    const v = n ?? 0;
    return Math.abs(v) < 10_000 ? int.format(v) : compact.format(v);
}

/** 12.345 → "12,3%" */
export function percent(n: number | null | undefined, digits = 1): string {
    const f = digits === 1 ? pct : new Intl.NumberFormat('pt-BR', { maximumFractionDigits: digits });
    return f.format(n ?? 0) + '%';
}

/** Variação percentual entre dois valores. null quando não há base de comparação. */
export function growth(current: number, previous: number): number | null {
    if (!previous) return current > 0 ? null : 0;
    return ((current - previous) / previous) * 100;
}

/** "+12,3%" / "−4,1%" */
export function signedPercent(n: number | null | undefined): string {
    if (n === null || n === undefined || !isFinite(n)) return '-';
    const sign = n > 0 ? '+' : n < 0 ? '−' : '';
    return sign + pct.format(Math.abs(n)) + '%';
}

export function plural(n: number, one: string, many: string): string {
    return `${int.format(n)} ${n === 1 ? one : many}`;
}

export function time(date: string | Date): string {
    return new Date(date).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
}

export function shortDate(date: string | Date): string {
    return new Date(date).toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' });
}

export function longDate(date: string | Date): string {
    return new Date(date).toLocaleDateString('pt-BR', { day: '2-digit', month: 'long', year: 'numeric' });
}

/** Converte "2026-12-11" sem cair no dia anterior por causa do fuso. */
export function parseISODate(iso: string): Date {
    const [y, m, d] = iso.slice(0, 10).split('-').map(Number);
    return new Date(y, (m ?? 1) - 1, d ?? 1);
}

const rtf = new Intl.RelativeTimeFormat('pt-BR', { numeric: 'auto' });

/** "há 5 minutos", "ontem", "há 3 dias" */
export function timeAgo(date: string | Date): string {
    const diff = (new Date(date).getTime() - Date.now()) / 1000;
    const abs = Math.abs(diff);
    if (abs < 45) return 'agora mesmo';
    if (abs < 3600) return rtf.format(Math.round(diff / 60), 'minute');
    if (abs < 86400) return rtf.format(Math.round(diff / 3600), 'hour');
    if (abs < 86400 * 30) return rtf.format(Math.round(diff / 86400), 'day');
    if (abs < 86400 * 365) return rtf.format(Math.round(diff / (86400 * 30)), 'month');
    return rtf.format(Math.round(diff / (86400 * 365)), 'year');
}

/** Minutos → "1h 20min" */
export function duration(minutes: number | null | undefined): string {
    if (minutes === null || minutes === undefined) return '-';
    const m = Math.round(minutes);
    if (m < 60) return `${m} min`;
    const h = Math.floor(m / 60);
    const r = m % 60;
    return r ? `${h}h ${r}min` : `${h}h`;
}

export function greeting(name?: string | null): string {
    const hour = new Date().getHours();
    const first = (name ?? '').trim().split(' ')[0] || '';
    const base = hour < 5 ? 'Boa noite' : hour < 12 ? 'Bom dia' : hour < 18 ? 'Boa tarde' : 'Boa noite';
    return first ? `${base}, ${first}` : base;
}

export function initials(name?: string | null): string {
    // Só palavras que começam com letra/número (ignora "(demo)", "-", "&"…).
    const parts = (name ?? '')
        .trim()
        .split(/\s+/)
        .filter((p) => /^[\p{L}\p{N}]/u.test(p));
    if (parts.length === 0) return '?';
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

export const ORDER_TYPE_LABEL: Record<string, string> = {
    delivery: 'Entrega',
    pickup: 'Retirada',
    dine_in: 'No local',
};

/**
 * Nomes curtos das formas do núcleo. Só para quando o servidor não mandou o
 * nome: prefira paymentName(), que usa o payment_method_label (ou o label das
 * linhas de relatório), com o nome das formas de extensões.
 */
export const PAYMENT_LABEL: Record<string, string> = {
    pix: 'PIX',
    credit_card: 'Crédito',
    debit_card: 'Débito',
    cash: 'Dinheiro',
    card_on_delivery: 'Cartão na entrega',
    pix_on_delivery: 'PIX na entrega',
    store_credit: 'Crédito da loja',
};

/** Nome da forma de pagamento: o do servidor; sem ele, o mapa do núcleo; sem forma, o `empty`. */
export function paymentName(method: string | null | undefined, serverLabel?: string | null, empty = '-'): string {
    if (serverLabel) return serverLabel;
    if (!method) return empty;
    return PAYMENT_LABEL[method] ?? method;
}

/** "sexta-feira, 11 de dezembro" */
export function weekdayDate(date: string | Date): string {
    return new Date(date).toLocaleDateString('pt-BR', { weekday: 'long', day: 'numeric', month: 'long' });
}

export const ORDER_SOURCE_LABEL: Record<string, string> = {
    online: 'Loja online',
    pos: 'PDV (balcão)',
    pdv_mobile: 'PDV celular',
    api: 'Integração',
};
