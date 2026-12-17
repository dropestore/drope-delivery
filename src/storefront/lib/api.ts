/**
 * Chamadas à REST pública (drope-delivery/v1/store/*). Sem nonce: a página
 * pode estar em cache e as rotas da loja são anônimas (limite por IP).
 */

export interface ApiFieldError {
    code: string;
    message: string;
    field: string | null;
    item: number | null;
}

export class ApiError extends Error {
    status: number;
    code: string;
    errors: ApiFieldError[];
    data: unknown;

    constructor(status: number, code: string, message: string, errors: ApiFieldError[] = [], data: unknown = null) {
        super(message);
        this.status = status;
        this.code = code;
        this.errors = errors;
        this.data = data;
    }

    /** Sem resposta do servidor (sem internet, tempo esgotado). */
    get network(): boolean {
        return this.status === 0;
    }
}

export const OFFLINE_MESSAGE = 'Sem conexão com a internet. Confira e tente de novo.';
const GENERIC = 'Não foi possível concluir agora. Tente de novo em instantes.';

let base = '/wp-json/drope-delivery/v1/';

export function setApiBase(url: string): void {
    base = url.endsWith('/') ? url : `${url}/`;
}

export function getApiBase(): string {
    return base;
}

/** Junta a rota ao endereço da REST (funciona também com ?rest_route=). */
export function apiUrl(path: string, query?: Record<string, string>): string {
    let url = base + path.replace(/^\/+/, '');
    if (query) {
        const qs = new URLSearchParams(query).toString();
        if (qs) url += (url.includes('?') ? '&' : '?') + qs;
    }
    return url;
}

export interface Reply<T> {
    status: number;
    data: T | null;
    etag: string | null;
}

interface Options {
    method?: 'GET' | 'POST';
    body?: unknown;
    etag?: string | null;
    timeout?: number;
    signal?: AbortSignal;
}

export async function request<T>(path: string, options: Options = {}): Promise<Reply<T>> {
    const controller = new AbortController();
    const timer = window.setTimeout(() => controller.abort(), options.timeout ?? 20000);
    if (options.signal) {
        if (options.signal.aborted) controller.abort();
        else options.signal.addEventListener('abort', () => controller.abort(), { once: true });
    }

    const headers: Record<string, string> = { Accept: 'application/json' };
    if (options.body !== undefined) headers['Content-Type'] = 'application/json';
    if (options.etag) headers['If-None-Match'] = options.etag;

    let response: Response;
    try {
        response = await fetch(path.startsWith('http') ? path : apiUrl(path), {
            method: options.method ?? (options.body !== undefined ? 'POST' : 'GET'),
            headers,
            body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
            credentials: 'same-origin',
            cache: 'no-store',
            signal: controller.signal,
        });
    } catch {
        throw new ApiError(0, 'network', OFFLINE_MESSAGE);
    } finally {
        window.clearTimeout(timer);
    }

    if (response.status === 304) {
        return { status: 304, data: null, etag: response.headers.get('ETag') };
    }

    let data: unknown = null;
    try {
        data = await response.json();
    } catch {
        data = null;
    }

    if (!response.ok) {
        const body = (data && typeof data === 'object' ? data : {}) as {
            code?: string;
            message?: string;
            errors?: ApiFieldError[];
        };
        const errors = Array.isArray(body.errors) ? body.errors : [];
        const message =
            typeof body.message === 'string' && body.message && !/^<|rest_|wp_die/i.test(body.message)
                ? body.message
                : response.status === 429
                  ? 'Muitas tentativas seguidas. Aguarde um minuto e tente de novo.'
                  : GENERIC;
        throw new ApiError(response.status, body.code || `http_${response.status}`, message, errors, data);
    }

    return { status: response.status, data: data as T, etag: response.headers.get('ETag') };
}

export async function get<T>(path: string, options: Omit<Options, 'method' | 'body'> = {}): Promise<T> {
    const reply = await request<T>(path, { ...options, method: 'GET' });
    return reply.data as T;
}

export async function post<T>(path: string, body: unknown, options: Omit<Options, 'method' | 'body'> = {}): Promise<T> {
    const reply = await request<T>(path, { ...options, method: 'POST', body });
    return reply.data as T;
}

export function errorMessage(error: unknown): string {
    if (error instanceof ApiError) return error.message;
    if (error instanceof Error && error.message) return error.message;
    return GENERIC;
}
