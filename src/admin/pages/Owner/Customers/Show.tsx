import { useState, type CSSProperties, type ElementType, type ReactNode } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import OwnerLayout from '@/layouts/OwnerLayout';
import {
    Ban,
    BarChart3,
    CalendarDays,
    ChevronRight,
    Clock,
    CreditCard,
    Crown,
    Heart,
    Home,
    Lightbulb,
    Mail,
    MapPin,
    MessageCircle,
    Moon,
    Package,
    Pencil,
    Phone,
    Receipt,
    Repeat,
    ShoppingBag,
    Sparkles,
    StickyNote,
    ThumbsUp,
    Trash2,
    Wallet,
} from 'lucide-react';
import {
    EmptyState,
    Field,
    HelpTip,
    LockedFeature,
    PageHeader,
    Pagination,
    Section,
    StatCard,
    StatusPill,
    toneChip,
    useModuleActive,
    type Tone,
} from '@/components/panel';
import { Slot, useSlotFilled } from '@/app/slots';
import { CustomerWallet, type CustomerWalletData } from '@/components/owner/CustomerWallet';
import { MarketingOptOut, type MarketingState } from '@/components/owner/MarketingOptOut';
import { PersonalData } from '@/components/owner/PersonalData';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { PhoneInput } from '@/components/ui/phone-input';
import { Textarea } from '@/components/ui/textarea';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { toast } from '@/components/ui/toast-notification';
import { cn } from '@/lib/utils';
import { money, number, plural, ORDER_TYPE_LABEL, paymentName } from '@/lib/format';
import {
    AWAY_AFTER_DAYS,
    PAYMENT_STATUS,
    customerSegments,
    daysSince,
    firstName,
    formatDateBR,
    formatPhone,
    planFeatures,
    relativeDays,
    whatsappUrl,
} from './customer-utils';

interface CustomerData {
    id: number;
    phone: string;
    name: string;
    email: string | null;
    /** A equipe confirmou que o e-mail é do cliente (sem isso, as ferramentas de dados pessoais do WordPress não usam a ficha). */
    email_confirmed: boolean;
    notes: string | null;
    total_orders: number;
    paid_orders: number;
    cancelled_orders: number;
    total_spent: number;
    avg_ticket: number;
    first_order_at: string | null;
    last_order_at: string | null;
    month_orders: number;
    month_revenue: number;
    favourite_product: string | null;
    favourite_payment: string | null;
    avg_frequency_days: number | null;
    cashback_balance: number;
    cashback_percentage: number;
    cashback_expiry_days: number;
    credit_balance: number;
    /** Saldo e extrato (Wallet\Panel), só quando o cliente já teve algum crédito. */
    wallet?: CustomerWalletData | null;
    created_at: string | null;
    /** Não quer receber promoções (Crm\OptOut). */
    marketing?: MarketingState;
}

interface OrderItem {
    id: number;
    order_number: string;
    order_type: string;
    subtotal: number;
    delivery_fee: number;
    discount: number;
    total: number;
    payment_method: string;
    /** Nome da forma (servidor, com o das formas de extensões). */
    payment_method_label?: string;
    payment_status: string;
    cancelled?: boolean;
    cashback_credited: boolean;
    cashback_amount: number;
    cashback_expires: string | null;
    status: { name: string; color: string } | null;
    created_at: string;
}

interface Address {
    id: number;
    label: string;
    street: string | null;
    number: string | null;
    complement: string | null;
    reference?: string | null;
    bairro: string | null;
    city: string | null;
    state: string | null;
    cep: string | null;
    is_default: boolean;
}

interface PaginatedOrders {
    data: OrderItem[];
    current_page: number;
    last_page: number;
    total: number;
    from?: number | null;
    to?: number | null;
}

interface Props {
    customer: CustomerData;
    addresses: Address[];
    orders: PaginatedOrders;
    /** Créditos da carteira (preenchidos pelo PRO). */
    credits?: unknown[];
}

type SuggestionAction = { label: string; href: string } | { label: string; external: string } | { label: string; onClick: () => void };

interface Suggestion {
    tone: Tone;
    icon: ElementType;
    title: string;
    message: string;
    action?: SuggestionAction | null;
}

type EditField = 'name' | 'phone' | 'email' | 'notes';

const NOTES_MAX = 2000;

