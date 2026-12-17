/**
 * Tempo real do painel no WordPress, sem servidor de WebSocket.
 *
 * O "pulso" da loja é um arquivo JSON pequeno em wp-content/uploads
 * (drope-delivery/pulse/<segredo>.json) que o plugin regrava a cada pedido
 * novo ou mudança. O servidor web entrega esse arquivo direto, sem carregar o
 * WordPress: o painel confere a cada 2,5 s quase sem custo, e só quando o
 * número muda busca os dados de verdade. Sem o arquivo (pasta sem escrita),
 * cai para a rota leve da REST (/drope-delivery/v1/pulse).
 *
 * Mesma API do SaaS: useRealtimeStatus, useOnReconnect, useStoreEvents.
 */
import { useEffect, useRef, useState } from 'react';
import { boot, restFetch } from './panel';

export type RealtimeStatus = 'connected' | 'connecting' | 'offline';

export interface PulseData {
    rev: number;
    at?: number;
    orders?: number;
}

type Listener = (pulse: PulseData) => void;

const VISIBLE_MS = 2500;
const HIDDEN_MS = 15000;

let status: RealtimeStatus = 'connecting';
let lastRev: number | null = null;
let timer: ReturnType<typeof setTimeout> | null = null;
let useRest = false;
let failures = 0;
let running = false;
const changeListeners = new Set<Listener>();
const statusListeners = new Set<(s: RealtimeStatus) => void>();
const reconnectListeners = new Set<() => void>();

function setStatus(next: RealtimeStatus) {
    if (next === status) return;
    const wasOffline = status === 'offline';
    status = next;
    statusListeners.forEach((fn) => fn(next));
    if (next === 'connected' && wasOffline) reconnectListeners.forEach((fn) => fn());
}

async function readPulse(): Promise<PulseData | null> {
    const cfg = boot().pulse;
    if (!useRest && cfg.url) {
        try {
            const res = await fetch(`${cfg.url}?t=${Date.now()}`, { cache: 'no-store', credentials: 'omit' });
            if (res.ok) return (await res.json()) as PulseData;
            if (res.status === 404 || res.status === 403) useRest = true;
        } catch {
            /* sem rede: tenta a REST abaixo */
        }
    }
    try {
        const res = await restFetch(cfg.rest || 'pulse', { method: 'GET', cache: 'no-store' });
        if (res.ok) return (await res.json()) as PulseData;
    } catch {
        /* offline */
    }
    return null;
}

async function tick() {
    timer = null;
    if (!running) return;
    const pulse = await readPulse();

    if (pulse && typeof pulse.rev === 'number') {
        failures = 0;
        setStatus('connected');
        if (lastRev !== null && pulse.rev !== lastRev) {
            changeListeners.forEach((fn) => fn(pulse));
        }
        lastRev = pulse.rev;
    } else {
        failures++;
        if (failures >= 2) setStatus('offline');
    }

    schedule();
}

function schedule() {
    if (!running || timer) return;
    const delay = document.visibilityState === 'visible' ? VISIBLE_MS : HIDDEN_MS;
    timer = setTimeout(tick, failures > 3 ? Math.min(delay * failures, 30000) : delay);
}

function ensureRunning() {
    if (running) return;
    running = true;
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && running) {
            if (timer) clearTimeout(timer);
            timer = null;
            tick();
        }
    });
    window.addEventListener('online', () => {
        if (timer) clearTimeout(timer);
        timer = null;
        tick();
    });
    tick();
}

/** Assina as mudanças da loja (pedido novo, etapa, pagamento). */
export function onStoreChange(fn: Listener): () => void {
    ensureRunning();
    changeListeners.add(fn);
    return () => changeListeners.delete(fn);
}

/** Força uma conferência agora (ex.: logo depois de mudar um pedido). */
export function pokePulse() {
    if (!running) return;
    if (timer) clearTimeout(timer);
    timer = null;
    setTimeout(tick, 400);
}

export function useRealtimeStatus(): RealtimeStatus {
    const [s, setS] = useState<RealtimeStatus>(status);
    useEffect(() => {
        ensureRunning();
        setS(status);
        statusListeners.add(setS);
        return () => {
            statusListeners.delete(setS);
        };
    }, []);
    return s;
}

/** Chama `cb` quando a conexão volta depois de cair. */
export function useOnReconnect(cb: () => void) {
    const ref = useRef(cb);
    ref.current = cb;
    useEffect(() => {
        const fn = () => ref.current();
        reconnectListeners.add(fn);
        return () => {
            reconnectListeners.delete(fn);
        };
    }, []);
}

/**
 * Chama `onChange` quando um pedido da loja é criado ou muda, e quando a
 * conexão volta. Rajadas viram uma chamada só (no máximo uma a cada
 * `delayMs`). Com o app em segundo plano, guarda para quando ele voltar.
 *
 * O primeiro parâmetro existe para manter a assinatura do SaaS (id da loja).
 */
export function useStoreEvents(_tenantId: string | number | null | undefined, onChange: () => void, delayMs = 600) {
    const ref = useRef(onChange);
    ref.current = onChange;

    useEffect(() => {
        let t: ReturnType<typeof setTimeout> | undefined;
        let stale = false;
        const run = () => {
            t = undefined;
            if (document.visibilityState !== 'visible') {
                stale = true;
                return;
            }
            ref.current();
        };
        const scheduleRun = () => {
            if (!t) t = setTimeout(run, delayMs);
        };
        const onVisible = () => {
            if (document.visibilityState === 'visible' && stale) {
                stale = false;
                ref.current();
            }
        };
        const off = onStoreChange(scheduleRun);
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            clearTimeout(t);
            off();
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [delayMs]);

    useOnReconnect(() => ref.current());
}

export const STORE_ORDER_EVENTS = ['order.created', 'order.status_changed', 'order.payment_status_changed', 'order.updated'] as const;
