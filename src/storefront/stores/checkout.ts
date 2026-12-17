/**
 * $store.checkout: Sacola → Checkout → Pagamento → Confirmar.
 *
 * O servidor é a fonte da verdade: a cada mudança (itens, tipo, endereço,
 * cupom, forma de pagamento) pede POST /store/quote e mostra o que ele
 * devolver (frete, desconto, total e erros). O pedido sai em POST
 * /store/orders com uma chave por tentativa (idempotency_key).
 *
 * Nome, telefone e endereços ficam salvos só neste aparelho.
 *
 * Formas de pagamento de extensões (api.payments.register): desenhadas no
 * dd-ref="payext" da etapa Pagamento; prepare() roda antes de criar o pedido
 * e complete() logo depois (lib/payment-methods.ts). O cartão online é uma
 * delas: o formulário é do gateway que cobra (DROPE Delivery PRO).
 *
 * Saldo do cliente (docs/contratos.md, "Saldo"): POST /store/wallet só responde
 * o saldo do telefone que já fez pedido neste aparelho. "Usar meu saldo"
 * começa desligado; ligado, a cotação mostra "Saldo usado" e, se o saldo cobre
 * tudo, a forma de pagamento vira "Saldo da loja" (store_credit) sozinha.
 */
import type { Address, PaymentMethod, PublicOrder, Quote, QuoteError, WalletInfo, Zone } from '../types';
import { ApiError, errorMessage, get, post } from '../lib/api';
import { emit } from '../lib/events';
import { date, maskMoney, money, parseMoney, scheduledWhen } from '../lib/format';
import { paymentMethods, runCleanup, type CheckoutPaymentContext, type Cleanup, type PaymentHandler } from '../lib/payment-methods';
import { digits, isValidPhone, local, maskCep, maskPhone } from '../lib/phone';
import { load, save } from '../lib/storage';
import { uuid } from '../lib/uuid';
import type { CartStore } from './cart';
import type { DdStore } from './dd';
import type { OrdersStore } from './orders';

export interface SavedAddress extends Address {
    id: string;
    zone_id: number | null;
    used_at: number;
}

type Step = 'sacola' | 'checkout' | 'pagamento';

const ITEM_CODES = new Set([
    'empty_cart',
    'too_many_items',
    'invalid_item',
    'invalid_quantity',
    'product_not_found',
    'product_unavailable',
    'product_outside_hours',
    'option_invalid',
    'option_unavailable',
    'group_min_not_met',
    'group_max_exceeded',
    'out_of_stock',
    'bump_unavailable',
    'below_minimum',
]);
const PAY_CODES = new Set(['payment_method_required', 'payment_method_not_allowed', 'invalid_change', 'wallet_changed']);

/** Forma do pedido pago todo com o saldo (o servidor só aceita quando o saldo cobre o total). */
export const WALLET_METHOD = 'store_credit';

/** Campos do pedido que o núcleo entende mas não preenche: as extensões mandam como estão (api.field). */
const SHARED_FIELDS = new Set(['scheduled_for', 'order_bump_ids', 'wallet_requested', 'table_token']);

export const METHOD_ICONS: Record<string, string> = {
    pix: 'pix',
    credit_card: 'card',
    debit_card: 'card',
    pix_on_delivery: 'pix',
    cash: 'money',
    card_on_delivery: 'card',
};

function emptyAddress(): Address {
    return { cep: '', street: '', number: '', complement: '', bairro: '', city: '', state: '', reference: '' };
}

function stepOf(e: QuoteError): Step | 'global' {
    if (e.code === 'store_closed' || e.code === 'rate_limited' || e.code === 'duplicate_in_progress') return 'global';
    if (e.item !== null && e.item !== undefined) return 'sacola';
    if (ITEM_CODES.has(e.code) || /^items/.test(e.field ?? '')) return 'sacola';
    if (PAY_CODES.has(e.code) || /^(payment_method|troco_amount)/.test(e.field ?? '')) return 'pagamento';
    return 'checkout';
}

/** "Cupom inválido. Remova o cupom para continuar." → "Cupom inválido." */
function couponText(message: string): string {
    return message.replace(/\s*Remova o cupom para continuar\.?$/i, '').trim();
}

