/**
 * Cliente HTTP do painel.
 *
 * As telas falam em caminhos virtuais ("/dashboard/coupons/12"), como no SaaS.
 * Aqui eles viram chamadas à REST API do WordPress:
 *
 *   GET  /wp-json/drope-delivery/v1/panel?path=/dashboard/coupons&screen_query=page%3D2
 *   POST /wp-json/drope-delivery/v1/panel  { method, path, data, query }
 *
 * Autenticação: cookie do WordPress + X-WP-Nonce. Nonce vencido (aba aberta
 * por mais de um dia, comum no gestor de pedidos) é renovado sozinho e a
 * chamada é repetida uma vez.
 */

export interface BootConfig {
    rest: { root: string; nonce: string; wpRoot: string };
    ajaxUrl: string;
    adminUrl: string;
    siteUrl: string;
    storeUrl: string | null;
    logoutUrl: string;
    pluginUrl: string;
    version: string;
    pulse: { url: string | null; rest: string };
    initialPath: string;
    homePath: string;
    appMode: 'admin' | 'app';
    extensions: Array<{ id: string; script: string; style?: string | null }>;
    [key: string]: unknown;
}

declare global {
    interface Window {
        DropeDeliveryBoot?: BootConfig;
    }
}

/** fetch original do navegador (o painel troca window.fetch em app/compat.ts). */
const rawFetch: typeof fetch = window.fetch.bind(window);

export function boot(): BootConfig {
    const cfg = window.DropeDeliveryBoot;
    if (!cfg) throw new Error('DROPE Delivery: configuração do painel ausente.');
    return cfg;
}

let nonce: string | null = null;
let refreshing: Promise<string | null> | null = null;

function currentNonce(): string {
    if (nonce === null) nonce = boot().rest.nonce;
    return nonce;
}

async function refreshNonce(): Promise<string | null> {
    if (refreshing) return refreshing;
    refreshing = (async () => {
        try {
            const body = new URLSearchParams({ action: 'drope_delivery_nonce' });
            const res = await rawFetch(boot().ajaxUrl, { method: 'POST', body, credentials: 'same-origin' });
            if (!res.ok) return null;
            const json = (await res.json()) as { success?: boolean; data?: { nonce?: string } };
            if (json?.success && json.data?.nonce) {
                nonce = json.data.nonce;
                return nonce;
            }
            if (json && json.success === false) {
                // Sessão do WordPress acabou: volta para o login.
                window.location.href = boot().adminUrl.replace(/\/wp-admin\/?$/, '/wp-login.php') + '?redirect_to=' + encodeURIComponent(window.location.href);
            }
            return null;
        } catch {
            return null;
        } finally {
            setTimeout(() => (refreshing = null), 0);
        }
    })();
    return refreshing;
}

/**
 * Parâmetros que mudam a rota ou o verbo da REST do WordPress. O PHP troca
 * espaço, ponto e "[" por "_" no nome, ignora espaços no começo e corta no
 * byte nulo ("rest.route" vira "rest_route"), então a conferência faz o mesmo.
 */
const RESERVED = /^(rest_route|_method|_envelope|_jsonp)/;

