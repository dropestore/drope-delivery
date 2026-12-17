import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * Barra flutuante de ações para formulários longos (Salvar / Descartar).
 * Fica presa ao rodapé da tela enquanto o usuário rola a página.
 */
export function StickyActions({
    children,
    message,
    show = true,
    className,
}: {
    children: ReactNode;
    /** Texto à esquerda (ex.: "Você tem alterações não salvas"). */
    message?: ReactNode;
    show?: boolean;
    className?: string;
}) {
    if (!show) return null;
    return (
        <div className={cn('pointer-events-none sticky bottom-24 z-30 mt-6 lg:bottom-5', className)}>
            <div className="pointer-events-auto mx-auto flex max-w-3xl animate-slide-in-up items-center justify-between gap-3 rounded-2xl border border-border bg-popover/90 p-2 pl-4 text-popover-foreground shadow-float backdrop-blur-xl">
                <p className="min-w-0 truncate text-sm text-muted-foreground">{message ?? 'Lembre de salvar suas alterações.'}</p>
                <div className="flex shrink-0 items-center gap-2">{children}</div>
            </div>
        </div>
    );
}
