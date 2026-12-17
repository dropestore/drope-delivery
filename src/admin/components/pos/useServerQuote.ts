import { useEffect, useState } from 'react';
import { csrfFetch } from '@/lib/csrf';
import type { PosQuote } from '@/types/pos';

/**
 * Prévia do pedido calculada pelo servidor (taxa de entrega, cupom, desconto,
 * taxa do cartão e total), com espera curta entre mudanças. `body` nulo limpa
 * a prévia (ex.: carrinho vazio). Erro de validação (422) vem em `validation`.
 */
export function useServerQuote(url: string, body: Record<string, unknown> | null, delay = 350) {
    const [quote, setQuote] = useState<PosQuote | null>(null);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    const [validation, setValidation] = useState<Record<string, string>>({});
    const key = body ? JSON.stringify(body) : '';

    useEffect(() => {
        if (!key) {
            setQuote(null);
            setLoading(false);
            setFailed(false);
            setValidation({});
            return;
        }
        const ctrl = new AbortController();
        setLoading(true);
        const timer = setTimeout(async () => {
            try {
                const res = await csrfFetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: key,
                    signal: ctrl.signal,
                });
                if (ctrl.signal.aborted) return;
                if (res.ok) {
                    const data = (await res.json()) as { quote: PosQuote };
                    setQuote(data.quote);
                    setValidation({});
                    setFailed(false);
                } else if (res.status === 422) {
                    const data = (await res.json().catch(() => ({}))) as { errors?: Record<string, string[]> };
                    const flat: Record<string, string> = {};
                    for (const [field, messages] of Object.entries(data.errors ?? {})) flat[field] = messages?.[0] ?? '';
                    setValidation(flat);
                    setFailed(false);
                } else {
                    setFailed(true);
                }
            } catch {
                if (!ctrl.signal.aborted) setFailed(true);
            } finally {
                if (!ctrl.signal.aborted) setLoading(false);
            }
        }, delay);
        return () => {
            clearTimeout(timer);
            ctrl.abort();
        };
    }, [url, key, delay]);

    return { quote, loading, failed, validation };
}
