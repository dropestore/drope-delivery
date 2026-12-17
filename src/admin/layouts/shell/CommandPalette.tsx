import { useEffect, useMemo, useRef, useState, type ElementType } from 'react';
import { router } from '@inertiajs/react';
import { Dialog as DialogPrimitive } from '@base-ui/react/dialog';
import { ArrowRight, CornerDownLeft, ExternalLink, LayoutPanelLeft, LogOut, Moon, Search, Sun, UserRound } from 'lucide-react';
import { openWpProfile, wpAdminUrl, wpLogout } from '@/lib/wp';
import { Kbd } from '@/components/ui/kbd';
import { cn, normalizeForSearch } from '@/lib/utils';
import { useTheme } from '@/lib/theme';
import type { NavGroup } from './nav';

interface Entry {
    id: string;
    label: string;
    description?: string;
    group: string;
    icon: ElementType;
    keywords?: string;
    run: () => void;
    external?: boolean;
}

/**
 * Busca rápida (Ctrl+K / ⌘K): navega para qualquer tela ou executa ações,
 * entendendo sinônimos ("taxa de entrega" → Configurações da loja).
 */
export function CommandPalette({
    open,
    onOpenChange,
    groups,
    storeUrl,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    groups: NavGroup[];
    storeUrl?: string | null;
}) {
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(0);
    const listRef = useRef<HTMLDivElement>(null);
    const { theme, setTheme } = useTheme();

    const entries = useMemo<Entry[]>(() => {
        const nav: Entry[] = groups.flatMap((g) =>
            g.items.map((it) => ({
                id: it.href,
                label: it.label,
                description: it.description,
                group: g.label,
                icon: it.icon,
                keywords: it.keywords,
                run: () => (it.external ? (window.location.href = it.href) : router.visit(it.href)),
            })),
        );
        const actions: Entry[] = [];
        if (storeUrl) {
            actions.push({
                id: 'open-store',
                label: 'Abrir minha loja',
                description: 'Ver a loja como o cliente vê',
                group: 'Ações',
                icon: ExternalLink,
                keywords: 'cardápio online site link vitrine',
                external: true,
                run: () => window.open(storeUrl, '_blank', 'noopener'),
            });
        }
        actions.push(
            {
                id: 'theme',
                label: theme === 'dark' ? 'Usar tema claro' : 'Usar tema escuro',
                group: 'Ações',
                icon: theme === 'dark' ? Sun : Moon,
                keywords: 'tema escuro claro dark light modo noturno',
                run: () => setTheme(theme === 'dark' ? 'light' : 'dark'),
            },
            { id: 'profile', label: 'Meu perfil', description: 'Nome, e-mail e senha (conta do WordPress)', group: 'Ações', icon: UserRound, keywords: 'perfil senha conta 2fa', run: openWpProfile },
            { id: 'wp-admin', label: 'Painel do WordPress', description: 'Voltar ao wp-admin', group: 'Ações', icon: LayoutPanelLeft, keywords: 'wordpress wp admin painel plugins temas', external: true, run: () => (window.location.href = wpAdminUrl()) },
            { id: 'logout', label: 'Sair', group: 'Ações', icon: LogOut, keywords: 'sair logout desconectar', run: wpLogout },
        );
        return [...nav, ...actions];
    }, [groups, storeUrl, theme, setTheme]);

    const results = useMemo(() => {
        const q = normalizeForSearch(query.trim());
        if (!q) return entries;
        const terms = q.split(/\s+/);
        return entries
            .map((e) => {
                const hay = normalizeForSearch(`${e.label} ${e.description ?? ''} ${e.keywords ?? ''} ${e.group}`);
                const label = normalizeForSearch(e.label);
                if (!terms.every((t) => hay.includes(t))) return null;
                const score = (label.startsWith(q) ? 3 : 0) + (label.includes(q) ? 2 : 0) + (hay.includes(q) ? 1 : 0);
                return { e, score };
            })
            .filter((x): x is { e: Entry; score: number } => x !== null)
            .sort((a, b) => b.score - a.score)
            .map((x) => x.e);
    }, [entries, query]);

    useEffect(() => {
        setIndex(0);
    }, [query]);
    useEffect(() => {
        if (open) setQuery('');
    }, [open]);

    useEffect(() => {
        const el = listRef.current?.querySelector<HTMLElement>(`[data-index="${index}"]`);
        el?.scrollIntoView({ block: 'nearest' });
    }, [index]);

    function choose(e: Entry | undefined) {
        if (!e) return;
        onOpenChange(false);
        // pequeno atraso para o fechamento do diálogo não "brigar" com a navegação
        setTimeout(() => e.run(), 60);
    }

    function onKeyDown(ev: React.KeyboardEvent) {
        if (ev.key === 'ArrowDown') {
            ev.preventDefault();
            setIndex((i) => Math.min(results.length - 1, i + 1));
        } else if (ev.key === 'ArrowUp') {
            ev.preventDefault();
            setIndex((i) => Math.max(0, i - 1));
        } else if (ev.key === 'Enter') {
            ev.preventDefault();
            choose(results[index]);
        }
    }

    // Agrupa mantendo a ordem dos resultados
    const grouped = useMemo(() => {
        const map = new Map<string, { e: Entry; i: number }[]>();
        results.forEach((e, i) => {
            if (!map.has(e.group)) map.set(e.group, []);
            map.get(e.group)!.push({ e, i });
        });
        return [...map.entries()];
    }, [results]);

    return (
        <DialogPrimitive.Root open={open} onOpenChange={onOpenChange}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Backdrop className="fixed inset-0 z-[80] bg-black/45 backdrop-blur-sm transition-opacity duration-200 data-ending-style:opacity-0 data-starting-style:opacity-0" />
                <DialogPrimitive.Popup
                    className="fixed top-[12vh] left-1/2 z-[81] flex max-h-[70vh] w-[min(640px,calc(100vw-1.5rem))] -translate-x-1/2 flex-col overflow-hidden rounded-3xl border border-border bg-popover text-popover-foreground shadow-float outline-none transition-[opacity,transform] duration-200 data-ending-style:scale-[0.97] data-ending-style:opacity-0 data-starting-style:scale-[0.97] data-starting-style:opacity-0"
                    onKeyDown={onKeyDown}
                >
                    <DialogPrimitive.Title className="sr-only">Buscar no painel</DialogPrimitive.Title>
                    <div className="flex items-center gap-3 border-b border-border px-5">
                        <Search className="size-5 shrink-0 text-muted-foreground" />
                        <input
                            autoFocus
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="O que você quer fazer? Ex.: cupom, horário, taxa de entrega…"
                            className="h-16 w-full bg-transparent text-base text-foreground outline-none placeholder:text-muted-foreground"
                            aria-label="Buscar"
                        />
                        <Kbd>Esc</Kbd>
                    </div>
                    <div ref={listRef} className="flex-1 overflow-y-auto p-2">
                        {results.length === 0 && (
                            <div className="px-4 py-12 text-center">
                                <p className="font-semibold text-foreground">Nada encontrado</p>
                                <p className="mt-1 text-sm text-muted-foreground">Tente outra palavra, como "pedidos", "produtos" ou "horário".</p>
                            </div>
                        )}
                        {grouped.map(([group, items]) => (
                            <div key={group} className="mb-1.5">
                                <p className="px-3 pt-2 pb-1.5 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">{group}</p>
                                {items.map(({ e, i }) => {
                                    const Icon = e.icon;
                                    const active = i === index;
                                    return (
                                        <button
                                            key={e.id}
                                            type="button"
                                            data-index={i}
                                            onMouseMove={() => setIndex(i)}
                                            onClick={() => choose(e)}
                                            className={cn(
                                                'flex w-full items-center gap-3 rounded-2xl px-3 py-2.5 text-left transition-colors',
                                                active ? 'bg-muted' : 'hover:bg-muted/60',
                                            )}
                                        >
                                            <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-xl border border-border bg-card transition-colors', active && 'border-transparent bg-brand text-brand-foreground')}>
                                                <Icon className="size-4" />
                                            </span>
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-sm font-semibold text-foreground">{e.label}</span>
                                                {e.description && <span className="block truncate text-xs text-muted-foreground">{e.description}</span>}
                                            </span>
                                            {active ? (
                                                <CornerDownLeft className="size-4 shrink-0 text-muted-foreground" />
                                            ) : e.external ? (
                                                <ExternalLink className="size-3.5 shrink-0 text-muted-foreground/60" />
                                            ) : (
                                                <ArrowRight className="size-3.5 shrink-0 text-muted-foreground/40" />
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        ))}
                    </div>
                    <div className="flex items-center gap-4 border-t border-border bg-subtle px-5 py-2.5 text-[11px] text-muted-foreground">
                        <span className="flex items-center gap-1.5"><Kbd>↑</Kbd><Kbd>↓</Kbd> navegar</span>
                        <span className="flex items-center gap-1.5"><Kbd>Enter</Kbd> abrir</span>
                    </div>
                </DialogPrimitive.Popup>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}
