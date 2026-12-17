/**
 * Detalhes do cardápio no painel: selos, porção, preço riscado e horários de venda.
 * Espelha App\Services\Catalog\ProductDetails e ProductAvailability (PHP), para a
 * prévia do painel mostrar o mesmo texto que o cliente vai ler na vitrine.
 */

/** Janela de venda: dias (0 = domingo até 6 = sábado) e horário "HH:MM". */
export interface AvailabilityWindow {
    days: number[];
    start: string;
    end: string;
}

export const MAX_WINDOWS = 4;
export const MAX_SERVES = 20;

export const DIETARY_OPTIONS = [
    { value: 'vegano', label: 'Vegano' },
    { value: 'vegetariano', label: 'Vegetariano' },
    { value: 'sem_lactose', label: 'Sem lactose' },
    { value: 'zero_acucar', label: 'Zero açúcar' },
    { value: 'organico', label: 'Orgânico' },
] as const;

export type DietaryTag = (typeof DIETARY_OPTIONS)[number]['value'];

export const PORTION_UNITS = [
    { value: 'g', label: 'g (gramas)', one: 'g', many: 'g' },
    { value: 'kg', label: 'kg (quilos)', one: 'kg', many: 'kg' },
    { value: 'ml', label: 'ml (mililitros)', one: 'ml', many: 'ml' },
    { value: 'l', label: 'L (litros)', one: 'L', many: 'L' },
    { value: 'unidades', label: 'unidades', one: 'unidade', many: 'unidades' },
    { value: 'fatias', label: 'fatias', one: 'fatia', many: 'fatias' },
    { value: 'pedacos', label: 'pedaços', one: 'pedaço', many: 'pedaços' },
] as const;

export type PortionUnit = (typeof PORTION_UNITS)[number]['value'];

export const WEEKDAYS = [
    { value: 0, short: 'Dom', name: 'Domingo' },
    { value: 1, short: 'Seg', name: 'Segunda' },
    { value: 2, short: 'Ter', name: 'Terça' },
    { value: 3, short: 'Qua', name: 'Quarta' },
    { value: 4, short: 'Qui', name: 'Quinta' },
    { value: 5, short: 'Sex', name: 'Sexta' },
    { value: 6, short: 'Sáb', name: 'Sábado' },
] as const;

const DAY_SHORT = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
const DAY_PLURAL = ['aos domingos', 'às segundas', 'às terças', 'às quartas', 'às quintas', 'às sextas', 'aos sábados'];

export function dietaryLabel(value: string): string | null {
    return DIETARY_OPTIONS.find((o) => o.value === value)?.label ?? null;
}

/** "a, b e c". */
export function joinPt(items: string[]): string {
    if (items.length <= 1) return items[0] ?? '';
    return `${items.slice(0, -1).join(', ')} e ${items[items.length - 1]}`;
}

function toMinutes(time: string): number | null {
    const m = /^(\d{1,2}):(\d{2})(?::\d{2})?$/.exec((time ?? '').trim());
    if (!m) return null;
    const h = Number(m[1]);
    const i = Number(m[2]);
    if (h > 23 || i > 59) return null;
    return h * 60 + i;
}

function cleanTime(time: string): string | null {
    const min = toMinutes(time);
    if (min === null) return null;
    return `${String(Math.floor(min / 60)).padStart(2, '0')}:${String(min % 60).padStart(2, '0')}`;
}

/** "07:00" → "7h"; "10:30" → "10h30". */
export function clock(time: string): string {
    const min = toMinutes(time) ?? 0;
    const h = Math.floor(min / 60);
    const i = min % 60;
    return `${h}h${i > 0 ? String(i).padStart(2, '0') : ''}`;
}

/** Fim antes do início: a janela passa da meia-noite (ex.: 18h às 2h). */
export function isOvernight(w: AvailabilityWindow): boolean {
    const s = toMinutes(w.start);
    const e = toMinutes(w.end);
    return s !== null && e !== null && e < s;
}

/** Problema de uma janela para mostrar ao lojista (null = ok). */
export function windowProblem(w: AvailabilityWindow): string | null {
    if (!w.days || w.days.length === 0) return 'Escolha pelo menos um dia da semana.';
    const s = toMinutes(w.start);
    const e = toMinutes(w.end);
    if (s === null || e === null) return 'Informe o início e o fim.';
    if (s === e) return 'O fim precisa ser diferente do início. Para o dia todo, use 00:00 às 23:59.';
    return null;
}

