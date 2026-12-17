/**
 * Camada de compatibilidade com o @inertiajs/react.
 *
 * As telas do painel vieram do DROPE Delivery SaaS (Laravel + Inertia). Este
 * módulo implementa a mesma API — Link, router, usePage, useForm, Head,
 * Deferred, usePoll — sobre o roteador do painel no WordPress (hash na URL e
 * REST API). Assim as telas rodam com mudanças mínimas.
 *
 * Diferenças conscientes:
 *  - A URL do navegador guarda o caminho no hash: admin.php?page=drope-delivery#/dashboard/coupons
 *  - Visitas que não são GET preservam o estado da tela por padrão (como o Link do Inertia).
 */
import {
    createElement,
    forwardRef,
    useCallback,
    useEffect,
    useRef,
    useState,
    useSyncExternalStore,
    type AnchorHTMLAttributes,
    type MouseEvent,
    type ReactNode,
} from 'react';
import { flushSync } from 'react-dom';
import { buildQuery, panelRequest } from './panel';

// ─── Tipos ──────────────────────────────────────────────────────────────────

export type Method = 'get' | 'post' | 'put' | 'patch' | 'delete';
export type Errors = Record<string, string>;

export interface Page<P = Record<string, any>> {
    component: string;
    props: P & { errors: Errors; flash?: Record<string, string | null> };
    url: string;
    version: string | null;
}

export interface VisitOptions {
    method?: Method;
    data?: Record<string, any> | FormData;
    replace?: boolean;
    preserveScroll?: boolean | ((page: Page) => boolean) | 'errors';
    preserveState?: boolean | ((page: Page) => boolean) | 'errors' | null;
    only?: string[];
    except?: string[];
    headers?: Record<string, string>;
    forceFormData?: boolean;
    /** Troca de tela com View Transitions (quando o navegador suporta). */
    viewTransition?: boolean;
    onBefore?: (visit: ActiveVisit) => boolean | void;
    onStart?: (visit: ActiveVisit) => void;
    onProgress?: (progress: unknown) => void;
    onSuccess?: (page: Page) => void | Promise<void>;
    onError?: (errors: Errors) => void;
    onFinish?: (visit: ActiveVisit) => void;
    onCancel?: () => void;
    onCancelToken?: (token: { cancel: () => void }) => void;
}

export interface ActiveVisit extends VisitOptions {
    url: string;
    method: Method;
    cancelled: boolean;
    completed: boolean;
}

type RouterEvent = 'before' | 'start' | 'progress' | 'success' | 'error' | 'finish' | 'navigate' | 'invalid' | 'exception';

interface State {
    page: Page | null;
    key: number;
    /** Número da navegação que está na tela. Recarga pedida por uma tela que já saiu é descartada. */
    screen: number;
    loading: boolean;
    error: { status: number; message: string } | null;
}

// ─── Estado global ──────────────────────────────────────────────────────────

let state: State = { page: null, key: 0, screen: 0, loading: false, error: null };
const subscribers = new Set<() => void>();
const listeners: Record<string, Set<(event: CustomEvent) => void>> = {};
let flashHandler: ((flash: Record<string, string | null | undefined>) => void) | null = null;
/** Navegação em andamento, sempre a mais nova: só ela troca a tela. */
let currentAbort: AbortController | null = null;
/** Para onde a pessoa foi por último (link, voltar/avançar ou endereço). */
let lastMove: { url: string } | null = null;
let lastScreen = 0;
let lastNavigateUrl = '';
let pageResolver: ((component: string) => Promise<unknown>) | null = null;

/** O App carrega o código da tela antes de trocar (sem piscar carregando). */
export function setPageResolver(fn: typeof pageResolver) {
    pageResolver = fn;
}

async function ensureComponent(component: string) {
    if (!pageResolver) return;
    try {
        await pageResolver(component);
    } catch {
        /* o App mostra o erro ao tentar renderizar */
    }
}

function setState(patch: Partial<State>) {
    state = { ...state, ...patch };
    subscribers.forEach((fn) => fn());
}

