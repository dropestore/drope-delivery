/**
 * Copiar para a área de transferência.
 *
 * `navigator.clipboard` só existe em contexto seguro (https ou localhost). Em
 * http (ex.: ambiente local *.test) ou em alguns navegadores/apps embutidos ele
 * é `undefined`, e chamar `navigator.clipboard.writeText` quebra sem aviso.
 * Por isso há uma alternativa com <textarea> + execCommand('copy').
 */

/** Copia o texto. Devolve `true` se conseguiu. */
export async function copyToClipboard(text: string): Promise<boolean> {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            return true;
        }
    } catch {
        /* tenta a alternativa abaixo */
    }
    try {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '0';
        ta.style.left = '0';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        ta.setSelectionRange(0, text.length);
        const ok = document.execCommand('copy');
        document.body.removeChild(ta);
        return ok;
    } catch {
        return false;
    }
}

/** Igual a `copyToClipboard`, mas a Promise é rejeitada se não der para copiar (para usar com `.then/.catch` ou `try/await`). */
export async function copyText(text: string): Promise<void> {
    if (!(await copyToClipboard(text))) {
        throw new Error('Não foi possível copiar.');
    }
}
