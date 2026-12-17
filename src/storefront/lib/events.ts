/**
 * Eventos da loja na `window`, com o prefixo "dd:" (ex.: dd:cart). O núcleo
 * avisa o que acontece; o PRO e as extensões ouvem com api.on() ou com
 * window.addEventListener('dd:cart', ...). O detalhe vai em event.detail.
 *
 * Do núcleo: ready, menu, category, cart, quote, route, order, tracking
 * (lista completa em docs/contratos.md §7.2).
 */

export type Off = () => void;

/** Avisa um evento (detail vai em event.detail). */
export function emit(name: string, detail?: unknown): void {
    try {
        window.dispatchEvent(new CustomEvent(`dd:${name}`, { detail }));
    } catch {
        // Um ouvinte com erro não pode parar a loja.
    }
}

/** Ouve um evento; devolve a função que para de ouvir. */
export function on<T = unknown>(name: string, handler: (detail: T, event: CustomEvent<T>) => void): Off {
    const listener = (event: Event) => {
        const e = event as CustomEvent<T>;
        try {
            handler(e.detail, e);
        } catch (error) {
            console.error(`[DROPE Delivery] Erro no ouvinte de dd:${name}`, error);
        }
    };
    window.addEventListener(`dd:${name}`, listener);
    return () => window.removeEventListener(`dd:${name}`, listener);
}
