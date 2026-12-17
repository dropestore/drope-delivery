/**
 * Formas de pagamento de extensões (PRO, gateways do WooCommerce...).
 *
 * O servidor continua decidindo quais formas a loja aceita: a forma precisa
 * estar em config.payments.methods (filtro drope_delivery_storefront_payment_methods)
 * e ser aceita no pedido (filtro drope_delivery_payment_methods). Aqui fica só o
 * comportamento na loja: o que desenhar quando o cliente escolhe a forma e
 * como concluir o pagamento depois que o pedido é criado.
 *
 * Sem nada registrado, a loja oferece o Pix com a chave da loja e o pagamento
 * na entrega. O cartão online também vem por aqui: o formulário é do gateway
 * que cobra o cartão (extensão de Pagamento online).
 */
import type { PublicOrder, Quote, StoreConfig } from '../types';

export type Cleanup = () => void;

/** O que a forma recebe no checkout. */
export interface CheckoutPaymentContext {
    /** Chave da forma escolhida (ex.: credit_card). */
    key: string;
    /** Total do pedido em centavos (da última cotação do servidor). */
    total: number;
    quote: Quote | null;
    orderType: string;
    customer: { name: string; phone: string; email: string };
    config: StoreConfig;
    /** Mostra (ou limpa, com '') o erro embaixo da forma de pagamento. */
    setError(message: string): void;
    /** Liga ou desliga o "carregando" da forma. */
    setLoading(loading: boolean): void;
}

/** O que a forma recebe na tela do pedido (pagamento pendente). */
export interface TrackingPaymentContext {
    token: string;
    config: StoreConfig;
    /** Relê o pedido no servidor (ex.: depois de pagar). */
    reload(): Promise<void>;
    /** Aviso no topo da tela do pedido. */
    notice(kind: PaymentNotice['kind'], text: string): void;
}

export interface PaymentNotice {
    kind: 'ok' | 'error' | 'info';
    text: string;
}

type Maybe<T> = T | null | undefined | void;

export interface PaymentHandler {
    /** Chave da forma (a mesma do servidor): letras minúsculas, números, _ e -. */
    key: string;
    /** Rótulo no checkout (padrão: o que veio do servidor). */
    label?: string;
    /** Linha de apoio embaixo do rótulo. */
    hint?: string;
    /** 'pix', 'card', 'money' ou o endereço de uma imagem (24 px). */
    icon?: string;
    /** Checkout: desenha o que a forma precisa (formulário, aviso). Pode devolver a limpeza. */
    mount?(el: HTMLElement, ctx: CheckoutPaymentContext): Maybe<Cleanup> | Promise<Maybe<Cleanup>>;
    /** Checkout: o total ou os dados mudaram (com a forma desenhada). */
    update?(ctx: CheckoutPaymentContext): void;
    /** "Finalizar pedido": devolva uma mensagem para impedir (ex.: cartão incompleto). */
    validate?(ctx: CheckoutPaymentContext): Maybe<string> | Promise<Maybe<string>>;
    /** "Confirmar pedido", antes de criar o pedido (ex.: gerar o token do cartão). Erro = o pedido não é criado. */
    prepare?(ctx: CheckoutPaymentContext): unknown;
    /** Logo depois de criar o pedido (ex.: cobrar). Devolve o aviso da tela do pedido. */
    complete?(order: PublicOrder, prepared: unknown, ctx: CheckoutPaymentContext): Maybe<PaymentNotice> | Promise<Maybe<PaymentNotice>>;
    /** Tela do pedido, enquanto ele espera o pagamento (ex.: QR code, "pagar de novo"). */
    pending?(el: HTMLElement, order: PublicOrder, ctx: TrackingPaymentContext): Maybe<Cleanup> | Promise<Maybe<Cleanup>>;
    /** O pedido foi relido com a parte do pagamento pendente na tela. */
    refresh?(order: PublicOrder, ctx: TrackingPaymentContext): void;
}

const KEY = /^[a-z0-9_-]{1,40}$/;
const handlers = new Map<string, PaymentHandler>();

export const paymentMethods = {
    /** Registra (ou troca) o comportamento de uma forma de pagamento. */
    register(handler: PaymentHandler): void {
        const key = String(handler?.key ?? '');
        if (!KEY.test(key)) {
            console.error(`[DROPE Delivery] Forma de pagamento com chave inválida: "${key}".`);
            return;
        }
        handlers.set(key, handler);
    },

    get(key: string | null | undefined): PaymentHandler | null {
        return key ? (handlers.get(key) ?? null) : null;
    },

    has(key: string | null | undefined): boolean {
        return !!key && handlers.has(key);
    },

    keys(): string[] {
        return [...handlers.keys()];
    },
};

export type PaymentMethods = typeof paymentMethods;

/** Chama a limpeza devolvida por mount()/pending() sem deixar um erro parar a loja. */
export function runCleanup(cleanup: Maybe<Cleanup>): void {
    if (typeof cleanup !== 'function') return;
    try {
        cleanup();
    } catch (error) {
        console.error('[DROPE Delivery] Erro ao limpar a forma de pagamento', error);
    }
}
