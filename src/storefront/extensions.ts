/**
 * Encaixe do PRO e das extensões na loja (lado do núcleo).
 *
 * window.ddStore é a fila: quem carrega antes da loja põe ali a sua função
 * (ou { id, setup }); a loja roda todas antes do Alpine.start(). Depois de
 * ligar, window.ddStore vira um objeto com push() que roda na hora.
 *
 * Ordem de carregamento: a loja liga depois do DOMContentLoaded (os scripts
 * com defer das extensões já rodaram) e ainda espera as extensões listadas
 * no boot (boot.extensions) que não chegaram — script adiado por plugin de
 * otimização, por exemplo — por até 3 s. Chegar = push com o mesmo id, ou o
 * <script id="drope-delivery-storefront-<id>-js"> terminar (load/error).
 */
import type { StoreApi, StoreEntry, StoreQueue, StoreSetup } from './sdk';
import type { Boot } from './types';
import type { CartStore } from './stores/cart';
import type { CheckoutStore } from './stores/checkout';
import type { OrdersStore } from './stores/orders';
import { addRoute, hasRoute, type DdStore } from './stores/dd';
import { ApiError, apiUrl, get, post, request } from './lib/api';
import { emit, on } from './lib/events';
import { money } from './lib/format';
import { paymentMethods } from './lib/payment-methods';
import { addPricingRule, breakdown } from './lib/pricing';
import { drop, load, save, storageKey } from './lib/storage';

const WAIT_MS = 3000;

let api: StoreApi | null = null;
let started = false;
const arrived = new Set<string>();
let waiter: (() => void) | null = null;

/** Handle do script de uma extensão (o mesmo do PHP). */
export function scriptId(id: string): string {
    return `drope-delivery-storefront-${id}-js`;
}

function markArrived(id: string): void {
    arrived.add(id);
    waiter?.();
}

/**
 * Chamado quando o script da loja roda (antes do DOMContentLoaded): ouve o
 * fim dos scripts das extensões, para não esperar por quem já chegou sem id.
 */
export function watchExtensionScripts(ids: string[]): void {
    for (const id of ids) {
        const el = document.getElementById(scriptId(id));
        if (!el) continue;
        el.addEventListener('load', () => markArrived(id), { once: true });
        el.addEventListener('error', () => markArrived(id), { once: true });
    }
}

function run(entry: StoreEntry): void {
    const setup: StoreSetup | undefined = typeof entry === 'function' ? entry : entry?.setup;
    const id = typeof entry === 'object' && entry && typeof entry.id === 'string' ? entry.id : '';
    if (typeof setup === 'function' && api) {
        try {
            setup(api);
        } catch (error) {
            console.error(`[DROPE Delivery] Erro na extensão da loja${id ? ` "${id}"` : ''}`, error);
        }
    }
    if (id) markArrived(id);
}

/** Cria a api da loja (as lojas do Alpine já existem). */
export function createApi(Alpine: any, boot: Boot): StoreApi {
    const ext = (boot.ext ?? {}) as Record<string, unknown>;
    const stores = {
        get dd(): DdStore {
            return Alpine.store('dd');
        },
        get cart(): CartStore {
            return Alpine.store('cart');
        },
        get checkout(): CheckoutStore {
            return Alpine.store('checkout');
        },
        get orders(): OrdersStore {
            return Alpine.store('orders');
        },
    };

    api = {
        version: boot.v,
        Alpine,
        boot,
        ext: <T>(id: string) => (ext[id] ?? {}) as T,
        stores,
        data: (name, factory) => Alpine.data(name, factory),
        store: (name: string, value?: unknown) => (value === undefined ? Alpine.store(name) : (Alpine.store(name, value), Alpine.store(name))),
        on,
        emit,
        money,
        rest: {
            get: (path, options = {}) => get(path, options),
            post: (path, body, options = {}) => post(path, body, options),
            request: (path, options = {}) => request(path, options),
            url: apiUrl,
            ApiError,
        },
        storage: { load, save, drop, key: storageKey },
        toast: (text, kind = 'ok', ms) => stores.dd.toast(text, kind, ms),
        go: (path, replace = false) => stores.dd.go(path, replace),
        back: () => stores.dd.back(),
        routes: {
            add: (name: string) => {
                const ok = addRoute(name);
                // Página aberta direto em #/<nome>: a tela abre já com a rota nova.
                if (ok) stores.dd.sync();
                else if (!hasRoute(name)) console.error(`[DROPE Delivery] Nome de tela inválido: "${name}".`);
                return ok;
            },
            has: hasRoute,
        },
        payments: paymentMethods,
        pricing: { add: addPricingRule, breakdown },
        field: (key: string, read: (full: boolean) => unknown) => {
            if (!/^[a-z][a-z0-9_]{0,39}$/.test(key) || typeof read !== 'function') {
                console.error(`[DROPE Delivery] Campo de pedido inválido: "${key}".`);
                return () => undefined;
            }
            const fields = stores.checkout.fields;
            fields[key] = read;
            return () => {
                if (fields[key] === read) delete fields[key];
            };
        },
        get started() {
            return started;
        },
    } as StoreApi;

    return api;
}

/** Roda a fila (quem chegou antes da loja) e passa a rodar na hora quem chegar depois. */
export function drainQueue(): void {
    const queued = window.ddStore;
    const entries: StoreEntry[] = Array.isArray(queued) ? queued.slice() : [];
    const queue: StoreQueue = {
        push(...more: StoreEntry[]) {
            more.forEach(run);
            return 0;
        },
    };
    window.ddStore = queue;
    entries.forEach(run);
}

/** Espera as extensões do boot que ainda não chegaram (no máximo 3 s). */
export function waitForExtensions(ids: string[]): Promise<void> {
    const missing = () => ids.filter((id) => !arrived.has(id) && document.getElementById(scriptId(id)));
    if (!missing().length) return Promise.resolve();
    return new Promise((resolve) => {
        const timer = window.setTimeout(done, WAIT_MS);
        function done() {
            window.clearTimeout(timer);
            waiter = null;
            resolve();
        }
        waiter = () => {
            if (!missing().length) done();
        };
    });
}

export function markStarted(): void {
    started = true;
}
