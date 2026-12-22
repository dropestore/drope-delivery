/**
 * Acompanhamento do pedido: página ([drope_delivery_tracking], ?pedido=) ou
 * tela por cima da loja (#/pedido/<token> logo depois de pedir,
 * #/acompanhar/<token> em "Meus pedidos").
 *
 * Ao vivo sem pesar o servidor: confere a cada 5 s o arquivo de pulso do
 * pedido (JSON estático em uploads, servido sem PHP) e só lê o pedido pela
 * REST quando o número de revisão muda. Sem pulso: REST a cada 15 s.
 *
 * Pedido que a loja juntou a outro: a REST responde 404 order_merged com só
 * o número do pedido que ficou; a tela avisa. Se os dois saíram do mesmo
 * aparelho, vem também o token, e a tela leva até ele.
 */
import { renderPix, renewPix, type PixView } from '../payments';
import type { PublicOrder, StoreStage } from '../types';
import { ApiError, errorMessage, get, getApiBase } from '../lib/api';
import { emit } from '../lib/events';
import { addMinutes, date, fold, money, scheduledWhen, time, when } from '../lib/format';
import { paymentMethods, runCleanup, type Cleanup, type PaymentHandler, type TrackingPaymentContext } from '../lib/payment-methods';
import { isUuid } from '../lib/uuid';
import { addressLine, orderMessage, PAYMENT_LABELS, waLink } from '../lib/whatsapp';
import { mergedInto, type Flash, type MergedInto } from '../stores/orders';
import { component } from './magic';

type Scene = 'loading' | 'received' | 'payment' | 'confirmed' | 'cooking' | 'ready' | 'delivery' | 'done' | 'cancelled';

const TOKEN_PLACEHOLDER = '00000000-0000-4000-8000-000000000000';

/**
 * Cor da etapa para o palco do mascote (como o OrderScene::tone do SaaS): cor
 * com pouca saturação (cinza) vira vazio e o palco fica com a cor da loja.
 */
function stageTone(hex: string | null | undefined): string {
    const m = /^#([0-9a-f]{6})$/i.exec((hex ?? '').trim());
    if (!m) return '';
    const [r, g, b] = [0, 2, 4].map((i) => parseInt(m[1].slice(i, i + 2), 16) / 255);
    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    const l = (max + min) / 2;
    const d = max - min;
    const sat = d === 0 ? 0 : d / (1 - Math.abs(2 * l - 1));
    return sat < 0.18 ? '' : '#' + m[1].toUpperCase();
}

/** O desenho de cada etapa do sistema, pelo papel dela (role: docs/pro/etapas.md). */
const ROLE_SCENES: Record<string, Scene> = {
    novo: 'received',
    confirmado: 'confirmed',
    'aguardando-retirada': 'ready',
    'em-entrega': 'delivery',
    finalizado: 'done',
    cancelado: 'cancelled',
};

/** A etapa serve para este tipo de pedido? (Statuses::fitsOrderType) */
function fitsType(stage: StoreStage, type: string): boolean {
    if (stage.scope === 'delivery') return type === 'delivery';
    if (stage.scope === 'pickup') return type !== 'delivery';
    return true;
}

/**
 * O desenho (cena do mascote) da etapa do pedido, como o OrderScene do SaaS:
 * primeiro as marcas da etapa (cancelamento, final, em entrega), depois o
 * papel dela no sistema (novo, confirmado...), depois o nome. Uma etapa que o
 * dono criou e cujo nome não diz nada fica com o desenho de onde ela está no
 * fluxo: depois de "Confirmado" é preparo, depois de "Em entrega" é entrega.
 */
