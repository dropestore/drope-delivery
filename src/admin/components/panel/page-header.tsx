import type { ElementType, ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { cn } from '@/lib/utils';

interface Props {
    title: ReactNode;
    /** Frase curta e simples explicando para que serve a página. */
    description?: ReactNode;
    icon?: ElementType;
    /** Botões de ação (lado direito; empilham no celular). */
    actions?: ReactNode;
    /** Link "voltar" exibido acima do título. */
    back?: { href: string; label?: string };
    /** Conteúdo extra abaixo da descrição (ex.: badges, abas). */
    children?: ReactNode;
    className?: string;
}

/** Cabeçalho padrão de toda página do painel. A prop `icon` é aceita por compatibilidade, mas não é desenhada. */
export function PageHeader({ title, description, actions, back, children, className }: Props) {
    return (
        <div className={cn('mb-6 flex flex-col gap-4 animate-fade-up sm:mb-8', className)}>
            {back && (
                <Link
                    href={back.href}
                    className="inline-flex w-fit items-center gap-1.5 rounded-lg text-sm font-medium text-muted-foreground transition-colors hover:text-foreground"
                >
                    <ArrowLeft className="size-4" />
                    {back.label ?? 'Voltar'}
                </Link>
            )}
            <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div className="min-w-0">
                    <h1 className="text-2xl font-semibold tracking-tight text-foreground sm:text-[1.7rem] sm:leading-tight">{title}</h1>
                    {description && <p className="mt-1 max-w-2xl text-sm leading-relaxed text-muted-foreground">{description}</p>}
                </div>
                {actions && <div className="flex shrink-0 flex-wrap items-center gap-2">{actions}</div>}
            </div>
            {children}
        </div>
    );
}
