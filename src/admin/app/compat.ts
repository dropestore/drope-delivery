/**
 * Compatibilidade com as telas do SaaS.
 *
 * As telas foram escritas para um site onde "/dashboard/..." é um endereço de
 * verdade. Aqui o painel vive em admin.php?page=drope-delivery#/dashboard/...,
 * então:
 *
 *  - fetch('/dashboard/...') vai para o roteador do painel (REST do WordPress);
 *  - <a href="/dashboard/..."> abre a tela pelo roteador (ou numa aba nova,
 *    no endereço certo, quando o link pede target=_blank).
 */
import { isPanelPath, panelFetch, boot } from '@/lib/panel';
import { router } from '@/lib/inertia';

const nativeFetch = window.fetch.bind(window);

function pathOf(input: RequestInfo | URL): string | null {
    let raw: string;
    if (typeof input === 'string') raw = input;
    else if (input instanceof URL) raw = input.href;
    else raw = input.url;

    if (raw.startsWith('/')) return raw;
    try {
        const url = new URL(raw, window.location.href);
        if (url.origin !== window.location.origin) return null;
        return url.pathname + url.search;
    } catch {
        return null;
    }
}

/** Endereço completo de uma tela do painel (para abrir em outra aba). */
export function panelHref(path: string): string {
    return boot().adminUrl.replace(/\/?$/, '/') + 'admin.php?page=drope-delivery#' + path;
}

export function installCompat() {
    window.fetch = ((input: RequestInfo | URL, init?: RequestInit) => {
        const path = pathOf(input);
        if (path && isPanelPath(path)) return panelFetch(path, init ?? {});
        return nativeFetch(input, init);
    }) as typeof window.fetch;

    document.addEventListener(
        'click',
        (e) => {
            if (e.defaultPrevented || e.button !== 0) return;
            const a = (e.target as Element | null)?.closest?.('a[href]') as HTMLAnchorElement | null;
            if (!a) return;
            const href = a.getAttribute('href') ?? '';
            if (!href.startsWith('/') || !isPanelPath(href) || a.hasAttribute('download')) return;
            e.preventDefault();
            if (a.target === '_blank' || e.metaKey || e.ctrlKey || e.shiftKey) {
                window.open(panelHref(href), '_blank', 'noopener');
                return;
            }
            router.visit(href);
        },
        true,
    );
}

export { nativeFetch };
