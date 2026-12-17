/**
 * $store.dd: a loja (dados públicos, cardápio, status), o endereço da tela
 * aberta (#/produto/12, #/sacola...), avisos e utilidades dos templates.
 *
 * As telas abrem com history.pushState: o Voltar do celular fecha a tela de
 * cima. Quem chega direto num endereço (#/sacola) volta para a loja.
 */
import type { Boot, Menu, Product, StoreConfig } from '../types';
import { request } from '../lib/api';
import { scrollerOf, topDialog } from '../lib/dialog';
import { money } from '../lib/format';

type HistoryState = { dd?: number; ddScroll?: number } | null;

/** Guarda no histórico onde a tela de cima estava rolada (para o Voltar devolver o mesmo ponto). */
function rememberScroll(): void {
    const scroller = scrollerOf(topDialog());
    if (!scroller) return;
    const state = history.state && typeof history.state === 'object' ? (history.state as Record<string, unknown>) : {};
    history.replaceState({ ...state, ddScroll: Math.round(scroller.scrollTop) }, '');
}

/** Depois de desenhar a tela nova: volta ao ponto guardado (Voltar) ou ao topo (tela nova). */
function restoreScroll(): void {
    const y = Number((history.state as HistoryState)?.ddScroll ?? 0) || 0;
    requestAnimationFrame(() =>
        requestAnimationFrame(() => {
            const scroller = scrollerOf(topDialog());
            if (scroller) scroller.scrollTop = y;
        }),
    );
}

export const ROUTES = ['produto', 'busca', 'sacola', 'checkout', 'pagamento', 'pedido', 'acompanhar', 'pedidos', 'promos', 'perfil'] as const;
/** Telas do núcleo + as de extensões (api.routes.add). */
export type RouteName = 'home' | (typeof ROUTES)[number] | (string & {});

/** Telas que extensões acrescentaram (#/roleta, #/fidelidade...). */
const CUSTOM_ROUTES = new Set<string>();

/** Acrescenta uma tela (#/nome e #/nome/parâmetro). Nome: letras minúsculas, números e hífen. */
export function addRoute(name: string): boolean {
    if (!/^[a-z][a-z0-9-]{1,30}$/.test(name) || (ROUTES as readonly string[]).includes(name)) return false;
    CUSTOM_ROUTES.add(name);
    return true;
}

export function hasRoute(name: string): boolean {
    return (ROUTES as readonly string[]).includes(name) || CUSTOM_ROUTES.has(name);
}

export interface Route {
    name: RouteName;
    param: string;
}

export interface Toast {
    id: number;
    text: string;
    kind: 'ok' | 'error' | 'info';
}

let toastId = 0;

export function parseHash(hash: string): Route {
    const m = /^#\/([a-z][a-z0-9-]*)(?:\/([^/?#]+))?\/?$/.exec(hash || '');
    if (!m || !hasRoute(m[1])) return { name: 'home', param: '' };
    let param = '';
    try {
        param = decodeURIComponent(m[2] ?? '');
    } catch {
        param = '';
    }
    return { name: m[1] as RouteName, param };
}

