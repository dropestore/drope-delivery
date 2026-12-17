import type { ElementType, ReactNode } from 'react';
import { cn } from '@/lib/utils';

interface Props {
    title?: ReactNode;
    description?: ReactNode;
    icon?: ElementType;
    /** Ação no canto superior direito (link "Ver tudo", filtro, botão). */
    action?: ReactNode;
    children: ReactNode;
    className?: string;
    contentClassName?: string;
    /** Remove o padding interno do conteúdo (tabelas/listas encostadas na borda). */
    flush?: boolean;
    style?: React.CSSProperties;
}

/**
 * Cartão de seção: o bloco básico de conteúdo de todas as páginas.
 * Visual plano: fundo do cartão + borda fina, sem sombra. A prop `icon` é aceita por compatibilidade,
 * mas não é desenhada — títulos claros dispensam ícones decorativos.
 */
export function Section({ title, description, action, children, className, contentClassName, flush, style }: Props) {
    const hasHeader = title || description || action;
    return (
        <section style={style} className={cn('flex flex-col rounded-2xl border border-border bg-card text-card-foreground', className)}>
            {hasHeader && (
                <header className="flex items-start justify-between gap-3 px-5 pt-5 pb-1">
                    <div className="min-w-0">
                        {title && <h2 className="text-[0.95rem] font-semibold tracking-tight text-foreground">{title}</h2>}
                        {description && <p className="mt-0.5 text-[0.8rem] leading-relaxed text-muted-foreground">{description}</p>}
                    </div>
                    {action && <div className="shrink-0">{action}</div>}
                </header>
            )}
            <div className={cn(flush ? 'pt-3' : 'p-5', hasHeader && !flush && 'pt-4', 'flex-1', contentClassName)}>{children}</div>
        </section>
    );
}
