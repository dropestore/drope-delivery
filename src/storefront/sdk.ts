/**
 * SDK da loja online para o PRO e as extensões pagas.
 *
 * No JS da extensão (build/vite.storefront-plugin.config.ts):
 *
 *   import { onStore } from '@drope/storefront';
 *
 *   onStore('minha-extensao', (api) => {
 *       api.data('ddMinhaCoisa', () => ({ aberto: false }));
 *       api.on('order', ({ order }) => console.log('Pedido', order.order_number));
 *   });
 *
 * Sem build: (window.ddStore ||= []).push({ id: 'minha-extensao', setup(api) { ... } }).
 *
 * Este arquivo só tem tipos e o ajudante onStore(): não traz o Alpine nem
 * nada do núcleo para o arquivo da extensão. A loja já está na página e
 * entrega tudo pela api (Alpine, lojas $store, eventos, REST...).
 * Contrato completo: docs/contratos.md §7.2.
 */
import type { PaymentMethods } from './lib/payment-methods';
import type { PriceLine, PricingRule } from './lib/pricing';
import type { CartStore } from './stores/cart';
import type { CheckoutStore } from './stores/checkout';
import type { DdStore } from './stores/dd';
import type { OrdersStore } from './stores/orders';
import type { Boot, Product } from './types';
import type { ApiError, Reply } from './lib/api';

export type { CheckoutPaymentContext, Cleanup, PaymentHandler, PaymentNotice, TrackingPaymentContext } from './lib/payment-methods';
export type { PriceLine, PricingRule } from './lib/pricing';
export type { Boot, CartItem, Menu, Product, PublicOrder, Quote, StoreConfig, WelcomeNotice } from './types';
export type { CartStore, CheckoutStore, DdStore, OrdersStore };

/** O Alpine da loja (instância própria, prefixo dd-). */
export interface AlpineLike {
    data(name: string, callback: (...args: any[]) => object): void;
    store(name: string, value?: unknown): any;
    effect(callback: () => void): unknown;
    reactive<T extends object>(value: T): T;
    nextTick(callback?: () => void): Promise<void>;
    initTree(el: Element): void;
    directive(name: string, handler: (...args: any[]) => unknown): unknown;
    magic(name: string, handler: (...args: any[]) => unknown): void;
    [key: string]: any;
}

export interface RestOptions {
    etag?: string | null;
    timeout?: number;
    signal?: AbortSignal;
}

/** O que a loja entrega para quem se registra. */
export interface StoreApi {
    /** Versão do plugin grátis. */
    version: string;
    /** O Alpine da loja: use para Alpine.data/store/directive (nunca importe outro Alpine). */
    Alpine: AlpineLike;
    /** Dados de partida da página (boot). */
    boot: Boot;
    /** Dados da sua extensão: boot.ext[id] (Storefront\Assets::extension, args.data). */
    ext<T = Record<string, unknown>>(id: string): T;
    /** As lojas do Alpine ($store.dd, $store.cart, $store.checkout, $store.orders). */
    stores: { dd: DdStore; cart: CartStore; checkout: CheckoutStore; orders: OrdersStore };
    /** Alpine.data com o prefixo da loja (use um nome com o prefixo da extensão). */
    data(name: string, factory: (...args: any[]) => object): void;
    /** Alpine.store: lê (um argumento) ou cria (dois). */
    store<T = any>(name: string, value?: T): T;
    /** Ouve um evento da loja (cart, quote, route, order, tracking, menu, ready...). Devolve a função que para. */
    on<T = any>(name: string, handler: (detail: T, event: CustomEvent<T>) => void): () => void;
    /** Avisa um evento (dd:<nome> na window). Use o id da extensão no nome: "roleta:girou". */
    emit(name: string, detail?: unknown): void;
    /** 1234 → "R$ 12,34". */
    money(cents: number | null | undefined): string;
    /** REST pública da loja (drope-delivery/v1/...), com o mesmo tratamento de erro do núcleo. */
    rest: {
        get<T = unknown>(path: string, options?: RestOptions): Promise<T>;
        post<T = unknown>(path: string, body: unknown, options?: RestOptions): Promise<T>;
        request<T = unknown>(path: string, options?: RestOptions & { method?: 'GET' | 'POST'; body?: unknown }): Promise<Reply<T>>;
        url(path: string, query?: Record<string, string>): string;
        /** Para conferir erros: error instanceof api.rest.ApiError (status, code, message, errors, data). */
        ApiError: typeof ApiError;
    };
    /** Guardado só neste aparelho (localStorage, com o prefixo do site). */
    storage: {
        load<T>(key: string, fallback: T): T;
        save(key: string, value: unknown): void;
        drop(key: string): void;
        key(key: string): string;
    };
    /** Aviso rápido no rodapé da loja. */
    toast(text: string, kind?: 'ok' | 'error' | 'info', ms?: number): void;
    /** Abre uma tela ("#/sacola", "#/roleta"); replace troca a atual. */
    go(path: string, replace?: boolean): void;
    /** Fecha a tela de cima (como o Voltar do celular). */
    back(): void;
    /** Telas da extensão: routes.add('roleta') libera #/roleta e #/roleta/<parâmetro>. */
    routes: { add(name: string): boolean; has(name: string): boolean };
    /** Formas de pagamento (PRO, gateways): register({ key, mount, prepare, complete, pending... }). */
    payments: PaymentMethods;
    /**
     * Prévia do preço por quantidade (formas de venda, como atacado e pack): add(regra) liga uma regra
     * (devolve a função que tira); breakdown() dá as linhas que a loja usa. A regra precisa fazer a mesma
     * conta do filtro drope_delivery_price_breakdown do servidor, que é quem decide o preço.
     */
    pricing: {
        add(rule: PricingRule): () => void;
        breakdown(product: Product, units: number, unitPrice: number): PriceLine[];
    };
    /**
     * Campo da extensão no pedido: vai na cotação e no pedido, dentro de "context".
     * scheduled_for, order_bump_ids, wallet_requested e table_token vão como estão (o núcleo os entende);
     * qualquer outra chave vai em context.ext.<chave> (no PHP: $ctx['ext']['<chave>'] e $data['ext']).
     * read(full) roda a cada cotação (full = true só ao criar o pedido); undefined ou null = não manda.
     * Se read() lê dados reativos (api.store, $store), a loja cota de novo sozinha quando eles mudam.
     * Chave: [a-z][a-z0-9_]{0,39}. Devolve a função que remove o campo.
     */
    field(key: string, read: (full: boolean) => unknown): () => void;
    /** true depois que o Alpine ligou (quem chega depois roda na hora). */
    readonly started: boolean;
}

export type StoreSetup = (api: StoreApi) => void;
export type StoreEntry = StoreSetup | { id?: string; setup?: StoreSetup };

/** window.ddStore: uma lista antes da loja ligar; depois, um objeto com push() que roda na hora. */
export interface StoreQueue {
    push(...entries: StoreEntry[]): number;
}

declare global {
    interface Window {
        ddStore?: StoreEntry[] | StoreQueue;
    }
}

/**
 * Registra a extensão na loja, em qualquer ordem de carregamento: antes da
 * loja ligar entra na fila (roda antes do Alpine.start); depois, roda na hora.
 * Use o mesmo id do Storefront\Assets::extension() do PHP: a loja espera por ele.
 */
export function onStore(id: string, setup: StoreSetup): void {
    (window.ddStore ||= []).push({ id, setup });
}