function orderLink(o: OrderItem) {
    return `/dashboard/orders/${o.id}`;
}

const digits = (v: string | null | undefined) => (v ?? '').replace(/\D/g, '').replace(/^55(?=\d{10,11}$)/, '');

function PaymentBadge({ status }: { status: string }) {
    const info = PAYMENT_STATUS[status];
    if (!info) return null;
    return <Badge variant={info.variant}>{info.label}</Badge>;
}

/** Cartão de indicador com texto (para valores que não são números). */
function InfoStat({
    label,
    value,
    sub,
    icon: Icon,
    tone,
    style,
}: {
    label: string;
    value: ReactNode;
    sub?: ReactNode;
    icon: ElementType;
    tone: Tone;
    style?: CSSProperties;
}) {
    return (
        <div className="flex animate-fade-up flex-col rounded-2xl border border-border bg-card p-5 shadow-card stagger" style={style}>
            <div className="flex items-center gap-2.5">
                <span className={cn('flex size-9 items-center justify-center rounded-xl', toneChip[tone])}>
                    <Icon className="size-[1.05rem]" strokeWidth={2.1} />
                </span>
                <span className="text-[0.8rem] font-medium text-muted-foreground">{label}</span>
            </div>
            <p className="mt-4 text-[1.75rem] leading-none font-bold tracking-tight text-foreground">{value}</p>
            {sub && <p className="mt-auto pt-3 text-xs text-muted-foreground">{sub}</p>}
        </div>
    );
}

function Fact({ icon: Icon, tone, label, value, sub }: { icon: ElementType; tone: Tone; label: string; value: ReactNode; sub?: ReactNode }) {
    return (
        <div className="flex items-start gap-3 rounded-xl bg-subtle p-3.5">
            <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-xl', toneChip[tone])}>
                <Icon className="size-4" />
            </span>
            <div className="min-w-0">
                <p className="text-xs text-muted-foreground">{label}</p>
                <p className="mt-0.5 truncate text-sm font-semibold text-foreground">{value}</p>
                {sub && <p className="mt-0.5 text-[11px] leading-snug text-muted-foreground">{sub}</p>}
            </div>
        </div>
    );
}