function emit(name: RouterEvent, detail: Record<string, unknown>): boolean {
    const event = new CustomEvent(`inertia:${name}`, { detail, cancelable: true });
    listeners[name]?.forEach((fn) => fn(event));
    document.dispatchEvent(event);
    return !event.defaultPrevented;
}

/** O shell registra quem mostra as mensagens (toast). */
export function setFlashHandler(fn: typeof flashHandler) {
    flashHandler = fn;
}

export function subscribe(fn: () => void): () => void {
    subscribers.add(fn);
    return () => subscribers.delete(fn);
}

export function getState(): State {
    return state;
}

/** Começa uma navegação: a anterior, se ainda não chegou, é descartada. Com `url`, foi a pessoa que escolheu a tela. */
function startNavigation(url?: string): AbortController {
    currentAbort?.abort();
    currentAbort = new AbortController();
    if (url) lastMove = { url };
    return currentAbort;
}

/** Fim de um pedido: a barra de progresso só apaga se não há navegação mais nova em andamento. */
function finishRequest(abort: AbortController) {
    if (currentAbort === abort) currentAbort = null;
    if (!currentAbort) setState({ loading: false });
}

// ─── URL (hash) ─────────────────────────────────────────────────────────────

let homePath = '/dashboard';

export function setHomePath(path: string) {
    homePath = path;
}

