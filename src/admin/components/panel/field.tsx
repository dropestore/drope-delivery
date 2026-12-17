import type { ReactNode } from 'react';
import { CircleAlert } from 'lucide-react';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { HelpTip } from './help-tip';

/** Campo de formulário: rótulo + dica + erro, sempre no mesmo padrão. */
export function Field({
    label,
    htmlFor,
    hint,
    help,
    error,
    required,
    optional,
    children,
    className,
}: {
    label?: ReactNode;
    htmlFor?: string;
    /** Texto de apoio abaixo do campo. */
    hint?: ReactNode;
    /** Explicação extra num "?" ao lado do rótulo. */
    help?: ReactNode;
    error?: string | null;
    required?: boolean;
    optional?: boolean;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('flex flex-col gap-2', className)}>
            {label && (
                <Label htmlFor={htmlFor}>
                    {label}
                    {required && <span className="text-danger">*</span>}
                    {optional && <span className="text-xs font-normal text-muted-foreground">(opcional)</span>}
                    {help && <HelpTip>{help}</HelpTip>}
                </Label>
            )}
            {children}
            {error ? (
                <p className="flex items-center gap-1.5 text-xs font-medium text-danger-text animate-fade-in">
                    <CircleAlert className="size-3.5 shrink-0" />
                    {error}
                </p>
            ) : hint ? (
                <p className="text-xs leading-relaxed text-muted-foreground">{hint}</p>
            ) : null}
        </div>
    );
}