export function createCheckoutStore(dd: () => DdStore, cart: () => CartStore, orders: () => OrdersStore) {
    return {
        orderType: 'delivery' as 'delivery' | 'pickup' | 'dine_in',
        /** Mesa do pedido (extensão Mesas, QR Code da mesa): com ela, o pedido é só para consumo no local. */
        table: null as { number: string } | null,
        customer: { name: '', phone: '', email: '' },
        addresses: [] as SavedAddress[],
        addressId: '',
        editingId: '',
        formOpen: false,
        form: emptyAddress(),
        zoneId: null as number | null,
        saveAddress: true,
        cepLoading: false,
        cepMessage: '',
        cepFound: false,

        couponInput: '',
        coupon: '',
        couponError: '',
        couponLoading: false,

        disposables: null as boolean | null,
        observations: '',
        payment: '',
        troco: '',
        noChange: false,

        quote: null as Quote | null,
        quoting: false,
        quoteFailed: '',
        quoteSeq: 0,
        quoteTimer: 0,
        lastQuoteKey: '',
        /** Campos de extensões no pedido (api.field): chave → leitura. */
        fields: {} as Record<string, (full: boolean) => unknown>,
        /** Prévia (centavos) do que extensões somam ao pedido fora da sacola, como as ofertas do PRO. */
        extraSubtotal: 0,

        touched: { checkout: false, pagamento: false },
        localErrors: {} as Record<string, string>,

        confirmOpen: false,
        placing: false,
        placeError: '',
        attemptKey: '',

        /** Saldo do cliente (só depois da prova do aparelho; vazio para os outros). */
        wallet: { phone: '', balance: 0, next_expiry: null } as WalletInfo,
        walletSeq: 0,
        /** "Usar meu saldo": começa desligado a cada pedido. */
        useWallet: false,
        /** Forma escolhida antes de o saldo cobrir o pedido todo (volta se deixar de cobrir). */
        paymentBeforeWallet: '',

        /** Forma de pagamento de extensão desenhada agora (chave) e o seu estado. */
        extFor: '',
        extEl: null as HTMLElement | null,
        extCleanup: null as Cleanup | null,
        extLoading: false,
        extError: '',

        init() {
            const saved = load<{ name?: string; phone?: string; email?: string } | null>('customer', null);
            if (saved) {
                this.customer.name = String(saved.name ?? '');
                this.customer.phone = maskPhone(saved.phone ?? '');
                this.customer.email = String(saved.email ?? '');
            }
            this.addresses = load<SavedAddress[]>('addresses', [])
                .filter((a) => a && a.id && a.street)
                .slice(0, 5);
            this.addresses.sort((a, b) => (b.used_at ?? 0) - (a.used_at ?? 0));
            if (this.addresses.length) this.addressId = this.addresses[0].id;
            else this.formOpen = true;

            const prefs = load<{ type?: string; payment?: string } | null>('prefs', null);
            const modes = this.modes;
            this.orderType = (
                prefs?.type && (modes as string[]).includes(prefs.type) ? prefs.type : (modes[0] ?? 'delivery')
            ) as typeof this.orderType;
            if (prefs?.payment && prefs.payment !== WALLET_METHOD) this.payment = prefs.payment;

            const pending = load<string>('coupon', '');
            if (pending) {
                this.coupon = pending;
                this.couponInput = pending;
            }
        },

        // ── Dados da loja ───────────────────────────────────────────────

        get cfg() {
            return dd().config;
        },

        get modes(): ('delivery' | 'pickup' | 'dine_in')[] {
            if (this.table) return ['dine_in'];
            const modes = (this.cfg.order?.modes ?? []).filter((m) => m !== 'delivery' || this.cfg.delivery?.delivery_enabled !== false);
            return modes.length ? modes : ['pickup'];
        },

        get deliveryMode(): string {
            return this.cfg.delivery?.mode ?? 'fixed';
        },

        get zones(): Zone[] {
            return this.cfg.delivery?.bairros ?? [];
        },

        get byBairro(): boolean {
            return !!this.cfg.delivery?.requires_bairro && this.zones.length > 0;
        },

        get needsCep(): boolean {
            return !!this.cfg.delivery?.requires_cep;
        },

        get zone(): Zone | null {
            return this.zones.find((z) => z.id === this.zoneId) ?? null;
        },

        typeLabel(type: string): string {
            return type === 'delivery' ? 'Entrega' : type === 'pickup' ? 'Retirar' : 'Na loja';
        },

        // ── Endereço ────────────────────────────────────────────────────

        get savedAddress(): SavedAddress | null {
            return this.addresses.find((a) => a.id === this.addressId) ?? null;
        },

        /** Endereço que vai no pedido (o salvo escolhido ou o formulário). */
        currentAddress(): Address | null {
            if (this.orderType !== 'delivery') return null;
            const a = !this.formOpen && this.savedAddress ? this.savedAddress : this.form;
            if (!a.street.trim() && !a.bairro.trim() && !digits(a.cep)) return null;
            return {
                cep: digits(a.cep),
                street: a.street.trim(),
                number: a.number.trim(),
                complement: a.complement.trim(),
                bairro: a.bairro.trim(),
                city: a.city.trim(),
                state: a.state.trim().toUpperCase(),
                reference: a.reference.trim(),
            };
        },

        addressText(a: Partial<Address> | null): string {
            if (!a) return '';
            const first = [a.street, a.number].filter(Boolean).join(', ');
            return [first, a.complement, a.bairro].filter((s) => s && String(s).trim()).join(' · ');
        },

        /** Erro do endereço (antes de ir ao servidor). '' = ok. */
        addressProblem(): string {
            const a = this.currentAddress();
            if (!a) return this.byBairro ? 'Escolha o bairro e informe o endereço.' : 'Informe o endereço de entrega.';
            if (this.needsCep && digits(a.cep).length !== 8) return 'Informe o CEP.';
            if (this.byBairro && !a.bairro) return 'Escolha o bairro.';
            if (!a.street) return 'Informe a rua.';
            if (!a.number) return 'Informe o número (ou S/N).';
            if (!a.bairro && !this.byBairro) return 'Informe o bairro.';
            return '';
        },

        newAddress() {
            this.editingId = '';
            this.form = emptyAddress();
            this.zoneId = null;
            this.cepFound = false;
            this.cepMessage = '';
            this.formOpen = true;
            this.addressId = '';
        },

        pickAddress(id: string) {
            this.addressId = id;
            this.formOpen = false;
            this.editingId = '';
        },

        editAddress(id: string) {
            const a = this.addresses.find((x) => x.id === id);
            if (!a) return;
            this.editingId = id;
            this.addressId = '';
            this.form = {
                cep: maskCep(a.cep),
                street: a.street,
                number: a.number,
                complement: a.complement,
                bairro: a.bairro,
                city: a.city,
                state: a.state,
                reference: a.reference,
            };
            this.zoneId = a.zone_id ?? this.zones.find((z) => z.name === a.bairro)?.id ?? null;
            this.cepFound = !!a.cep;
            this.formOpen = true;
        },

        removeAddress(id: string) {
            this.addresses = this.addresses.filter((a) => a.id !== id);
            save('addresses', this.addresses);
            if (this.addressId === id) {
                this.addressId = this.addresses[0]?.id ?? '';
                if (!this.addressId) this.newAddress();
            }
        },

        cancelForm() {
            if (!this.addresses.length) return;
            this.formOpen = false;
            this.editingId = '';
            this.addressId = this.addressId || this.addresses[0].id;
        },

        pickZone(id: string | number) {
            const zone = this.zones.find((z) => z.id === Number(id)) ?? null;
            this.zoneId = zone?.id ?? null;
            this.form.bairro = zone?.name ?? '';
        },

        zoneLabel(z: Zone): string {
            return `${z.name}: ${z.fee > 0 ? money(z.fee) : 'Grátis'}`;
        },

        onCep() {
            this.form.cep = maskCep(this.form.cep);
            this.cepMessage = '';
            if (digits(this.form.cep).length === 8) this.lookupCep();
        },

        async lookupCep() {
            const cep = digits(this.form.cep);
            if (cep.length !== 8 || this.cepLoading) return;
            this.cepLoading = true;
            this.cepMessage = '';
            try {
                const r = await get<{ cep: string; street: string; bairro: string; city: string; state: string; complement?: string }>(
                    `store/cep/${cep}`,
                    {
                        timeout: 12000,
                    },
                );
                if (r.street) this.form.street = r.street;
                if (r.bairro) this.form.bairro = r.bairro;
                if (r.city) this.form.city = r.city;
                if (r.state) this.form.state = r.state;
                this.cepFound = true;
            } catch (e) {
                this.cepFound = true; // libera os campos para preencher à mão
                this.cepMessage =
                    e instanceof ApiError && e.code === 'cep_not_found'
                        ? 'CEP não encontrado. Confira ou preencha o endereço.'
                        : e instanceof ApiError && e.code === 'cep_invalid'
                          ? 'CEP inválido.'
                          : 'Não foi possível consultar o CEP agora. Preencha o endereço manualmente.';
            } finally {
                this.cepLoading = false;
            }
        },

        // ── Cliente ─────────────────────────────────────────────────────

        onPhone() {
            this.customer.phone = maskPhone(this.customer.phone);
            void this.loadWallet();
        },

        get phoneOk(): boolean {
            return isValidPhone(this.customer.phone);
        },

        customerProblems(): Record<string, string> {
            const out: Record<string, string> = {};
            if (!this.customer.name.trim()) out['customer.name'] = 'Informe seu nome.';
            if (!local(this.customer.phone)) out['customer.phone'] = 'Informe seu telefone com DDD.';
            else if (!this.phoneOk) out['customer.phone'] = 'Confira seu telefone: informe o DDD e o número completo.';
            if (this.cfg.order?.require_email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(this.customer.email.trim())) {
                out['customer.email'] = 'Informe um e-mail válido.';
            }
            return out;
        },

        // ── Cupom ───────────────────────────────────────────────────────

        async applyCoupon() {
            const code = this.couponInput.trim().toUpperCase().replace(/\s+/g, '');
            if (!code) {
                this.couponError = 'Digite o código do cupom.';
                return;
            }
            this.couponInput = code;
            this.coupon = code;
            this.couponError = '';
            this.couponLoading = true;
            await this.runQuote();
            this.couponLoading = false;
            const err = this.quote?.errors.find((e) => e.code === 'coupon_invalid' || e.code === 'coupon_exhausted' || e.field === 'coupon_code');
            if (err) {
                this.couponError = couponText(err.message);
                this.coupon = '';
                save('coupon', '');
                this.scheduleQuote(0);
            } else if (this.quote?.coupon) {
                save('coupon', code);
                dd().toast('Cupom aplicado!');
            }
        },

        removeCoupon() {
            this.coupon = '';
            this.couponInput = '';
            this.couponError = '';
            save('coupon', '');
        },

        /** Da tela de promoções: guarda o cupom para o checkout. */
        useCoupon(code: string) {
            this.couponInput = code;
            this.coupon = code;
            this.couponError = '';
            save('coupon', code);
        },

        // ── Saldo ───────────────────────────────────────────────────────

        /**
         * Busca o saldo do telefone digitado. Só pergunta quem já pediu neste
         * aparelho: o servidor exige a prova (pedido concluído com este telefone
         * neste aparelho) e, para os outros, responde sempre "sem saldo".
         */
        async loadWallet(force = false) {
            const phone = this.phoneOk ? local(this.customer.phone) : '';
            if (!phone || !orders().ordered) {
                if (this.wallet.phone || this.wallet.balance) this.wallet = { phone: '', balance: 0, next_expiry: null };
                return;
            }
            if (!force && this.wallet.phone === phone) return;
            const seq = ++this.walletSeq;
            try {
                const res = await post<{ balance: number; next_expiry: { amount?: number; at?: string } | null }>(
                    'store/wallet',
                    { phone, device_id: deviceId() },
                    { timeout: 10000 },
                );
                if (seq !== this.walletSeq || local(this.customer.phone) !== phone) return;
                const next = res?.next_expiry;
                this.wallet = {
                    phone,
                    balance: Math.max(0, Math.floor(Number(res?.balance) || 0)),
                    next_expiry:
                        next && typeof next.at === 'string' && next.at
                            ? { amount: Math.max(0, Math.floor(Number(next.amount) || 0)), at: next.at }
                            : null,
                };
            } catch {
                // Sem resposta: o pedido segue sem o saldo (não pergunta de novo a cada cotação).
                if (seq === this.walletSeq) this.wallet = { phone, balance: 0, next_expiry: null };
            }
        },

        /** Há saldo para o telefone digitado (o alternador "Usar meu saldo" aparece). */
        get walletAvailable(): boolean {
            return this.wallet.balance > 0 && this.phoneOk && this.wallet.phone === local(this.customer.phone);
        },

        get walletApplied(): boolean {
            return this.useWallet && this.walletAvailable;
        },

        /** Saldo usado neste pedido (o que a cotação aplicou). */
        get walletDiscount(): number {
            return this.quote?.wallet_discount ?? 0;
        },

        /** O saldo paga o pedido todo: não há forma de pagamento a escolher. */
        get walletCoversAll(): boolean {
            return this.walletApplied && this.walletDiscount > 0 && !!this.quote && this.quote.total === 0;
        },

        /** "R$ 7,00 vence em 31/12/2026" (a validade mais próxima; o saldo todo: "Vence em 31/12/2026"). */
        get walletExpiry(): string {
            const next = this.wallet.next_expiry;
            const when = next ? date(next.at) : '';
            if (!next || !when) return '';
            return next.amount > 0 && next.amount < this.wallet.balance ? `${money(next.amount)} vence em ${when}` : `Vence em ${when}`;
        },

        toggleWallet(on?: boolean) {
            this.useWallet = typeof on === 'boolean' ? on : !this.useWallet;
            if (!this.useWallet) this.syncWalletPayment();
        },

        /** Saldo cobre tudo → forma "Saldo da loja"; deixou de cobrir → volta a forma de antes. */
        syncWalletPayment() {
            if (this.walletCoversAll) {
                if (this.payment !== WALLET_METHOD) {
                    this.paymentBeforeWallet = this.payment;
                    this.payment = WALLET_METHOD;
                    this.troco = '';
                    this.noChange = false;
                    this.extError = '';
                    delete this.localErrors.payment_method;
                }
            } else if (this.payment === WALLET_METHOD) {
                this.payment = this.paymentBeforeWallet !== WALLET_METHOD ? this.paymentBeforeWallet : '';
                this.paymentBeforeWallet = '';
            }
        },

        // ── Pagamento ───────────────────────────────────────────────────

        get methods() {
            const allowed = this.quote?.payment_methods;
            return (this.cfg.payments?.methods ?? []).filter((m) => !allowed || !allowed.length || allowed.includes(m.key));
        },

        get methodsNow() {
            return this.methods.filter((m) => m.group === 'now');
        },

        get methodsLater() {
            return this.methods.filter((m) => m.group !== 'now');
        },

        get laterTitle(): string {
            return this.orderType === 'delivery' ? 'Pagar na entrega' : this.orderType === 'pickup' ? 'Pagar na retirada' : 'Pagar na loja';
        },

        methodLabel(key: string): string {
            if (key === WALLET_METHOD) return 'Saldo da loja';
            const m = (this.cfg.payments?.methods ?? []).find((x) => x.key === key);
            const label = paymentMethods.get(key)?.label || m?.label || key;
            if (this.orderType === 'pickup') return label.replace('na entrega', 'na retirada');
            if (this.orderType === 'dine_in') return label.replace('na entrega', 'na loja');
            return label;
        },

        methodHint(m: PaymentMethod): string {
            return paymentMethods.get(m.key)?.hint ?? m.hint ?? '';
        },

        methodIcon(key: string): string {
            const icon = paymentMethods.get(key)?.icon ?? '';
            if (icon === 'pix' || icon === 'card' || icon === 'money') return icon;
            if (this.methodImage(key)) return 'image';
            return METHOD_ICONS[key] ?? 'card';
        },

        /** Ícone de extensão em imagem (endereço https, relativo ou data:image). */
        methodImage(key: string): string {
            const icon = paymentMethods.get(key)?.icon ?? '';
            return /^(https?:\/\/|\/|data:image\/)/i.test(icon) ? icon : '';
        },

        pickMethod(key: string) {
            this.payment = key;
            this.paymentBeforeWallet = '';
            if (key !== 'cash') {
                this.troco = '';
                this.noChange = false;
            }
            this.extError = '';
            delete this.localErrors.payment_method;
        },

        onTroco() {
            this.troco = maskMoney(this.troco);
            if (this.troco) this.noChange = false;
        },

        get trocoValue(): number | null {
            return this.payment === 'cash' && !this.noChange ? parseMoney(this.troco) : null;
        },

        /** Cartão pago pelo site (o formulário é do gateway, registrado por extensão: api.payments.register). */
        get isCardOnline(): boolean {
            return (this.payment === 'credit_card' || this.payment === 'debit_card') && !!this.cfg.payments?.card_online;
        },

        get isPixOnline(): boolean {
            return this.payment === 'pix' && !!this.cfg.payments?.pix_online && !paymentMethods.has('pix');
        },

        // ── Formas de pagamento de extensões ────────────────────────────

        /** Comportamento de extensão da forma escolhida (só se a loja aceita a forma agora). */
        get extHandler(): PaymentHandler | null {
            const key = this.payment;
            if (!key || !paymentMethods.has(key) || !this.methods.some((m) => m.key === key)) return null;
            return paymentMethods.get(key);
        },

        get extHasForm(): boolean {
            return typeof this.extHandler?.mount === 'function';
        },

        payContext(): CheckoutPaymentContext {
            return {
                key: this.payment,
                total: this.total,
                quote: this.quote,
                orderType: this.orderType,
                customer: { name: this.customer.name.trim(), phone: local(this.customer.phone), email: this.customer.email.trim() },
                config: this.cfg,
                setError: (message: string) => {
                    this.extError = message ? String(message) : '';
                },
                setLoading: (loading: boolean) => {
                    this.extLoading = !!loading;
                },
            };
        },

        async mountExt(el: HTMLElement | null) {
            const handler = this.extHandler;
            if (!el || !handler) return;
            if (this.extFor === this.payment && this.extEl === el) {
                try {
                    handler.update?.(this.payContext());
                } catch (e) {
                    console.error('[DROPE Delivery] Erro na forma de pagamento', e);
                }
                return;
            }
            this.unmountExt();
            const key = this.payment;
            this.extFor = key;
            this.extEl = el;
            if (typeof handler.mount !== 'function') return;
            try {
                const cleanup = await handler.mount(el, this.payContext());
                if (this.extFor === key) this.extCleanup = typeof cleanup === 'function' ? cleanup : null;
                else runCleanup(cleanup);
            } catch (e) {
                this.extLoading = false;
                this.extError = errorMessage(e);
            }
        },

        unmountExt() {
            runCleanup(this.extCleanup);
            this.extCleanup = null;
            this.extEl?.replaceChildren();
            this.extEl = null;
            this.extFor = '';
            this.extLoading = false;
            this.extError = '';
        },

        get surchargeNote(): string {
            const s = this.cfg.payments?.card_surcharge;
            if (!s || s.type === 'none' || !s.value) return '';
            return s.type === 'fixed'
                ? `Taxa de ${money(s.value)} para pagamento com cartão.`
                : `Taxa de ${(s.value / 100).toLocaleString('pt-BR')}% para pagamento com cartão.`;
        },

        // ── Cotação no servidor ─────────────────────────────────────────

        get step(): Step | '' {
            const r = dd().route.name;
            return r === 'sacola' || r === 'checkout' || r === 'pagamento' ? (r as Step) : '';
        },

        /** Contexto do pedido (só o que o navegador pode decidir). */
        context(full: boolean): Record<string, unknown> {
            const ctx: Record<string, unknown> = { order_type: this.orderType };
            const address = this.currentAddress();
            if (address) ctx.address = address;
            if (this.payment) ctx.payment_method = this.payment;
            if (this.coupon) ctx.coupon_code = this.coupon;
            if (full || (this.customer.name.trim() && this.phoneOk) || this.walletApplied) {
                ctx.customer = {
                    name: this.customer.name.trim(),
                    phone: local(this.customer.phone),
                    email: this.customer.email.trim() || undefined,
                };
            }
            if (this.trocoValue) ctx.troco_amount = this.trocoValue;
            if (full) {
                if (this.observations.trim()) ctx.observations = this.observations.trim().slice(0, 500);
                if (this.cfg.order?.disposables) ctx.wants_disposables = this.disposables === true;
                ctx.device_id = deviceId();
            }
            // Saldo: na cotação, o que o cliente tem; no pedido, o valor exato que ele viu (o servidor recusa se mudou).
            if (this.walletApplied) {
                const wanted = full ? this.walletDiscount : this.wallet.balance;
                if (wanted > 0) {
                    ctx.wallet_requested = wanted;
                    ctx.device_id = deviceId();
                }
            }
            // Campos de extensões (api.field): os do núcleo nunca são trocados; os próprios vão em ctx.ext.
            const ext: Record<string, unknown> = {};
            for (const [key, read] of Object.entries(this.fields)) {
                try {
                    const value = read(full);
                    if (value === undefined || value === null) continue;
                    if (!SHARED_FIELDS.has(key)) ext[key] = value;
                    else if (!(key in ctx)) ctx[key] = value;
                } catch (error) {
                    console.error(`[DROPE Delivery] Erro no campo "${key}" de uma extensão da loja`, error);
                }
            }
            if (Object.keys(ext).length) ctx.ext = ext;
            return ctx;
        },

        get quoteKey(): string {
            if (!this.step || !cart().items.length) return '';
            return JSON.stringify([cart().payload(), this.context(false)]);
        },

        scheduleQuote(delay = 350) {
            window.clearTimeout(this.quoteTimer);
            this.quoteTimer = window.setTimeout(() => void this.runQuote(), delay);
        },

        async runQuote(): Promise<Quote | null> {
            window.clearTimeout(this.quoteTimer);
            if (!cart().items.length) {
                this.quote = null;
                return null;
            }
            const seq = ++this.quoteSeq;
            this.quoting = true;
            this.quoteFailed = '';
            try {
                const q = await post<Quote>('store/quote', { cart: cart().payload(), context: this.context(false) }, { timeout: 15000 });
                if (seq !== this.quoteSeq) return this.quote;
                this.quote = q;
                this.lastQuoteKey = this.quoteKey;
                this.syncWalletPayment();
                void this.loadWallet();
                if (this.extFor && q) {
                    try {
                        this.extHandler?.update?.(this.payContext());
                    } catch (e) {
                        console.error('[DROPE Delivery] Erro na forma de pagamento', e);
                    }
                }
                return q;
            } catch (e) {
                if (seq === this.quoteSeq) this.quoteFailed = errorMessage(e);
                return null;
            } finally {
                if (seq === this.quoteSeq) this.quoting = false;
            }
        },

        // ── Valores (do servidor; prévia enquanto ele não responde) ─────

        get subtotal(): number {
            return this.quote ? this.quote.subtotal : this.bagSubtotal;
        },

        /** Prévia dos produtos: a sacola mais o que extensões somaram (extraSubtotal). */
        get bagSubtotal(): number {
            return cart().subtotal + Math.max(0, Number(this.extraSubtotal) || 0);
        },

        get deliveryFee(): number | null {
            if (this.orderType !== 'delivery') return 0;
            if (
                this.quote &&
                this.quote.order_type === 'delivery' &&
                !this.errorsFor('checkout').some((e) => e.code === 'address_required' || e.code === 'delivery_unavailable')
            ) {
                return this.quote.delivery_fee;
            }
            if (this.byBairro && this.zone) return this.zone.fee;
            if (this.deliveryMode === 'fixed') {
                const free = this.cfg.delivery?.free_above;
                return free && this.subtotal >= free ? 0 : (this.cfg.delivery?.fixed_fee ?? 0);
            }
            return null;
        },

        get surcharge(): number {
            return this.quote?.card_surcharge ?? 0;
        },

        get couponDiscount(): number {
            return this.quote?.coupon_discount ?? 0;
        },

        /** Desconto que não é cupom nem saldo (ex.: o do lojista). */
        get otherDiscount(): number {
            return Math.max(0, (this.quote?.discount ?? 0) - (this.quote?.coupon_discount ?? 0) - this.walletDiscount);
        },

        get total(): number {
            if (this.quote) return this.quote.total;
            return this.subtotal + (this.deliveryFee ?? 0);
        },

        get minimum(): number {
            return Math.max(this.quote?.minimum_order ?? 0, this.cfg.order?.minimum ?? 0);
        },

        get missingForMinimum(): number {
            return this.minimum > 0 ? Math.max(0, this.minimum - this.bagSubtotal) : 0;
        },

        get estimate(): string {
            const min =
                this.quote?.estimated_minutes ??
                (this.orderType === 'delivery' ? (this.zone?.estimated_minutes ?? this.cfg.order?.delivery_minutes) : this.cfg.order?.pickup_minutes);
            if (!min) return '';
            return min > 60 ? `${Math.floor(min / 60)}h${String(min % 60).padStart(2, '0')}` : `${min} min`;
        },

        // ── Erros ───────────────────────────────────────────────────────

        errorsFor(step: Step | 'global'): QuoteError[] {
            const list = this.quote?.errors ?? [];
            return list.filter((e) => {
                if (stepOf(e) !== step) return false;
                if (/^customer/.test(e.field ?? '') && !this.touched.checkout) return false;
                if ((e.code === 'payment_method_required' || e.code === 'invalid_change') && !this.touched.pagamento) return false;
                if (e.field === 'coupon_code') return false; // mostrado no campo do cupom
                if (e.code === 'address_required' && !this.touched.checkout) return false;
                return true;
            });
        },

        get globalError(): string {
            return this.errorsFor('global')[0]?.message ?? '';
        },

        /** Erro geral do topo: com a loja fechada, o "fechada" já está no aviso da loja. */
        get topError(): string {
            const e = this.errorsFor('global')[0];
            if (!e) return '';
            return e.code === 'store_closed' && !dd().isOpen ? '' : e.message;
        },

        /** Horário agendado que o servidor aceitou ("amanhã, 17/12, às 19:30"), para o resumo e a confirmação. */
        get scheduledLabel(): string {
            const at = this.quote?.scheduled_for;
            return at ? scheduledWhen(at) : '';
        },

        itemError(index: number): string {
            return this.quote?.errors.find((e) => e.item === index)?.message ?? '';
        },

        fieldError(field: string): string {
            if (this.localErrors[field]) return this.localErrors[field];
            const e = (this.quote?.errors ?? []).find((x) => x.field === field || (x.field ?? '').startsWith(`${field}.`));
            if (!e) return '';
            if (/^customer/.test(field) && !this.touched.checkout) return '';
            if (field === 'address' && !this.touched.checkout && e.code === 'address_required') return '';
            if ((e.code === 'payment_method_required' || e.code === 'invalid_change') && !this.touched.pagamento) return '';
            // Já escolheu a forma de pagamento: o aviso da cotação anterior some antes da próxima.
            if (e.code === 'payment_method_required' && this.payment) return '';
            return e.message;
        },

        get sacolaErrors(): string[] {
            return this.errorsFor('sacola')
                .filter((e) => e.item === null || e.item === undefined)
                .map((e) => e.message);
        },

        // ── Passos ──────────────────────────────────────────────────────

        goCheckout() {
            if (!cart().items.length) return;
            dd().go('#/checkout');
        },

        /** Checkout → Pagamento (confere nome, telefone e endereço). */
        async toPayment() {
            this.touched.checkout = true;
            const errors = this.customerProblems();
            if (this.orderType === 'delivery') {
                const problem = this.addressProblem();
                if (problem) errors.address = problem;
            }
            if (this.cfg.order?.disposables && this.disposables === null) {
                errors.disposables = 'Responda se deseja talheres e descartáveis.';
            }
            this.localErrors = errors;
            if (Object.keys(errors).length) {
                focusError();
                return;
            }
            const q = await this.runQuote();
            if (!q) {
                dd().toast(this.quoteFailed || 'Não foi possível calcular agora. Tente de novo.', 'error');
                return;
            }
            const blocking = [...this.errorsFor('sacola'), ...this.errorsFor('checkout'), ...this.errorsFor('global')];
            if (blocking.length) {
                if (this.errorsFor('sacola').length) dd().go('#/sacola', true);
                focusError();
                return;
            }
            dd().go('#/pagamento');
        },

        /** "Finalizar pedido": confere tudo e abre a confirmação. */
        async finish() {
            this.touched.pagamento = true;
            const errors: Record<string, string> = {};
            if (!this.payment) errors.payment_method = 'Escolha a forma de pagamento.';
            // Cartão pelo site sem o formulário do gateway (o script da extensão não carregou).
            if (this.isCardOnline && !this.extHandler)
                errors.payment_method = 'O pagamento com cartão não carregou. Recarregue a página ou escolha outra forma de pagamento.';
            this.localErrors = errors;
            if (Object.keys(errors).length) {
                focusError();
                return;
            }
            const q = await this.runQuote();
            if (!q) {
                dd().toast(this.quoteFailed || 'Não foi possível calcular agora. Tente de novo.', 'error');
                return;
            }
            if (this.trocoValue && this.trocoValue < q.total) {
                this.localErrors = { troco_amount: `O troco precisa ser para um valor maior que o total (${money(q.total)}).` };
                focusError();
                return;
            }
            if (q.errors.length) {
                const first = q.errors[0];
                const step = stepOf(first);
                if (step === 'sacola' || step === 'checkout') dd().go(`#/${step}`, true);
                focusError();
                return;
            }
            const handler = this.extHandler;
            if (handler?.validate) {
                let problem = '';
                try {
                    problem = String((await handler.validate(this.payContext())) || '');
                } catch (e) {
                    problem = errorMessage(e);
                }
                if (problem) {
                    this.extError = problem;
                    focusError();
                    return;
                }
            }
            this.placeError = '';
            this.attemptKey = uuid();
            this.confirmOpen = true;
        },

        // ── Pedido ──────────────────────────────────────────────────────

        async place() {
            if (this.placing) return;
            this.placing = true;
            this.placeError = '';

            // Forma de extensão: prepara antes de criar o pedido (ex.: token do cartão).
            const handler = this.extHandler;
            let prepared: unknown = undefined;
            if (handler?.prepare) {
                try {
                    prepared = await handler.prepare(this.payContext());
                } catch (e) {
                    this.placing = false;
                    this.confirmOpen = false;
                    this.extError = errorMessage(e);
                    focusError();
                    return;
                }
            }

            const body = { cart: cart().payload(), context: this.context(true), idempotency_key: this.attemptKey || (this.attemptKey = uuid()) };
            const items = cart().payload();
            try {
                const res = await post<{ order: PublicOrder; payment: Record<string, unknown> | null }>('store/orders', body, { timeout: 45000 });
                this.attemptKey = '';
                await this.after(res.order, items, handler, prepared);
            } catch (e) {
                if (e instanceof ApiError && e.network) {
                    // Mesma chave na próxima tentativa: se o pedido chegou, não duplica.
                    this.placeError = 'Sem resposta da loja. Confira sua internet e toque em "Confirmar pedido" de novo.';
                } else {
                    this.attemptKey = '';
                    const errors = e instanceof ApiError ? e.errors : [];
                    const changed = errors.find((x) => x.code === 'wallet_changed');
                    if (changed) {
                        // Outro pedido usou o saldo: mostra o novo total antes de enviar de novo.
                        this.confirmOpen = false;
                        dd().toast(changed.message, 'error', 6000);
                        await this.loadWallet(true);
                        await this.runQuote();
                        return;
                    }
                    if (errors.length) {
                        this.quote = this.quote ? { ...this.quote, errors, valid: false } : this.quote;
                        const step = stepOf(errors[0]);
                        if (step === 'sacola' || step === 'checkout') {
                            this.confirmOpen = false;
                            dd().go(`#/${step}`, true);
                            dd().toast(errors[0].message, 'error', 5000);
                        } else {
                            this.placeError = errors[0].message;
                        }
                    } else {
                        this.placeError = errorMessage(e);
                    }
                }
            } finally {
                this.placing = false;
            }
        },

        async after(
            order: PublicOrder,
            items: ReturnType<CartStore['payload']>,
            handler: PaymentHandler | null = null,
            prepared: unknown = undefined,
        ) {
            // Contexto da forma de pagamento antes de limpar a sacola e a cotação.
            const payCtx = handler?.complete ? this.payContext() : null;
            orders().add(order, items);
            emit('order', { order, items });
            this.remember();
            cart().clear();
            this.coupon = '';
            this.couponInput = '';
            save('coupon', '');
            this.observations = '';
            this.troco = '';
            this.noChange = false;
            this.disposables = null;
            this.quote = null;
            this.useWallet = false;
            if (this.payment === WALLET_METHOD) this.payment = this.paymentBeforeWallet;
            this.paymentBeforeWallet = '';
            this.wallet = { phone: '', balance: 0, next_expiry: null };
            this.touched = { checkout: false, pagamento: false };
            this.localErrors = {};

            if (handler?.complete && payCtx) {
                try {
                    const notice = await handler.complete(order, prepared, payCtx);
                    if (notice && notice.text) orders().flash(order.token, notice.kind || 'info', notice.text);
                } catch (e) {
                    orders().flash(order.token, 'error', errorMessage(e));
                }
            }
            this.unmountExt();
            this.confirmOpen = false;
            dd().resetTo(`#/pedido/${order.token}`);
        },

        /** Guarda nome, telefone e endereço neste aparelho. */
        remember() {
            save('customer', { name: this.customer.name.trim(), phone: local(this.customer.phone), email: this.customer.email.trim() });
            const payment = this.payment === WALLET_METHOD ? this.paymentBeforeWallet : this.payment;
            // Pedido da mesa (QR Code) não vira o tipo preferido: em casa, o cliente volta ao que usava.
            const type = this.table ? (load<{ type?: string } | null>('prefs', null)?.type ?? '') : this.orderType;
            save('prefs', { type, payment: payment === WALLET_METHOD ? '' : payment });
            if (this.orderType !== 'delivery') return;

            if (!this.formOpen && this.savedAddress) {
                this.savedAddress.used_at = Date.now();
            } else if (this.saveAddress) {
                const a = this.currentAddress();
                if (a) {
                    const same = (x: SavedAddress) =>
                        x.id === this.editingId ||
                        (x.street.toLowerCase() === a.street.toLowerCase() &&
                            x.number === a.number &&
                            x.bairro.toLowerCase() === a.bairro.toLowerCase());
                    const existing = this.addresses.find(same);
                    const entry: SavedAddress = { ...a, id: existing?.id ?? uuid(), zone_id: this.zoneId, used_at: Date.now() };
                    this.addresses = [entry, ...this.addresses.filter((x) => !same(x))].slice(0, 5);
                    this.addressId = entry.id;
                    this.formOpen = false;
                    this.editingId = '';
                }
            }
            this.addresses.sort((x, y) => y.used_at - x.used_at);
            save('addresses', this.addresses);
        },

        get confirmAddress(): string {
            return this.addressText(this.currentAddress());
        },

        get confirmPayment(): string {
            const label = this.methodLabel(this.payment);
            return this.trocoValue ? `${label} · troco para ${money(this.trocoValue)}` : label;
        },
    };
}

export type CheckoutStore = ReturnType<typeof createCheckoutStore>;

function deviceId(): string {
    let id = load<string>('device', '');
    if (!/^[a-z0-9-]{16,64}$/i.test(id)) {
        id = uuid();
        save('device', id);
    }
    return id;
}

/** Leva o foco ao primeiro erro visível (depois de desenhar). */
export function focusError(): void {
    window.setTimeout(() => {
        const el = document.querySelector<HTMLElement>('.dd-layer .is-invalid, .dd-layer [data-dd-error]:not([hidden])');
        if (!el) return;
        el.scrollIntoView({ block: 'center', behavior: 'smooth' });
        const field = el.matches('input, select, textarea, button') ? el : el.querySelector<HTMLElement>('input, select, textarea, button');
        field?.focus({ preventScroll: true });
    }, 60);
}
