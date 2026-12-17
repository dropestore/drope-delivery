import type { ElementType, ReactNode } from 'react';
import { cn } from '@/lib/utils';

/** Estado vazio amigável: diz o que é, por que está vazio e o que fazer. */
export function EmptyState({
    icon: Icon,
    title,
    description,
    action,
    className,
    compact,
}: {
    icon?: ElementType;
    title: ReactNode;
    description?: ReactNode;
    action?: ReactNode;
    className?: string;
    compact?: boolean;
}) {
    return (
        <div className={cn('flex flex-col items-center justify-center text-center animate-fade-in', compact ? 'gap-2 px-4 py-8' : 'gap-3 px-6 py-14', className)}>
            {Icon && (
                <div className="relative mb-1">
                    <div className={cn('relative flex items-center justify-center rounded-full bg-muted text-muted-foreground', compact ? 'size-11' : 'size-14')}>
                        <Icon className={compact ? 'size-5' : 'size-6'} strokeWidth={1.75} />
                    </div>
                </div>
            )}
            <p className={cn('font-semibold text-foreground', compact ? 'text-sm' : 'text-base')}>{title}</p>
            {description && <p className="max-w-sm text-sm leading-relaxed text-muted-foreground">{description}</p>}
            {action && <div className="mt-2">{action}</div>}
        </div>
    );
}
