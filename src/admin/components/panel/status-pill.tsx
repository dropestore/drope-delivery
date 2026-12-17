import { cn } from '@/lib/utils';

/** Pílula de status com a cor definida pelo lojista (hex). Legível nos dois temas. */
export function StatusPill({ color, label, pulse, className }: { color?: string | null; label: string; pulse?: boolean; className?: string }) {
    const c = color || '#94a3b8';
    return (
        <span
            className={cn('inline-flex h-6 items-center gap-1.5 rounded-full px-2.5 text-xs font-semibold whitespace-nowrap', className)}
            style={{ backgroundColor: `color-mix(in oklab, ${c} 14%, transparent)`, color: `color-mix(in oklab, ${c} 75%, var(--foreground))` }}
        >
            <span className={cn('size-1.5 rounded-full', pulse && 'live-dot size-2')} style={{ backgroundColor: c, color: c }} />
            {label}
        </span>
    );
}