function withoutReserved(qs: string): string {
    return qs
        .split('&')
        .filter((pair) => {
            let name = pair.split('=', 1)[0].replace(/\+/g, ' ');
            try {
                name = decodeURIComponent(name);
            } catch {
                return false;
            }
            return !RESERVED.test(name.split('\0', 1)[0].replace(/^ +/, '').replace(/[ .[]/g, '_'));
        })
        .join('&');
}

/**
 * Junta uma rota à raiz da REST. Funciona com links permanentes
 * (/wp-json/drope-delivery/v1/) e sem eles (index.php?rest_route=/drope-delivery/v1/).
 */
export function joinRest(root: string, route: string): string {
    if (/^https?:\/\//.test(route)) return route;
    const [path, raw] = route.replace(/^\//, '').split(/\?(.*)/s, 2);
    const qs = raw ? withoutReserved(raw) : '';
    const base = root.replace(/\/?$/, '/') + path;
    if (!qs) return base;
    return base + (root.includes('?') ? '&' : '?') + qs;
}

/** URL na REST do DROPE Delivery (drope-delivery/v1). */
export function restUrl(route: string): string {
    return joinRest(boot().rest.root, route);
}

/** URL na REST do próprio WordPress (wp/v2/media...). */
export function wpRestUrl(route: string): string {
    return joinRest(boot().rest.wpRoot, route);
}

/**
 * fetch para a REST do WordPress (rota relativa a /wp-json/drope-delivery/v1/,
 * ou URL completa da REST), com nonce e uma nova tentativa se ele venceu.
 */
export async function restFetch(route: string, init: RequestInit = {}, retry = true): Promise<Response> {
    const url = restUrl(route);
    const headers = new Headers(init.headers);
    headers.set('X-WP-Nonce', currentNonce());
    if (!headers.has('Accept')) headers.set('Accept', 'application/json');
    if (init.body && typeof init.body === 'string' && !headers.has('Content-Type')) headers.set('Content-Type', 'application/json');

    const res = await rawFetch(url, { ...init, headers, credentials: 'same-origin' });

    if (res.status === 403 && retry) {
        const copy = res.clone();
        try {
            const body = (await copy.json()) as { code?: string };
            if (body?.code === 'rest_cookie_invalid_nonce' || body?.code === 'rest_forbidden') {
                const fresh = await refreshNonce();
                if (fresh) return restFetch(route, init, false);
            }
        } catch {
            /* corpo não é JSON: devolve como veio */
        }
    }

    return res;
}

/** É um caminho do painel? ("/dashboard/...", "/pdv/...", "/app/...") */
export function isPanelPath(url: string): boolean {
    return /^\/(dashboard|pdv|app|panel)(\/|$|\?)/.test(url);
}

function splitUrl(url: string): { path: string; query: Record<string, string> } {
    const [path, qs = ''] = url.split('?', 2);
    const query: Record<string, string> = {};
    new URLSearchParams(qs).forEach((v, k) => {
        query[k] = v;
    });
    return { path, query };
}

function toQueryString(params: Record<string, unknown>, prefix = ''): string[] {
    const out: string[] = [];
    for (const [k, v] of Object.entries(params)) {
        if (v === undefined || v === null || v === '') continue;
        const key = prefix ? `${prefix}[${k}]` : k;
        if (typeof v === 'object' && !Array.isArray(v)) {
            out.push(...toQueryString(v as Record<string, unknown>, key));
        } else if (Array.isArray(v)) {
            v.forEach((item, i) => {
                if (typeof item === 'object' && item !== null) out.push(...toQueryString(item as Record<string, unknown>, `${key}[${i}]`));
                else out.push(`${encodeURIComponent(`${key}[]`)}=${encodeURIComponent(String(item))}`);
            });
        } else {
            out.push(`${encodeURIComponent(key)}=${encodeURIComponent(String(v))}`);
        }
    }
    return out;
}

export function buildQuery(params: Record<string, unknown>): string {
    return toQueryString(params).join('&');
}

/**
 * Chamada ao roteador do painel. Devolve o Response da REST (status e corpo
 * iguais aos do controlador: 200, 422 com { errors }, 403...).
 */
export async function panelRequest(
    method: string,
    url: string,
    data?: Record<string, unknown> | FormData | null,
    extraHeaders?: HeadersInit,
): Promise<Response> {
    const { path, query } = splitUrl(url);
    const m = method.toUpperCase();

    if (m === 'GET') {
        // A query da tela vem do endereço (depois do #), que qualquer link pode trazer. Ela vai fechada num
        // parâmetro só: solta na URL, "rest_route" e "_method" fariam o WordPress atender outra rota com o nonce daqui.
        const qs = buildQuery({ ...query, ...((data as Record<string, unknown>) ?? {}) });
        return restFetch(`panel?path=${encodeURIComponent(path)}${qs ? '&screen_query=' + encodeURIComponent(qs) : ''}`, { method: 'GET', headers: extraHeaders });
    }

    if (data instanceof FormData) {
        // Arquivo só sobe por POST: "_method" (como no Laravel) diz o verbo de verdade.
        const override = data.get('_method');
        const verb = typeof override === 'string' && /^(PUT|PATCH|DELETE|POST)$/i.test(override) ? override.toUpperCase() : m;
        // "items[0][name]" → "data[items][0][name]" (o PHP monta o array sozinho).
        const form = new FormData();
        data.forEach((v, k) => {
            if (k === '_method') return;
            const i = k.indexOf('[');
            const key = i === -1 ? `data[${k}]` : `data[${k.slice(0, i)}]${k.slice(i)}`;
            form.append(key, v);
        });
        form.append('method', verb);
        form.append('path', path);
        Object.entries(query).forEach(([k, v]) => form.append(`query[${k}]`, v));
        return restFetch('panel', { method: 'POST', body: form, headers: extraHeaders });
    }

    return restFetch('panel', {
        method: 'POST',
        body: JSON.stringify({ method: m, path, data: data ?? {}, query }),
        headers: extraHeaders,
    });
}

/**
 * Substituto do fetch() para as telas portadas do SaaS: mesmo formato de
 * chamada, mas caminhos do painel vão para o roteador do WordPress.
 */
export async function panelFetch(input: RequestInfo | URL, init: RequestInit = {}): Promise<Response> {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url;

    if (!isPanelPath(url)) return rawFetch(input, init);

    let data: Record<string, unknown> | FormData | null = null;
    const body = init.body;
    if (body instanceof FormData) {
        data = body;
    } else if (typeof body === 'string' && body !== '') {
        try {
            data = JSON.parse(body) as Record<string, unknown>;
        } catch {
            data = Object.fromEntries(new URLSearchParams(body));
        }
    } else if (body instanceof URLSearchParams) {
        data = Object.fromEntries(body);
    }

    if (data && !(data instanceof FormData) && typeof data._method === 'string') {
        const override = String(data._method);
        delete data._method;
        return panelRequest(override, url, data);
    }

    return panelRequest(init.method ?? 'GET', url, data);
}

/** Atalhos JSON: lançam erro com a mensagem do servidor quando não dá certo. */
export async function panelJson<T = unknown>(method: string, url: string, data?: Record<string, unknown> | FormData | null): Promise<T> {
    const res = await panelRequest(method, url, data);
    let json: unknown = null;
    try {
        json = await res.json();
    } catch {
        /* sem corpo */
    }
    if (!res.ok) {
        const err = new Error(
            (json as { message?: string; error?: string } | null)?.message ?? (json as { error?: string } | null)?.error ?? 'Algo deu errado. Tente de novo.',
        ) as Error & { status?: number; errors?: Record<string, string> };
        err.status = res.status;
        err.errors = (json as { errors?: Record<string, string> } | null)?.errors;
        throw err;
    }
    return json as T;
}

/** O nonce atual (para quem monta a própria chamada, ex.: upload de mídia). */
export function restNonce(): string {
    return currentNonce();
}

/** URL de um arquivo do plugin (imagens, sons). */
export function pluginAsset(path: string): string {
    return boot().pluginUrl.replace(/\/?$/, '/') + path.replace(/^\//, '');
}