export default function CustomerShow({ customer, addresses, orders, credits = [] }: Props) {
    const { props: pageProps } = usePage();
    const features = planFeatures(pageProps as Record<string, unknown>);
    const cashback = useModuleActive('cashback');
    const walletSlot = useSlotFilled('customer.wallet');

    // ── Editar cliente ──
    const [editOpen, setEditOpen] = useState(false);
    const [form, setForm] = useState({ name: '', phone: '', email: '', notes: '' });
    const [confirmEmail, setConfirmEmail] = useState(false);
    const [errors, setErrors] = useState<Partial<Record<EditField, string>>>({});
    const [saving, setSaving] = useState(false);

    function openEdit() {
        setForm({
            // "Cliente" é o que a ficha mostra quando o cadastro não tem nome.
            name: customer.name === 'Cliente' ? '' : customer.name,
            phone: customer.phone ? `+${customer.phone.replace(/\D/g, '')}` : '',
            email: customer.email ?? '',
            notes: customer.notes ?? '',
        });
        setConfirmEmail(false);
        setErrors({});
        setEditOpen(true);
    }

    function set(field: EditField, value: string) {
        setForm((f) => ({ ...f, [field]: value }));
        setErrors((e) => ({ ...e, [field]: undefined }));
    }

    // E-mail que veio de um pedido (qualquer um digita): a equipe confirma antes de ele valer para exportar ou apagar os dados.
    const askEmail = !!customer.email && !customer.email_confirmed && form.email.trim() === customer.email;

    function submitEdit() {
        // Só o que mudou: editar só a observação não "trava" o nome.
        const payload: Partial<Record<EditField, string | null>> & { email_confirmed?: boolean } = {};
        if (form.name.trim() !== customer.name) payload.name = form.name.trim();
        if (digits(form.phone) !== digits(customer.phone)) payload.phone = form.phone.trim();
        if (form.email.trim() !== (customer.email ?? '')) payload.email = form.email.trim() || null;
        else if (askEmail && confirmEmail) payload.email_confirmed = true;
        if (form.notes.trim() !== (customer.notes ?? '')) payload.notes = form.notes.trim() || null;

        if (Object.keys(payload).length === 0) {
            setEditOpen(false);
            return;
        }
        if (payload.name !== undefined && (payload.name ?? '').length < 2) {
            setErrors({ name: 'Use pelo menos 2 caracteres.' });
            return;
        }

        setSaving(true);
        router.patch(`/dashboard/customers/${customer.id}`, payload, {
            preserveScroll: true,
            onSuccess: () => setEditOpen(false),
            onError: (errs) => {
                setErrors(errs as Partial<Record<EditField, string>>);
                const known = ['name', 'phone', 'email', 'notes'];
                const other = Object.entries(errs).find(([k]) => !known.includes(k));
                if (other && typeof other[1] === 'string') toast.error(other[1]);
            },
            onFinish: () => setSaving(false),
        });
    }

    function removeAddress(addr: Address) {
        toast.confirm(`Remover o endereço "${addr.label}"? O cliente precisará digitá-lo de novo no próximo pedido.`, () => {
            router.delete(`/dashboard/customers/addresses/${addr.id}`, { preserveState: true, preserveScroll: true });
        });
    }

    const name = customer.name || 'Cliente';
    const first = firstName(name);
    const daysAgo = daysSince(customer.last_order_at);
    const segments = customerSegments(customer);
    const wa = whatsappUrl(customer.phone);
    const hasOrders = customer.total_orders > 0;

    // ── Uma sugestão do que fazer, com base nos dados do cliente ──
    const couponAction: SuggestionAction | null = features.coupons
        ? { label: 'Criar um cupom', href: '/dashboard/coupons/create' }
        : features.campaigns
          ? { label: 'Criar uma campanha', href: '/dashboard/campaigns/create' }
          : wa
            ? { label: 'Chamar no WhatsApp', external: wa }
            : null;

    let suggestion: Suggestion | null;
    const freq = customer.avg_frequency_days;
    if (!hasOrders) {
        suggestion =
            customer.cancelled_orders > 0
                ? {
                      tone: 'warning',
                      icon: Ban,
                      title: `Os pedidos de ${first} foram cancelados`,
                      message: 'Vale chamar no WhatsApp para entender o que aconteceu e convidar para pedir de novo.',
                      action: wa ? { label: 'Chamar no WhatsApp', external: wa } : null,
                  }
                : null;
    } else if (daysAgo > AWAY_AFTER_DAYS) {
        suggestion = {
            tone: 'warning',
            icon: Moon,
            title: `${first} não pede há ${daysAgo} dias`,
            message: 'Que tal enviar um cupom de desconto para trazer de volta? Um recado carinhoso no WhatsApp também costuma funcionar.',
            action: couponAction,
        };
    } else if (freq && freq >= 1 && customer.total_orders >= 3 && daysAgo >= 7 && daysAgo > freq * 1.5) {
        suggestion = {
            tone: 'info',
            icon: Clock,
            title: `${first} está demorando mais que o normal`,
            message: `Costuma pedir a cada ${Math.round(freq)} dias, mas o último pedido foi há ${daysAgo} dias. Um lembrete pode ajudar.`,
            action: wa ? { label: 'Chamar no WhatsApp', external: wa } : couponAction,
        };
    } else if (customer.total_orders === 1) {
        suggestion = {
            tone: 'info',
            icon: Sparkles,
            title: 'Primeiro pedido feito!',
            message: `Um cupom de "segunda compra" é a melhor forma de fazer ${first} voltar e virar cliente fiel.`,
            action: couponAction,
        };
    } else if (customer.total_orders >= 10) {
        suggestion = {
            tone: 'violet',
            icon: Crown,
            title: 'Cliente VIP',
            message: `${first} já fez ${number(customer.total_orders)} pedidos. Que tal agradecer com um cupom especial enviado no WhatsApp?`,
            action: couponAction,
        };
    } else {
        suggestion = {
            tone: 'success',
            icon: ThumbsUp,
            title: 'Cliente em dia',
            message: `Último pedido ${relativeDays(customer.last_order_at).toLowerCase()}.${customer.favourite_product ? ` O favorito é "${customer.favourite_product}". Vale destacar esse produto nas promoções.` : ''}`,
            action: null,
        };
    }
    const SuggestionIcon = suggestion?.icon;

    return (
        <OwnerLayout title={name}>
            <PageHeader
                back={{ href: '/dashboard/customers', label: 'Todos os clientes' }}
                title="Ficha do cliente"
                description="Pedidos, preferências, endereços e anotações de quem compra com você."
            />

            <div className="space-y-5">
                {/* ── Perfil ── */}
                <section className="relative animate-fade-up overflow-hidden rounded-2xl border border-border bg-card shadow-card">
                    <div className="relative flex flex-col gap-5 p-5 sm:flex-row sm:items-center sm:justify-between sm:p-6">
                        <div className="flex min-w-0 items-center gap-4">
                            <Avatar name={name} size="lg" className="size-16 text-xl shadow-card" />
                            <div className="min-w-0">
                                <h2 className="truncate text-xl font-bold tracking-tight text-foreground sm:text-2xl">{name}</h2>
                                <div className="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-muted-foreground">
                                    <span className="inline-flex items-center gap-1.5 tabular">
                                        <Phone className="size-3.5" />
                                        {formatPhone(customer.phone)}
                                    </span>
                                    {customer.email && (
                                        <a
                                            href={`mailto:${customer.email}`}
                                            className="inline-flex min-w-0 items-center gap-1.5 hover:text-foreground hover:underline"
                                        >
                                            <Mail className="size-3.5 shrink-0" />
                                            <span className="truncate">{customer.email}</span>
                                        </a>
                                    )}
                                    <span className="inline-flex items-center gap-1.5">
                                        <CalendarDays className="size-3.5" />
                                        Cliente desde {formatDateBR(customer.first_order_at ?? customer.created_at)}
                                    </span>
                                </div>
                                {segments.length > 0 && hasOrders && (
                                    <div className="mt-2.5 flex flex-wrap gap-1.5">
                                        {segments.map((s) => {
                                            const Icon = s.icon;
                                            return (
                                                <span
                                                    key={s.key}
                                                    title={s.hint}
                                                    className={cn(
                                                        'inline-flex h-6 items-center gap-1 rounded-full px-2.5 text-xs font-semibold',
                                                        toneChip[s.tone],
                                                    )}
                                                >
                                                    <Icon className="size-3" strokeWidth={2.4} />
                                                    {s.label}
                                                </span>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        </div>
                        <div className="flex flex-wrap gap-2 sm:shrink-0">
                            {wa && (
                                <Button
                                    variant="outline"
                                    render={<a href={wa} target="_blank" rel="noopener noreferrer" />}
                                    nativeButton={false}
                                    className="flex-1 sm:flex-none"
                                >
                                    <MessageCircle /> WhatsApp
                                </Button>
                            )}
                            <Button variant="outline" onClick={openEdit} className="flex-1 sm:flex-none">
                                <Pencil /> Editar
                            </Button>
                            <Slot name="customer.actions" customer={customer} />
                        </div>
                    </div>
                </section>

                {/* ── Sugestão ── */}
                {suggestion && SuggestionIcon && (
                    <div
                        className={cn(
                            'flex animate-fade-up flex-col gap-3 rounded-2xl p-4 stagger sm:flex-row sm:items-center',
                            toneChip[suggestion.tone],
                        )}
                        style={{ '--i': 1 } as CSSProperties}
                    >
                        <div className="flex min-w-0 flex-1 items-start gap-3">
                            <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-card/70">
                                <SuggestionIcon className="size-5" />
                            </span>
                            <div className="min-w-0">
                                <p className="flex items-center gap-1.5 text-sm font-semibold">
                                    <Lightbulb className="size-3.5 opacity-70" />
                                    {suggestion.title}
                                </p>
                                <p className="mt-0.5 text-sm leading-relaxed opacity-90">{suggestion.message}</p>
                            </div>
                        </div>
                        {suggestion.action && (
                            <div className="shrink-0 pl-13 sm:pl-0">
                                {'href' in suggestion.action ? (
                                    <Button variant="outline" size="sm" render={<Link href={suggestion.action.href} />} nativeButton={false}>
                                        {suggestion.action.label} <ChevronRight />
                                    </Button>
                                ) : 'external' in suggestion.action ? (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        render={<a href={suggestion.action.external} target="_blank" rel="noopener noreferrer" />}
                                        nativeButton={false}
                                    >
                                        {suggestion.action.label} <ChevronRight />
                                    </Button>
                                ) : (
                                    <Button variant="outline" size="sm" onClick={suggestion.action.onClick}>
                                        {suggestion.action.label} <ChevronRight />
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                )}

                {/* ── Indicadores ── */}
                <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                    <StatCard
                        label="Pedidos"
                        value={customer.total_orders}
                        icon={ShoppingBag}
                        tone="info"
                        hint="Pedidos que valeram: sem os cancelados e sem Pix que não foi pago."
                        footer={
                            customer.cancelled_orders > 0
                                ? `Fora ${plural(customer.cancelled_orders, 'cancelado', 'cancelados')}`
                                : plural(customer.paid_orders, 'pedido pago', 'pedidos pagos')
                        }
                        style={{ '--i': 2 } as CSSProperties}
                    />
                    <StatCard
                        label="Total gasto"
                        value={customer.total_spent}
                        format="money"
                        icon={Wallet}
                        tone="success"
                        hint="Soma dos pedidos deste cliente. Pedidos cancelados e Pix que não foi pago ficam de fora."
                        footer="Sem pedidos cancelados"
                        style={{ '--i': 3 } as CSSProperties}
                    />
                    <StatCard
                        label="Ticket médio"
                        value={customer.avg_ticket}
                        format="money"
                        icon={Receipt}
                        tone="violet"
                        footer="Valor médio por pedido"
                        style={{ '--i': 4 } as CSSProperties}
                    />
                    <InfoStat
                        label="Último pedido"
                        value={!customer.last_order_at ? '-' : daysAgo <= 0 ? 'Hoje' : daysAgo === 1 ? 'Ontem' : `${daysAgo} dias`}
                        sub={
                            !customer.last_order_at
                                ? 'Nenhum pedido válido'
                                : daysAgo > 1
                                  ? `atrás · ${formatDateBR(customer.last_order_at)}`
                                  : formatDateBR(customer.last_order_at, true)
                        }
                        icon={Clock}
                        tone={daysAgo > AWAY_AFTER_DAYS ? 'warning' : 'brand'}
                        style={{ '--i': 5 } as CSSProperties}
                    />
                </div>

                {/* ── Preferências ── */}
                <Section
                    title="Preferências e hábitos"
                    description="O que esse cliente mais pede e como costuma pagar."
                    icon={Heart}
                    className="animate-fade-up stagger"
                    style={{ '--i': 6 } as CSSProperties}
                >
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
                        <Fact icon={Heart} tone="danger" label="Produto favorito" value={customer.favourite_product ?? 'Ainda não definido'} />
                        <Fact icon={CreditCard} tone="info" label="Pagamento preferido" value={customer.favourite_payment ?? '-'} />
                        <Fact
                            icon={Repeat}
                            tone="success"
                            label="Costuma pedir"
                            value={
                                customer.avg_frequency_days !== null
                                    ? customer.avg_frequency_days < 1
                                        ? 'Mais de 1 vez por dia'
                                        : `A cada ${Math.round(customer.avg_frequency_days)} dias`
                                    : hasOrders
                                      ? 'Só 1 pedido até agora'
                                      : '-'
                            }
                            sub={customer.avg_frequency_days !== null ? 'Média entre um pedido e outro' : undefined}
                        />
                        <Fact
                            icon={BarChart3}
                            tone="brand"
                            label="Este mês"
                            value={plural(customer.month_orders, 'pedido', 'pedidos')}
                            sub={customer.month_revenue > 0 ? `${money(customer.month_revenue)} em pedidos` : undefined}
                        />
                        <Fact
                            icon={Ban}
                            tone={customer.cancelled_orders > 0 ? 'warning' : 'neutral'}
                            label="Cancelados"
                            value={customer.cancelled_orders > 0 ? plural(customer.cancelled_orders, 'pedido', 'pedidos') : 'Nenhum'}
                            sub={customer.cancelled_orders > 0 ? 'Não entram no total gasto' : undefined}
                        />
                    </div>
                </Section>

                <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
                    {/* ── Histórico de pedidos ── */}
                    <Section
                        flush
                        title={
                            <span className="flex items-center gap-1.5">
                                Histórico de pedidos
                                <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-semibold text-muted-foreground tabular">
                                    {number(orders.total)}
                                </span>
                            </span>
                        }
                        description="Toque em um pedido para ver os detalhes."
                        icon={Package}
                        className="animate-fade-up stagger lg:col-span-2"
                        style={{ '--i': 7 } as CSSProperties}
                    >
                        {orders.data.length === 0 ? (
                            <EmptyState
                                compact
                                icon={ShoppingBag}
                                title="Nenhum pedido nesta página"
                                description="Os pedidos deste cliente vão aparecer aqui."
                            />
                        ) : (
                            <>
                                <div className="hidden md:block">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead className="pl-5">Pedido</TableHead>
                                                <TableHead>Status</TableHead>
                                                <TableHead>Pagamento</TableHead>
                                                <TableHead className={cn('text-right', !cashback && 'pr-5')}>Total</TableHead>
                                                {cashback && (
                                                    <TableHead className="pr-5 text-right">
                                                        <span className="inline-flex items-center gap-1">
                                                            Cashback
                                                            <HelpTip>
                                                                Valor que o cliente ganhou de volta neste pedido e até quando pode usar.
                                                            </HelpTip>
                                                        </span>
                                                    </TableHead>
                                                )}
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {orders.data.map((o) => (
                                                <TableRow
                                                    key={o.id}
                                                    className={cn('cursor-pointer hover:bg-accent/60', o.cancelled && 'text-muted-foreground')}
                                                    onClick={() => router.get(orderLink(o))}
                                                >
                                                    <TableCell className="pl-5 whitespace-normal">
                                                        <Link
                                                            href={orderLink(o)}
                                                            onClick={(e) => e.stopPropagation()}
                                                            className={cn(
                                                                'font-semibold tabular hover:underline focus-visible:underline focus-visible:outline-none',
                                                                o.cancelled ? 'text-muted-foreground' : 'text-foreground',
                                                            )}
                                                        >
                                                            #{o.order_number}
                                                        </Link>
                                                        <p className="text-xs text-muted-foreground">
                                                            {formatDateBR(o.created_at, true)} · {ORDER_TYPE_LABEL[o.order_type] ?? o.order_type}
                                                        </p>
                                                    </TableCell>
                                                    <TableCell>
                                                        {o.status ? (
                                                            <StatusPill color={o.status.color} label={o.status.name} />
                                                        ) : (
                                                            <span className="text-muted-foreground/60">-</span>
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="whitespace-normal">
                                                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                            <span className="text-muted-foreground">
                                                                {paymentName(o.payment_method, o.payment_method_label, '')}
                                                            </span>
                                                            <PaymentBadge status={o.payment_status} />
                                                        </div>
                                                    </TableCell>
                                                    <TableCell
                                                        className={cn(
                                                            'text-right font-semibold tabular',
                                                            !cashback && 'pr-5',
                                                            o.cancelled ? 'text-muted-foreground line-through' : 'text-foreground',
                                                        )}
                                                    >
                                                        {money(o.total)}
                                                    </TableCell>
                                                    {cashback && (
                                                        <TableCell className="pr-5 text-right">
                                                            {o.cashback_credited && o.cashback_amount > 0 ? (
                                                                <div className="flex flex-col items-end">
                                                                    <span className="font-semibold text-success-text tabular">
                                                                        +{money(o.cashback_amount)}
                                                                    </span>
                                                                    {o.cashback_expires && (
                                                                        <span className="text-[11px] text-muted-foreground">
                                                                            até {formatDateBR(o.cashback_expires)}
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            ) : (
                                                                <span className="text-muted-foreground/60">-</span>
                                                            )}
                                                        </TableCell>
                                                    )}
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>

                                <ul className="divide-y divide-border md:hidden">
                                    {orders.data.map((o) => (
                                        <li key={o.id}>
                                            <Link
                                                href={orderLink(o)}
                                                className="flex items-start justify-between gap-3 px-4 py-3.5 transition-colors active:bg-accent/60"
                                            >
                                                <div className="min-w-0">
                                                    <p
                                                        className={cn(
                                                            'font-semibold tabular',
                                                            o.cancelled ? 'text-muted-foreground' : 'text-foreground',
                                                        )}
                                                    >
                                                        #{o.order_number}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {formatDateBR(o.created_at, true)} · {ORDER_TYPE_LABEL[o.order_type] ?? o.order_type}
                                                    </p>
                                                    <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                                        {o.status && <StatusPill color={o.status.color} label={o.status.name} />}
                                                        <PaymentBadge status={o.payment_status} />
                                                    </div>
                                                </div>
                                                <div className="shrink-0 text-right">
                                                    <p
                                                        className={cn(
                                                            'font-bold tabular',
                                                            o.cancelled ? 'text-muted-foreground line-through' : 'text-foreground',
                                                        )}
                                                    >
                                                        {money(o.total)}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {paymentName(o.payment_method, o.payment_method_label, '')}
                                                    </p>
                                                    {cashback && o.cashback_credited && o.cashback_amount > 0 && (
                                                        <p className="mt-1 text-xs font-semibold text-success-text tabular">
                                                            +{money(o.cashback_amount)} cashback
                                                        </p>
                                                    )}
                                                </div>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>

                                {orders.last_page > 1 && (
                                    <div className="border-t border-border px-4 py-3.5 sm:px-5">
                                        <Pagination
                                            currentPage={orders.current_page}
                                            lastPage={orders.last_page}
                                            total={orders.total}
                                            from={orders.from}
                                            to={orders.to}
                                            noun="pedidos"
                                        />
                                    </div>
                                )}
                            </>
                        )}
                    </Section>

                    <div className="space-y-5">
                        {/* ── Observações ── */}
                        <Section
                            title={
                                <span className="flex items-center gap-1.5">
                                    Observações
                                    <HelpTip>Anotações da equipe sobre o cliente. O cliente não vê.</HelpTip>
                                </span>
                            }
                            icon={StickyNote}
                            action={
                                <Button size="sm" variant="ghost" onClick={openEdit}>
                                    <Pencil /> {customer.notes ? 'Editar' : 'Anotar'}
                                </Button>
                            }
                            className="animate-fade-up stagger"
                            style={{ '--i': 8 } as CSSProperties}
                        >
                            {customer.notes ? (
                                <p className="text-sm leading-relaxed break-words whitespace-pre-line text-foreground">{customer.notes}</p>
                            ) : (
                                <p className="text-sm leading-relaxed text-muted-foreground">
                                    Anote o que a equipe precisa lembrar: alergias, preferências, ponto de referência, combinados.
                                </p>
                            )}
                        </Section>

                        {/* ── Promoções no WhatsApp (SAIR / VOLTAR) ── */}
                        {customer.marketing && <MarketingOptOut customerId={customer.id} state={customer.marketing} />}

                        <Slot name="customer.loyalty" customer={customer} />
                        {/* ── Saldo (núcleo, só leitura) e cashback (extensão Cashback: o encaixe customer.wallet mostra o saldo com as ações) ── */}
                        {customer.wallet && !(cashback && walletSlot) && <CustomerWallet wallet={customer.wallet} />}
                        <LockedFeature
                            module="cashback"
                            product="addon"
                            title="Saldo e cashback"
                            description="Devolva parte de cada compra como saldo, dê crédito de presente e veja o saldo de cada cliente."
                            slot="customer.wallet"
                            slotProps={{ customer, credits }}
                            compact={!!customer.wallet}
                            className="animate-fade-up stagger"
                        />

                        {/* ── Endereços ── */}
                        <Section
                            title={
                                <span className="flex items-center gap-1.5">
                                    Endereços salvos
                                    {addresses.length > 0 && (
                                        <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-semibold text-muted-foreground tabular">
                                            {addresses.length}
                                        </span>
                                    )}
                                </span>
                            }
                            icon={MapPin}
                            className="animate-fade-up stagger"
                            style={{ '--i': 9 } as CSSProperties}
                        >
                            {addresses.length === 0 ? (
                                <p className="text-sm leading-relaxed text-muted-foreground">
                                    Nenhum endereço salvo. Quando o cliente pede para entrega, o endereço fica guardado aqui para os próximos pedidos.
                                </p>
                            ) : (
                                <ul className="space-y-2.5">
                                    {addresses.map((addr) => (
                                        <li key={addr.id} className="flex items-start gap-3 rounded-xl border border-border p-3.5">
                                            <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                                                {addr.is_default ? <Home className="size-4" /> : <MapPin className="size-4" />}
                                            </span>
                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <p className="text-sm font-semibold text-foreground">{addr.label}</p>
                                                    {addr.is_default && <Badge variant="brand">Principal</Badge>}
                                                </div>
                                                <p className="mt-0.5 text-xs leading-relaxed break-words text-muted-foreground">
                                                    {[addr.street, addr.number].filter(Boolean).join(', ')}
                                                    {addr.complement ? ` (${addr.complement})` : ''}
                                                </p>
                                                <p className="text-xs leading-relaxed text-muted-foreground">
                                                    {[addr.bairro, addr.city, addr.state].filter(Boolean).join(' · ')}
                                                    {addr.cep ? ` · CEP ${addr.cep.replace(/^(\d{5})(\d{3})$/, '$1-$2')}` : ''}
                                                </p>
                                                {addr.reference && (
                                                    <p className="text-xs leading-relaxed text-muted-foreground">Referência: {addr.reference}</p>
                                                )}
                                            </div>
                                            <Button
                                                variant="ghost"
                                                size="icon-sm"
                                                onClick={() => removeAddress(addr)}
                                                aria-label={`Remover endereço ${addr.label}`}
                                                className="shrink-0 hover:bg-danger-soft hover:text-danger-text"
                                            >
                                                <Trash2 />
                                            </Button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Section>

                        {/* ── Apagar os dados pessoais (LGPD) ── */}
                        <PersonalData customerId={customer.id} name={customer.name} style={{ '--i': 10 } as CSSProperties} />
                    </div>
                </div>
            </div>

            {/* ── Editar cliente ── */}
            <Dialog open={editOpen} onOpenChange={(open) => !saving && setEditOpen(open)}>
                {/* 678px de altura no celular: em tela mais baixa (667px) passaria da tela sem rolar. */}
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Editar cliente</DialogTitle>
                        <DialogDescription>O nome que você escolher aqui não muda mais quando o cliente fizer pedidos.</DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            submitEdit();
                        }}
                        className="grid grid-cols-1 gap-4"
                    >
                        <Field label="Nome" htmlFor="customer_name" required error={errors.name}>
                            <Input
                                id="customer_name"
                                value={form.name}
                                maxLength={120}
                                autoFocus
                                onChange={(e) => set('name', e.target.value)}
                                placeholder="Nome do cliente"
                            />
                        </Field>
                        <Field
                            label="Telefone"
                            htmlFor="customer_phone"
                            required
                            error={errors.phone}
                            hint="Mudou de número? Os pedidos passam para o número novo. Se ele já tiver cadastro, os dois viram um só."
                        >
                            <PhoneInput id="customer_phone" value={form.phone} onChange={(v) => set('phone', v)} placeholder="(11) 99999-9999" />
                        </Field>
                        <Field label="E-mail" htmlFor="customer_email" optional error={errors.email}>
                            <Input
                                id="customer_email"
                                type="email"
                                inputMode="email"
                                value={form.email}
                                maxLength={190}
                                onChange={(e) => set('email', e.target.value)}
                                placeholder="cliente@email.com"
                            />
                        </Field>
                        {askEmail && (
                            <label className="flex cursor-pointer items-start gap-3 rounded-xl bg-subtle px-3.5 py-3">
                                <Switch size="sm" className="mt-0.5" checked={confirmEmail} onCheckedChange={setConfirmEmail} aria-label="E-mail confirmado" />
                                <span className="min-w-0 text-sm">
                                    <span className="block font-medium text-foreground">Confirmei que este e-mail é do cliente</span>
                                    <span className="mt-0.5 block text-muted-foreground">
                                        Ele foi digitado num pedido. O WordPress só exporta ou apaga dados pessoais pelo e-mail depois que você confirmar com
                                        o cliente, pelo telefone.
                                    </span>
                                </span>
                            </label>
                        )}
                        <Field
                            label="Observações"
                            htmlFor="customer_notes"
                            optional
                            error={errors.notes}
                            hint={`Só a equipe vê. ${number(form.notes.length)}/${number(NOTES_MAX)} caracteres.`}
                        >
                            <Textarea
                                id="customer_notes"
                                rows={4}
                                value={form.notes}
                                maxLength={NOTES_MAX}
                                onChange={(e) => set('notes', e.target.value)}
                                placeholder="Ex.: alérgico a camarão; prefere que toque o interfone 12."
                            />
                        </Field>
                        <DialogFooter>
                            <Button type="button" variant="ghost" onClick={() => setEditOpen(false)} disabled={saving}>
                                Cancelar
                            </Button>
                            <Button type="submit" variant="brand" disabled={saving || form.name.trim().length < 2 || digits(form.phone).length < 10}>
                                {saving ? 'Salvando…' : 'Salvar'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </OwnerLayout>
    );
}
