/**
 * $store.orders: "Meus pedidos" deste aparelho (até 20, por 90 dias).
 * Só guarda o que o próprio cliente fez aqui: nenhum pedido é buscado pelo
 * telefone. O token de cada pedido é a chave para acompanhar.
 */
import type { PublicOrder } from '../types';
import { ApiError, get } from '../lib/api';
import { load, save, storageKey } from '../lib/storage';
import { isUuid } from '../lib/uuid';

const KEY = 'orders';
const MAX = 20;
const TTL = 90 * 24 * 3600 * 1000;
/** Marca "já pediu neste aparelho" (fica mesmo se a lista for limpa). */
const ORDERED = 'ordered';

export interface SavedOrder {
    token: string;
    number: number;
    created_at: string;
    total: number;
    order_type: string;
    payment_method: string;
    status: { name: string; color: string; slug: string; done: boolean; cancelled: boolean };
    items: { name: string; quantity: number }[];
    cart: { product_id: number; quantity: number; options: { option_id: number; quantity: number }[]; observation?: string }[];
    saved_at: number;
    /** A loja juntou este pedido a outro (o acompanhamento segue por ele). */
    merged_into?: { number: number; token: string | null } | null;
}

export interface Flash {
    token: string;
    kind: 'ok' | 'error' | 'info';
    text: string;
}

/** Pedido juntado a outro: o número do que ficou e o token dele, que só vem quando os dois são deste aparelho. */
export interface MergedInto {
    order_number: number;
    token: string | null;
}

/** Erro 404 order_merged da REST → para onde o pedido foi (ou null). */
export function mergedInto(error: unknown): MergedInto | null {
    if (!(error instanceof ApiError) || error.code !== 'order_merged') return null;
    const into = (error.data as { merged_into?: Partial<MergedInto> } | null)?.merged_into;
    const token = String(into?.token ?? '').toLowerCase();
    const number = Number(into?.order_number ?? 0);
    return number > 0 ? { order_number: number, token: isUuid(token) ? token : null } : null;
}

function statusOf(order: PublicOrder): SavedOrder['status'] {
    return {
        name: order.cancelled ? 'Cancelado' : (order.status?.name ?? 'Recebido'),
        color: order.cancelled ? '#EF4444' : (order.status?.color ?? '#6B7280'),
        slug: order.status?.slug ?? '',
        done: !!(order.cancelled || order.status?.is_terminal || order.status?.is_cancellation),
        cancelled: !!(order.cancelled || order.status?.is_cancellation),
    };
}

export function createOrdersStore() {
    return {
        list: [] as SavedOrder[],
        flashes: [] as Flash[],
        refreshing: false,
        /** Já fez pedido neste aparelho (as Boas-vindas somem). */
        ordered: false,

        init() {
            this.list = this.read();
            this.ordered = this.list.length > 0 || !!load<boolean>(ORDERED, false);
            window.addEventListener('storage', (e: StorageEvent) => {
                if (e.key === storageKey(KEY)) this.list = this.read();
                if (e.key === storageKey(ORDERED) || e.key === storageKey(KEY))
                    this.ordered = this.list.length > 0 || !!load<boolean>(ORDERED, false);
            });
        },

        read(): SavedOrder[] {
            const all = load<SavedOrder[]>(KEY, []);
            const now = Date.now();
            return (Array.isArray(all) ? all : [])
                .filter((o) => o && isUuid(o.token) && now - (o.saved_at ?? 0) < TTL)
                .sort((a, b) => (b.created_at > a.created_at ? 1 : -1))
                .slice(0, MAX);
        },

        persist() {
            save(KEY, this.list.slice(0, MAX));
        },

        get active(): SavedOrder[] {
            const limit = Date.now() - 12 * 3600 * 1000;
            return this.list.filter((o) => !o.status.done && new Date(o.created_at).getTime() > limit);
        },

        find(token: string): SavedOrder | null {
            return this.list.find((o) => o.token === token) ?? null;
        },

        add(order: PublicOrder, cart: SavedOrder['cart']) {
            const entry: SavedOrder = {
                token: order.token,
                number: order.order_number,
                created_at: order.created_at,
                total: order.total,
                order_type: order.order_type,
                payment_method: order.payment_method,
                status: statusOf(order),
                items: order.items.filter((i) => !i.is_extra_fee).map((i) => ({ name: i.product_name, quantity: i.quantity })),
                cart,
                saved_at: Date.now(),
            };
            this.list = [entry, ...this.list.filter((o) => o.token !== order.token)].slice(0, MAX);
            this.persist();
            this.ordered = true;
            save(ORDERED, true);
        },

        /** A loja juntou o pedido a outro: a lista mostra para onde ele foi. */
        merged(token: string, into: MergedInto) {
            const entry = this.find(token);
            if (!entry) return;
            entry.merged_into = { number: into.order_number, token: into.token };
            entry.status = { name: `Juntado ao nº\u00a0${into.order_number}`, color: '#6B7280', slug: 'merged', done: true, cancelled: false };
            this.persist();
        },

        /** Atualiza o que mostramos (status, total) com o pedido lido da loja. */
        update(order: PublicOrder) {
            const entry = this.find(order.token);
            if (!entry) return;
            entry.status = statusOf(order);
            entry.total = order.total;
            entry.number = order.order_number;
            this.persist();
        },

        remove(token: string) {
            this.list = this.list.filter((o) => o.token !== token);
            this.persist();
        },

        clear() {
            this.list = [];
            this.persist();
        },

        /** Confere a etapa dos pedidos em andamento (até 5). */
        async refresh() {
            if (this.refreshing) return;
            const pending = this.list.filter((o) => !o.status.done).slice(0, 5);
            if (!pending.length) return;
            this.refreshing = true;
            try {
                await Promise.all(
                    pending.map(async (o) => {
                        try {
                            const order = await get<PublicOrder>(`store/orders/${o.token}`, { timeout: 12000 });
                            if (order) this.update(order);
                        } catch (e) {
                            // Juntado a outro pedido: guarda para onde foi; outro erro: fica com o último status.
                            const into = mergedInto(e);
                            if (into) this.merged(o.token, into);
                        }
                    }),
                );
            } finally {
                this.refreshing = false;
            }
        },

        /** Aviso para mostrar na tela do pedido (ex.: resultado do cartão). */
        flash(token: string, kind: Flash['kind'], text: string) {
            this.flashes = [...this.flashes.filter((f) => f.token !== token), { token, kind, text }];
        },

        takeFlash(token: string): Flash | null {
            const f = this.flashes.find((x) => x.token === token) ?? null;
            if (f) this.flashes = this.flashes.filter((x) => x.token !== token);
            return f;
        },
    };
}

export type OrdersStore = ReturnType<typeof createOrdersStore>;