export function createDdStore(boot: Boot) {
    return {
        config: boot.config as StoreConfig,
        menu: boot.menu as Menu,
        configHash: boot.configHash,
        menuEtag: `"${boot.menuHash}"` as string | null,
        configEtag: (boot.configHash ? `"${boot.configHash}"` : null) as string | null,
        app: !!boot.app,
        storeUrl: boot.storeUrl,
        trackingUrl: boot.trackingUrl,
        route: parseHash(window.location.hash) as Route,
        toasts: [] as Toast[],
        iosSheet: false,
        online: navigator.onLine !== false,
        index: {} as Record<number, Product>,
        refreshing: false,
        lastRefresh: 0,

        init() {
            this.reindex();
        },

        reindex() {
            const index: Record<number, Product> = {};
            for (const p of this.menu.products ?? []) index[p.id] = p;
            this.index = index;
        },

        product(id: number | string): Product | null {
            return this.index[Number(id)] ?? null;
        },

        products(ids: number[]): Product[] {
            return (ids ?? []).map((id) => this.index[id]).filter(Boolean) as Product[];
        },

        // ── Status da loja ──────────────────────────────────────────────

        get isOpen(): boolean {
            return !!this.config.status?.is_open;
        },

        /** Dá para montar e finalizar o pedido agora (aberta, ou fechada aceitando agendado). */
        get canOrder(): boolean {
            return this.isOpen || !!this.config.status?.accepts_orders;
        },

        get openPill(): string {
            if (this.isOpen) return 'Aberta agora';
            const label = this.config.status?.opens_label;
            return label ? `Fechada · abre ${label}` : 'Fechada';
        },

        get statusText(): string {
            if (this.isOpen) {
                return this.config.order.modes.includes('delivery') && this.config.delivery?.delivery_enabled !== false
                    ? 'Aberta agora, fazemos entregas!'
                    : 'Aberta agora, faça seu pedido!';
            }
            const label = this.config.status?.opens_label;
            const note = (this.config.status?.closed_message ?? '').trim();
            const hint = (this.config.status?.closed_hint ?? '').trim();
            const text = label ? `Loja fechada · Abre ${label}` : 'Loja fechada';
            const full = note ? `${text}. ${note}` : text;
            return hint ? `${full}${/[.!?]$/.test(full) ? '' : '.'} ${hint}` : full;
        },

        // ── Endereços (telas) ───────────────────────────────────────────

        /** Lê o endereço. As telas são páginas: a de cima volta ao ponto em que estava (Voltar) ou abre no topo. */
        sync() {
            const next = parseHash(window.location.hash);
            if (next.name !== this.route.name || next.param !== this.route.param) {
                this.route = next;
                restoreScroll();
            }
        },

        /** Abre uma tela (empilha no histórico). replace = troca a atual. */
        go(path: string, replace = false) {
            const hash = path.startsWith('#') ? path : `#${path}`;
            const target = parseHash(hash);
            const base = window.location.pathname + window.location.search;
            const depth = Number((history.state as { dd?: number } | null)?.dd ?? 0);
            if (replace) {
                history.replaceState({ dd: depth }, '', target.name === 'home' ? base : base + hash);
            } else {
                if (target.name === 'home') {
                    this.home();
                    return;
                }
                if (target.name === this.route.name && target.param === this.route.param) return;
                rememberScroll();
                history.pushState({ dd: depth + 1 }, '', base + hash);
            }
            this.sync();
        },

        /** Volta n telas de uma vez (ex.: do Pagamento para a Sacola). Quem chegou direto pelo link abre a tela no lugar. */
        backTo(steps: number, path: string) {
            const depth = Number((history.state as { dd?: number } | null)?.dd ?? 0);
            if (steps > 0 && depth >= steps) {
                history.go(-steps);
                return;
            }
            this.go(path, true);
        },

        /** Fecha a tela de cima (Voltar). */
        back() {
            const depth = Number((history.state as { dd?: number } | null)?.dd ?? 0);
            if (depth > 0) {
                history.back();
                return;
            }
            history.replaceState({ dd: 0 }, '', window.location.pathname + window.location.search);
            this.sync();
        },

        /** Fecha tudo e volta para a loja. */
        home() {
            if (this.route.name === 'home') return;
            const depth = Number((history.state as { dd?: number } | null)?.dd ?? 0);
            if (depth > 0) {
                history.go(-depth);
                return;
            }
            this.back();
        },

        /** Desempilha todas as telas e abre outra (ex.: pedido feito → acompanhamento). */
        resetTo(path: string) {
            const depth = Number((history.state as { dd?: number } | null)?.dd ?? 0);
            if (depth <= 0) {
                this.go(path, true);
                return;
            }
            let done = false;
            const finish = () => {
                if (done) return;
                done = true;
                window.removeEventListener('popstate', finish);
                this.go(path);
            };
            window.addEventListener('popstate', finish);
            window.setTimeout(finish, 1500); // navegador que não avisa o popstate
            history.go(-depth);
        },

        toTop(event?: Event) {
            if (this.route.name !== 'home') return;
            event?.preventDefault();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        },

        // ── Textos ──────────────────────────────────────────────────────

        money(cents: number | null | undefined): string {
            return money(cents);
        },

        priceLabel(p: Product | null): string {
            if (!p) return '';
            if (p.pricing === 'hide') return '';
            if (p.pricing === 'consultation') return 'Sob consulta';
            if (p.pricing === 'from') return `A partir de ${money(p.price)}`;
            return money(p.price);
        },

        // ── Avisos ──────────────────────────────────────────────────────

        toast(text: string, kind: Toast['kind'] = 'ok', ms = 3200) {
            const id = ++toastId;
            this.toasts = [...this.toasts.slice(-2), { id, text, kind }];
            window.setTimeout(() => {
                this.toasts = this.toasts.filter((t) => t.id !== id);
            }, ms);
        },

        async share() {
            const url = this.storeUrl || window.location.href.split('#')[0];
            const data = { title: this.config.name, text: this.config.description || `Peça online: ${this.config.name}`, url };
            try {
                if (navigator.share) {
                    await navigator.share(data);
                    return;
                }
            } catch (e) {
                if ((e as DOMException)?.name === 'AbortError') return;
            }
            const ok = await copyText(url);
            this.toast(ok ? 'Link da loja copiado' : 'Não foi possível copiar o link', ok ? 'ok' : 'error');
        },

        async copy(text: string, done = 'Copiado!') {
            const ok = await copyText(text);
            this.toast(ok ? done : 'Não foi possível copiar', ok ? 'ok' : 'error');
            return ok;
        },

        // ── Dados frescos (a página pode ter vindo de um cache) ──────────

        async refresh(force = false) {
            if (this.refreshing || (!force && Date.now() - this.lastRefresh < 30000)) return;
            this.refreshing = true;
            this.lastRefresh = Date.now();
            try {
                const [config, menu] = await Promise.allSettled([
                    request<StoreConfig>('store/config', { etag: this.configEtag, timeout: 15000 }),
                    request<{ menu: Menu; hash: string } | Menu>('store/menu', { etag: this.menuEtag, timeout: 20000 }),
                ]);
                if (config.status === 'fulfilled' && config.value.status === 200 && config.value.data) {
                    this.config = config.value.data;
                    this.configEtag = config.value.etag;
                }
                if (config.status === 'fulfilled' && config.value.status === 304 && config.value.etag) {
                    this.configEtag = config.value.etag;
                }
                if (menu.status === 'fulfilled' && menu.value.status === 200 && menu.value.data) {
                    const body = menu.value.data as { menu?: Menu };
                    this.menu = (body.menu ?? body) as Menu;
                    this.menuEtag = menu.value.etag;
                    this.reindex();
                    window.dispatchEvent(new CustomEvent('dd:menu'));
                }
                this.online = true;
            } catch {
                // fica com o que veio na página
            } finally {
                this.refreshing = false;
                this.scheduleStatusCheck();
            }
        },

        statusTimer: 0 as number,

        /** Abre/fecha sozinho na hora certa (sem recarregar a página). */
        scheduleStatusCheck() {
            window.clearTimeout(this.statusTimer);
            const s = this.config.status;
            const next = s?.is_open ? s.closes_at : s?.opens_at;
            let at = 0;
            if (next && /^\d{4}-/.test(next)) {
                at = new Date(next).getTime();
            } else if (next && /^\d{1,2}:\d{2}$/.test(next)) {
                const [h, m] = next.split(':').map(Number);
                const d = new Date();
                d.setHours(h, m, 0, 0);
                if (d.getTime() < Date.now()) d.setDate(d.getDate() + 1);
                at = d.getTime();
            }
            const wait = at > Date.now() ? Math.min(at - Date.now() + 5000, 6 * 3600 * 1000) : 5 * 60 * 1000;
            this.statusTimer = window.setTimeout(() => this.refresh(true), wait);
        },
    };
}

export type DdStore = ReturnType<typeof createDdStore>;

async function copyText(text: string): Promise<boolean> {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            return true;
        }
    } catch {
        // segue para o jeito antigo
    }
    try {
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.cssText = 'position:fixed;top:-1000px;opacity:0';
        document.body.appendChild(area);
        area.select();
        const ok = document.execCommand('copy');
        area.remove();
        return ok;
    } catch {
        return false;
    }
}
