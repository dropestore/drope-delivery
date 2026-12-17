/** Telefone do Brasil: máscara e conferência (mesma regra do Support\Phone::looksLikeBr). */

export function digits(value: string | null | undefined): string {
    return String(value ?? '').replace(/\D+/g, '');
}

/** Só o número local (DDD + número), sem o 55. */
export function local(value: string | null | undefined): string {
    let d = digits(value);
    if (d.length > 11 && d.startsWith('55')) d = d.slice(2);
    return d.slice(0, 11);
}

/** "(82) 99999-9999" ou "(82) 3333-3333", enquanto digita. */
export function maskPhone(value: string | null | undefined): string {
    const d = local(value);
    if (!d) return '';
    if (d.length <= 2) return `(${d}`;
    if (d.length <= 6) return `(${d.slice(0, 2)}) ${d.slice(2)}`;
    if (d.length <= 10) return `(${d.slice(0, 2)}) ${d.slice(2, 6)}-${d.slice(6)}`;
    return `(${d.slice(0, 2)}) ${d.slice(2, 7)}-${d.slice(7)}`;
}

export function isValidPhone(value: string | null | undefined): boolean {
    const d = local(value);
    if (Number.parseInt(d.slice(0, 2), 10) < 11) return false;
    if (d.length === 11) return d[2] === '9';
    if (d.length === 10) return ['2', '3', '4', '5'].includes(d[2]);
    return false;
}

/** CEP "57000-000". */
export function maskCep(value: string | null | undefined): string {
    const d = digits(value).slice(0, 8);
    return d.length > 5 ? `${d.slice(0, 5)}-${d.slice(5)}` : d;
}
