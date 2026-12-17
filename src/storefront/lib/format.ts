/** Dinheiro, datas e textos (pt-BR). Valores sempre em centavos. */

const BRL = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });

export function money(cents: number | null | undefined): string {
    const value = Number(cents);
    return BRL.format((Number.isFinite(value) ? value : 0) / 100);
}

/** "R$ 50,00" / "50" / "50,5" → centavos (null se vazio). */
export function parseMoney(text: string | number | null | undefined): number | null {
    if (typeof text === 'number') return Math.round(text);
    const raw = String(text ?? '').trim();
    if (!raw) return null;
    const clean = raw.replace(/[^\d,.-]/g, '');
    if (!clean) return null;
    // "1.234,56" → 1234.56 ; "1234.5" → 1234.5
    const normalized = clean.includes(',') ? clean.replace(/\./g, '').replace(',', '.') : clean;
    const value = Number.parseFloat(normalized);
    return Number.isFinite(value) && value >= 0 ? Math.round(value * 100) : null;
}

/** Máscara de dinheiro ao digitar: "5000" → "50,00". */
export function maskMoney(text: string): string {
    const digits = String(text ?? '')
        .replace(/\D+/g, '')
        .replace(/^0+(?=\d)/, '')
        .slice(0, 9);
    if (!digits) return '';
    const cents = Number.parseInt(digits, 10);
    return (cents / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

export function plural(n: number, one: string, many: string): string {
    return `${n} ${n === 1 ? one : many}`;
}

function toDate(iso: string | null | undefined): Date | null {
    if (!iso) return null;
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? null : d;
}

const TIME = new Intl.DateTimeFormat('pt-BR', { hour: '2-digit', minute: '2-digit' });
const DAY = new Intl.DateTimeFormat('pt-BR', { day: '2-digit', month: '2-digit' });
const FULL = new Intl.DateTimeFormat('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric' });

export function time(iso: string | null | undefined): string {
    const d = toDate(iso);
    return d ? TIME.format(d) : '';
}

export function addMinutes(iso: string | null | undefined, minutes: number): string {
    const d = toDate(iso);
    return d ? TIME.format(new Date(d.getTime() + minutes * 60000)) : '';
}

/** "hoje às 19:40", "ontem às 12:05", "12/03 às 19:40". */
export function when(iso: string | null | undefined): string {
    const d = toDate(iso);
    if (!d) return '';
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);
    const same = (a: Date, b: Date) => a.toDateString() === b.toDateString();
    const day = same(d, today) ? 'hoje' : same(d, yesterday) ? 'ontem' : DAY.format(d);
    return `${day} às ${TIME.format(d)}`;
}

const WEEKDAYS = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];

/**
 * Horário agendado como o cliente escolheu ("hoje, 16/12, às 19:30", "amanhã, ...", "sábado, 19/12, às 19:30"),
 * no fuso que vem no texto ISO do servidor (o da loja), não no do aparelho. Checkout e acompanhamento usam este.
 */
export function scheduledWhen(iso: string | null | undefined): string {
    const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/.exec(iso ?? '');
    if (!m) return when(iso);
    const [, y, mo, d, h, mi, tz] = m;
    const offset = tz === 'Z' ? 0 : (tz[0] === '-' ? -1 : 1) * (Number(tz.slice(1, 3)) * 60 + Number(tz.slice(-2)));
    const now = new Date(Date.now() + offset * 60000); // "agora" no relógio da loja (campos UTC)
    const today = Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate());
    const day = Date.UTC(Number(y), Number(mo) - 1, Number(d));
    const diff = Math.round((day - today) / 86400000);
    const name = diff === 0 ? 'hoje' : diff === 1 ? 'amanhã' : WEEKDAYS[new Date(day).getUTCDay()];
    return `${name}, ${d}/${mo}, às ${h}:${mi}`;
}

/** "2025-12-31" → "31/12/2025". */
export function date(iso: string | null | undefined): string {
    if (!iso) return '';
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
    if (m) return `${m[3]}/${m[2]}/${m[1]}`;
    const d = toDate(iso);
    return d ? FULL.format(d) : '';
}

/** Sem acento e minúsculo (busca). */
export function fold(text: string): string {
    return String(text ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase();
}
