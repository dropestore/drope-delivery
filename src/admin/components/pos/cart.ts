import { itemSubtotal } from '@/lib/pricing';
import type { CartItem, CartItemExtra, PosProduct } from '@/types/pos';

/** Limites aceitos pelo servidor (CounterOrder::rules). */
export const MAX_ITEM_QTY = 99;
export const MAX_CART_LINES = 50;

/** Sabores cobrados pelo maior/média substituem o preço do item (não somam como adicional). */
export function replacesBase(group: { type?: string; pricing_mode?: string | null }): boolean {
    return group.type === 'flavor' && !!group.pricing_mode && group.pricing_mode !== 'sum';
}

/**
 * Preço base efetivo e adicionais por unidade, com a mesma regra do servidor
 * (OrderPlacementService::priceOptions): sabores no modo maior/média trocam o
 * preço do item; os demais somam preço x quantidade.
 */
export function unitPricing(product: PosProduct, extras: CartItemExtra[]): { base: number; addons: number } {
    let base = product.price;
    let addons = 0;
    for (const group of product.extra_groups) {
        const chosen = extras.filter((e) => e.group_id === group.id);
        if (chosen.length === 0) continue;
        if (replacesBase(group)) {
            const prices: number[] = [];
            for (const e of chosen) for (let i = 0; i < Math.max(1, e.quantity); i++) prices.push(e.price);
            base = group.pricing_mode === 'highest' ? Math.max(...prices) : Math.round(prices.reduce((a, b) => a + b, 0) / prices.length);
        } else {
            addons += chosen.reduce((s, e) => s + e.price * Math.max(1, e.quantity), 0);
        }
    }
    return { base, addons };
}

function extrasKey(extras: CartItemExtra[]): string {
    return [...extras]
        .sort((a, b) => a.option_id - b.option_id)
        .map((e) => `${e.option_id}x${e.quantity}`)
        .join('.');
}

/** Total de uma linha: linhas de preço (unidade ou formas de venda de extensão) + adicionais por unidade real. */
export function lineTotal(item: CartItem): number {
    return itemSubtotal(item, item.quantity, item.extras_total, item.price).subtotal;
}

export function cartSubtotal(cart: CartItem[]): number {
    return cart.reduce((s, i) => s + lineTotal(i), 0);
}

export function toCartItem(product: PosProduct, extras: CartItemExtra[], observations: string, quantity = 1): CartItem {
    const { base, addons } = unitPricing(product, extras);
    return {
        product_id: product.id,
        name: product.name,
        price: base,
        quantity: Math.min(MAX_ITEM_QTY, Math.max(1, quantity)),
        extras,
        observations,
        extras_total: addons,
        ...(product.ext ? { ext: product.ext } : {}),
    };
}

/** Soma na linha igual (mesmo produto, opções e observação) ou cria outra. */
export function addToCart(prev: CartItem[], product: PosProduct, extras: CartItemExtra[], observations: string, quantity = 1): CartItem[] {
    const key = extrasKey(extras);
    const idx = prev.findIndex((i) => i.product_id === product.id && extrasKey(i.extras) === key && i.observations === observations);
    if (idx !== -1) {
        return prev.map((i, n) => (n === idx ? { ...i, quantity: Math.min(MAX_ITEM_QTY, i.quantity + quantity) } : i));
    }
    if (prev.length >= MAX_CART_LINES) return prev;
    return [...prev, toCartItem(product, extras, observations, quantity)];
}

/** Itens no formato do servidor: só ids e quantidades (o preço vem do banco). */
export function payloadItems(cart: CartItem[]) {
    return cart.map((i) => ({
        product_id: i.product_id,
        quantity: i.quantity,
        options: i.extras.map((e) => ({ option_id: e.option_id, quantity: Math.max(1, e.quantity) })),
        observation: i.observations.trim() || null,
    }));
}

/** Chave única de uma tentativa de envio (o mesmo envio repetido vira o mesmo pedido). */
export function newAttemptKey(): string {
    try {
        if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    } catch {
        /* contexto sem https: usa o modo simples abaixo */
    }
    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}-${Math.random().toString(36).slice(2, 12)}`;
}
