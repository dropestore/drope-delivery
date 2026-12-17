/**
 * Pedaço de tela de um recurso pago, dentro de uma tela do plugin grátis.
 *
 *   <LockedFeature module="scheduling" title="Pedidos agendados" description="..." />
 *
 * Com o recurso liberado (PRO/addon ativo e licenciado), quem preenche o
 * espaço é a extensão, pelo <Slot>. Sem ele, aparece um cartão discreto com
 * cadeado e o caminho para liberar.
 */
import { Link, usePage } from '@inertiajs/react';
import { Crown, Lock, Puzzle } from 'lucide-react';
import type { ReactNode } from 'react';
import { Slot, useSlotFilled } from '@/app/slots';
import { cn } from '@/lib/utils';

interface Props {
    /** Chave do recurso (Modules do PHP): 'scheduling', 'pixels', 'kds'... */
    module: string;
    title: string;
    description?: string;
    /** 'pro' (padrão) ou 'addon'. */
    product?: 'pro' | 'addon';
    /** Slot que a extensão preenche quando o recurso está liberado (padrão: "locked.<module>"). */
    slot?: string;
    /** Props passadas ao slot. */
    slotProps?: Record<string, unknown>;
    className?: string;
    /** Versão compacta (uma linha). */
    compact?: boolean;
    children?: ReactNode;
}

export function useModuleActive(module: string): boolean {
    const { modules } = usePage<{ modules?: Record<string, boolean> }>().props;
    return !!modules?.[module];
}

export function LockedFeature({ module, title, description, product = 'pro', slot, slotProps, className, compact, children }: Props) {
    const active = useModuleActive(module);
    const slotName = slot ?? `locked.${module}`;
    const filled = useSlotFilled(slotName);

    if (active && filled) return <Slot name={slotName} {...(slotProps ?? {})} />;
    if (active) return <>{children ?? null}</>;

    const Icon = product === 'pro' ? Crown : Puzzle;

    return (
        <div
            className={cn(
                'relative flex gap-3 overflow-hidden rounded-2xl border border-dashed border-border bg-subtle/60',
                compact ? 'items-center px-3.5 py-2.5' : 'items-start p-4',
                className,
            )}
        >
            <span className={cn('flex shrink-0 items-center justify-center rounded-xl bg-brand/10 text-brand', compact ? 'size-8' : 'size-10')}>
                <Lock className={compact ? 'size-4' : 'size-[18px]'} />
            </span>
            <div className="min-w-0 flex-1">
                <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-foreground">
                    {title}
                    <span className="inline-flex items-center gap-1 rounded-full bg-brand px-1.5 py-0.5 text-[10px] font-bold tracking-wide text-brand-foreground uppercase">
                        <Icon className="size-3" />
                        {product === 'pro' ? 'PRO' : 'Extensão'}
                    </span>
                </p>
                {!compact && description && <p className="mt-1 text-sm text-muted-foreground">{description}</p>}
            </div>
            <Link
                href={`/dashboard/extensoes?recurso=${encodeURIComponent(module)}`}
                className={cn(
                    'shrink-0 rounded-lg bg-foreground px-3 text-xs font-semibold text-background transition-opacity hover:opacity-90',
                    compact ? 'py-1.5' : 'mt-0.5 py-2',
                )}
            >
                Liberar
            </Link>
        </div>
    );
}
