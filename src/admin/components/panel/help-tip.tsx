import type { ReactNode } from 'react';
import { CircleHelp } from 'lucide-react';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';

/** Ícone "?" que explica um termo em linguagem simples. */
export function HelpTip({ children, className }: { children: ReactNode; className?: string }) {
    return (
        <Tooltip>
            <TooltipTrigger
                render={<button type="button" aria-label="Ajuda" className={cn('inline-flex text-muted-foreground/70 transition-colors hover:text-foreground', className)} />}
            >
                <CircleHelp className="size-3.5" />
            </TooltipTrigger>
            <TooltipContent className="max-w-64 leading-relaxed">{children}</TooltipContent>
        </Tooltip>
    );
}