/** Janelas válidas, com dias em ordem e horas "HH:MM" (mesma limpeza do servidor). */
export function cleanWindows(windows: AvailabilityWindow[] | null | undefined): AvailabilityWindow[] {
    if (!Array.isArray(windows)) return [];
    const out: AvailabilityWindow[] = [];
    for (const w of windows) {
        if (!w || typeof w !== 'object') continue;
        const days = Array.from(new Set((w.days ?? []).map(Number).filter((d) => Number.isInteger(d) && d >= 0 && d <= 6))).sort((a, b) => a - b);
        const start = cleanTime(w.start);
        const end = cleanTime(w.end);
        if (days.length === 0 || !start || !end || start === end) continue;
        out.push({ days, start, end });
        if (out.length >= MAX_WINDOWS) break;
    }
    return out;
}

/** "de seg a sex", "sáb e dom", "aos sábados", "todos os dias". */
export function describeDays(input: number[]): string {
    const days = Array.from(new Set(input)).sort((a, b) => a - b);
    if (days.length === 7) return 'todos os dias';
    if (days.length === 1) return DAY_PLURAL[days[0]] ?? '';

    // Começa logo depois de um dia de folga para juntar sequências que passam pelo domingo.
    let first = days[0];
    for (const d of days) {
        if (!days.includes((d + 6) % 7)) {
            first = d;
            break;
        }
    }
    const runs: number[][] = [];
    let run: number[] = [];
    for (let i = 0; i < 7; i++) {
        const d = (first + i) % 7;
        if (days.includes(d)) {
            run.push(d);
        } else if (run.length > 0) {
            runs.push(run);
            run = [];
        }
    }
    if (run.length > 0) runs.push(run);

    const items: string[] = [];
    for (const r of runs) {
        if (r.length >= 3) {
            items.push(`de ${DAY_SHORT[r[0]]} a ${DAY_SHORT[r[r.length - 1]]}`);
        } else {
            for (const d of r) items.push(DAY_SHORT[d]);
        }
    }
    return joinPt(items);
}

/** "de seg a sex, 7h às 10h30"; "sáb e dom, 11h às 15h e 18h às 23h" (null = sempre). */
export function describeWindows(windows: AvailabilityWindow[] | null | undefined): string | null {
    const clean = cleanWindows(windows);
    if (clean.length === 0) return null;

    const groups = new Map<string, { days: number[]; times: string[] }>();
    for (const w of clean) {
        const key = w.days.join(',');
        const time = w.start === '00:00' && w.end === '23:59' ? 'o dia todo' : `${clock(w.start)} às ${clock(w.end)}`;
        const group = groups.get(key) ?? { days: w.days, times: [] };
        if (!group.times.includes(time)) group.times.push(time);
        groups.set(key, group);
    }

    return Array.from(groups.values())
        .map((g) => `${describeDays(g.days)}, ${joinPt(g.times)}`)
        .join('; ');
}

/** "Disponível de seg a sex, 7h às 10h30" (null = sempre). */
export function availabilityText(windows: AvailabilityWindow[] | null | undefined): string | null {
    const text = describeWindows(windows);
    return text ? `Disponível ${text}` : null;
}

/** Desconto em % quando o preço original é maior (null = sem promoção). */
export function discountPercent(price: number, compareAt: number | null | undefined): number | null {
    if (!compareAt || price <= 0 || compareAt <= price) return null;
    return Math.max(1, Math.round((1 - price / compareAt) * 100));
}

export function servesLabel(serves: number | null | undefined): string | null {
    if (!serves || serves < 1) return null;
    return `Serve ${serves} ${serves === 1 ? 'pessoa' : 'pessoas'}`;
}

/** "500 g", "1,5 kg", "8 fatias", "1 fatia" (null = não informado). */
export function portionLabel(quantity: number | string | null | undefined, unit: string | null | undefined): string | null {
    const q = typeof quantity === 'string' ? parseFloat(quantity.replace(',', '.')) : quantity;
    const u = PORTION_UNITS.find((o) => o.value === unit);
    if (!u || q === null || q === undefined || !Number.isFinite(q) || q <= 0) return null;
    const number = q.toLocaleString('pt-BR', { maximumFractionDigits: 2 });
    return `${number} ${Math.abs(q - 1) < 0.0001 ? u.one : u.many}`;
}

/** "Serve 2 pessoas · 500 g" (null = nenhum detalhe). */
export function detailsLine(serves: number | null | undefined, quantity: number | string | null | undefined, unit: string | null | undefined): string | null {
    const parts = [servesLabel(serves), portionLabel(quantity, unit)].filter(Boolean);
    return parts.length > 0 ? parts.join(' · ') : null;
}
