/**
 * Prévia do preço no navegador (o servidor recalcula tudo no pedido): o
 * mesmo cálculo do Orders\Placement + Orders\Pricing.
 *
 *  - sabores (grupo type 'flavor') com pricing_mode 'highest'/'average'
 *    trocam o preço base e passam a valer 0 como adicional;
 *  - adicionais somam por unidade;
 *  - quantidade: tudo na unidade. Formas de venda de extensão (atacado e
 *    pack, do PRO) entram por api.pricing.add(regra), a mesma conta do filtro
 *    drope_delivery_price_breakdown do servidor, com a mesma conferência.
 */
import type { Group, Product, Selection } from '../types';

export interface PriceLine {
    kind: 'pack' | 'wholesale' | 'unit';
    quantity: number;
    unit_price: number;
    pack_units: number | null;
    subtotal: number;
}

/**
 * Regra de preço de extensão: recebe as linhas até aqui (padrão: tudo na unidade),
 * o produto (com product.ext), as unidades e o preço da unidade (com sabores) e
 * devolve as linhas novas (nada = mantém).
 */
export type PricingRule = (lines: PriceLine[], product: Product, units: number, unitPrice: number) => PriceLine[] | null | undefined | void;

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

function line(kind: PriceLine['kind'], quantity: number, unitPrice: number, packUnits: number | null = null): PriceLine {
    const units = kind === 'pack' ? packUnits : null;
    return { kind, quantity, unit_price: unitPrice, pack_units: units, subtotal: quantity * unitPrice };
}

const isCount = (n: unknown): n is number => typeof n === 'number' && Number.isInteger(n) && n >= 0;

/** As linhas da regra, refeitas como no servidor (Orders\Pricing); null se algo não bater. */
function checked(lines: unknown, units: number): PriceLine[] | null {
    if (!Array.isArray(lines) || !lines.length) return null;
    const out: PriceLine[] = [];
    let total = 0;
    for (const l of lines as Partial<PriceLine>[]) {
        const kind = l?.kind;
        const pack = kind === 'pack' ? l.pack_units : null;
        if ((kind !== 'unit' && kind !== 'wholesale' && kind !== 'pack') || !isCount(l.quantity) || !l.quantity || !isCount(l.unit_price))
            return null;
        if (kind === 'pack' && (!isCount(pack) || pack < 2)) return null;
        out.push(line(kind, l.quantity, l.unit_price, pack ?? null));
        total += l.quantity * (pack ?? 1);
    }
    return total === units ? out : null;
}

function isFlavorPricing(group: Group): boolean {
    return group.type === 'flavor' && group.pricing_mode !== 'sum';
}

/** [preço base de uma unidade, adicionais por unidade]. */
export function unitParts(product: Product, sel: Selection): [number, number] {
    let unit = product.price;
    const replaced = new Set<number>();

    for (const group of product.groups) {
        if (!isFlavorPricing(group)) continue;
        const prices: number[] = [];
        for (const option of group.options) {
            const qty = sel[group.id]?.[option.id] ?? 0;
            for (let i = 0; i < qty; i++) prices.push(option.price);
        }
        if (prices.length) {
            unit = group.pricing_mode === 'highest' ? Math.max(...prices) : Math.round(prices.reduce((a, b) => a + b, 0) / prices.length);
            group.options.forEach((o) => replaced.add(o.id));
        }
    }

    let extras = 0;
    for (const group of product.groups) {
        for (const option of group.options) {
            const qty = sel[group.id]?.[option.id] ?? 0;
            if (qty > 0 && !replaced.has(option.id)) extras += option.price * qty;
        }
    }
    return [unit, extras];
}

/** Linhas de preço do item: unidade + regras das extensões (como o servidor). */
export function breakdown(product: Product, units: number, unitPrice: number): PriceLine[] {
    if (units <= 0) return [];
    const unitLines = [line('unit', units, unitPrice)];
    let lines: PriceLine[] = unitLines;
    for (const rule of rules) {
        try {
            const next = rule(
                lines.map((l) => ({ ...l })),
                product,
                units,
                unitPrice,
            );
            if (next) lines = next;
        } catch (error) {
            console.error('[DROPE Delivery] Erro numa regra de preço', error);
        }
    }
    return lines === unitLines ? unitLines : (checked(lines, units) ?? unitLines);
}

function realUnits(line: PriceLine): number {
    return line.kind === 'pack' ? line.quantity * Math.max(1, line.pack_units ?? 1) : line.quantity;
}

/** Total da linha (quantidade × preço com adicionais, atacado e pack). */
export function lineTotal(product: Product, quantity: number, sel: Selection): number {
    const [unit, extras] = unitParts(product, sel);
    return breakdown(product, quantity, unit).reduce((sum, line) => sum + line.subtotal + extras * realUnits(line), 0);
}

/** Opções do item da sacola → seleção {grupo: {opção: qtd}}. */
export function selectionFrom(options: { option_id: number; group_id: number; quantity: number }[]): Selection {
    const sel: Selection = {};
    for (const o of options) {
        (sel[o.group_id] ??= {})[o.option_id] = (sel[o.group_id]?.[o.option_id] ?? 0) + o.quantity;
    }
    return sel;
}