/** Caminho atual do painel, lido do hash ("#/dashboard/coupons?page=2"). */
export function currentUrl(): string {
    const hash = window.location.hash.replace(/^#/, '');
    return hash.startsWith('/') ? hash : homePath;
}

const pathOf = (url: string) => url.split('?')[0];
// "/dashboard/store?x=1#online" → "/dashboard/store?x=1" (a seção dentro da tela não é outra tela).
const screenOf = (url: string) => url.split('#')[0];

/** Endereço da tela mostrada. No voltar/avançar, o hash já é o da tela que ainda está chegando. */
function shownUrl(): string {
    return state.page && screenOf(lastNavigateUrl) !== screenOf(state.page.url) ? state.page.url : currentUrl();
}

function writeHash(url: string, replace: boolean) {
    const target = '#' + url;
    if (window.location.hash === target) return;
    lastNavigateUrl = url;
    if (replace) {
        history.replaceState(history.state, '', target);
    } else {
        history.pushState(history.state, '', target);
    }
}

function mergeQuery(url: string, data?: Record<string, any>): string {
    if (!data || Object.keys(data).length === 0) return url;
    const [path, qs = ''] = url.split('?', 2);
    const current: Record<string, any> = {};
    new URLSearchParams(qs).forEach((v, k) => (current[k] = v));
    const query = buildQuery({ ...current, ...data });
    return query ? `${path}?${query}` : path;
}

function resolveOption<T>(value: T | ((page: Page) => boolean) | 'errors' | undefined | null, page: Page, fallback: boolean): boolean {
    if (typeof value === 'function') return (value as (p: Page) => boolean)(page);
    if (value === 'errors') return Object.keys(page.props.errors ?? {}).length > 0;
    if (value === undefined || value === null) return fallback;
    return Boolean(value);
}

// ─── Visitas ────────────────────────────────────────────────────────────────

async function visit(href: string, options: VisitOptions = {}): Promise<void> {
    const method = (options.method ?? 'get').toLowerCase() as Method;
    let url = href || currentUrl();
    if (url.startsWith('#')) url = url.slice(1);
    if (/^https?:\/\//.test(url)) {
        window.location.href = url;
        return;
    }

    const isGet = method === 'get';
    if (isGet && options.data && !(options.data instanceof FormData)) {
        url = mergeQuery(url, options.data);
    }

    const active: ActiveVisit = { ...options, url, method, cancelled: false, completed: false };

    if (options.onBefore && options.onBefore(active) === false) return;
    if (!emit('before', { visit: active })) return;

    let abort = isGet ? startNavigation(url) : new AbortController();
    const moveBefore = lastMove;
    options.onCancelToken?.({
        cancel: () => {
            active.cancelled = true;
            abort.abort();
            options.onCancel?.();
        },
    });

    emit('start', { visit: active });
    options.onStart?.(active);
    setState({ loading: true });

    try {
        const res = await panelRequest(method, url, isGet ? null : (options.data ?? {}), options.headers);
        if (active.cancelled || abort.signal.aborted) return;

        let body: any = null;
        try {
            body = await res.json();
        } catch {
            body = null;
        }

        // 422: erros de validação.
        if (res.status === 422 && body?.__drope === 'errors') {
            const errors: Errors = body.errors ?? {};
            if (state.page) {
                setState({ page: { ...state.page, props: { ...state.page.props, errors } } });
            }
            emit('error', { errors });
            options.onError?.(errors);
            if (body.message && Object.keys(errors).length === 0) flashHandler?.({ error: body.message });
            return;
        }

        if (!res.ok || !body || body.__drope === 'error') {
            const message = body?.message ?? 'Algo deu errado. Tente de novo.';
            if (isGet && !state.page) {
                setState({ error: { status: res.status, message } });
            } else {
                flashHandler?.({ error: message });
            }
            emit('invalid', { response: { status: res.status, body } });
            options.onError?.({ _error: message });
            if (res.status === 401) window.location.reload();
            return;
        }

        if (body.flash) flashHandler?.(body.flash);

        const location: string = body.location || currentUrl();
        // Enquanto gravava, a pessoa foi para outra tela: ela fica lá (vira só uma recarga, como o "back").
        const elsewhere = !isGet && lastMove !== moveBefore && pathOf(lastMove?.url ?? '') !== pathOf(location);

        if (body.__drope === 'redirect' && !elsewhere) {
            const samePage = pathOf(location) === pathOf(currentUrl());
            if (!isGet) abort = startNavigation();
            await loadPage(location, {
                replace: options.replace ?? false,
                preserveScroll: options.preserveScroll ?? (samePage ? true : false),
                preserveState: options.preserveState ?? (samePage && !isGet ? true : null),
                pushHash: true,
                onSuccess: options.onSuccess,
                viewTransition: options.viewTransition,
                signal: abort.signal,
            });
            return;
        }

        if (body.__drope === 'back' || body.__drope === 'redirect') {
            await loadPage(shownUrl(), {
                replace: true,
                preserveScroll: options.preserveScroll ?? true,
                preserveState: options.preserveState ?? true,
                pushHash: false,
                onSuccess: options.onSuccess,
                only: options.only,
            });
            return;
        }

        if (body.__drope === 'page') {
            const page: Page = { component: body.component, props: { errors: {}, ...body.props }, url, version: null };
            await ensureComponent(page.component);
            if (abort.signal.aborted) return;
            applyPage(page, {
                replace: options.replace ?? false,
                preserveScroll: resolveOption(options.preserveScroll, page, false),
                preserveState: resolveOption(options.preserveState, page, !isGet),
                pushHash: isGet || page.url !== currentUrl(),
                viewTransition: options.viewTransition,
                screen: ++lastScreen,
            });
            emit('success', { page });
            await options.onSuccess?.(page);
            return;
        }

        // Resposta crua (JSON de dados): só avisa o sucesso.
        await options.onSuccess?.(state.page as Page);
    } catch (e) {
        if ((e as Error)?.name === 'AbortError' || abort.signal.aborted) return;
        flashHandler?.({ error: 'Sem conexão com o servidor. Confira a internet e tente de novo.' });
        emit('exception', { exception: e });
        options.onError?.({ _error: 'network' });
    } finally {
        active.completed = true;
        finishRequest(abort);
        if (!active.cancelled) {
            emit('finish', { visit: active });
            options.onFinish?.(active);
        }
    }
}

interface LoadOptions {
    replace?: boolean;
    preserveScroll?: VisitOptions['preserveScroll'];
    preserveState?: VisitOptions['preserveState'];
    pushHash?: boolean;
    only?: string[];
    onSuccess?: VisitOptions['onSuccess'];
    viewTransition?: boolean;
    /** Navegação dona desta carga. Sem ela é uma recarga: só vale enquanto a tela que a pediu está aberta. */
    signal?: AbortSignal;
}

type Fetched = { ok: boolean; status: number; body: any };

async function fetchPage(url: string, only?: string[]): Promise<Fetched> {
    const res = await panelRequest('GET', url, only?.length ? { _only: only.join(',') } : null);
    let body: any = null;
    try {
        body = await res.json();
    } catch {
        body = null;
    }
    return { ok: res.ok, status: res.status, body };
}

/** Busca a tela de um caminho e mostra. */
async function loadPage(url: string, opts: LoadOptions = {}, prefetched?: Fetched | null): Promise<void> {
    const screen = state.screen;
    const stale = () => (opts.signal ? opts.signal.aborted : state.screen !== screen);

    const res = prefetched ?? (await fetchPage(url, opts.only));
    if (stale()) return;
    const body = res.body;

    if (!res.ok || !body || body.__drope !== 'page') {
        if (body?.__drope === 'redirect' && body.location) {
            if (body.flash) flashHandler?.(body.flash);
            return loadPage(body.location, { ...opts, replace: true });
        }
        const message = body?.message ?? 'Não foi possível abrir esta tela.';
        if (state.page) flashHandler?.({ error: message });
        else setState({ error: { status: res.status, message } });
        return;
    }

    if (body.flash) flashHandler?.(body.flash);

    const page: Page = { component: body.component, props: { errors: {}, ...body.props }, url, version: null };

    await ensureComponent(page.component);
    if (stale()) return;

    // Recarga parcial: troca só as props pedidas.
    if (opts.only?.length && state.page) {
        // O endereço virou outra tela (licença, permissão): com parte das props ela quebraria, então vem inteira.
        if (state.page.component !== page.component) return loadPage(url, { ...opts, only: undefined });
        const merged = { ...state.page.props };
        for (const key of opts.only) merged[key] = page.props[key];
        page.props = merged as Page['props'];
    }

    applyPage(page, {
        replace: opts.replace ?? false,
        preserveScroll: resolveOption(opts.preserveScroll, page, false),
        preserveState: resolveOption(opts.preserveState, page, false),
        pushHash: opts.pushHash ?? true,
        viewTransition: opts.viewTransition,
        screen: opts.signal ? ++lastScreen : screen,
    });
    emit('success', { page });
    await opts.onSuccess?.(page);
}

interface ApplyOptions {
    replace: boolean;
    preserveScroll: boolean;
    preserveState: boolean;
    pushHash: boolean;
    viewTransition?: boolean;
    screen: number;
}

function applyPage(page: Page, opts: ApplyOptions) {
    if (opts.pushHash) writeHash(page.url, opts.replace);
    const sameComponent = state.page?.component === page.component;
    const commit = () => {
        // Na transição o navegador só chama isto depois: se uma tela mais nova já entrou, esta não volta por cima.
        if (opts.screen < state.screen) return;
        setState({
            page,
            screen: opts.screen,
            key: opts.preserveState && sameComponent ? state.key : state.key + 1,
            error: null,
        });
    };

    const doc = document as Document & { startViewTransition?: (cb: () => void) => unknown };
    const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if (opts.viewTransition && !reduced && typeof doc.startViewTransition === 'function' && state.page) {
        doc.startViewTransition(() => flushSync(commit));
    } else {
        commit();
    }
    emit('navigate', { page });
    if (!opts.preserveScroll) {
        requestAnimationFrame(() => {
            window.scrollTo({ top: 0 });
            document.querySelectorAll('[data-scroll-region]').forEach((el) => el.scrollTo({ top: 0 }));
        });
    }
}

interface InitialFetch {
    url: string;
    promise: Promise<{ status: number; body: any } | null>;
}

/**
 * Primeira carga e botões voltar/avançar do navegador.
 * A página do painel já dispara a busca da primeira tela antes de o JS
 * carregar (window.DropeDeliveryInitial): as duas coisas correm juntas.
 */
export function startRouter() {
    const go = () => {
        const url = currentUrl();
        if (url === lastNavigateUrl && state.page) return;
        if (state.page) {
            // Só a seção mudou (#online → #entrega): a própria tela cuida, sem recarregar.
            if (screenOf(url) === screenOf(lastNavigateUrl)) {
                lastNavigateUrl = url;
                return;
            }
            // Voltar/avançar do navegador também passa pelo "before" (ex.: alterações não salvas).
            // Se a tela segurar, o endereço volta para onde estava.
            const pending: ActiveVisit = { url, method: 'get', cancelled: false, completed: false };
            if (!emit('before', { visit: pending })) {
                history.pushState(history.state, '', '#' + lastNavigateUrl);
                return;
            }
        }
        lastNavigateUrl = url;
        const abort = startNavigation(url);
        setState({ loading: true });
        loadPage(url, { pushHash: false, signal: abort.signal }).finally(() => finishRequest(abort));
    };
    window.addEventListener('hashchange', go);
    window.addEventListener('popstate', go);
    if (!window.location.hash) history.replaceState(history.state, '', '#' + homePath);

    const initial = (window as unknown as { DropeDeliveryInitial?: InitialFetch }).DropeDeliveryInitial;
    const url = currentUrl();
    if (initial && initial.url === url) {
        lastNavigateUrl = url;
        const abort = startNavigation(url);
        setState({ loading: true });
        initial.promise
            .then((r) => (r && r.status === 200 && r.body?.__drope === 'page' ? { ok: true, status: 200, body: r.body } : null))
            .catch(() => null)
            .then((prefetched) => loadPage(url, { pushHash: false, signal: abort.signal }, prefetched))
            .finally(() => finishRequest(abort));
        return;
    }
    go();
}

export const router = {
    visit,
    get(url: string, data: Record<string, any> = {}, options: VisitOptions = {}) {
        return visit(url, { ...options, method: 'get', data });
    },
    post(url: string, data: Record<string, any> | FormData = {}, options: VisitOptions = {}) {
        return visit(url, { ...options, method: 'post', data });
    },
    put(url: string, data: Record<string, any> | FormData = {}, options: VisitOptions = {}) {
        return visit(url, { ...options, method: 'put', data });
    },
    patch(url: string, data: Record<string, any> | FormData = {}, options: VisitOptions = {}) {
        return visit(url, { ...options, method: 'patch', data });
    },
    delete(url: string, options: VisitOptions = {}) {
        return visit(url, { ...options, method: 'delete' });
    },
    reload(options: VisitOptions = {}) {
        return loadPage(shownUrl(), {
            replace: true,
            preserveScroll: options.preserveScroll ?? true,
            preserveState: options.preserveState ?? true,
            pushHash: false,
            only: options.only,
            onSuccess: options.onSuccess,
        }).finally(() => options.onFinish?.({ ...options, url: currentUrl(), method: 'get', cancelled: false, completed: true }));
    },
    replace(page: Partial<Page>) {
        if (!state.page) return;
        setState({ page: { ...state.page, ...page, props: { ...state.page.props, ...(page.props ?? {}) } as Page['props'] } });
    },
    on(name: RouterEvent, callback: (event: CustomEvent) => void): () => void {
        (listeners[name] ??= new Set()).add(callback);
        return () => listeners[name]?.delete(callback);
    },
    cancel() {
        currentAbort?.abort();
    },
    get page(): Page | null {
        return state.page;
    },
};

// ─── Hooks e componentes ────────────────────────────────────────────────────

export function useRouterState(): State {
    return useSyncExternalStore(subscribe, getState, getState);
}

export function usePage<P = Record<string, any>>(): Page<P> {
    const s = useRouterState();
    return (s.page ?? { component: '', props: { errors: {} }, url: currentUrl(), version: null }) as Page<P>;
}

interface LinkProps extends Omit<AnchorHTMLAttributes<HTMLAnchorElement>, 'onError' | 'onProgress'> {
    href: string;
    method?: Method | string;
    data?: Record<string, any>;
    as?: string;
    preserveScroll?: VisitOptions['preserveScroll'];
    preserveState?: VisitOptions['preserveState'];
    replace?: boolean;
    only?: string[];
    except?: string[];
    headers?: Record<string, string>;
    prefetch?: boolean | string | string[];
    cacheFor?: number | string;
    onSuccess?: VisitOptions['onSuccess'];
    onError?: VisitOptions['onError'];
    onFinish?: VisitOptions['onFinish'];
    onStart?: VisitOptions['onStart'];
    onBefore?: VisitOptions['onBefore'];
    /** Troca de tela com View Transitions (quando o navegador suporta). */
    viewTransition?: boolean;
    children?: ReactNode;
}

export const Link = forwardRef<HTMLAnchorElement, LinkProps>(function Link(
    {
        href,
        method = 'get',
        data,
        as = 'a',
        preserveScroll,
        preserveState,
        replace,
        only,
        except,
        headers,
        prefetch: _prefetch,
        cacheFor: _cacheFor,
        onSuccess,
        onError,
        onFinish,
        onStart,
        onBefore,
        onClick,
        viewTransition,
        children,
        ...rest
    },
    ref,
) {
    const m = String(method).toLowerCase() as Method;
    const external = /^(https?:|mailto:|tel:|whatsapp:)/.test(href) || rest.target === '_blank';
    const finalHref = external ? href : '#' + (m === 'get' && data ? mergeQuery(href, data) : href);

    const handle = (e: MouseEvent<HTMLAnchorElement>) => {
        onClick?.(e);
        if (e.defaultPrevented || external) return;
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        e.preventDefault();
        visit(href, {
            method: m,
            data,
            preserveScroll,
            preserveState: preserveState ?? (m !== 'get' ? true : null),
            replace,
            only,
            except,
            headers,
            viewTransition,
            onSuccess,
            onError,
            onFinish,
            onStart,
            onBefore,
        });
    };

    const tag = m !== 'get' && as === 'a' ? 'button' : as;
    const props: Record<string, unknown> = { ...rest, ref, onClick: handle };
    if (tag === 'a') props.href = finalHref;
    else if (tag === 'button') props.type = (rest as { type?: string }).type ?? 'button';

    return createElement(tag, props, children);
});

/** Título da aba do navegador. */
export function Head({ title, children }: { title?: string; children?: ReactNode }) {
    useEffect(() => {
        if (title) document.title = `${title} · DROPE Delivery`;
    }, [title]);
    void children;
    return null;
}

/**
 * Props adiadas: o servidor manda a tela sem elas (lista em page.deferred) e
 * aqui pedimos o resto logo depois, numa recarga parcial.
 */
export function Deferred({ data, fallback, children }: { data: string | string[]; fallback?: ReactNode; children: ReactNode | (() => ReactNode) }) {
    const page = usePage();
    const { screen } = useRouterState();
    const keys = Array.isArray(data) ? data : [data];
    const ready = keys.every((k) => page.props[k] !== undefined);
    const requested = useRef<string | null>(null);
    // Navegação nova na mesma tela descarta o pedido anterior: estes dados são pedidos de novo.
    const signature = screen + '|' + page.component + '|' + keys.join(',');

    useEffect(() => {
        // Pronto: libera para pedir de novo quando uma ação recarregar a tela sem estes dados.
        if (ready) {
            requested.current = null;
            return;
        }
        if (requested.current === signature) return;
        requested.current = signature;
        router.reload({ only: keys, preserveScroll: true, preserveState: true });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ready, signature]);

    if (!ready) return <>{fallback ?? null}</>;
    return <>{typeof children === 'function' ? (children as () => ReactNode)() : children}</>;
}

/** Recarrega a tela de tempos em tempos (só com a aba visível). */
export function usePoll(interval: number, options: VisitOptions = {}, config: { autoStart?: boolean; keepAlive?: boolean } = {}) {
    const optsRef = useRef(options);
    optsRef.current = options;
    const timer = useRef<ReturnType<typeof setInterval> | null>(null);

    const start = useCallback(() => {
        if (timer.current) return;
        timer.current = setInterval(() => {
            if (!config.keepAlive && document.visibilityState !== 'visible') return;
            router.reload({ ...optsRef.current, preserveScroll: true, preserveState: true });
        }, interval);
    }, [interval, config.keepAlive]);

    const stop = useCallback(() => {
        if (timer.current) clearInterval(timer.current);
        timer.current = null;
    }, []);

    useEffect(() => {
        if (config.autoStart !== false) start();
        return stop;
    }, [start, stop, config.autoStart]);

    return { start, stop };
}

// ─── useForm ────────────────────────────────────────────────────────────────

type FormDataShape = Record<string, any>;

export interface InertiaFormProps<T extends FormDataShape> {
    data: T;
    isDirty: boolean;
    errors: Partial<Record<keyof T | string, string>>;
    hasErrors: boolean;
    processing: boolean;
    progress: null;
    wasSuccessful: boolean;
    recentlySuccessful: boolean;
    setData: {
        (key: keyof T | string, value: any): void;
        (data: T): void;
        (fn: (previous: T) => T): void;
    };
    transform: (fn: (data: T) => Record<string, any>) => void;
    setDefaults: (key?: keyof T | T, value?: any) => void;
    reset: (...fields: (keyof T | string)[]) => void;
    clearErrors: (...fields: (keyof T | string)[]) => void;
    setError: {
        (field: keyof T | string, message: string): void;
        (errors: Record<string, string>): void;
    };
    submit: (method: Method | { url: string; method: Method }, url?: string | VisitOptions, options?: VisitOptions) => void;
    get: (url: string, options?: VisitOptions) => void;
    post: (url: string, options?: VisitOptions) => void;
    put: (url: string, options?: VisitOptions) => void;
    patch: (url: string, options?: VisitOptions) => void;
    delete: (url: string, options?: VisitOptions) => void;
    cancel: () => void;
}

function hasFiles(data: unknown): boolean {
    if (data instanceof File || data instanceof Blob) return true;
    if (Array.isArray(data)) return data.some(hasFiles);
    if (data && typeof data === 'object') return Object.values(data as Record<string, unknown>).some(hasFiles);
    return false;
}

function appendForm(form: FormData, key: string, value: unknown) {
    if (value === undefined) return;
    if (value === null) {
        form.append(key, '');
    } else if (value instanceof File || value instanceof Blob) {
        form.append(key, value);
    } else if (Array.isArray(value)) {
        value.forEach((v, i) => appendForm(form, `${key}[${i}]`, v));
    } else if (typeof value === 'object') {
        Object.entries(value as Record<string, unknown>).forEach(([k, v]) => appendForm(form, `${key}[${k}]`, v));
    } else if (typeof value === 'boolean') {
        form.append(key, value ? '1' : '0');
    } else {
        form.append(key, String(value));
    }
}

function toFormData(data: Record<string, unknown>): FormData {
    const form = new FormData();
    Object.entries(data).forEach(([k, v]) => appendForm(form, k, v));
    return form;
}

export function useForm<T extends FormDataShape>(rememberOrData: string | T, maybeData?: T): InertiaFormProps<T> {
    const initial = (typeof rememberOrData === 'string' ? maybeData : rememberOrData) ?? ({} as T);
    const [defaults, setDefaultsState] = useState<T>(initial);
    const [data, setDataState] = useState<T>(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const [wasSuccessful, setWasSuccessful] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const transformRef = useRef<(d: T) => Record<string, any>>((d) => d);
    const cancelRef = useRef<(() => void) | null>(null);
    const mounted = useRef(true);
    const recentTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const dataRef = useRef(data);
    dataRef.current = data;

    useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
            if (recentTimer.current) clearTimeout(recentTimer.current);
        };
    }, []);

    const submit = useCallback((methodOrPair: Method | { url: string; method: Method }, urlOrOptions?: string | VisitOptions, maybeOptions: VisitOptions = {}) => {
        let method: Method;
        let url: string;
        let options: VisitOptions;
        if (typeof methodOrPair === 'object') {
            method = methodOrPair.method;
            url = methodOrPair.url;
            options = (urlOrOptions as VisitOptions) ?? {};
        } else {
            method = methodOrPair;
            url = urlOrOptions as string;
            options = maybeOptions;
        }

        const payload = transformRef.current(dataRef.current);
        const body = options.forceFormData || hasFiles(payload) ? toFormData(payload) : payload;

        visit(url, {
            ...options,
            method,
            data: body,
            preserveState: options.preserveState ?? true,
            onCancelToken: (token) => {
                cancelRef.current = token.cancel;
                options.onCancelToken?.(token);
            },
            onBefore: (v) => {
                setWasSuccessful(false);
                setRecentlySuccessful(false);
                return options.onBefore?.(v);
            },
            onStart: (v) => {
                setProcessing(true);
                options.onStart?.(v);
            },
            onSuccess: async (page) => {
                if (mounted.current) {
                    setProcessing(false);
                    setErrors({});
                    setWasSuccessful(true);
                    setRecentlySuccessful(true);
                    recentTimer.current = setTimeout(() => mounted.current && setRecentlySuccessful(false), 2000);
                }
                await options.onSuccess?.(page);
            },
            onError: (errs) => {
                if (mounted.current) {
                    setProcessing(false);
                    const real = { ...errs };
                    delete real._error;
                    setErrors(real);
                }
                options.onError?.(errs);
            },
            onFinish: (v) => {
                if (mounted.current) setProcessing(false);
                cancelRef.current = null;
                options.onFinish?.(v);
            },
        });
    }, []);

    const setData = useCallback((keyOrData: any, value?: any) => {
        if (typeof keyOrData === 'function') {
            setDataState((prev) => keyOrData(prev));
        } else if (typeof keyOrData === 'string') {
            setDataState((prev) => setPath(prev, keyOrData, value));
        } else {
            setDataState(keyOrData);
        }
    }, []) as InertiaFormProps<T>['setData'];

    const isDirty = JSON.stringify(data) !== JSON.stringify(defaults);

    return {
        data,
        isDirty,
        errors: errors as InertiaFormProps<T>['errors'],
        hasErrors: Object.keys(errors).length > 0,
        processing,
        progress: null,
        wasSuccessful,
        recentlySuccessful,
        setData,
        transform: (fn) => {
            transformRef.current = fn;
        },
        setDefaults: (key?: any, value?: any) => {
            if (key === undefined) setDefaultsState(dataRef.current);
            else if (typeof key === 'string') setDefaultsState((prev) => ({ ...prev, [key]: value }));
            else setDefaultsState((prev) => ({ ...prev, ...key }));
        },
        reset: (...fields) => {
            if (fields.length === 0) {
                setDataState(defaults);
            } else {
                setDataState((prev) => {
                    const next = { ...prev };
                    fields.forEach((f) => ((next as any)[f] = (defaults as any)[f]));
                    return next;
                });
            }
        },
        clearErrors: (...fields) => {
            if (fields.length === 0) setErrors({});
            else
                setErrors((prev) => {
                    const next = { ...prev };
                    fields.forEach((f) => delete next[f as string]);
                    return next;
                });
        },
        setError: ((field: any, message?: string) => {
            if (typeof field === 'string') setErrors((prev) => ({ ...prev, [field]: message ?? '' }));
            else setErrors((prev) => ({ ...prev, ...field }));
        }) as InertiaFormProps<T>['setError'],
        submit,
        get: (url, options) => submit('get', url, options),
        post: (url, options) => submit('post', url, options),
        put: (url, options) => submit('put', url, options),
        patch: (url, options) => submit('patch', url, options),
        delete: (url, options) => submit('delete', url, options),
        cancel: () => cancelRef.current?.(),
    };
}

/** setData('a.b.0.c', valor) também funciona com caminhos aninhados. */
function setPath<T extends FormDataShape>(obj: T, path: string, value: any): T {
    if (!path.includes('.')) return { ...obj, [path]: value };
    const keys = path.split('.');
    const root: any = Array.isArray(obj) ? [...obj] : { ...obj };
    let cursor = root;
    keys.forEach((k, i) => {
        if (i === keys.length - 1) {
            cursor[k] = value;
        } else {
            const next = cursor[k];
            cursor[k] = Array.isArray(next) ? [...next] : { ...(next ?? {}) };
            cursor = cursor[k];
        }
    });
    return root;
}

// Compatibilidade: alguns arquivos importam createInertiaApp/InertiaLinkProps.
export type InertiaLinkProps = LinkProps;
export const useRemember = <S,>(initial: S): [S, (v: S) => void] => useState<S>(initial);
