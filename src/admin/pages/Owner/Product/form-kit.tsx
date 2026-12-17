/**
 * Peças de formulário compartilhadas pelas telas do cardápio
 * (produtos, adicionais e ofertas no carrinho).
 */
import { useId, type ComponentProps, type ElementType, type ReactNode } from 'react';
import { ImageIcon, X } from 'lucide-react';
import { Switch } from '@/components/ui/switch';
import { money } from '@/lib/format';
import { boot } from '@/lib/panel';
import { cn } from '@/lib/utils';

/* ── Dinheiro ─────────────────────────────────────────────────────────── */

export type PricingMode = 'show' | 'hide' | 'from' | 'consultation';

/** Texto do preço como o cliente vê no cardápio (null = não aparece). */
export function priceLabel(mode: PricingMode, cents: number): string | null {
    switch (mode) {
        case 'from':
            return `A partir de ${money(cents)}`;
        case 'consultation':
            return 'Sob consulta';
        case 'hide':
            return null;
        default:
            return money(cents);
    }
}

/** Reformata texto livre como BRL pt-BR — só dígitos, os 2 últimos são centavos.
 *  "123" → "1,23", "1234" → "12,34", "123456" → "1.234,56", "" → "". */
export function formatBrlInput(input: string): string {
    const digits = input.replace(/\D/g, '');
    if (digits === '') return '';
    return (parseInt(digits, 10) / 100).toLocaleString('pt-BR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

/** Converte "1.234,56" de volta para centavos inteiros. */
export function parseBrlToCents(value: string): number {
    const normalized = (value || '0').replace(/\./g, '').replace(',', '.');
    return Math.round(parseFloat(normalized || '0') * 100);
}

/** Campo de dinheiro com prefixo "R$" e máscara automática (digite só números). */
export function MoneyInput({
    value,
    onChange,
    id,
    placeholder = '0,00',
    invalid,
    size = 'default',
    className,
    ...rest
}: {
    value: string;
    onChange: (formatted: string) => void;
    id?: string;
    placeholder?: string;
    invalid?: boolean;
    size?: 'sm' | 'default';
    className?: string;
} & Omit<ComponentProps<'input'>, 'value' | 'onChange' | 'size'>) {
    return (
        <div className={cn('relative', className)}>
            <span
                className={cn(
                    'pointer-events-none absolute top-1/2 -translate-y-1/2 font-medium text-muted-foreground select-none',
                    size === 'sm' ? 'left-2.5 text-xs' : 'left-3.5 text-sm',
                )}
            >
                R$
            </span>
            <input
                id={id}
                type="text"
                inputMode="numeric"
                autoComplete="off"
                value={value}
                onChange={(e) => onChange(formatBrlInput(e.target.value))}
                placeholder={placeholder}
                aria-invalid={invalid || undefined}
                className={cn(
                    'w-full min-w-0 rounded-xl border border-input bg-card text-foreground tabular shadow-card transition-[border-color,box-shadow] outline-none placeholder:text-muted-foreground/80 hover:border-foreground/20 focus-visible:border-brand focus-visible:ring-4 focus-visible:ring-brand/15 aria-invalid:border-danger aria-invalid:ring-4 aria-invalid:ring-danger/15',
                    size === 'sm' ? 'h-8 rounded-lg pr-2 pl-8 text-sm' : 'h-10 pr-3.5 pl-10 text-base md:text-sm',
                )}
                {...rest}
            />
        </div>
    );
}

/* ── Interruptor com explicação ───────────────────────────────────────── */

/**
 * Cartão com Switch + título + explicação do efeito. Quando ligado e houver
 * `children`, revela os campos extras logo abaixo.
 */
export function ToggleCard({
    checked,
    onCheckedChange,
    title,
    description,
    icon: Icon,
    children,
    className,
}: {
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
    title: ReactNode;
    description?: ReactNode;
    icon?: ElementType;
    children?: ReactNode;
    className?: string;
}) {
    const id = useId();
    return (
        <div
            className={cn(
                'rounded-2xl border bg-card transition-[border-color,background-color] duration-200',
                checked ? 'border-brand/35 bg-brand-soft/35' : 'border-border',
                className,
            )}
        >
            <div className="flex items-start gap-3 p-4">
                {Icon && (
                    <span
                        className={cn(
                            'mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-xl transition-colors',
                            checked ? 'bg-brand-soft text-brand-text' : 'bg-muted text-muted-foreground',
                        )}
                    >
                        <Icon className="size-4" />
                    </span>
                )}
                <label htmlFor={id} className="min-w-0 flex-1 cursor-pointer">
                    <span className="block text-sm font-semibold text-foreground">{title}</span>
                    {description && <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">{description}</span>}
                </label>
                <Switch id={id} checked={checked} onCheckedChange={(v) => onCheckedChange(v)} className="mt-1" />
            </div>
            {checked && children && <div className="animate-fade-in border-t border-border/70 p-4">{children}</div>}
        </div>
    );
}

/* ── Escolha única em cartões ─────────────────────────────────────────── */

export interface ChoiceOption<T extends string> {
    value: T;
    label: ReactNode;
    description?: ReactNode;
    icon?: ElementType;
}

/** Grupo de opções em cartões (escolha única), acessível como radiogroup. */
export function ChoiceCards<T extends string>({
    value,
    onChange,
    options,
    columns = 2,
    label,
    size = 'default',
}: {
    value: T;
    onChange: (v: T) => void;
    options: ChoiceOption<T>[];
    columns?: 1 | 2 | 3 | 4;
    label?: string;
    size?: 'sm' | 'default';
}) {
    const name = useId();
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className={cn(
                'grid gap-2',
                columns === 2 && 'sm:grid-cols-2',
                columns === 3 && 'sm:grid-cols-3',
                columns === 4 && 'grid-cols-2 lg:grid-cols-4',
            )}
        >
            {options.map((o) => {
                const active = o.value === value;
                const Icon = o.icon;
                return (
                    <label
                        key={o.value}
                        className={cn(
                            'group relative flex cursor-pointer items-start gap-3 rounded-xl border bg-card text-left transition-[border-color,background-color,box-shadow] duration-200 has-focus-visible:ring-4 has-focus-visible:ring-brand/15',
                            size === 'sm' ? 'p-3' : 'p-3.5',
                            active ? 'border-brand bg-brand-soft/50 shadow-card' : 'border-border hover:border-foreground/20 hover:bg-subtle',
                        )}
                    >
                        <input
                            type="radio"
                            name={name}
                            value={o.value}
                            checked={active}
                            onChange={() => onChange(o.value)}
                            className="sr-only"
                        />
                        {Icon ? (
                            <span
                                className={cn(
                                    'flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors',
                                    active ? 'bg-brand text-brand-foreground' : 'bg-muted text-muted-foreground',
                                )}
                            >
                                <Icon className="size-4" />
                            </span>
                        ) : (
                            <span
                                aria-hidden
                                className={cn(
                                    'mt-0.5 flex size-4 shrink-0 items-center justify-center rounded-full border-2 transition-colors',
                                    active ? 'border-brand bg-brand' : 'border-input bg-card',
                                )}
                            >
                                {active && <span className="size-1.5 rounded-full bg-brand-foreground" />}
                            </span>
                        )}
                        <span className="min-w-0">
                            <span className="block text-sm font-semibold text-foreground">{o.label}</span>
                            {o.description && <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">{o.description}</span>}
                        </span>
                    </label>
                );
            })}
        </div>
    );
}

/* ── Seleção múltipla ─────────────────────────────────────────────────── */

/** Pílula que liga/desliga (seleção múltipla curta, ex.: categorias, tipos de pedido). */
export function TogglePill({
    active,
    onClick,
    children,
    icon: Icon,
}: {
    active: boolean;
    onClick: () => void;
    children: ReactNode;
    icon?: ElementType;
}) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'inline-flex h-9 items-center gap-1.5 rounded-full border px-3.5 text-sm font-medium transition-[background-color,border-color,color,transform] duration-200 outline-none focus-visible:ring-4 focus-visible:ring-brand/15 active:scale-[0.97]',
                active
                    ? 'border-primary bg-primary text-primary-foreground shadow-card'
                    : 'border-border bg-card text-foreground hover:border-foreground/20 hover:bg-muted',
            )}
        >
            {Icon && <Icon className="size-3.5" />}
            {children}
        </button>
    );
}

