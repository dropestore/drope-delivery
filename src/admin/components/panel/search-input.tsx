import { useEffect, useRef, useState, type ComponentProps } from 'react';
import { Search, X } from 'lucide-react';
import { cn } from '@/lib/utils';

/**
 * Campo de busca com ícone, botão de limpar e "debounce" opcional.
 * - Controlado: passe `value` + `onChange`.
 * - Com `onSearch` + `debounce`, dispara a busca só quando o usuário para de digitar.
 */
export function SearchInput({
    value,
    onChange,
    onSearch,
    debounce = 0,
    placeholder = 'Buscar…',
    className,
    inputClassName,
    ...props
}: Omit<ComponentProps<'input'>, 'value' | 'onChange'> & {
    value: string;
    onChange: (value: string) => void;
    onSearch?: (value: string) => void;
    debounce?: number;
    inputClassName?: string;
}) {
    const [internal, setInternal] = useState(value);
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    const first = useRef(true);

    useEffect(() => setInternal(value), [value]);

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        if (!onSearch) return;
        clearTimeout(timer.current);
        timer.current = setTimeout(() => onSearch(internal), debounce);
        return () => clearTimeout(timer.current);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [internal]);

    return (
        <div className={cn('relative w-full', className)}>
            <Search className="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
            <input
                type="search"
                value={internal}
                onChange={(e) => {
                    setInternal(e.target.value);
                    onChange(e.target.value);
                }}
                placeholder={placeholder}
                className={cn(
                    'h-10 w-full min-w-0 rounded-xl border border-input bg-card pr-9 pl-10 text-sm text-foreground shadow-xs transition-[border-color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-brand focus-visible:ring-3 focus-visible:ring-brand/20 [&::-webkit-search-cancel-button]:hidden',
                    inputClassName,
                )}
                {...props}
            />
            {internal && (
                <button
                    type="button"
                    aria-label="Limpar busca"
                    onClick={() => {
                        setInternal('');
                        onChange('');
                    }}
                    className="absolute top-1/2 right-2 flex size-6 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                >
                    <X className="size-3.5" />
                </button>
            )}
        </div>
    );
}
