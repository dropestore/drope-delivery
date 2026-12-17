import * as React from 'react';
import { brPhoneDigits } from '@/lib/phone';
import { cn } from '@/lib/utils';

/**
 * Telefone do Brasil com máscara "(82) 99999-9999".
 *
 * Mesma API do campo do SaaS: `value` e `onChange` trabalham com o número
 * completo (+55DDDNÚMERO). Sem biblioteca externa: leve e sem CSS extra.
 */
interface PhoneInputProps {
    value?: string;
    onChange?: (value: string) => void;
    placeholder?: string;
    className?: string;
    disabled?: boolean;
    required?: boolean;
    name?: string;
    id?: string;
    autoFocus?: boolean;
}

export function maskBrPhone(digits: string): string {
    if (!digits) return '';
    let out = '(' + digits.slice(0, 2);
    if (digits.length > 2) out += ') ' + (digits.length === 10 ? digits.slice(2, 6) : digits.slice(2, 7));
    if (digits.length > 6 && digits.length === 10) out += '-' + digits.slice(6, 10);
    else if (digits.length > 7) out += '-' + digits.slice(7, 11);
    return out;
}

/** "+5582999999999" | "82999999999" → "82999999999". */
function toLocal(value: string): string {
    return brPhoneDigits(value || '');
}

export function PhoneInput({ value = '', onChange, placeholder = '(82) 99999-9999', className, disabled, required, name, id, autoFocus }: PhoneInputProps) {
    const [text, setText] = React.useState(() => maskBrPhone(toLocal(value)));
    const last = React.useRef(value);

    // Valor mudou por fora (ex.: escolheu um cliente): atualiza o campo.
    React.useEffect(() => {
        if (value === last.current) return;
        last.current = value;
        setText(maskBrPhone(toLocal(value)));
    }, [value]);

    function handle(e: React.ChangeEvent<HTMLInputElement>) {
        const digits = brPhoneDigits(e.target.value);
        setText(maskBrPhone(digits));
        const full = digits ? '+55' + digits : '';
        last.current = full;
        onChange?.(full);
    }

    return (
        <div className={cn('relative flex w-full items-center', className)}>
            <span className="pointer-events-none absolute left-3 flex items-center gap-1.5 text-sm text-muted-foreground select-none" aria-hidden>
                <span className="text-base leading-none">🇧🇷</span>
                <span>+55</span>
            </span>
            <input
                id={id}
                name={name}
                type="tel"
                inputMode="tel"
                autoComplete="tel-national"
                value={text}
                onChange={handle}
                placeholder={placeholder}
                disabled={disabled}
                required={required}
                autoFocus={autoFocus}
                className={cn(
                    'h-9 w-full min-w-0 rounded-lg border border-input bg-transparent pr-3 pl-[4.6rem] text-base shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground',
                    'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm dark:bg-input/30',
                )}
            />
        </div>
    );
}

export default PhoneInput;
