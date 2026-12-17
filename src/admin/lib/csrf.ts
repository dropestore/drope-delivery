/**
 * Compatibilidade com o lib/csrf do SaaS: no WordPress a proteção é o nonce
 * da REST API (X-WP-Nonce), renovado sozinho pelo cliente do painel.
 */
import { boot, panelFetch } from './panel';

/** Nonce atual da REST API (para formulários que precisem dele). */
export function getCsrfToken(): string {
    return boot().rest.nonce;
}

/** fetch() com autenticação do painel; caminhos /dashboard/... vão para o roteador do WordPress. */
export function csrfFetch(input: RequestInfo | URL, init: RequestInit = {}): Promise<Response> {
    return panelFetch(input, init);
}

export { panelFetch };
