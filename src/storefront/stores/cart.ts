/**
 * $store.cart: a sacola, guardada só neste aparelho (3 dias). O total aqui é
 * prévia; o servidor recalcula tudo na cotação e no pedido.
 */
import type { CartItem, CartOption, Product, Selection } from '../types';
import { load, save, storageKey } from '../lib/storage';
import { lineTotal, selectionFrom, unitParts } from '../lib/pricing';
import type { DdStore } from './dd';

const KEY = 'cart';
const TTL = 3 * 24 * 3600 * 1000;
const MAX_ITEMS = 50;

interface Saved {
    v: 1;
    at: number;
    items: CartItem[];
}

function keyFor(productId: number, options: CartOption[], observation: string): string {
    const opts = options
        .map((o) => `${o.option_id}x${o.quantity}`)
        .sort()
        .join(',');
    return `${productId}|${opts}|${observation.trim().toLowerCase()}`;
}

export function createCartStore(dd: () => DdStore) {
    return {
        items: [] as CartItem[],

        init() {
            this.items = this.read();
            window.addEventListener('storage', (e: StorageEvent) => {
                if (e.key === storageKey(KEY)) this.items = this.read();
            });
            window.addEventListener('dd:menu', () => this.sync());
        },

        read(): CartItem[] {
            const saved = load<Saved | null>(KEY, null);
            if (!saved || saved.v !== 1 || !Array.isArray(saved.items) || Date.now() - saved.at > TTL) return [];
            return saved.items.filter((i) => i && i.product_id && i.quantity > 0);
        },

        persist() {
            if (this.items.length) save(KEY, { v: 1, at: Date.now(), items: this.items } satisfies Saved);
            else save(KEY, { v: 1, at: Date.now(), items: [] } satisfies Saved);
        },

        get count(): number {
            return this.items.reduce((n, i) => n + i.quantity, 0);
        },

        get subtotal(): number {
            return this.items.reduce((sum, i) => sum + this.lineTotal(i), 0);
        },

        lineTotal(item: CartItem): number {
            const product = dd().product(item.product_id);
            if (!product) return item.unit * item.quantity;
            return lineTotal(product, item.quantity, selectionFrom(item.options));
        },

        /** "2x Bacon, Cheddar" */
        optionsText(item: CartItem): string {
            return item.options.map((o) => (o.quantity > 1 ? `${o.quantity}x ${o.name}` : o.name)).join(', ');
        },

        quantityOf(productId: number): number {
            return this.items.filter((i) => i.product_id === productId).reduce((n, i) => n + i.quantity, 0);
        },

        add(product: Product, sel: Selection, quantity: number, observation = ''): boolean {
            const options: CartOption[] = [];
            for (const group of product.groups) {
                for (const option of group.options) {
                    const qty = sel[group.id]?.[option.id] ?? 0;
                    if (qty > 0) {
                        options.push({ option_id: option.id, group_id: group.id, quantity: qty, name: option.name, price: option.price });
                    }
                }
            }
            const obs = observation.trim().slice(0, 500);
            const key = keyFor(product.id, options, obs);
            const [unit, extras] = unitParts(product, sel);
            const existing = this.items.find((i) => i.key === key);
            const max = product.stock !== null && product.stock > 0 ? product.stock : 99;

            if (existing) {
                existing.quantity = Math.min(max, existing.quantity + quantity);
                existing.name = product.name;
            } else {
                if (this.items.length >= MAX_ITEMS) {
                    dd().toast('Sua sacola está cheia. Finalize este pedido primeiro.', 'error');
                    return false;
                }
                this.items.push({
                    key,
                    product_id: product.id,
                    name: product.name,
                    image: product.thumb || product.image || '',
                    quantity: Math.min(max, quantity),
                    options,
                    observation: obs,
                    unit: unit + extras,
                });
            }
            this.persist();
            return true;
        },

        inc(key: string) {
            const item = this.items.find((i) => i.key === key);
            if (!item) return;
            const product = dd().product(item.product_id);
            const max = product && product.stock !== null && product.stock > 0 ? product.stock : 99;
            if (item.quantity >= max) {
                dd().toast(product && product.stock ? `Só temos ${product.stock} em estoque` : 'Quantidade máxima', 'info');
                return;
            }
            item.quantity++;
            this.persist();
        },

        dec(key: string) {
            const item = this.items.find((i) => i.key === key);
            if (!item) return;
            if (item.quantity <= 1) {
                this.remove(key);
                return;
            }
            item.quantity--;
            this.persist();
        },

        remove(key: string) {
            this.items = this.items.filter((i) => i.key !== key);
            this.persist();
        },

        clear() {
            this.items = [];
            this.persist();
        },

        /** Formato da REST: [{product_id, quantity, options:[{option_id, quantity}], observation}]. */
        payload() {
            return this.items.map((i) => ({
                product_id: i.product_id,
                quantity: i.quantity,
                options: i.options.map((o) => ({ option_id: o.option_id, quantity: o.quantity })),
                observation: i.observation || undefined,
            }));
        },

        /** Cardápio novo: tira o que não existe mais. */
        sync() {
            const before = this.items.length;
            this.items = this.items.filter((item) => {
                const product = dd().product(item.product_id);
                if (!product) return false;
                const ids = new Set<number>();
                product.groups.forEach((g) => g.options.forEach((o) => ids.add(o.id)));
                return item.options.every((o) => ids.has(o.option_id));
            });
            for (const item of this.items) {
                const product = dd().product(item.product_id);
                if (product) {
                    item.name = product.name;
                    item.image = product.thumb || product.image || item.image;
                }
            }
            if (this.items.length !== before) {
                this.persist();
                dd().toast('Um item da sua sacola saiu do cardápio e foi removido.', 'info', 4500);
            }
        },

        /** Põe de volta os itens de um pedido antigo ("Pedir de novo"). */
        reorder(items: { product_id: number; quantity: number; options: { option_id: number; quantity: number }[]; observation?: string }[]): number {
            let added = 0;
            for (const raw of items ?? []) {
                const product = dd().product(raw.product_id);
                if (!product || product.sold_out) continue;
                const sel: Selection = {};
                let ok = true;
                for (const o of raw.options ?? []) {
                    const group = product.groups.find((g) => g.options.some((op) => op.id === o.option_id && op.available));
                    if (!group) {
                        ok = false;
                        break;
                    }
                    (sel[group.id] ??= {})[o.option_id] = o.quantity;
                }
                if (!ok) continue;
                if (this.add(product, sel, Math.max(1, raw.quantity), raw.observation ?? '')) added++;
            }
            return added;
        },
    };
}

export type CartStore = ReturnType<typeof createCartStore>;