function sceneOf(status: PublicOrder['status'], stage: StoreStage | null, stages: StoreStage[]): Scene {
    if (!status) return 'received';
    if (status.is_cancellation) return 'cancelled';
    if (status.is_terminal) return 'done';
    if (status.is_in_delivery) return 'delivery';
    const role = stage?.role ?? null;
    if (role && ROLE_SCENES[role]) return ROLE_SCENES[role];

    const label = fold(`${status.slug ?? ''} ${status.name ?? ''}`);
    if (/saiu|em.entrega|a caminho|em rota|rota de entrega|out.?for.?delivery|despachad|entregando/.test(label)) return 'delivery';
    if (/retirad|retirar|pronto|pronta|pickup|buscar|aguardando entregador|esperando entregador/.test(label)) return 'ready';
    if (/prepar|cozinha|produc|forno|montag|montando|fazendo|chapa|separando/.test(label)) return 'cooking';
    if (/confirm|aceit|aprovad/.test(label)) return 'confirmed';
    if (stage?.is_default || /novo|nova|pendente|aguardando|recebid|analise/.test(label)) return 'received';

    if (stage) {
        // Pela posição: o desenho da etapa do sistema que vem antes dela no fluxo.
        const at = stages.indexOf(stage);
        for (let i = at - 1; i >= 0; i--) {
            const before = stages[i];
            if (before.is_cancellation || before.is_terminal) continue;
            if (before.is_in_delivery || before.role === 'em-entrega') return 'delivery';
            if (before.role === 'aguardando-retirada') return 'ready';
            if (before.role === 'confirmado') return 'cooking';
            if (before.role === 'novo' || before.is_default) return 'received';
        }
    }
    return 'confirmed';
}

