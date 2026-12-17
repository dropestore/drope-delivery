/**
 * Tema do painel (claro / escuro / sistema).
 *
 * A classe `.dark` é aplicada no <html> ANTES do primeiro paint por um script
 * inline em app.blade.php / pdv.blade.php (evita o "flash" branco). Este
 * módulo mantém o estado em sincronia, reage à preferência do sistema e faz
 * a troca com uma revelação circular (View Transitions API) quando disponível.
 */
import { useSyncExternalStore } from 'react';

export type ThemePreference = 'light' | 'dark' | 'system';
export type ResolvedTheme = 'light' | 'dark';

const STORAGE_KEY = 'drope-theme';
const listeners = new Set<() => void>();

function readPreference(): ThemePreference {
    try {
        const v = localStorage.getItem(STORAGE_KEY);
        if (v === 'light' || v === 'dark' || v === 'system') return v;
    } catch {
        /* storage indisponível (modo privado) */
    }
    return 'system';
}

function systemPrefersDark(): boolean {
    return typeof window !== 'undefined' && window.matchMedia?.('(prefers-color-scheme: dark)').matches;
}

function resolve(pref: ThemePreference): ResolvedTheme {
    if (pref === 'system') return systemPrefersDark() ? 'dark' : 'light';
    return pref;
}

let preference: ThemePreference = typeof window !== 'undefined' ? readPreference() : 'system';

function applyToDocument(theme: ResolvedTheme) {
    const root = document.documentElement;
    root.classList.toggle('dark', theme === 'dark');
    root.style.colorScheme = theme;
    const meta = document.querySelector<HTMLMetaElement>('meta[name="theme-color"][data-dynamic]');
    if (meta) meta.content = theme === 'dark' ? '#110f0d' : '#f6f5f3';
}

function emit() {
    listeners.forEach((l) => l());
}

if (typeof window !== 'undefined') {
    applyToDocument(resolve(preference));
    window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener?.('change', () => {
        if (preference === 'system') {
            applyToDocument(resolve('system'));
            emit();
        }
    });
    // Mantém abas diferentes sincronizadas
    window.addEventListener('storage', (e) => {
        if (e.key === STORAGE_KEY) {
            preference = readPreference();
            applyToDocument(resolve(preference));
            emit();
        }
    });
}

export function getThemePreference(): ThemePreference {
    return preference;
}

export function getResolvedTheme(): ResolvedTheme {
    return resolve(preference);
}

/**
 * Troca o tema. Se `origin` for informado (coordenadas do clique), anima com
 * um círculo que se expande a partir do botão.
 */
export function setThemePreference(next: ThemePreference, origin?: { x: number; y: number }) {
    const prevResolved = resolve(preference);
    preference = next;
    try {
        localStorage.setItem(STORAGE_KEY, next);
    } catch {
        /* ignore */
    }
    const nextResolved = resolve(next);

    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    const doc = document as Document & { startViewTransition?: (cb: () => void) => { ready: Promise<void>; finished: Promise<void> } };

    if (prevResolved === nextResolved || !doc.startViewTransition || reduceMotion || !origin) {
        applyToDocument(nextResolved);
        emit();
        return;
    }

    const root = document.documentElement;
    root.classList.add('theme-transition');
    const transition = doc.startViewTransition(() => {
        applyToDocument(nextResolved);
    });
    transition.ready
        .then(() => {
            const radius = Math.hypot(
                Math.max(origin.x, window.innerWidth - origin.x),
                Math.max(origin.y, window.innerHeight - origin.y),
            );
            root.animate(
                { clipPath: [`circle(0px at ${origin.x}px ${origin.y}px)`, `circle(${radius}px at ${origin.x}px ${origin.y}px)`] },
                { duration: 520, easing: 'cubic-bezier(0.16, 1, 0.3, 1)', pseudoElement: '::view-transition-new(root)' },
            );
        })
        .catch(() => {});
    transition.finished.finally(() => root.classList.remove('theme-transition'));
    emit();
}

function subscribe(cb: () => void) {
    listeners.add(cb);
    return () => listeners.delete(cb);
}

export function useTheme() {
    const pref = useSyncExternalStore(subscribe, getThemePreference, () => 'system' as ThemePreference);
    const resolved = useSyncExternalStore(subscribe, getResolvedTheme, () => 'light' as ResolvedTheme);
    return { preference: pref, theme: resolved, setTheme: setThemePreference };
}
