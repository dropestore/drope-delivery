import type { PricingLine } from '@/types/pos';

/**
 * Preço por quantidade no painel (PDV), o mesmo do servidor (Orders\Pricing):
 * o núcleo cobra a unidade (preço do item, ou o dos sabores). Formas de venda
 * de extensão (atacado e pack, do PRO) entram por addPricingRule(), com a
 * mesma conta do filtro drope_delivery_price_breakdown e a mesma conferência:
 * tipo conhecido, números inteiros e as unidades somando o pedido. Se algo
 * não bater, vale a unidade. O servidor recalcula tudo no pedido.
 *
 * Módulo compartilhado: a extensão importa '@/lib/pricing' e recebe esta
 * mesma instância (window.DropeDelivery.require).
 */
export interface PricingSource {
    base_price?: number;
    /** Dados de extensões do produto (ext.<id> do cardápio, ex.: ext.pro). */
    ext?: Record<string, unknown>;
}

/**
 * Regra de extensão: recebe as linhas até aqui (padrão: tudo na unidade), o
 * produto, as unidades e o preço da unidade, e devolve as linhas novas
 * (nada = mantém).
 */
export type PricingRule = (lines: PricingLine[], source: PricingSource, units: number, unitPrice: number) => PricingLine[] | null | undefined | void;

const rules: PricingRule[] = [];

/** Liga uma regra de preço (devolve a função que tira). */
export function addPricingRule(rule: PricingRule): () => void {
    if (typeof rule !== 'function') return () => undefined;
    rules.push(rule);
    return () => {
        const i = rules.indexOf(rule);
        if (i >= 0) rules.splice(i, 1);
    };
}

/** "Pack 12un", "Atacado", "Unidade" (Orders\Pricing::kindLabel). */
export function kindLabel(kind: PricingLine['kind'], packUnits?: number | null): string {
    if (kind === 'pack') return `Pack ${packUnits ?? '?'}un`;
    return kind === 'wholesale' ? 'Atacado' : 'Unidade';
}

/** Uma linha no formato do servidor (o subtotal sai da conta). */
export function pricingLine(kind: PricingLine['kind'], quantity: number, unitPrice: number, packUnits: number | null = null): PricingLine {
    const units = kind === 'pack' ? packUnits : null;
    return { kind, quantity, unit_price: unitPrice, pack_units: units, label: kindLabel(kind, units), subtotal: quantity * unitPrice };
}

const isCount = (n: unknown): n is number => typeof n === 'number' && Number.isInteger(n) && n >= 0;

/** As linhas da regra, refeitas como no servidor; null se algo não bater. */
function checked(lines: unknown, units: number): PricingLine[] | null {
    if (!Array.isArray(lines) || !lines.length) return null;
    const out: PricingLine[] = [];
    let total = 0;
    for (const l of lines as Partial<PricingLine>[]) {
        const kind = l?.kind;
        const pack = kind === 'pack' ? l.pack_units : null;
        if ((kind !== 'unit' && kind !== 'wholesale' && kind !== 'pack') || !isCount(l.quantity) || !l.quantity || !isCount(l.unit_price)) return null;
        if (kind === 'pack' && (!isCount(pack) || pack < 2)) return null;
        out.push(pricingLine(kind, l.quantity, l.unit_price, pack ?? null));
        total += l.quantity * (pack ?? 1);
    }
    return total === units ? out : null;
}

export function computeBreakdown(source: PricingSource, totalUnits: number, unitPriceOverride?: number): PricingLine[] {
    const qty = Math.max(0, Math.floor(totalUnits));
    if (qty <= 0) return [];

    const unitPrice = unitPriceOverride ?? (Number(source.base_price) || 0);
    const unitLines = [pricingLine('unit', qty, unitPrice)];
    let lines: PricingLine[] = unitLines;
    for (const rule of rules) {
        try {
            const next = rule(lines.map((l) => ({ ...l })), source, qty, unitPrice);
            if (next) lines = next;
        } catch (error) {
            console.error('[DROPE Delivery] Erro numa regra de preço', error);
        }
    }
    return lines === unitLines ? unitLines : (checked(lines, qty) ?? unitLines);
}

export function realUnitsForLine(line: PricingLine): number {
    return line.kind === 'pack' ? line.quantity * (line.pack_units ?? 1) : line.quantity;
}

export function totalRealUnits(lines: PricingLine[]): number {
    return lines.reduce((s, l) => s + realUnitsForLine(l), 0);
}

/** Subtotal for a cart item: lines + extras × real_units. */
export function itemSubtotal(
    source: PricingSource,
    quantity: number,
    extrasPerUnitCents: number,
    unitPriceOverride?: number,
): { lines: PricingLine[]; subtotal: number } {
    const lines = computeBreakdown(source, quantity, unitPriceOverride);
    const linesTotal = lines.reduce((s, l) => s + l.subtotal, 0);
    const real = totalRealUnits(lines);
    return { lines, subtotal: linesTotal + extrasPerUnitCents * real };
}