export function ddTracking(options: { page?: boolean; token?: string } = {}) {
    return component({
        page: !!options.page,
        token: '',
        order: null as PublicOrder | null,
        loading: false,
        errorKind: '' as '' | 'not_found' | 'network' | 'limited' | 'merged',
        /** Pedido juntado a outro: número e token do que ficou. */
        merged: null as MergedInto | null,
        rev: null as number | null,
        timer: 0,
        failures: 0,
        pulseFailures: 0,
        lastLoad: 0,
        updatedAt: '',
        flash: null as Flash | null,

        pix: null as PixView | null,
        pixKey: '',

        /** Pagamento pendente desenhado por uma extensão (ex.: o cartão do gateway) (token:forma) e a limpeza dele. */
        extKey: '',
        extCleanup: null as Cleanup | null,

        init() {
            if (this.page) {
                const fromUrl = new URLSearchParams(window.location.search).get('pedido') ?? '';
                this.token = isUuid(options.token) ? String(options.token) : isUuid(fromUrl) ? fromUrl.toLowerCase() : '';
                if (!this.token) {
                    this.errorKind = 'not_found';
                    return;
                }
                void this.load();
            } else {
                this.$watch('$store.dd.route', () => this.onRoute());
                this.onRoute();
            }
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible' && this.active && this.order) void this.load(true);
            });
        },

        destroy() {
            this.stop();
            this.clearPayment();
            this.stageObserver?.disconnect();
        },

        /** O mascote para de se mexer quando sai da tela (como o SaaS: .is-paused). */
        stageObserver: null as IntersectionObserver | null,

        stageEl: null as HTMLElement | null,

        watchStage() {
            const stage = this.$refs.stage as HTMLElement | undefined;
            if (!stage || stage === this.stageEl || !('IntersectionObserver' in window)) return;
            // O palco é recriado quando o pedido muda (dd-if): observa o novo.
            this.stageObserver?.disconnect();
            this.stageEl = stage;
            this.stageObserver = new IntersectionObserver((entries) => {
                for (const entry of entries) entry.target.classList.toggle('is-paused', !entry.isIntersecting);
            });
            this.stageObserver.observe(stage);
        },

        get open(): boolean {
            const name = this.$store.dd.route.name;
            return !this.page && (name === 'pedido' || name === 'acompanhar');
        },

        get active(): boolean {
            return this.page || this.open;
        },

        get fresh(): boolean {
            return !this.page && this.$store.dd.route.name === 'pedido';
        },

        onRoute() {
            if (!this.open) {
                this.stop();
                return;
            }
            const token = this.$store.dd.route.param.toLowerCase();
            if (!isUuid(token)) {
                this.reset();
                this.errorKind = 'not_found';
                return;
            }
            if (token !== this.token) {
                this.reset();
                this.token = token;
                void this.load();
            } else if (!this.timer) {
                void this.load(true);
            }
        },

        reset() {
            this.stop();
            this.clearPayment();
            this.order = null;
            this.errorKind = '';
            this.merged = null;
            this.rev = null;
            this.flash = null;
            this.failures = 0;
            this.pulseFailures = 0;
        },

        async load(silent = false) {
            if (!this.token) return;
            if (!silent) this.loading = true;
            this.lastLoad = Date.now();
            try {
                const order = await get<PublicOrder>(`store/orders/${this.token}`, { timeout: 15000 });
                if (!order || order.token !== this.token) return;
                this.order = order;
                this.errorKind = '';
                this.merged = null;
                this.failures = 0;
                this.updatedAt = time(new Date().toISOString());
                this.$store.orders.update(order);
                const flash = this.$store.orders.takeFlash(this.token);
                if (flash) this.flash = flash;
                this.$nextTick(() => {
                    this.renderPayment();
                    this.watchStage();
                });
                emit('tracking', { order, page: this.page });
            } catch (e) {
                this.failures++;
                const into = mergedInto(e);
                if (into) {
                    // Juntado a outro pedido: para de acompanhar este e mostra para onde foi.
                    this.clearPayment();
                    this.order = null;
                    this.merged = into;
                    this.errorKind = 'merged';
                    this.$store.orders.merged(this.token, into);
                } else if (e instanceof ApiError && e.status === 404) {
                    this.order = null;
                    this.errorKind = 'not_found';
                } else if (!this.order) {
                    this.errorKind = e instanceof ApiError && e.status === 429 ? 'limited' : 'network';
                }
            } finally {
                this.loading = false;
                this.schedule();
            }
        },

        retry() {
            this.errorKind = '';
            void this.load();
        },

        // ── Ao vivo ─────────────────────────────────────────────────────

        get live(): boolean {
            const o = this.order;
            if (!o) return false;
            return !this.finished || (o.payment_method === 'pix' && !o.paid && !o.cancelled);
        },

        schedule() {
            window.clearTimeout(this.timer);
            this.timer = 0;
            if (!this.active || !this.order || !this.live) return;
            const pulse = !!this.order.pulse_url && this.pulseFailures < 3;
            let wait = (pulse ? 5000 : 15000) * Math.pow(1.6, Math.min(this.failures, 4));
            if (document.visibilityState === 'hidden') wait = Math.max(wait, 30000);
            this.timer = window.setTimeout(() => void this.tick(), Math.min(wait, 90000));
        },

        stop() {
            window.clearTimeout(this.timer);
            this.timer = 0;
        },

        async tick() {
            this.timer = 0;
            if (!this.active || !this.order) return;
            const url = this.order.pulse_url;
            // Rede de segurança: lê o pedido de verdade a cada 2 minutos.
            if (!url || this.pulseFailures >= 3 || Date.now() - this.lastLoad > 120000) {
                await this.load(true);
                return;
            }
            try {
                const res = await fetch(`${url}${url.includes('?') ? '&' : '?'}t=${Date.now()}`, { cache: 'no-store', credentials: 'omit' });
                if (!res.ok) throw new Error(String(res.status));
                const pulse = (await res.json()) as { rev?: number };
                this.pulseFailures = 0;
                const rev = Number(pulse.rev ?? 0);
                if (this.rev !== null && rev !== this.rev) {
                    this.rev = rev;
                    await this.load(true);
                    return;
                }
                this.rev = rev;
            } catch {
                this.pulseFailures++;
            }
            this.schedule();
        },

        // ── Etapas ──────────────────────────────────────────────────────

        /** As etapas da loja, na ordem do fluxo (boot: StoreConfig::stages), com as que o dono criou no PRO. */
        get stages(): StoreStage[] {
            const list = this.$store.dd.config.stages;
            return Array.isArray(list) ? list : [];
        },

        /** A etapa do pedido na lista da loja (pelo slug, que é único). */
        get stageNow(): StoreStage | null {
            const slug = this.order?.status?.slug;
            return slug ? (this.stages.find((s) => s.slug === slug) ?? null) : null;
        },

        get scene(): Scene {
            const o = this.order;
            if (!o) return 'loading';
            if (o.cancelled || o.status?.is_cancellation) return 'cancelled';
            if (o.awaiting_payment && !o.paid) return 'payment';
            return sceneOf(o.status, this.stageNow, this.stages);
        },

        get finished(): boolean {
            return this.scene === 'done' || this.scene === 'cancelled';
        },

        /**
         * Os passos da barra: as etapas da loja que servem para o tipo do pedido
         * (sem a de cancelamento), como o OrderScene::context do SaaS. Sem a lista
         * (página antiga) ou com a etapa do pedido fora dela, os 5 passos de sempre.
         */
        get steps(): { key: string; name: string }[] {
            const type = String(this.order?.order_type ?? '');
            const now = this.stageNow;
            if (now) {
                const list = this.stages.filter((s) => !s.is_cancellation && (s === now || fitsType(s, type)));
                if (list.length > 1) return list.map((s) => ({ key: s.slug, name: s.name }));
            }
            const last =
                type === 'delivery'
                    ? ['Saiu para entrega', 'Entregue']
                    : type === 'pickup'
                      ? ['Pronto para retirar', 'Retirado']
                      : ['Pronto', 'Concluído'];
            return ['Recebido', 'Confirmado', 'Em preparo', ...last].map((name) => ({ key: name, name }));
        },

        /** Em que passo o pedido está (etapa final: todos feitos; cancelado: -1). */
        get stepIndex(): number {
            const scene = this.scene;
            if (scene === 'loading' || scene === 'cancelled') return -1;
            const steps = this.steps;
            if (scene === 'done') return steps.length;
            const now = this.stageNow;
            if (now) {
                const i = steps.findIndex((s) => s.key === now.slug);
                if (i >= 0) return i;
            }
            const map: Record<Scene, number> = {
                loading: -1,
                received: 0,
                payment: 0,
                confirmed: 1,
                cooking: 2,
                ready: this.order?.order_type === 'delivery' ? 2 : 3,
                delivery: 3,
                done: 4,
                cancelled: -1,
            };
            return Math.min(map[scene], steps.length - 1);
        },

        stepClass(index: number): string {
            if (this.stepIndex < 0) return '';
            if (index < this.stepIndex) return 'is-done';
            return index === this.stepIndex ? 'is-current' : '';
        },

        get title(): string {
            const type = this.order?.order_type;
            switch (this.scene) {
                case 'received':
                    return 'Pedido recebido';
                case 'payment':
                    return 'Aguardando pagamento';
                case 'confirmed':
                    return 'Pedido confirmado';
                case 'cooking':
                    return 'Em preparo';
                case 'ready':
                    return type === 'pickup' ? 'Pronto para retirar' : 'Pedido pronto';
                case 'delivery':
                    return 'Saiu para entrega';
                case 'done':
                    return type === 'delivery' ? 'Pedido entregue' : type === 'pickup' ? 'Pedido retirado' : 'Pedido concluído';
                case 'cancelled':
                    return 'Pedido cancelado';
                default:
                    return 'Carregando pedido...';
            }
        },

        get subtitle(): string {
            const o = this.order;
            const type = o?.order_type;
            switch (this.scene) {
                case 'received':
                    return 'Aguardando a loja confirmar seu pedido.';
                case 'payment':
                    return o?.payment_method === 'pix'
                        ? 'Pague o Pix para a loja começar a preparar seu pedido.'
                        : 'Conclua o pagamento para a loja receber seu pedido.';
                case 'confirmed':
                    return 'A loja já recebeu e confirmou seu pedido.';
                case 'cooking':
                    return 'Seu pedido está sendo preparado.';
                case 'ready':
                    return type === 'pickup'
                        ? 'Pode vir buscar seu pedido.'
                        : type === 'delivery'
                          ? 'Aguardando o entregador sair.'
                          : 'Seu pedido está pronto.';
                case 'delivery':
                    return 'Seu pedido está a caminho.';
                case 'done':
                    return 'Obrigado pela preferência! Bom apetite.';
                case 'cancelled':
                    return o?.cancel_reason ? `Motivo: ${o.cancel_reason}` : 'Fale com a loja se tiver alguma dúvida.';
                default:
                    return '';
            }
        },

        get icon(): string {
            const map: Record<Scene, string> = {
                loading: 'clock',
                received: 'note',
                payment: 'pix',
                confirmed: 'check',
                cooking: 'utensils',
                ready: 'bag',
                delivery: 'truck',
                done: 'check',
                cancelled: 'close',
            };
            return map[this.scene];
        },

        get forecast(): string {
            const o = this.order;
            if (!o || this.finished) return '';
            if (o.scheduled_for) return `Agendado para ${scheduledWhen(o.scheduled_for)}`;
            if (!o.estimated_minutes) return '';
            // Consumo no local (a mesa): o cliente não retira, o pedido vem até ele.
            const label =
                o.order_type === 'delivery'
                    ? 'Previsão de entrega'
                    : o.order_type === 'dine_in'
                      ? 'Previsão para ficar pronto'
                      : 'Previsão para retirar';
            return `${label}: até ${addMinutes(o.created_at, o.estimated_minutes)}`;
        },

        // ── Desenho do SaaS: mascote, etapa, previsão e histórico ────────

        /** Cena do mascote (as do SaaS): esperando pagamento conta como recebido. */
        get stage(): string {
            const s = this.scene;
            return s === 'loading' || s === 'payment' ? 'received' : s;
        },

        /** Cor da etapa (a que a loja escolheu); etapa cinza fica com a cor da loja (vazio). */
        get tone(): string {
            return stageTone(this.order?.status?.color);
        },

        /** O nome da etapa da loja, em destaque (como o SaaS). */
        get heroTitle(): string {
            if (this.scene === 'payment') return 'Aguardando pagamento';
            return this.order?.status?.name || this.title;
        },

        /** A frase de cada cena (as do SaaS). */
        get sceneLine(): string {
            const o = this.order;
            const type = o?.order_type;
            const pickup = type !== 'delivery';
            switch (this.scene) {
                case 'received':
                    return 'A loja recebeu seu pedido e vai confirmar em instantes.';
                case 'confirmed':
                    return 'Pedido aceito! A loja já vai começar a preparar.';
                case 'cooking':
                    return 'Seu pedido está sendo preparado agora.';
                case 'ready':
                    return type === 'dine_in'
                        ? 'Tudo pronto! Já vai para a sua mesa.'
                        : pickup
                          ? 'Tudo pronto! Pode vir buscar.'
                          : 'Tudo pronto! Esperando o entregador sair.';
                case 'delivery':
                    return 'Seu pedido saiu e está a caminho.';
                case 'done':
                    return pickup ? 'Pedido concluído. Bom apetite!' : 'Pedido entregue. Bom apetite!';
                case 'cancelled':
                    return o?.cancel_reason
                        ? `Este pedido foi cancelado. Motivo: ${o.cancel_reason}`
                        : 'Este pedido foi cancelado. Se tiver dúvidas, fale com a loja.';
                default:
                    return this.subtitle;
            }
        },

        get typeText(): string {
            const type = this.order?.order_type;
            return type === 'delivery' ? 'Entrega' : type === 'pickup' ? 'Retirada' : 'No local';
        },

        /** Pílula do cartão: "Previsão 19:40" ou "Agendado para ...". */
        get etaShort(): string {
            const o = this.order;
            if (!o || this.finished) return '';
            if (o.scheduled_for) return `Agendado para ${scheduledWhen(o.scheduled_for)}`;
            return o.estimated_minutes ? `Previsão ${addMinutes(o.created_at, o.estimated_minutes)}` : '';
        },

        /** Confirmação: "Previsão de entrega:" + "19:40" (ou o agendamento). */
        get etaLabel(): string {
            const o = this.order;
            if (o?.scheduled_for) return 'Seu pedido foi agendado para';
            return o?.order_type === 'delivery'
                ? 'Previsão de entrega:'
                : o?.order_type === 'dine_in'
                  ? 'Previsão para ficar pronto:'
                  : 'Previsão para retirar:';
        },

        get etaValue(): string {
            const o = this.order;
            if (!o || this.finished) return '';
            if (o.scheduled_for) return scheduledWhen(o.scheduled_for);
            return o.estimated_minutes ? addMinutes(o.created_at, o.estimated_minutes) : '';
        },

        /** Barrinha de andamento: feitas, a de agora (animada) e as que faltam (como o SaaS). */
        barClass(index: number): string {
            const at = this.stepIndex;
            if (at < 0) return '';
            if (index < at) return 'is-done';
            return index === at ? 'is-now' : '';
        },

        /** "Histórico do pedido": as etapas na ordem, com dia e hora ("16/12 19:40"). */
        get historyRows(): { name: string; at: string; last: boolean }[] {
            const list = [...(this.order?.history ?? [])].sort((a, b) => Date.parse(a.created_at) - Date.parse(b.created_at));
            return list.map((h, i) => ({
                name: h.status_name,
                at: `${date(h.created_at).slice(0, 5)} ${time(h.created_at)}`.trim(),
                last: i === list.length - 1,
            }));
        },

        // ── Textos do pedido ────────────────────────────────────────────

        get placedAt(): string {
            return when(this.order?.created_at);
        },

        get paymentLabel(): string {
            const o = this.order;
            if (!o) return '';
            // O nome vem do servidor (o mesmo do painel; extensões dão o das formas delas).
            const label = o.payment_method_label || PAYMENT_LABELS[o.payment_method] || o.payment_method;
            const place = o.order_type === 'pickup' ? 'na retirada' : o.order_type === 'dine_in' ? 'na loja' : 'na entrega';
            return label.replace('na entrega', place);
        },

        get paymentState(): string {
            const o = this.order;
            if (!o) return '';
            if (o.paid) return 'Pago';
            if (o.awaiting_payment) return 'Aguardando pagamento';
            if (['cash', 'card_on_delivery', 'pix_on_delivery'].includes(o.payment_method)) {
                return o.order_type === 'delivery' ? 'Pagar na entrega' : o.order_type === 'pickup' ? 'Pagar na retirada' : 'Pagar na loja';
            }
            return o.payment_method === 'pix' ? 'A loja confere o Pix' : '';
        },

        get address(): string {
            return addressLine(this.order?.address ?? null);
        },

        get storeAddress(): string {
            const a = this.$store.dd.config.address;
            return [a.line, [a.city, a.state].filter(Boolean).join(' - ')].filter(Boolean).join(' · ');
        },

        /** Os produtos do pedido. A taxa extra (embalagem, serviço...) fica em `fees`, como no painel. */
        get products(): PublicOrder['items'] {
            return (this.order?.items ?? []).filter((i) => !i.is_extra_fee);
        },

        get fees(): PublicOrder['items'] {
            return (this.order?.items ?? []).filter((i) => i.is_extra_fee);
        },

        extrasText(item: PublicOrder['items'][number]): string {
            return (item.extras ?? []).map((e) => (e.quantity > 1 ? `${e.quantity}x ${e.name}` : e.name)).join(', ');
        },

        money(cents: number): string {
            return money(cents);
        },

        /** Desconto que não é cupom nem saldo do cliente. */
        get otherDiscount(): number {
            const o = this.order;
            return o ? Math.max(0, o.discount - o.coupon_discount - (o.wallet_discount ?? 0)) : 0;
        },

        /** Saldo do cliente usado no pedido ("Saldo usado"). */
        get walletDiscount(): number {
            return Math.max(0, this.order?.wallet_discount ?? 0);
        },

        // ── WhatsApp e link ─────────────────────────────────────────────

        get storePhone(): string {
            return (this.order?.store?.whatsapp || this.$store.dd.config.whatsapp || '').replace(/\D+/g, '');
        },

        get link(): string {
            return this.urlFor(this.token);
        },

        /** Endereço de acompanhamento de um pedido (o mesmo que a loja manda ao cliente). */
        urlFor(token: string): string {
            const base = this.$store.dd.trackingUrl;
            return base ? base.replace(TOKEN_PLACEHOLDER, token) : `${window.location.href.split('#')[0]}#/acompanhar/${token}`;
        },

        /** "Ver pedido nº X": acompanhamento do pedido que ficou com os itens. */
        openMerged() {
            const into = this.merged;
            if (!into?.token) return;
            if (this.page) {
                window.location.href = this.urlFor(into.token);
                return;
            }
            this.$store.dd.go(`#/acompanhar/${into.token}`, true);
        },

        get contactLink(): string {
            const n = this.order?.order_number;
            return waLink(this.storePhone, n ? `Olá! Sobre o meu pedido #${n}` : 'Olá!');
        },

        get sendLink(): string {
            return this.order ? waLink(this.storePhone, orderMessage(this.order, this.link)) : '';
        },

        copyLink() {
            void this.$store.dd.copy(this.link, 'Link do pedido copiado');
        },

        newOrder() {
            if (this.page) {
                window.location.href = this.$store.dd.storeUrl || '/';
                return;
            }
            this.$store.dd.home();
        },

        // ── Pagamento pendente (Pix / cartão) ───────────────────────────

        get showPix(): boolean {
            const o = this.order;
            // "Pix na entrega" também mostra a chave da loja (como na loja do SaaS).
            return !!o && ['pix', 'pix_on_delivery'].includes(o.payment_method) && !o.paid && !o.cancelled && !!o.pix && !this.extHandler;
        },

        /** Extensão que desenha o pagamento pendente desta forma (api.payments.register com pending). */
        get extHandler(): PaymentHandler | null {
            const handler = paymentMethods.get(this.order?.payment_method);
            return handler && typeof handler.pending === 'function' ? handler : null;
        },

        get showExtPay(): boolean {
            const o = this.order;
            return !!o && !!this.extHandler && o.awaiting_payment && !o.paid && !o.cancelled;
        },

        payCtx(): TrackingPaymentContext {
            return {
                token: this.token,
                config: this.$store.dd.config,
                reload: () => this.load(true),
                notice: (kind, text) => {
                    this.flash = { token: this.token, kind, text: String(text ?? '') };
                },
            };
        },

        async renderExtPayment() {
            const o = this.order;
            const handler = this.extHandler;
            const el = this.$refs.payext;
            if (!this.showExtPay || !o || !handler?.pending || !el) {
                this.clearExtPayment();
                return;
            }
            const key = `${o.token}:${o.payment_method}`;
            if (this.extKey === key) {
                try {
                    handler.refresh?.(o, this.payCtx());
                } catch (e) {
                    console.error('[DROPE Delivery] Erro na forma de pagamento', e);
                }
                return;
            }
            this.clearExtPayment();
            this.extKey = key;
            try {
                const cleanup = await handler.pending(el, o, this.payCtx());
                if (this.extKey === key) this.extCleanup = typeof cleanup === 'function' ? cleanup : null;
                else runCleanup(cleanup);
            } catch (e) {
                this.flash = { token: this.token, kind: 'error', text: errorMessage(e) };
            }
        },

        clearExtPayment() {
            runCleanup(this.extCleanup);
            this.extCleanup = null;
            if (this.extKey) this.$refs.payext?.replaceChildren();
            this.extKey = '';
        },

        /** Pix com a chave da loja: "Enviar comprovante" pelo WhatsApp da loja. */
        proofButton(): HTMLElement {
            const a = document.createElement('a');
            a.className = 'dd-btn dd-btn--whatsapp dd-btn--block dd-pix-proof';
            a.href = waLink(this.storePhone, `Realizei o pagamento do pedido #${this.order?.order_number ?? ''}, vou enviar o comprovante`);
            a.target = '_blank';
            a.rel = 'noopener';
            a.textContent = 'Enviar comprovante';
            return a;
        },

        renderPayment() {
            const o = this.order;
            const pixEl = this.$refs.pix;
            if (this.showPix && o && o.pix && pixEl) {
                const data = { ...o.pix, amount: o.total };
                const key = JSON.stringify([o.pix.qr_code ?? o.pix.payload ?? '', o.pix.expires_at ?? '']);
                if (!this.pix) {
                    this.pix = renderPix(pixEl, {
                        ...data,
                        extra: o.pix.type === 'pix_manual' && this.storePhone ? this.proofButton() : null,
                        onExpire: () => void this.load(true),
                        onRenew: async () => {
                            const r = await renewPix(this.token, { apiBase: getApiBase() });
                            if (r.paid) {
                                void this.load(true);
                                return null;
                            }
                            return r.pix;
                        },
                    });
                } else if (key !== this.pixKey) {
                    this.pix.update(data);
                }
                this.pixKey = key;
            } else if (this.pix) {
                this.pix.destroy();
                this.pix = null;
                this.pixKey = '';
            }

            void this.renderExtPayment();
        },

        clearPayment() {
            if (this.pix) {
                this.pix.destroy();
                this.pix = null;
                this.pixKey = '';
            }
            this.clearExtPayment();
        },
    });
}
