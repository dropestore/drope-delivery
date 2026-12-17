/**
 * Registro das telas do painel.
 *
 * O servidor responde { component: 'Owner/Coupons/Index', props }. O nome é
 * resolvido aqui: telas do núcleo (pages/**), do PRO e dos addons (registradas
 * com DropeDelivery.extend). Quem registra por último ganha: uma extensão pode
 * substituir uma tela do núcleo.
 */
import type { ComponentType } from 'react';

export type PageComponent = ComponentType<any> & { layout?: unknown };
export type PageModule = { default: PageComponent };
export type PageLoader = () => Promise<PageModule>;

type Listener = () => void;

const loaders = new Map<string, PageLoader>();
const loaded = new Map<string, PageComponent>();
const pending = new Map<string, Promise<PageComponent>>();
const listeners = new Set<Listener>();

/**
 * Registra telas. Aceita o resultado de import.meta.glob('./pages/**\/*.tsx')
 * com o prefixo a tirar ('./pages/'), ou um mapa nome → import().
 */
export function registerPages(map: Record<string, PageLoader>, prefix = '') {
    for (const [key, loader] of Object.entries(map)) {
        const name = (prefix && key.startsWith(prefix) ? key.slice(prefix.length) : key).replace(/\.(tsx|jsx|ts|js)$/, '');
        loaders.set(name, loader);
        loaded.delete(name);
        pending.delete(name);
    }
    listeners.forEach((fn) => fn());
}

export function hasPage(name: string): boolean {
    return loaders.has(name);
}

/** Componente já carregado (render síncrono, sem piscar o Suspense). */
export function loadedPage(name: string): PageComponent | undefined {
    return loaded.get(name);
}

/** Carrega o código da tela (uma vez) antes de mostrá-la. */
export function loadPage(name: string): Promise<PageComponent> {
    const ready = loaded.get(name);
    if (ready) return Promise.resolve(ready);

    const running = pending.get(name);
    if (running) return running;

    const loader = loaders.get(name);
    if (!loader) {
        return Promise.reject(new PageNotFoundError(name));
    }

    const promise = loader()
        .then((mod) => {
            const comp = (mod && (mod as PageModule).default) as PageComponent | undefined;
            if (!comp) throw new Error(`A tela "${name}" não exporta um componente padrão.`);
            loaded.set(name, comp);
            pending.delete(name);
            return comp;
        })
        .catch((err) => {
            pending.delete(name);
            throw err;
        });

    pending.set(name, promise);
    return promise;
}

export function onPagesChange(fn: Listener): () => void {
    listeners.add(fn);
    return () => listeners.delete(fn);
}

export class PageNotFoundError extends Error {
    constructor(public readonly page: string) {
        super(`Tela não encontrada: ${page}`);
        this.name = 'PageNotFoundError';
    }
}