/** Caixa de seleção nativa estilizada com os tokens do painel. */
export function Checkbox({ className, ...props }: Omit<ComponentProps<'input'>, 'type'>) {
    return <input type="checkbox" className={cn('size-4 shrink-0 cursor-pointer rounded accent-brand', className)} {...props} />;
}

/* ── Imagem do produto ────────────────────────────────────────────────── */

/** Miniatura do produto com ícone quando não há foto. */
export function ProductThumb({
    src,
    alt = '',
    className,
    iconClassName,
}: {
    src: string | null | undefined;
    alt?: string;
    className?: string;
    iconClassName?: string;
}) {
    return (
        <div className={cn('relative shrink-0 overflow-hidden bg-muted', className)}>
            {src ? (
                <img src={src} alt={alt} loading="lazy" decoding="async" className="size-full object-cover" />
            ) : (
                <div className="flex size-full items-center justify-center bg-dots-pattern text-muted-foreground/60">
                    <ImageIcon className={cn('size-5', iconClassName)} strokeWidth={1.75} />
                </div>
            )}
        </div>
    );
}

/** Caminho público da imagem salva no banco ("products/x.webp" → "/products/x.webp"). */
/**
 * Limite de foto em MB para os campos de envio: o menor entre 8 MB (o que o
 * plugin aceita) e o limite de upload do PHP deste servidor.
 */
