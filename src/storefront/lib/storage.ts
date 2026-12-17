/**
 * Dados guardados SÓ neste aparelho (sacola, seus dados, endereços, seus
 * pedidos). Nada disso vai para o servidor fora do pedido: quem digita um
 * telefone nunca vê dados de outra pessoa.
 */

let prefix = 'dd_';

export function setSite(site: string): void {
    prefix = `dd_${site.replace(/[^a-z0-9]/gi, '')}_`;
}

export function storageKey(key: string): string {
    return prefix + key;
}

export function load<T>(key: string, fallback: T): T {
    try {
        const raw = window.localStorage.getItem(prefix + key);
        return raw ? (JSON.parse(raw) as T) : fallback;
    } catch {
        return fallback;
    }
}

export function save(key: string, value: unknown): void {
    try {
        window.localStorage.setItem(prefix + key, JSON.stringify(value));
    } catch {
        // Modo privado ou sem espaço: a loja funciona, só não lembra.
    }
}

export function drop(key: string): void {
    try {
        window.localStorage.removeItem(prefix + key);
    } catch {
        // idem
    }
}
