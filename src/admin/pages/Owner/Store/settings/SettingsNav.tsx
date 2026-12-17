import { useEffect, useRef } from 'react';
import { cn } from '@/lib/utils';
import type { SectionDef, SectionId } from './sections';

export interface SectionStatus {
    dirty: boolean;
    error: boolean;
    /** Seção de um recurso pago ainda não liberado. */
    locked?: boolean;
}

function ProChip({ onInk }: { onInk?: boolean }) {
    return (
        <span
            className={cn(
                'shrink-0 rounded-full px-1.5 py-px text-[9px] font-bold tracking-wide uppercase',
                onInk ? 'bg-primary-foreground/15 text-primary-foreground' : 'bg-brand-soft text-brand-text',
            )}
        >
            PRO
        </span>
    );
}

function StatusDot({ status, onInk }: { status?: SectionStatus; onInk?: boolean }) {
    if (!status?.error && !status?.dirty) return null;
    return (
        <span className="flex shrink-0 items-center">
            <span
                aria-hidden
                className={cn('size-2 rounded-full', status.error ? 'bg-danger' : 'bg-brand', onInk ? 'ring-2 ring-primary' : 'ring-2 ring-card')}
            />
            <span className="sr-only">{status.error ? '(tem campos com erro)' : '(alterações não salvas)'}</span>
        </span>
    );
}

/** Menu lateral (computador): seções agrupadas, com ícone e explicação curta. */
export function SettingsNavDesktop({
    sections,
    active,
    onSelect,
    status,
}: {
    sections: SectionDef[];
    active: SectionId;
    onSelect: (id: SectionId) => void;
    status: Partial<Record<SectionId, SectionStatus>>;
}) {
    const groups = sections.reduce<{ name: string; items: SectionDef[] }[]>((acc, s) => {
        const g = acc.find((x) => x.name === s.group);
        if (g) g.items.push(s);
        else acc.push({ name: s.group, items: [s] });
        return acc;
    }, []);

    return (
        <nav aria-label="Assuntos das configurações" className="rounded-2xl border border-border bg-card p-2 shadow-card">
            {groups.map((g, gi) => (
                <div key={g.name} className={cn(gi > 0 && 'mt-1 border-t border-border/70 pt-1')}>
                    <p className="px-3 pt-2.5 pb-1.5 text-[11px] font-semibold tracking-wider text-muted-foreground/80 uppercase">{g.name}</p>
                    <ul className="space-y-0.5">
                        {g.items.map((s) => {
                            const Icon = s.icon;
                            const isActive = s.id === active;
                            return (
                                <li key={s.id}>
                                    <button
                                        type="button"
                                        onClick={() => onSelect(s.id)}
                                        aria-current={isActive ? 'true' : undefined}
                                        className={cn(
                                            'group flex w-full items-center gap-3 rounded-xl px-2.5 py-2 text-left transition-[background-color,color,box-shadow] duration-200 outline-none focus-visible:ring-3 focus-visible:ring-ring',
                                            isActive ? 'bg-primary text-primary-foreground shadow-card' : 'text-foreground hover:bg-muted',
                                        )}
                                    >
                                        <span
                                            className={cn(
                                                'flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors duration-200',
                                                isActive
                                                    ? 'bg-primary-foreground/12 text-primary-foreground'
                                                    : 'bg-muted text-muted-foreground group-hover:bg-card group-hover:text-foreground',
                                            )}
                                        >
                                            <Icon className="size-4" />
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-sm font-semibold">{s.label}</span>
                                            <span
                                                className={cn(
                                                    'block truncate text-xs',
                                                    isActive ? 'text-primary-foreground/65' : 'text-muted-foreground',
                                                )}
                                            >
                                                {s.hint}
                                            </span>
                                        </span>
                                        {status[s.id]?.locked && <ProChip onInk={isActive} />}
                                        <StatusDot status={status[s.id]} onInk={isActive} />
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            ))}
        </nav>
    );
}

/** Abas em pílula (celular/tablet): rolam na horizontal e ficam presas no topo. */
export function SettingsNavMobile({
    sections,
    active,
    onSelect,
    status,
}: {
    sections: SectionDef[];
    active: SectionId;
    onSelect: (id: SectionId) => void;
    status: Partial<Record<SectionId, SectionStatus>>;
}) {
    const scroller = useRef<HTMLDivElement>(null);

    // Mantém a aba ativa visível (centralizada) ao trocar de seção.
    useEffect(() => {
        const el = scroller.current?.querySelector<HTMLElement>(`[data-section="${active}"]`);
        const box = scroller.current;
        if (!el || !box) return;
        const left = el.offsetLeft - box.clientWidth / 2 + el.clientWidth / 2;
        box.scrollTo({ left: Math.max(0, left), behavior: 'smooth' });
    }, [active]);

    return (
        <div className="sticky top-16 z-10 -mx-4 mb-5 border-b border-border/60 bg-background/85 py-2.5 backdrop-blur-xl sm:-mx-6 lg:hidden">
            <nav aria-label="Assuntos das configurações">
                <div ref={scroller} className="fade-x flex gap-2 overflow-x-auto scrollbar-hide px-4 sm:px-6">
                    {sections.map((s) => {
                        const Icon = s.icon;
                        const isActive = s.id === active;
                        const st = status[s.id];
                        return (
                            <button
                                key={s.id}
                                type="button"
                                data-section={s.id}
                                onClick={() => onSelect(s.id)}
                                aria-current={isActive ? 'true' : undefined}
                                className={cn(
                                    'inline-flex h-9 shrink-0 items-center gap-1.5 rounded-full border px-3.5 text-sm font-semibold transition-[background-color,color,border-color] duration-200 outline-none focus-visible:ring-3 focus-visible:ring-ring',
                                    isActive
                                        ? 'border-transparent bg-primary text-primary-foreground shadow-card'
                                        : 'border-border bg-card text-muted-foreground hover:text-foreground',
                                )}
                            >
                                <Icon className="size-4" />
                                {s.short ?? s.label}
                                {st?.locked && <ProChip onInk={isActive} />}
                                <StatusDot status={st} onInk={isActive} />
                            </button>
                        );
                    })}
                </div>
            </nav>
        </div>
    );
}