export function maxUploadMb(): number {
    let bytes = 0;
    try {
        bytes = Number(boot().maxUpload) || 0;
    } catch {
        bytes = 0;
    }
    return bytes > 0 ? Math.max(1, Math.min(8, Math.floor(bytes / 1024 / 1024))) : 8;
}

export function imageUrl(path: string | null | undefined): string | null {
    if (!path) return null;
    // No WordPress a foto já vem com o endereço completo da biblioteca de mídia.
    if (/^(https?:)?\/\//i.test(path) || path.startsWith('/') || path.startsWith('data:') || path.startsWith('blob:')) return path;
    return `/${path}`;
}

/* ── Etiquetas (tags) ─────────────────────────────────────────────────── */

/**
 * Etiqueta com a cor escolhida pelo lojista (vem do banco). Mistura a cor com
 * o texto do tema para ficar legível no claro e no escuro.
 */
export function TagChip({
    text,
    color,
    size = 'default',
    onRemove,
}: {
    text: string;
    color?: string;
    size?: 'xs' | 'default';
    onRemove?: () => void;
}) {
    const style = color
        ? {
              backgroundColor: `color-mix(in oklab, ${color} 16%, transparent)`,
              color: `color-mix(in oklab, ${color} 68%, var(--foreground))`,
          }
        : undefined;
    return (
        <span
            style={style}
            className={cn(
                'inline-flex max-w-full items-center gap-1 rounded-full font-semibold',
                !color && 'bg-muted text-muted-foreground',
                size === 'xs' ? 'h-5 px-2 text-[10px]' : 'h-7 pr-2 pl-2.5 text-xs',
            )}
        >
            <span className="truncate">{text}</span>
            {onRemove && (
                <button
                    type="button"
                    onClick={(e) => {
                        e.stopPropagation();
                        onRemove();
                    }}
                    aria-label={`Remover etiqueta ${text}`}
                    className="-mr-0.5 flex size-4.5 items-center justify-center rounded-full opacity-70 transition-opacity hover:opacity-100 focus-visible:opacity-100 focus-visible:outline-none"
                >
                    <X className="size-3" strokeWidth={2.5} />
                </button>
            )}
        </span>
    );
}

/* ── Dica contextual ──────────────────────────────────────────────────── */

export function TipCard({
    icon: Icon,
    title,
    children,
    action,
    tone = 'info',
    className,
}: {
    icon: ElementType;
    title?: ReactNode;
    children: ReactNode;
    action?: ReactNode;
    tone?: 'info' | 'warning' | 'brand' | 'success';
    className?: string;
}) {
    const toneCls = {
        info: 'bg-info-soft text-info-text',
        warning: 'bg-warning-soft text-warning-text',
        brand: 'bg-brand-soft text-brand-text',
        success: 'bg-success-soft text-success-text',
    }[tone];
    return (
        <div className={cn('flex flex-col gap-3 rounded-2xl p-4 sm:flex-row sm:items-center', toneCls, className)}>
            <div className="flex min-w-0 flex-1 items-start gap-3">
                <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-xl bg-card/70">
                    <Icon className="size-4" />
                </span>
                <div className="min-w-0 text-sm leading-relaxed">
                    {title && <p className="font-semibold">{title}</p>}
                    <div className={cn(title && 'opacity-90')}>{children}</div>
                </div>
            </div>
            {action && <div className="shrink-0 sm:ml-2">{action}</div>}
        </div>
    );
}
