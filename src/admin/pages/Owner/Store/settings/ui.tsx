import { useEffect, useRef, useState, type ChangeEvent, type ComponentProps, type CSSProperties, type ElementType, type ReactNode } from 'react';
import { Check, Copy, ImagePlus, Info, Trash2, Upload } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { toneChip, type Tone } from '@/components/panel';
import { cn } from '@/lib/utils';

// ─── Cabeçalho de cada seção ────────────────────────────────────────────────

export function SectionIntro({
    icon: Icon,
    title,
    description,
    action,
}: {
    icon: ElementType;
    title: ReactNode;
    description: ReactNode;
    action?: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div className="flex min-w-0 items-start gap-3.5">
                <span className="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-brand-soft text-brand-text">
                    <Icon className="size-5" />
                </span>
                <div className="min-w-0">
                    <h2 className="text-lg font-semibold tracking-tight text-foreground">{title}</h2>
                    <p className="mt-0.5 max-w-2xl text-sm leading-relaxed text-muted-foreground">{description}</p>
                </div>
            </div>
            {action && <div className="shrink-0">{action}</div>}
        </div>
    );
}

// ─── Liga/desliga com explicação ─────────────────────────────────────────────

export function SettingSwitch({
    id,
    title,
    description,
    checked,
    onCheckedChange,
    icon: Icon,
    disabled,
    className,
    children,
}: {
    id: string;
    title: ReactNode;
    description?: ReactNode;
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
    icon?: ElementType;
    disabled?: boolean;
    className?: string;
    /** Conteúdo extra abaixo (ex.: campos que só valem quando ligado). */
    children?: ReactNode;
}) {
    return (
        <div
            className={cn(
                'rounded-xl border p-4 transition-colors duration-200',
                checked ? 'border-brand/25 bg-brand-soft/35' : 'border-border bg-card hover:border-foreground/15',
                className,
            )}
        >
            <label htmlFor={id} className={cn('flex items-start gap-3', disabled ? 'cursor-not-allowed opacity-60' : 'cursor-pointer')}>
                {Icon && (
                    <span
                        className={cn(
                            'flex size-9 shrink-0 items-center justify-center rounded-xl transition-colors duration-200',
                            checked ? 'bg-brand text-brand-foreground' : 'bg-muted text-muted-foreground',
                        )}
                    >
                        <Icon className="size-4" />
                    </span>
                )}
                <span className="min-w-0 flex-1">
                    <span className="block text-sm font-semibold text-foreground">{title}</span>
                    {description && <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">{description}</span>}
                </span>
                <Switch id={id} checked={checked} onCheckedChange={(v) => onCheckedChange(v)} disabled={disabled} className="mt-0.5" />
            </label>
            {children}
        </div>
    );
}

// ─── Cartão de escolha (radio / checkbox) ───────────────────────────────────

export function ChoiceCard({
    type = 'radio',
    name,
    value,
    checked,
    onChange,
    icon: Icon,
    title,
    description,
    preview,
    className,
}: {
    type?: 'radio' | 'checkbox';
    name: string;
    value: string;
    checked: boolean;
    onChange: () => void;
    icon?: ElementType;
    title: ReactNode;
    description?: ReactNode;
    /** Ilustração opcional acima do texto. */
    preview?: ReactNode;
    className?: string;
}) {
    return (
        <label
            className={cn(
                'group relative flex cursor-pointer flex-col gap-3 rounded-2xl border bg-card p-4 text-left shadow-card transition-[border-color,box-shadow,transform] duration-200 hover:-translate-y-px hover:shadow-elevated has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-brand/20',
                checked ? 'border-brand ring-1 ring-brand' : 'border-border hover:border-foreground/20',
                className,
            )}
        >
            <input type={type} name={name} value={value} checked={checked} onChange={onChange} className="sr-only" />
            <span
                aria-hidden
                className={cn(
                    'absolute top-3.5 right-3.5 flex size-5 items-center justify-center border-2 transition-colors duration-200',
                    type === 'radio' ? 'rounded-full' : 'rounded-md',
                    checked ? 'border-brand bg-brand text-brand-foreground' : 'border-input bg-card',
                )}
            >
                {checked && <Check className="size-3 animate-pop" strokeWidth={3} />}
            </span>
            {preview}
            <span className="flex items-start gap-3 pr-7">
                {Icon && (
                    <span
                        className={cn(
                            'flex size-9 shrink-0 items-center justify-center rounded-xl transition-colors duration-200',
                            checked ? 'bg-brand-soft text-brand-text' : 'bg-muted text-muted-foreground',
                        )}
                    >
                        <Icon className="size-[1.125rem]" />
                    </span>
                )}
                <span className="min-w-0">
                    <span className="block text-sm font-semibold text-foreground">{title}</span>
                    {description && <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">{description}</span>}
                </span>
            </span>
        </label>
    );
}

// ─── Campo com prefixo/sufixo (R$, %, min, km…) ─────────────────────────────

export function AffixInput({
    prefix,
    suffix,
    invalid,
    className,
    inputClassName,
    ...props
}: Omit<ComponentProps<'input'>, 'prefix'> & {
    prefix?: ReactNode;
    suffix?: ReactNode;
    invalid?: boolean;
    inputClassName?: string;
}) {
    return (
        <div
            className={cn(
                'flex h-10 w-full items-center rounded-xl border bg-card shadow-card transition-[border-color,box-shadow] has-[:disabled]:cursor-not-allowed has-[:disabled]:bg-muted has-[:disabled]:opacity-60',
                invalid
                    ? 'border-danger ring-4 ring-danger/15'
                    : 'border-input hover:border-foreground/20 focus-within:border-brand focus-within:ring-4 focus-within:ring-brand/15',
                className,
            )}
        >
            {prefix && <span className="shrink-0 pl-3.5 text-sm font-medium text-muted-foreground select-none">{prefix}</span>}
            <input
                aria-invalid={invalid || undefined}
                className={cn(
                    'tabular h-full w-full min-w-0 bg-transparent px-3.5 text-base text-foreground outline-none placeholder:text-muted-foreground/80 disabled:cursor-not-allowed md:text-sm',
                    prefix ? 'pl-2' : undefined,
                    suffix ? 'pr-2' : undefined,
                    inputClassName,
                )}
                {...props}
            />
            {suffix && <span className="shrink-0 pr-3.5 text-sm font-medium text-muted-foreground select-none">{suffix}</span>}
        </div>
    );
}

// ─── Valor com 2 casas (centavos / pontos-base) ─────────────────────────────

/** 1250 → "12,50" */
export function formatCents(value: number): string {
    return ((value || 0) / 100).toFixed(2).replace('.', ',');
}

/** "12,50" → 1250 (só dígitos; a vírgula é automática) */
export function parseCents(raw: string): number {
    const digits = raw.replace(/\D/g, '');
    return parseInt(digits || '0', 10);
}

/** Campo de valor: guarda inteiro (centavos) e mostra "0,00". Digite só números. */
export function CentsInput({
    value,
    onChange,
    ...props
}: Omit<ComponentProps<typeof AffixInput>, 'value' | 'onChange'> & { value: number; onChange: (value: number) => void }) {
    return (
        <AffixInput
            inputMode="numeric"
            autoComplete="off"
            placeholder="0,00"
            {...props}
            value={formatCents(value)}
            onChange={(e: ChangeEvent<HTMLInputElement>) => onChange(parseCents(e.target.value))}
        />
    );
}

/** "01310100" → "01310-100" */
export function maskCep(raw: string): string {
    let v = raw.replace(/\D/g, '').slice(0, 8);
    if (v.length > 5) v = v.slice(0, 5) + '-' + v.slice(5);
    return v;
}

// ─── Número inteiro com mínimo/máximo ───────────────────────────────────────

/**
 * Campo numérico que deixa apagar e redigitar à vontade. Ao sair do campo, se ficou vazio volta para
 * `fallback`; fora dos limites, ajusta para o mínimo/máximo.
 */
export function NumberInput({
    value,
    onChange,
    fallback,
    min,
    max,
    ...props
}: Omit<ComponentProps<typeof AffixInput>, 'value' | 'onChange' | 'min' | 'max' | 'type'> & {
    value: number;
    onChange: (value: number) => void;
    fallback: number;
    min?: number;
    max?: number;
}) {
    const [text, setText] = useState(() => String(value ?? ''));
    const focused = useRef(false);

    useEffect(() => {
        if (!focused.current) setText(String(value ?? ''));
    }, [value]);

    const clamp = (n: number) => Math.min(max ?? Infinity, Math.max(min ?? -Infinity, n));

    return (
        <AffixInput
            type="number"
            inputMode="numeric"
            min={min}
            max={max}
            {...props}
            value={text}
            onFocus={(e) => {
                focused.current = true;
                props.onFocus?.(e);
            }}
            onChange={(e: ChangeEvent<HTMLInputElement>) => {
                const raw = e.target.value;
                setText(raw);
                const n = parseInt(raw, 10);
                if (raw !== '' && !Number.isNaN(n)) onChange(n);
            }}
            onBlur={(e) => {
                focused.current = false;
                const n = parseInt(text, 10);
                const next = text === '' || Number.isNaN(n) ? fallback : clamp(n);
                if (next !== value) onChange(next);
                setText(String(next));
                props.onBlur?.(e);
            }}
        />
    );
}

// ─── Cor (paleta + código) ──────────────────────────────────────────────────

const HEX = /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i;

export function isHexColor(value: string | null | undefined): value is string {
    return !!value && HEX.test(value);
}

function toPickerValue(color: string): string {
    if (!isHexColor(color)) return '#000000';
    const c = color.toLowerCase();
    return c.length === 4 ? `#${c[1]}${c[1]}${c[2]}${c[2]}${c[3]}${c[3]}` : c;
}

export function ColorField({
    id,
    value,
    onChange,
    placeholder,
    invalid,
    label,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    invalid?: boolean;
    /** Usado no rótulo acessível da paleta. */
    label: string;
}) {
    const valid = isHexColor(value);
    // A cor vem do cadastro da loja (dado), por isso vai em style.
    const swatch: CSSProperties | undefined = valid ? { backgroundColor: value } : undefined;
    return (
        <div className="flex items-center gap-2">
            <label
                className={cn(
                    'relative size-10 shrink-0 cursor-pointer overflow-hidden rounded-xl border border-input shadow-card transition-shadow hover:shadow-elevated focus-within:ring-4 focus-within:ring-brand/20',
                    !valid && 'bg-dots-pattern bg-muted',
                )}
                style={swatch}
            >
                <span className="sr-only">Escolher {label} na paleta</span>
                <input
                    type="color"
                    value={toPickerValue(value)}
                    onChange={(e) => onChange(e.target.value)}
                    className="absolute inset-0 size-full cursor-pointer opacity-0"
                />
            </label>
            <Input
                id={id}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={placeholder}
                maxLength={7}
                spellCheck={false}
                autoComplete="off"
                aria-invalid={invalid || undefined}
                className="font-mono"
            />
        </div>
    );
}

// ─── Envio de imagem com prévia ─────────────────────────────────────────────

type PickerVariant = 'logo' | 'icon' | 'wide' | 'app';

const pickerFrame: Record<PickerVariant, string> = {
    logo: 'size-24 rounded-2xl',
    icon: 'size-16 rounded-xl',
    app: 'size-20 rounded-[1.35rem]',
    wide: 'aspect-[1200/630] w-full max-w-md rounded-2xl',
};

export function ImagePicker({
    id,
    preview,
    pending,
    accept,
    onFile,
    variant = 'logo',
    emptyIcon: EmptyIcon = ImagePlus,
    hint,
    contain,
    buttonLabel,
    onRemove,
    removed,
    invalid,
}: {
    id: string;
    preview: string | null;
    /** Há uma imagem nova escolhida que ainda não foi salva. */
    pending?: boolean;
    accept: string;
    onFile: (file: File) => void;
    variant?: PickerVariant;
    emptyIcon?: ElementType;
    hint?: ReactNode;
    /** Mostra a imagem inteira (ícones com transparência). */
    contain?: boolean;
    buttonLabel?: string;
    /** Tira a imagem (vale ao salvar). */
    onRemove?: () => void;
    /** A imagem salva vai sair ao salvar. */
    removed?: boolean;
    invalid?: boolean;
}) {
    const inputRef = useRef<HTMLInputElement>(null);
    const open = () => inputRef.current?.click();
    const wide = variant === 'wide';

    return (
        <div className={cn('flex gap-4', wide ? 'flex-col' : 'items-center')}>
            <button
                type="button"
                onClick={open}
                aria-label={preview ? 'Trocar imagem' : 'Escolher imagem'}
                className={cn(
                    'group relative flex shrink-0 items-center justify-center overflow-hidden border bg-muted/60 transition-[border-color,box-shadow] outline-none hover:border-foreground/25 hover:shadow-elevated focus-visible:ring-4 focus-visible:ring-brand/20',
                    invalid ? 'border-danger ring-4 ring-danger/15' : preview ? 'border-border' : 'border-dashed border-input',
                    pickerFrame[variant],
                )}
            >
                {preview ? (
                    <img
                        src={preview}
                        alt=""
                        className={cn(
                            'size-full transition-transform duration-300 group-hover:scale-[1.03]',
                            contain ? 'bg-card object-contain p-1.5' : 'object-cover',
                        )}
                    />
                ) : (
                    <EmptyIcon className="size-6 text-muted-foreground/70 transition-colors group-hover:text-foreground" strokeWidth={1.75} />
                )}
            </button>
            <div className="min-w-0 space-y-2">
                <div className="flex flex-wrap items-center gap-2">
                    <Button type="button" variant="outline" size="sm" onClick={open}>
                        <Upload />
                        {buttonLabel ?? (preview ? 'Trocar imagem' : 'Enviar imagem')}
                    </Button>
                    {onRemove && preview && (
                        <Button type="button" variant="ghost" size="sm" onClick={onRemove} className="text-muted-foreground hover:text-danger-text">
                            <Trash2 />
                            Remover
                        </Button>
                    )}
                    {pending && (
                        <Badge variant="brand" className="animate-fade-in">
                            Nova: salve para aplicar
                        </Badge>
                    )}
                    {removed && !pending && (
                        <Badge variant="warning" className="animate-fade-in">
                            Removida: salve para aplicar
                        </Badge>
                    )}
                </div>
                {hint && <p className="text-xs leading-relaxed text-muted-foreground">{hint}</p>}
            </div>
            <input
                ref={inputRef}
                id={id}
                type="file"
                accept={accept}
                tabIndex={-1}
                className="sr-only"
                onChange={(e) => {
                    const input = e.currentTarget;
                    const file = input.files?.[0];
                    if (file) onFile(file);
                    // Deixa escolher o mesmo arquivo de novo (depois de "Remover").
                    input.value = '';
                }}
            />
        </div>
    );
}

/** Campo de um segredo salvo (chave, token): mostra só o final e deixa trocar ou tirar. */
export function SecretInput({
    id,
    value,
    onChange,
    saved,
    hint,
    placeholder,
    removing,
    onRemove,
    onUndoRemove,
    invalid,
    plain,
    className,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    /** Já há um valor salvo. */
    saved: boolean;
    /** Final mascarado do valor salvo ("••••1234"). */
    hint?: string | null;
    placeholder?: string;
    /** Marcado para sair ao salvar. */
    removing?: boolean;
    onRemove?: () => void;
    onUndoRemove?: () => void;
    invalid?: boolean;
    /** Mostra o que é digitado (ex.: chave Pix, que o cliente também vê). */
    plain?: boolean;
    className?: string;
}) {
    if (saved && removing) {
        return (
            <div
                className={cn(
                    'flex min-h-10 flex-wrap items-center gap-2 rounded-xl border border-dashed border-warning/50 bg-warning-soft/40 px-3.5 py-2',
                    className,
                )}
            >
                <span className="text-sm text-warning-text">Vai ser removido ao salvar.</span>
                {onUndoRemove && (
                    <Button type="button" variant="link" size="sm" className="h-auto px-0" onClick={onUndoRemove}>
                        Desfazer
                    </Button>
                )}
            </div>
        );
    }

    return (
        <div className={cn('space-y-2', className)}>
            <Input
                id={id}
                type={plain ? 'text' : 'password'}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={saved ? 'Deixe em branco para manter a atual' : placeholder}
                autoComplete={plain ? 'off' : 'new-password'}
                spellCheck={false}
                data-1p-ignore
                data-lpignore="true"
                aria-invalid={invalid || undefined}
                className={plain ? undefined : 'font-mono text-xs md:text-xs'}
            />
            {saved && (
                <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                    <span className="inline-flex items-center gap-1.5 rounded-full bg-success-soft px-2 py-0.5 font-semibold text-success-text">
                        <Check className="size-3" strokeWidth={3} />
                        Salvo
                    </span>
                    {hint && <span className="font-mono tabular">{hint}</span>}
                    {onRemove && !value && (
                        <Button
                            type="button"
                            variant="link"
                            size="sm"
                            className="h-auto px-0 text-xs text-muted-foreground hover:text-danger-text"
                            onClick={onRemove}
                        >
                            Remover
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}

/** Endereço para copiar (link da loja, URL do webhook). */
export function CopyField({ id, value, onCopy, className }: { id?: string; value: string; onCopy: () => void; className?: string }) {
    return (
        <div className={cn('flex items-center gap-2', className)}>
            <Input id={id} value={value} readOnly onFocus={(e) => e.currentTarget.select()} className="font-mono text-xs md:text-xs" />
            <Button type="button" variant="outline" onClick={onCopy} className="shrink-0">
                <Copy />
                Copiar
            </Button>
        </div>
    );
}

// ─── Aviso / dica ───────────────────────────────────────────────────────────

export function Callout({
    tone = 'info',
    icon: Icon = Info,
    title,
    children,
    action,
    className,
}: {
    tone?: Tone;
    icon?: ElementType;
    title?: ReactNode;
    children?: ReactNode;
    action?: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('flex gap-3 rounded-2xl p-4 text-sm animate-fade-in', toneChip[tone], className)}>
            <Icon className="mt-0.5 size-4 shrink-0" />
            <div className="min-w-0 flex-1 space-y-1">
                {title && <p className="font-semibold">{title}</p>}
                {children && <div className="leading-relaxed opacity-90">{children}</div>}
                {action && <div className="pt-2">{action}</div>}
            </div>
        </div>
    );
}

// ─── Lista de opções simples ────────────────────────────────────────────────

export interface SelectOption<T extends string = string> {
    value: T;
    label: string;
}

export function SimpleSelect<T extends string>({
    id,
    value,
    onChange,
    options,
    placeholder,
    invalid,
    className,
}: {
    id?: string;
    value: T | null;
    onChange: (value: T) => void;
    options: SelectOption<T>[];
    placeholder?: string;
    invalid?: boolean;
    className?: string;
}) {
    return (
        <Select
            items={options}
            value={value}
            onValueChange={(v) => {
                if (v != null) onChange(v as T);
            }}
        >
            <SelectTrigger id={id} aria-invalid={invalid || undefined} className={cn('w-full', className)}>
                <SelectValue placeholder={placeholder} />
            </SelectTrigger>
            <SelectContent>
                {options.map((o) => (
                    <SelectItem key={o.value} value={o.value}>
                        {o.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

// ─── Contador de caracteres ─────────────────────────────────────────────────

export function CharCount({ value, max }: { value: string | null | undefined; max: number }) {
    const n = (value ?? '').length;
    return (
        <span className={cn('tabular shrink-0 text-xs', n >= max ? 'font-semibold text-warning-text' : 'text-muted-foreground')}>
            {n}/{max}
        </span>
    );
}

/** Dica com contador alinhado à direita. */
export function HintWithCount({ children, value, max }: { children?: ReactNode; value: string | null | undefined; max: number }) {
    return (
        <span className="flex items-start justify-between gap-3">
            <span>{children}</span>
            <CharCount value={value} max={max} />
        </span>
    );
}

// ─── Passo a passo numerado ─────────────────────────────────────────────────

export function Steps({ steps }: { steps: { title: ReactNode; body: ReactNode }[] }) {
    return (
        <ol className="space-y-4">
            {steps.map((s, i) => (
                <li key={i} className="flex gap-3">
                    <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-bold text-primary-foreground tabular">
                        {i + 1}
                    </span>
                    <div className="min-w-0 space-y-1.5 pt-0.5">
                        <p className="text-sm font-semibold text-foreground">{s.title}</p>
                        <div className="text-sm leading-relaxed text-muted-foreground">{s.body}</div>
                    </div>
                </li>
            ))}
        </ol>
    );
}

/** Título pequeno para separar grupos dentro de um cartão. */
export function GroupLabel({ children, className }: { children: ReactNode; className?: string }) {
    return <p className={cn('text-[11px] font-semibold tracking-wider text-muted-foreground uppercase', className)}>{children}</p>;
}
