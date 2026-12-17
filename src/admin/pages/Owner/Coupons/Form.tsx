import { useMemo, useState, type CSSProperties, type FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import OwnerLayout from '@/layouts/OwnerLayout';
import {
    BadgePercent, CalendarRange, Check, DollarSign, Eye, Loader2, NotebookPen, Package, PartyPopper, Percent, ShieldCheck, Shuffle,
    Sparkles, TicketPercent, Truck, Wand2, X,
} from 'lucide-react';
import { Field, PageHeader, SearchInput, Section } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { toast } from '@/components/ui/toast-notification';
import { cn } from '@/lib/utils';
import { money } from '@/lib/format';
import type { PageProps } from '@/types';
import {
    MIN_SCOPE_LABEL, TYPE_INFO, centsToInput, couponSentence, discountValue, reaisToCents, type CouponFormat, type CouponType,
} from './coupon-utils';

interface Category {
    id: number;
    name: string;
}

interface Coupon {
    id: number;
    code: string;
    type: 'delivery' | 'order' | 'total';
    format: 'value' | 'percentage';
    amount: number;
    description: string | null;
    valid_from: string | null;
    valid_until: string | null;
    category_id: number | null;
    usage_limit: number | null;
    usage_limit_per_customer: number | null;
    min_order_value: number;
    min_order_scope: string;
    excluded_product_ids: number[] | null;
    is_public: boolean;
    is_active: boolean;
    /** Só vale no primeiro pedido do cliente (pode virar o cupom de boas-vindas). */
    first_order_only?: boolean;
}

interface ProductRef { id: number; name: string }

interface Props extends PageProps {
    coupon: Coupon | null;
    categories: Category[];
    products: ProductRef[];
}

interface CouponFormData {
    code: string;
    type: 'delivery' | 'order' | 'total';
    format: 'value' | 'percentage';
    amount: string;
    description: string;
    valid_from: string;
    valid_until: string;
    category_id: string;
    usage_limit: string;
    usage_limit_per_customer: string;
    min_order_value: string;
    min_order_scope: string;
    excluded_product_ids: number[];
    is_public: boolean;
    is_active: boolean;
    first_order_only: boolean;
    [key: string]: any;
}

const TYPE_OPTIONS: { value: CouponType; icon: typeof Package }[] = [
    { value: 'order', icon: Package },
    { value: 'delivery', icon: Truck },
    { value: 'total', icon: BadgePercent },
];

const SCOPE_ITEMS: Record<string, string> = {
    products: 'Em produtos',
    delivery: 'De taxa de entrega',
    total: 'No total',
};

const NO_CATEGORY = '__all';

function isoLocal(d: Date) {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function firstOrderFromUrl(): boolean {
    if (typeof window === 'undefined') return false;
    // O painel guarda a consulta no hash ("#/dashboard/coupons/create?primeiro_pedido=1").
    const fromHash = window.location.hash.split('?')[1] ?? '';
    return [fromHash, window.location.search].some((query) => new URLSearchParams(query).get('primeiro_pedido') === '1');
}

/** Valor que vai para o servidor: centavos (valor fixo) ou porcentagem inteira. */
function amountFromInput(input: string, format: CouponFormat): string {
    if (format === 'percentage') {
        const digits = input.replace(/\D/g, '');
        return digits ? String(parseInt(digits, 10)) : '';
    }
    const cents = reaisToCents(input);
    return cents === null ? '' : String(cents);
}

function ChoiceCard({
    active, onSelect, icon: Icon, title, description, name, className,
}: {
    active: boolean;
    onSelect: () => void;
    icon: typeof Package;
    title: string;
    description?: string;
    name: string;
    className?: string;
}) {
    return (
        <label
            className={cn(
                'relative flex cursor-pointer items-start gap-3 rounded-xl border p-3.5 transition-[border-color,box-shadow,background-color] has-focus-visible:ring-3 has-focus-visible:ring-ring',
                active ? 'border-brand bg-brand-soft/40 ring-3 ring-brand/15' : 'border-border hover:border-foreground/20 hover:bg-subtle',
                className,
            )}
        >
            <input type="radio" name={name} className="sr-only" checked={active} onChange={onSelect} />
            <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-lg', active ? 'bg-brand text-brand-foreground' : 'bg-muted text-muted-foreground')}>
                <Icon className="size-4" />
            </span>
            <span className="min-w-0">
                <span className="block text-sm font-semibold text-foreground">{title}</span>
                {description && <span className="mt-0.5 block text-xs leading-snug text-muted-foreground">{description}</span>}
            </span>
            {active && (
                <span className="absolute top-2.5 right-2.5 flex size-4 items-center justify-center rounded-full bg-brand text-brand-foreground">
                    <Check className="size-2.5" strokeWidth={3.5} />
                </span>
            )}
        </label>
    );
}

export default function CouponForm({ coupon, categories, products }: Props) {
    const isEditing = coupon !== null;

    const { data, setData, post, patch, transform, processing, errors } = useForm<CouponFormData>({
        code: coupon?.code ?? '',
        type: coupon?.type ?? 'order',
        format: coupon?.format ?? 'value',
        amount: coupon?.amount ? String(coupon.amount) : '',
        description: coupon?.description ?? '',
        valid_from: coupon?.valid_from ? String(coupon.valid_from).slice(0, 10) : '',
        valid_until: coupon?.valid_until ? String(coupon.valid_until).slice(0, 10) : '',
        category_id: coupon?.category_id ? String(coupon.category_id) : '',
        usage_limit: coupon?.usage_limit ? String(coupon.usage_limit) : '',
        usage_limit_per_customer: coupon?.usage_limit_per_customer ? String(coupon.usage_limit_per_customer) : '',
        min_order_value: coupon?.min_order_value ? String(coupon.min_order_value) : '',
        min_order_scope: coupon?.min_order_scope ?? 'products',
        excluded_product_ids: coupon?.excluded_product_ids ?? [],
        is_public: coupon?.is_public ?? false,
        is_active: coupon?.is_active ?? true,
        // "?primeiro_pedido=1" (atalho vindo de Fidelização › Boas-vindas) já deixa ligado no cupom novo.
        first_order_only: coupon ? !!coupon.first_order_only : firstOrderFromUrl(),
    });

    // O lojista digita em reais ("10,50"); o formulário envia em centavos, como antes.
    const [amountInput, setAmountInput] = useState(() =>
        coupon?.amount ? (coupon.format === 'value' ? centsToInput(coupon.amount) : String(coupon.amount)) : '',
    );
    const [minInput, setMinInput] = useState(() => centsToInput(coupon?.min_order_value));
    const [productSearch, setProductSearch] = useState('');

    const percentTooHigh = data.format === 'percentage' && Number(data.amount) > 100;

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        if (percentTooHigh) {
            toast.error('O desconto em porcentagem precisa ser de no máximo 100%.');
            return;
        }
        // A coluna min_order_value não aceita nulo: vazio = 0 (sem mínimo). Antes, editar um
        // cupom sem pedido mínimo enviava null e o salvamento falhava.
        transform((d) => ({ ...d, min_order_value: d.min_order_value === '' ? '0' : d.min_order_value }));
        const options = { onError: () => toast.error('Confira os campos destacados em vermelho.') };
        if (isEditing) {
            patch(`/dashboard/coupons/${coupon.id}`, options);
        } else {
            post('/dashboard/coupons', options);
        }
    };

    function changeAmount(raw: string) {
        const clean = data.format === 'percentage' ? raw.replace(/\D/g, '').slice(0, 3) : raw.replace(/[^\d.,]/g, '');
        setAmountInput(clean);
        setData('amount', amountFromInput(clean, data.format));
    }

    function changeFormat(format: CouponFormat) {
        if (format === data.format) return;
        let next = amountInput;
        if (format === 'percentage') {
            const cents = reaisToCents(amountInput);
            next = cents === null ? '' : String(Math.round(cents / 100));
        }
        setAmountInput(next);
        setData((prev) => ({ ...prev, format, amount: amountFromInput(next, format) }));
    }

    function changeMin(raw: string) {
        const clean = raw.replace(/[^\d.,]/g, '');
        setMinInput(clean);
        const cents = reaisToCents(clean);
        setData('min_order_value', cents === null ? '' : String(cents));
    }

    function generateCode() {
        const bases = ['PROMO', 'OFERTA', 'VOLTA', 'BEMVINDO', 'DESCONTO', 'GOSTOSO'];
        const base = bases[Math.floor(Math.random() * bases.length)];
        const n = data.format === 'percentage' ? Number(data.amount) || 0 : Math.round((Number(data.amount) || 0) / 100);
        const suffix = n > 0 && n < 1000 ? String(n) : String(Math.floor(10 + Math.random() * 90));
        setData('code', `${base}${suffix}`);
    }

    function setValidity(days: number | 'month' | null) {
        if (days === null) {
            setData('valid_until', '');
            return;
        }
        const t = new Date();
        const end = days === 'month' ? new Date(t.getFullYear(), t.getMonth() + 1, 0) : new Date(t.getFullYear(), t.getMonth(), t.getDate() + days);
        setData('valid_until', isoLocal(end));
    }

    function toggleProduct(id: number) {
        const current = data.excluded_product_ids || [];
        setData('excluded_product_ids', current.includes(id) ? current.filter((x: number) => x !== id) : [...current, id]);
    }

    const categoryItems = useMemo(
        () => ({ [NO_CATEGORY]: 'Qualquer produto', ...Object.fromEntries(categories.map((c) => [String(c.id), c.name])) }),
        [categories],
    );
    const categoryName = categories.find((c) => String(c.id) === data.category_id)?.name ?? null;

    const baseSentence = couponSentence({
        type: data.type,
        format: data.format,
        amount: Number(data.amount) || 0,
        valid_from: data.valid_from || null,
        valid_until: data.valid_until || null,
        usage_limit: Number(data.usage_limit) || null,
        usage_limit_per_customer: Number(data.usage_limit_per_customer) || null,
        min_order_value: Number(data.min_order_value) || 0,
        min_order_scope: data.min_order_scope,
        category_name: categoryName,
        excluded_count: data.excluded_product_ids?.length ?? 0,
    });
    const previewSentence = data.first_order_only ? `${baseSentence} Só no primeiro pedido do cliente.` : baseSentence;

    const filteredProducts = productSearch.trim()
        ? products.filter((p) => p.name.toLowerCase().includes(productSearch.trim().toLowerCase()))
        : products;
    const excludedCount = data.excluded_product_ids?.length ?? 0;
    const hasAmount = Number(data.amount) > 0;

    const today = isoLocal(new Date());
    const in7 = isoLocal(new Date(new Date().getFullYear(), new Date().getMonth(), new Date().getDate() + 7));
    const in30 = isoLocal(new Date(new Date().getFullYear(), new Date().getMonth(), new Date().getDate() + 30));
    const monthEnd = isoLocal(new Date(new Date().getFullYear(), new Date().getMonth() + 1, 0));
    const validityPresets: { key: string; label: string; value: number | 'month' | null; match: string }[] = [
        { key: '7', label: '7 dias', value: 7, match: in7 },
        { key: '30', label: '30 dias', value: 30, match: in30 },
        { key: 'month', label: 'Até o fim do mês', value: 'month', match: monthEnd },
        { key: 'none', label: 'Sem prazo', value: null, match: '' },
    ];

    const title = isEditing ? 'Editar cupom' : 'Novo cupom';

    const preview = (
        <div className="space-y-3">
            <div className="relative flex overflow-hidden rounded-2xl border border-border bg-card">
                <div
                    className={cn(
                        'flex w-28 shrink-0 flex-col items-center justify-center gap-0.5 px-2 py-6 text-center transition-colors',
                        data.is_active ? 'bg-brand text-brand-foreground' : 'bg-muted text-muted-foreground',
                    )}
                >
                    <span className="text-3xl leading-none font-black tracking-tight tabular">
                        {hasAmount ? discountValue(data.format, Number(data.amount), data.type) : data.format === 'percentage' ? '?%' : 'R$ ?'}
                    </span>
                    <span className="mt-1 text-[10px] font-bold tracking-wider uppercase opacity-90">
                        {data.format === 'percentage' && data.type === 'delivery' && Number(data.amount) >= 100 ? 'entrega' : 'de desconto'}
                    </span>
                    <span className="mt-2 rounded-full bg-card/20 px-2 py-0.5 text-[10px] font-semibold">{TYPE_INFO[data.type].title}</span>
                </div>
                <div className="relative w-0 border-l-2 border-dashed border-border" aria-hidden>
                    <span className="absolute -top-2.5 -left-2.5 size-5 rounded-full border border-border bg-background" />
                    <span className="absolute -bottom-2.5 -left-2.5 size-5 rounded-full border border-border bg-background" />
                </div>
                <div className="flex min-w-0 flex-1 flex-col justify-center gap-2 p-4">
                    <span className="w-fit max-w-full truncate rounded-lg border border-dashed border-foreground/20 bg-subtle px-2.5 py-1 font-mono text-sm font-bold tracking-wider text-foreground">
                        {data.code || 'SEUCODIGO'}
                    </span>
                    <div className="flex flex-wrap gap-1.5">
                        {data.is_active ? <Badge variant="success">Ligado</Badge> : <Badge variant="secondary">Desligado</Badge>}
                        {data.is_public ? <Badge variant="info">Na loja</Badge> : <Badge variant="outline">Só com código</Badge>}
                        {data.first_order_only && <Badge variant="violet">1º pedido</Badge>}
                    </div>
                </div>
            </div>
            <div className="rounded-2xl bg-info-soft p-4 text-info-text">
                <p className="flex items-center gap-1.5 text-xs font-semibold tracking-wide uppercase">
                    <Sparkles className="size-3.5" /> Resumo do cupom
                </p>
                <p className="mt-1.5 text-sm leading-relaxed font-medium first-letter:uppercase">
                    {hasAmount ? previewSentence : 'Preencha o valor do desconto para ver o resumo aqui.'}
                </p>
            </div>
        </div>
    );

    return (
        <OwnerLayout title={isEditing ? 'Editar Cupom' : 'Novo Cupom'}>
            <PageHeader
                back={{ href: '/dashboard/coupons', label: 'Cupons' }}
                icon={TicketPercent}
                title={title}
                description="Escolha o código, o desconto e as regras. Ao lado você vê como o cupom vai ficar."
            />

            <form onSubmit={handleSubmit} className="grid grid-cols-1 items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem] xl:grid-cols-[minmax(0,1fr)_22rem]">
                {/* Prévia (no topo no celular, fixa ao lado no computador) */}
                <aside className="animate-fade-up lg:sticky lg:top-24 lg:order-2" aria-label="Prévia do cupom">
                    <p className="mb-2 flex items-center gap-1.5 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        <Eye className="size-3.5" /> Prévia
                    </p>
                    {preview}
                </aside>

                <div className="min-w-0 space-y-5 lg:order-1">
                    {/* Código e desconto */}
                    <Section title="Código e desconto" description="O código é o que o cliente digita na hora de pagar." icon={BadgePercent} className="animate-fade-up stagger" style={{ '--i': 0 } as CSSProperties}>
                        <div className="grid grid-cols-1 gap-5">
                            <Field label="Código do cupom" htmlFor="code" required error={errors.code} hint="Só letras, números, - ou _. Sem espaços.">
                                <div className="flex gap-2">
                                    <Input
                                        id="code"
                                        type="text"
                                        value={data.code}
                                        onChange={(e) => setData('code', e.target.value.toUpperCase().replace(/\s+/g, ''))}
                                        placeholder="Ex.: BEMVINDO10"
                                        className="font-mono font-semibold tracking-wider uppercase"
                                        maxLength={50}
                                        autoComplete="off"
                                        aria-invalid={!!errors.code}
                                    />
                                    <Button type="button" variant="outline" onClick={generateCode} className="shrink-0" title="Sugerir um código">
                                        <Shuffle /> <span className="hidden sm:inline">Sugerir</span>
                                    </Button>
                                </div>
                            </Field>

                            <Field label="Tipo de desconto" required error={errors.format}>
                                <div role="radiogroup" aria-label="Tipo de desconto" className="grid grid-cols-2 gap-2.5">
                                    <ChoiceCard name="format" active={data.format === 'value'} onSelect={() => changeFormat('value')} icon={DollarSign} title="Valor em reais" description="Ex.: R$ 10 de desconto" />
                                    <ChoiceCard name="format" active={data.format === 'percentage'} onSelect={() => changeFormat('percentage')} icon={Percent} title="Porcentagem" description="Ex.: 10% de desconto" />
                                </div>
                            </Field>

                            <Field
                                label={data.format === 'percentage' ? 'Quantos % de desconto' : 'Quanto de desconto'}
                                htmlFor="amount"
                                required
                                error={errors.amount ?? (percentTooHigh ? 'Use um valor de até 100%.' : undefined)}
                                hint={data.format === 'percentage' ? 'Ex.: 10 para 10% de desconto. 100% na entrega = entrega grátis.' : 'Ex.: 10,00 para R$ 10 de desconto.'}
                                className="sm:max-w-xs"
                            >
                                <div className="relative">
                                    {data.format === 'value' && (
                                        <span className="pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-sm font-semibold text-muted-foreground">R$</span>
                                    )}
                                    <Input
                                        id="amount"
                                        type="text"
                                        inputMode={data.format === 'percentage' ? 'numeric' : 'decimal'}
                                        value={amountInput}
                                        onChange={(e) => changeAmount(e.target.value)}
                                        placeholder={data.format === 'percentage' ? '10' : '0,00'}
                                        className={cn('text-base font-semibold tabular', data.format === 'value' ? 'pl-10' : 'pr-9')}
                                        aria-invalid={!!errors.amount || percentTooHigh}
                                    />
                                    {data.format === 'percentage' && (
                                        <span className="pointer-events-none absolute top-1/2 right-3.5 -translate-y-1/2 text-sm font-semibold text-muted-foreground">%</span>
                                    )}
                                </div>
                            </Field>

                            <Field label="Onde o desconto vale" required error={errors.type}>
                                <div role="radiogroup" aria-label="Onde o desconto vale" className="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                                    {TYPE_OPTIONS.map((opt) => (
                                        <ChoiceCard
                                            key={opt.value}
                                            name="type"
                                            active={data.type === opt.value}
                                            onSelect={() => setData('type', opt.value)}
                                            icon={opt.icon}
                                            title={TYPE_INFO[opt.value].title}
                                            description={TYPE_INFO[opt.value].description}
                                        />
                                    ))}
                                </div>
                            </Field>
                        </div>
                    </Section>

                    {/* Validade */}
                    <Section title="Validade" description="Deixe em branco para o cupom valer para sempre." icon={CalendarRange} className="animate-fade-up stagger" style={{ '--i': 1 } as CSSProperties}>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Field label="Começa a valer em" htmlFor="valid_from" optional error={errors.valid_from} hint="Em branco = já vale hoje.">
                                <Input id="valid_from" type="date" value={data.valid_from} onChange={(e) => setData('valid_from', e.target.value)} aria-invalid={!!errors.valid_from} />
                            </Field>
                            <Field label="Vale até" htmlFor="valid_until" optional error={errors.valid_until} hint="O cupom funciona até o fim deste dia.">
                                <Input
                                    id="valid_until"
                                    type="date"
                                    value={data.valid_until}
                                    min={data.valid_from || undefined}
                                    onChange={(e) => setData('valid_until', e.target.value)}
                                    aria-invalid={!!errors.valid_until}
                                />
                            </Field>
                        </div>
                        <div className="mt-3 flex flex-wrap items-center gap-1.5">
                            <span className="mr-1 text-xs text-muted-foreground">Atalhos:</span>
                            {validityPresets.map((p) => {
                                const active = p.value === null ? !data.valid_until : data.valid_until === p.match;
                                return (
                                    <button
                                        key={p.key}
                                        type="button"
                                        onClick={() => setValidity(p.value)}
                                        className={cn(
                                            'h-7 rounded-full border px-3 text-xs font-semibold transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                            active ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-card text-muted-foreground hover:bg-muted hover:text-foreground',
                                        )}
                                    >
                                        {p.label}
                                    </button>
                                );
                            })}
                        </div>
                        {data.valid_until && data.valid_until < today && (
                            <p className="mt-3 text-xs font-medium text-warning-text">Atenção: essa data já passou, então o cupom ficará vencido.</p>
                        )}
                    </Section>

                    {/* Regras */}
                    <Section title="Regras de uso" description="Todas são opcionais. Em branco = sem limite." icon={ShieldCheck} className="animate-fade-up stagger" style={{ '--i': 2 } as CSSProperties}>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Field label="Pedido mínimo" htmlFor="min_order_value" optional error={errors.min_order_value ?? errors.min_order_scope} hint="O cupom só funciona a partir desse valor." className="sm:col-span-2">
                                <div className="flex flex-col gap-2 sm:flex-row">
                                    <div className="relative sm:max-w-48">
                                        <span className="pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-sm font-semibold text-muted-foreground">R$</span>
                                        <Input
                                            id="min_order_value"
                                            type="text"
                                            inputMode="decimal"
                                            value={minInput}
                                            onChange={(e) => changeMin(e.target.value)}
                                            placeholder="Sem mínimo"
                                            className="pl-10 tabular"
                                            aria-invalid={!!errors.min_order_value}
                                        />
                                    </div>
                                    <Select items={SCOPE_ITEMS} value={data.min_order_scope} onValueChange={(v) => v && setData('min_order_scope', String(v))}>
                                        <SelectTrigger className="w-full sm:w-56" aria-label="O mínimo conta">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {Object.entries(SCOPE_ITEMS).map(([value, label]) => (
                                                <SelectItem key={value} value={value}>
                                                    {label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                {Number(data.min_order_value) > 0 && (
                                    <p className="text-xs text-muted-foreground">
                                        Exige pedidos a partir de <strong className="text-foreground">{money(Number(data.min_order_value))}</strong> {MIN_SCOPE_LABEL[data.min_order_scope]}.
                                    </p>
                                )}
                            </Field>

                            <Field label="Quantas vezes no total" htmlFor="usage_limit" optional error={errors.usage_limit} hint="Ex.: 50 = só os 50 primeiros pedidos.">
                                <Input
                                    id="usage_limit"
                                    type="number"
                                    inputMode="numeric"
                                    value={data.usage_limit}
                                    onChange={(e) => setData('usage_limit', e.target.value)}
                                    placeholder="Sem limite"
                                    min={1}
                                    aria-invalid={!!errors.usage_limit}
                                />
                            </Field>

                            <Field label="Quantas vezes por cliente" htmlFor="usage_limit_per_customer" optional error={errors.usage_limit_per_customer} hint="Ex.: 1 = cada cliente usa só uma vez.">
                                <Input
                                    id="usage_limit_per_customer"
                                    type="number"
                                    inputMode="numeric"
                                    value={data.usage_limit_per_customer}
                                    onChange={(e) => setData('usage_limit_per_customer', e.target.value)}
                                    placeholder="Sem limite"
                                    min={1}
                                    aria-invalid={!!errors.usage_limit_per_customer}
                                />
                            </Field>

                            <div className="sm:col-span-2">
                                <label
                                    htmlFor="first_order_only"
                                    className={cn(
                                        'flex cursor-pointer items-start justify-between gap-4 rounded-xl border p-3.5 transition-colors',
                                        data.first_order_only ? 'border-violet/30 bg-violet-soft/50' : 'border-border hover:border-foreground/20 hover:bg-subtle',
                                    )}
                                >
                                    <span className="flex min-w-0 items-start gap-3">
                                        <span
                                            className={cn(
                                                'flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors',
                                                data.first_order_only ? 'bg-violet text-violet-foreground' : 'bg-muted text-muted-foreground',
                                            )}
                                        >
                                            <PartyPopper className="size-4" />
                                        </span>
                                        <span className="min-w-0">
                                            <span className="block text-sm font-semibold text-foreground">Só no primeiro pedido do cliente</span>
                                            <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">
                                                Bom para atrair clientes novos: quem já pediu na loja não consegue usar. Pode ser o cupom das boas-vindas, em Fidelização.
                                            </span>
                                        </span>
                                    </span>
                                    <Switch
                                        id="first_order_only"
                                        checked={data.first_order_only}
                                        onCheckedChange={(v) => setData('first_order_only', v)}
                                        aria-invalid={!!errors.first_order_only || undefined}
                                        className="mt-0.5"
                                    />
                                </label>
                                {errors.first_order_only && <p className="mt-1.5 text-xs font-medium text-danger-text">{errors.first_order_only}</p>}
                            </div>

                            <Field
                                label="Só para uma categoria"
                                optional
                                error={errors.category_id}
                                hint="Se escolher, o pedido precisa ter pelo menos um produto dessa categoria."
                                className="sm:col-span-2"
                            >
                                <Select
                                    items={categoryItems}
                                    value={data.category_id || NO_CATEGORY}
                                    onValueChange={(v) => setData('category_id', !v || v === NO_CATEGORY ? '' : String(v))}
                                >
                                    <SelectTrigger className="w-full sm:max-w-sm" aria-label="Categoria do cupom">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={NO_CATEGORY}>Qualquer produto</SelectItem>
                                        {categories.map((cat) => (
                                            <SelectItem key={cat.id} value={String(cat.id)}>
                                                {cat.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </Field>

                            {products.length > 0 && (
                                <Field
                                    label={
                                        <>
                                            Produtos fora da promoção
                                            {excludedCount > 0 && <Badge variant="danger" className="ml-1">{excludedCount}</Badge>}
                                        </>
                                    }
                                    optional
                                    error={errors.excluded_product_ids}
                                    hint="Marque os produtos que não podem usar este cupom."
                                    className="sm:col-span-2"
                                >
                                    <div className="overflow-hidden rounded-xl border border-border">
                                        {products.length > 8 && (
                                            <div className="border-b border-border p-2">
                                                <SearchInput value={productSearch} onChange={setProductSearch} placeholder="Buscar produto…" aria-label="Buscar produto" inputClassName="h-9" />
                                            </div>
                                        )}
                                        <ul className="max-h-56 divide-y divide-border overflow-y-auto">
                                            {filteredProducts.length === 0 && <li className="px-3 py-4 text-center text-sm text-muted-foreground">Nenhum produto encontrado.</li>}
                                            {filteredProducts.map((p) => {
                                                const excluded = (data.excluded_product_ids || []).includes(p.id);
                                                return (
                                                    <li key={p.id}>
                                                        <label className={cn('flex cursor-pointer items-center gap-3 px-3 py-2.5 text-sm transition-colors hover:bg-subtle', excluded && 'bg-danger-soft/50')}>
                                                            <input type="checkbox" checked={excluded} onChange={() => toggleProduct(p.id)} className="size-4 rounded" />
                                                            <span className={cn('min-w-0 flex-1 truncate', excluded ? 'text-muted-foreground line-through' : 'text-foreground')}>{p.name}</span>
                                                            {excluded && <span className="text-[11px] font-semibold text-danger-text">Fora</span>}
                                                        </label>
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                        {excludedCount > 0 && (
                                            <div className="flex items-center justify-between border-t border-border bg-subtle px-3 py-2 text-xs text-muted-foreground">
                                                <span>{excludedCount === 1 ? '1 produto fora' : `${excludedCount} produtos fora`}</span>
                                                <button type="button" onClick={() => setData('excluded_product_ids', [])} className="inline-flex items-center gap-1 font-semibold text-foreground hover:underline">
                                                    <X className="size-3" /> Limpar
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                </Field>
                            )}
                        </div>
                    </Section>

                    {/* Visibilidade */}
                    <Section title="Ligar e divulgar" icon={Wand2} className="animate-fade-up stagger" style={{ '--i': 3 } as CSSProperties}>
                        <div className="divide-y divide-border">
                            <div className="flex items-start justify-between gap-4 pb-4">
                                <div>
                                    <p className="text-sm font-semibold text-foreground">Cupom ligado</p>
                                    <p className="mt-0.5 text-sm leading-relaxed text-muted-foreground">Quando desligado, ninguém consegue usar este código.</p>
                                    {errors.is_active && <p className="mt-1 text-xs font-medium text-danger-text">{errors.is_active}</p>}
                                </div>
                                <Switch checked={data.is_active} onCheckedChange={(v) => setData('is_active', v)} aria-label="Cupom ligado" />
                            </div>
                            <div className="flex items-start justify-between gap-4 pt-4">
                                <div>
                                    <p className="text-sm font-semibold text-foreground">Mostrar na loja</p>
                                    <p className="mt-0.5 text-sm leading-relaxed text-muted-foreground">
                                        Aparece na página de promoções para qualquer cliente ver. Desligado, só funciona para quem tem o código.
                                    </p>
                                    {errors.is_public && <p className="mt-1 text-xs font-medium text-danger-text">{errors.is_public}</p>}
                                </div>
                                <Switch checked={data.is_public} onCheckedChange={(v) => setData('is_public', v)} aria-label="Mostrar cupom na loja" />
                            </div>
                        </div>
                    </Section>

                    {/* Anotação */}
                    <Section title="Anotação interna" description="Só você vê. Ajuda a lembrar para que serve o cupom." icon={NotebookPen} className="animate-fade-up stagger" style={{ '--i': 4 } as CSSProperties}>
                        <Field htmlFor="description" error={errors.description}>
                            <Textarea
                                id="description"
                                value={data.description}
                                onChange={(e) => setData('description', e.target.value)}
                                placeholder="Ex.: Cupom para clientes que fizeram aniversário."
                                rows={2}
                                maxLength={255}
                                className="min-h-20 resize-none"
                                aria-invalid={!!errors.description}
                            />
                        </Field>
                    </Section>

                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="ghost" render={<Link href="/dashboard/coupons" />} nativeButton={false}>
                            Cancelar
                        </Button>
                        <Button type="submit" variant="brand" disabled={processing} className="sm:min-w-40">
                            {processing ? <Loader2 className="animate-spin" /> : <Check />}
                            {processing ? 'Salvando…' : isEditing ? 'Salvar alterações' : 'Criar cupom'}
                        </Button>
                    </div>
                </div>
            </form>
        </OwnerLayout>
    );
}
