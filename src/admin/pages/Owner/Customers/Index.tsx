import { useMemo, useState, type CSSProperties } from 'react';
import { router, usePage, Link } from '@inertiajs/react';
import OwnerLayout from '@/layouts/OwnerLayout';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    CalendarRange,
    ChevronRight,
    Download,
    Eye,
    Lightbulb,
    MessageCircle,
    MoreHorizontal,
    Pencil,
    Receipt,
    ShoppingBag,
    SlidersHorizontal,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import {
    EmptyState,
    Field,
    HelpTip,
    PageHeader,
    Pagination,
    SearchInput,
    Section,
    Segmented,
    StatCard,
    toneChip,
    type SegmentOption,
} from '@/components/panel';
import { Slot } from '@/app/slots';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PhoneInput } from '@/components/ui/phone-input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn } from '@/lib/utils';
import { money, number, plural } from '@/lib/format';
import {
    AWAY_AFTER_DAYS,
    SEGMENTS,
    customerSegments,
    daysSince,
    formatDateBR,
    formatPhone,
    planFeatures,
    relativeDays,
    whatsappUrl,
    type Segment,
    type SegmentKey,
} from './customer-utils';

interface Customer {
    id: number;
    customer_name: string | null;
    customer_phone: string;
    total_orders: number;
    paid_orders?: number;
    total_spent: number;
    avg_ticket: number;
    last_order_at: string | null;
    first_order_at: string | null;
}

interface PaginatedCustomers {
    data: Customer[];
    current_page: number;
    last_page: number;
    per_page: number;
    from: number | null;
    to: number | null;
    total: number;
}

interface GlobalStats {
    total_customers: number;
    total_orders: number;
    total_revenue: number;
    paid_orders: number;
}

interface Filters {
    search?: string | null;
    date_from?: string | null;
    date_to?: string | null;
    min_orders?: number | null;
    sort_by: string;
    sort_dir: string;
    segment?: SegmentKey | null;
}

type SegmentCounts = Record<'all' | SegmentKey, number>;

interface Props {
    customers: PaginatedCustomers;
    globalStats: GlobalStats;
    filters: Filters;
    segments?: SegmentCounts;
    export_url?: string;
}

const SORT_LABELS: Record<string, string> = {
    'total_orders:desc': 'Mais pedidos',
    'total_orders:asc': 'Menos pedidos',
    'total_spent:desc': 'Quem mais gastou',
    'total_spent:asc': 'Quem menos gastou',
    'last_order_at:desc': 'Pediu mais recentemente',
    'last_order_at:asc': 'Sem pedir há mais tempo',
    'first_order_at:desc': 'Clientes mais novos',
    'first_order_at:asc': 'Clientes mais antigos',
    'customer_name:asc': 'Nome (A-Z)',
    'customer_name:desc': 'Nome (Z-A)',
};

function SegmentChip({ segment, size = 'sm' }: { segment: Segment; size?: 'xs' | 'sm' }) {
    const Icon = segment.icon;
    return (
        <span
            title={segment.hint}
            className={cn(
                'inline-flex items-center gap-1 rounded-full font-semibold whitespace-nowrap',
                size === 'xs' ? 'h-5 px-1.5 text-[10px]' : 'h-6 px-2 text-[11px]',
                toneChip[segment.tone],
            )}
        >
            <Icon className={size === 'xs' ? 'size-2.5' : 'size-3'} strokeWidth={2.4} />
            {segment.label}
        </span>
    );
}

function SortHeader({
    column,
    children,
    align = 'left',
    sortBy,
    sortDir,
    onSort,
}: {
    column: string;
    children: string;
    align?: 'left' | 'right' | 'center';
    sortBy: string;
    sortDir: string;
    onSort: (column: string) => void;
}) {
    const active = sortBy === column;
    const Icon = !active ? ArrowUpDown : sortDir === 'asc' ? ArrowUp : ArrowDown;
    return (
        <button
            type="button"
            onClick={() => onSort(column)}
            className={cn(
                'inline-flex items-center gap-1 rounded-md uppercase transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                active && 'text-foreground',
                align === 'right' && 'ml-auto',
                align === 'center' && 'mx-auto',
            )}
            aria-label={`Ordenar por ${children.toLowerCase()}`}
        >
            {children}
            <Icon className={cn('size-3', active ? 'text-brand' : 'text-muted-foreground/50')} />
        </button>
    );
}

function RowMenu({ c, onOpen, onEditPhone }: { c: Customer; onOpen: (c: Customer) => void; onEditPhone: (c: Customer) => void }) {
    const wa = whatsappUrl(c.customer_phone);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                render={
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label={`Ações para ${c.customer_name || 'cliente'}`}
                        onClick={(e) => e.stopPropagation()}
                    />
                }
            >
                <MoreHorizontal />
            </DropdownMenuTrigger>
            <DropdownMenuContent onClick={(e) => e.stopPropagation()}>
                <DropdownMenuItem onClick={() => onOpen(c)}>
                    <Eye /> Ver ficha do cliente
                </DropdownMenuItem>
                {wa && (
                    <DropdownMenuItem onClick={() => window.open(wa, '_blank', 'noopener')}>
                        <MessageCircle /> Chamar no WhatsApp
                    </DropdownMenuItem>
                )}
                <DropdownMenuSeparator />
                <DropdownMenuItem onClick={() => onEditPhone(c)}>
                    <Pencil /> Corrigir telefone
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

const digits = (v: string | null | undefined) => (v ?? '').replace(/\D/g, '').replace(/^55(?=\d{10,11}$)/, '');

export default function CustomersIndex({ customers, globalStats, filters, segments, export_url }: Props) {
    const { props: pageProps } = usePage();
    const features = planFeatures(pageProps as Record<string, unknown>);

    const [search, setSearch] = useState(filters.search ?? '');
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? '');
    const [dateTo, setDateTo] = useState(filters.date_to ?? '');
    const [minOrders, setMinOrders] = useState(filters.min_orders?.toString() ?? '');
    const [showFilters, setShowFilters] = useState(!!(filters.date_from || filters.date_to || filters.min_orders));

    // Corrigir telefone
    const [editingPhone, setEditingPhone] = useState<{ id: number; old: string; name: string } | null>(null);
    const [newPhone, setNewPhone] = useState('');
    const [phoneError, setPhoneError] = useState<string | null>(null);
    const [savingPhone, setSavingPhone] = useState(false);

    function handleSavePhone() {
        if (!editingPhone || !newPhone.trim()) return;
        setSavingPhone(true);
        setPhoneError(null);
        router.patch(
            `/dashboard/customers/${editingPhone.id}`,
            { phone: newPhone.trim() },
            {
                preserveScroll: true,
                onSuccess: () => setEditingPhone(null),
                onError: (errors) => {
                    const first = errors.phone ?? Object.values(errors)[0];
                    setPhoneError(typeof first === 'string' ? first : 'Não foi possível atualizar o telefone.');
                },
                onFinish: () => setSavingPhone(false),
            },
        );
    }

    function openEditPhone(c: Customer) {
        setEditingPhone({ id: c.id, old: c.customer_phone, name: c.customer_name || 'Cliente' });
        setNewPhone(c.customer_phone ? `+${c.customer_phone.replace(/\D/g, '')}` : '');
        setPhoneError(null);
    }

    function buildParams(overrides: Record<string, unknown> = {}) {
        const params: Record<string, unknown> = {
            search: search || undefined,
            date_from: dateFrom || undefined,
            date_to: dateTo || undefined,
            min_orders: minOrders ? parseInt(minOrders) : undefined,
            segment: filters.segment || undefined,
            sort_by: filters.sort_by,
            sort_dir: filters.sort_dir,
            ...overrides,
        };
        return Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== '')) as Record<
            string,
            string | number
        >;
    }

    function applyFilters(overrides: Record<string, unknown> = {}) {
        router.get('/dashboard/customers', buildParams(overrides), { preserveState: true, replace: true });
    }

    function clearFilters() {
        setSearch('');
        setDateFrom('');
        setDateTo('');
        setMinOrders('');
        router.get('/dashboard/customers', {}, { preserveState: true, replace: true });
    }

    function handleSort(column: string) {
        const newDir = filters.sort_by === column && filters.sort_dir === 'desc' ? 'asc' : 'desc';
        applyFilters({ sort_by: column, sort_dir: newDir });
    }

    function openCustomer(c: Customer) {
        router.get(`/dashboard/customers/${c.id}`);
    }

    const segment = filters.segment ?? null;
    const hasActiveFilters = !!(filters.search || filters.date_from || filters.date_to || filters.min_orders || segment);
    const advancedCount = [filters.date_from || filters.date_to, filters.min_orders].filter(Boolean).length;
    const sortValue = `${filters.sort_by}:${filters.sort_dir}`;

    const avgTicket = globalStats.paid_orders > 0 ? Math.round(globalStats.total_revenue / globalStats.paid_orders) : 0;
    const ordersPerCustomer = globalStats.total_customers > 0 ? globalStats.total_orders / globalStats.total_customers : 0;

    // CSV com a mesma busca, etiqueta, filtros e ordenação da tela.
    const exportHref = useMemo(() => {
        if (!export_url) return null;
        const params = new URLSearchParams();
        const current: Record<string, unknown> = {
            search: filters.search,
            date_from: filters.date_from,
            date_to: filters.date_to,
            min_orders: filters.min_orders,
            segment: filters.segment,
            sort_by: filters.sort_by,
            sort_dir: filters.sort_dir,
        };
        Object.entries(current).forEach(([k, v]) => {
            if (v !== undefined && v !== null && v !== '') params.set(k, String(v));
        });
        const qs = params.toString();
        return qs ? `${export_url}${export_url.includes('?') ? '&' : '?'}${qs}` : export_url;
    }, [export_url, filters]);

    const segmentOptions: SegmentOption<'all' | SegmentKey>[] = [
        { value: 'all', label: 'Todos', count: segments?.all },
        ...(Object.values(SEGMENTS).map((s) => ({
            value: s.key,
            label: s.key === 'away' ? 'Sumidos' : s.key === 'new' ? 'Novos' : s.key === 'frequent' ? 'Frequentes' : s.label,
            icon: s.icon,
            count: segments?.[s.key],
        })) as SegmentOption<'all' | SegmentKey>[]),
    ];

    // Dica contextual com base no que está na tela
    const tip = useMemo(() => {
        const rows = customers.data;
        const away = rows.filter((c) => daysSince(c.last_order_at) > AWAY_AFTER_DAYS);
        const awayVip = away.filter((c) => c.total_orders >= 4);
        const couponHref = features.coupons ? '/dashboard/coupons/create' : null;
        const campaignHref = features.campaigns ? '/dashboard/campaigns/create' : null;
        const action = couponHref
            ? { label: 'Criar um cupom para eles voltarem', href: couponHref }
            : campaignHref
              ? { label: 'Criar uma campanha', href: campaignHref }
              : null;

        if (awayVip.length > 0) {
            return {
                title: `${plural(awayVip.length, 'cliente fiel sumiu', 'clientes fiéis sumiram')}`,
                message: `Nesta lista há ${plural(awayVip.length, 'cliente', 'clientes')} que já ${awayVip.length === 1 ? 'pediu' : 'pediram'} várias vezes, mas não ${awayVip.length === 1 ? 'pede' : 'pedem'} há mais de ${AWAY_AFTER_DAYS} dias. Um cupom especial costuma trazer de volta.`,
                action,
            };
        }
        if (rows.length > 0 && segment !== 'away' && away.length >= Math.ceil(rows.length / 2)) {
            return {
                title: 'Muitos clientes sem pedir',
                message: `${plural(away.length, 'cliente', 'clientes')} desta lista não ${away.length === 1 ? 'pede' : 'pedem'} há mais de ${AWAY_AFTER_DAYS} dias. Uma promoção pode reativar essas pessoas.`,
                action,
            };
        }
        if (globalStats.total_customers >= 5 && ordersPerCustomer < 1.5) {
            return {
                title: 'A maioria pediu só uma vez',
                message:
                    'Cada cliente fez, em média, menos de 2 pedidos. Um cupom de "segunda compra" ajuda a transformar quem chegou agora em cliente fiel.',
                action,
            };
        }
        return null;
    }, [customers.data, features.coupons, features.campaigns, globalStats.total_customers, ordersPerCustomer, segment]);

    const isEmpty = customers.data.length === 0;
    const sortProps = { sortBy: filters.sort_by, sortDir: filters.sort_dir, onSort: handleSort };
    const segmentInfo = segment ? SEGMENTS[segment] : null;

    return (
        <OwnerLayout title="Clientes">
            <PageHeader
                icon={Users}
                title="Clientes"
                description="Todo mundo que já pediu na sua loja. Veja quem compra mais, quem chegou agora e quem sumiu. Toque em um cliente para ver a ficha completa."
                actions={
                    exportHref && globalStats.total_customers > 0 ? (
                        <Button variant="outline" render={<a href={exportHref} download />} nativeButton={false}>
                            <Download /> Exportar CSV
                        </Button>
                    ) : undefined
                }
            />

            <div className="space-y-5">
                {/* Indicadores gerais */}
                <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                    <StatCard
                        label="Clientes"
                        value={globalStats.total_customers}
                        icon={Users}
                        tone="brand"
                        footer="Pessoas diferentes que já pediram"
                        style={{ '--i': 0 } as CSSProperties}
                    />
                    <StatCard
                        label="Pedidos"
                        value={globalStats.total_orders}
                        icon={ShoppingBag}
                        tone="info"
                        footer={
                            ordersPerCustomer > 0
                                ? `${ordersPerCustomer.toLocaleString('pt-BR', { maximumFractionDigits: 1 })} por cliente, em média`
                                : 'Nenhum pedido ainda'
                        }
                        style={{ '--i': 1 } as CSSProperties}
                    />
                    <StatCard
                        label="Faturamento"
                        value={globalStats.total_revenue}
                        format="moneyCompact"
                        icon={Wallet}
                        tone="success"
                        hint="Soma dos pedidos de todos os clientes. Pedidos cancelados e Pix que não foi pago ficam de fora."
                        footer="Sem pedidos cancelados"
                        style={{ '--i': 2 } as CSSProperties}
                    />
                    <StatCard
                        label="Ticket médio"
                        value={avgTicket}
                        format="money"
                        icon={Receipt}
                        tone="violet"
                        hint="Quanto cada pedido rende, em média (sem contar os cancelados)."
                        footer="Valor médio por pedido"
                        style={{ '--i': 3 } as CSSProperties}
                    />
                </div>

                {/* Dica contextual */}
                {tip && (
                    <div
                        className="flex animate-fade-up items-start gap-3 rounded-2xl bg-info-soft p-4 text-info-text stagger"
                        style={{ '--i': 4 } as CSSProperties}
                    >
                        <Lightbulb className="mt-0.5 size-5 shrink-0" />
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-semibold">{tip.title}</p>
                            <p className="mt-0.5 text-sm leading-relaxed opacity-90">{tip.message}</p>
                            {tip.action && (
                                <Link
                                    href={tip.action.href}
                                    className="mt-2 inline-flex items-center gap-1 text-sm font-semibold underline-offset-4 hover:underline"
                                >
                                    {tip.action.label}
                                    <ChevronRight className="size-4" />
                                </Link>
                            )}
                        </div>
                    </div>
                )}

                {/* Busca, etiquetas, ordenação e filtros */}
                <div className="flex animate-fade-up flex-col gap-3 stagger" style={{ '--i': 5 } as CSSProperties}>
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <SearchInput
                            value={search}
                            onChange={setSearch}
                            onSearch={(v) => applyFilters({ search: v || undefined })}
                            debounce={450}
                            placeholder="Buscar por nome, telefone ou e-mail…"
                            aria-label="Buscar cliente por nome, telefone ou e-mail"
                            className="sm:max-w-sm"
                        />
                        <div className="flex items-center gap-2">
                            <Select
                                items={SORT_LABELS}
                                value={sortValue}
                                onValueChange={(v) => {
                                    if (!v) return;
                                    const [sort_by, sort_dir] = String(v).split(':');
                                    applyFilters({ sort_by, sort_dir });
                                }}
                            >
                                <SelectTrigger className="min-w-0 flex-1 sm:w-56 sm:flex-none" aria-label="Ordenar clientes">
                                    <ArrowUpDown className="text-muted-foreground" />
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(SORT_LABELS).map(([value, label]) => (
                                        <SelectItem key={value} value={value}>
                                            {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Button
                                type="button"
                                variant={showFilters || advancedCount > 0 ? 'secondary' : 'outline'}
                                onClick={() => setShowFilters((s) => !s)}
                                aria-expanded={showFilters}
                                className="shrink-0"
                            >
                                <SlidersHorizontal />
                                Filtros
                                {advancedCount > 0 && (
                                    <span className="flex size-5 items-center justify-center rounded-full bg-brand text-[10px] font-bold text-brand-foreground tabular">
                                        {advancedCount}
                                    </span>
                                )}
                            </Button>
                        </div>
                        {hasActiveFilters && (
                            <Button type="button" variant="ghost" size="sm" onClick={clearFilters} className="w-fit sm:ml-auto">
                                <X /> Limpar tudo
                            </Button>
                        )}
                    </div>

                    {segments && globalStats.total_customers > 0 && (
                        <div className="-mx-4 overflow-x-auto px-4 pb-1 scrollbar-hide sm:mx-0 sm:px-0 sm:pb-0">
                            <Segmented
                                value={segment ?? 'all'}
                                onChange={(v) => applyFilters({ segment: v === 'all' ? undefined : v })}
                                options={segmentOptions}
                                size="sm"
                            />
                        </div>
                    )}

                    {showFilters && (
                        <Section
                            title="Filtrar clientes"
                            description="Veja só quem pediu em um período ou quem já fez um número mínimo de pedidos."
                            icon={CalendarRange}
                            className="animate-fade-up"
                        >
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    applyFilters();
                                }}
                                className="grid grid-cols-1 gap-4 sm:grid-cols-3"
                            >
                                <Field label="Pediu a partir de" htmlFor="date_from">
                                    <Input
                                        id="date_from"
                                        type="date"
                                        value={dateFrom}
                                        max={dateTo || undefined}
                                        onChange={(e) => setDateFrom(e.target.value)}
                                    />
                                </Field>
                                <Field label="Pediu até" htmlFor="date_to">
                                    <Input
                                        id="date_to"
                                        type="date"
                                        value={dateTo}
                                        min={dateFrom || undefined}
                                        onChange={(e) => setDateTo(e.target.value)}
                                    />
                                </Field>
                                <Field label="Mínimo de pedidos" htmlFor="min_orders" hint="Ex.: 3 mostra só quem pediu 3 vezes ou mais.">
                                    <Input
                                        id="min_orders"
                                        type="number"
                                        min="0"
                                        inputMode="numeric"
                                        value={minOrders}
                                        onChange={(e) => setMinOrders(e.target.value)}
                                        placeholder="Qualquer quantidade"
                                    />
                                </Field>
                                <div className="flex flex-wrap justify-end gap-2 sm:col-span-3">
                                    {hasActiveFilters && (
                                        <Button type="button" variant="ghost" onClick={clearFilters}>
                                            Limpar filtros
                                        </Button>
                                    )}
                                    <Button type="submit">Aplicar filtros</Button>
                                </div>
                            </form>
                        </Section>
                    )}
                </div>

                {/* Lista */}
                <Section
                    flush
                    title={
                        <span className="flex items-center gap-1.5">
                            {segmentInfo
                                ? segment === 'away'
                                    ? 'Clientes sumidos'
                                    : `Clientes: ${segmentInfo.label}`
                                : hasActiveFilters
                                  ? 'Clientes encontrados'
                                  : 'Todos os clientes'}
                            <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-semibold text-muted-foreground tabular">
                                {number(customers.total)}
                            </span>
                        </span>
                    }
                    description={segmentInfo?.hint}
                    action={
                        <span className="hidden items-center gap-1.5 text-xs text-muted-foreground sm:flex">
                            O que significam as etiquetas?
                            <HelpTip>
                                <span className="flex flex-col gap-1.5">
                                    {Object.values(SEGMENTS).map((s) => (
                                        <span key={s.key}>
                                            <strong>{s.label}:</strong> {s.hint}
                                        </span>
                                    ))}
                                </span>
                            </HelpTip>
                        </span>
                    }
                    className="animate-fade-up stagger"
                    style={{ '--i': 6 } as CSSProperties}
                >
                    {isEmpty ? (
                        <EmptyState
                            icon={Users}
                            title={hasActiveFilters ? 'Nenhum cliente encontrado' : 'Seus clientes vão aparecer aqui'}
                            description={
                                hasActiveFilters
                                    ? 'Nenhum cliente combina com a busca ou os filtros. Tente outro nome, telefone ou período.'
                                    : 'Assim que alguém fizer o primeiro pedido, você verá aqui o nome, o telefone e quanto essa pessoa já gastou.'
                            }
                            action={
                                hasActiveFilters ? (
                                    <Button variant="outline" onClick={clearFilters}>
                                        <X /> Limpar filtros
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <>
                            {/* Desktop: tabela */}
                            <div className="hidden md:block">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className="pl-5">
                                                <SortHeader column="customer_name" {...sortProps}>
                                                    Cliente
                                                </SortHeader>
                                            </TableHead>
                                            <TableHead>Telefone</TableHead>
                                            <TableHead className="text-center">
                                                <SortHeader column="total_orders" align="center" {...sortProps}>
                                                    Pedidos
                                                </SortHeader>
                                            </TableHead>
                                            <TableHead className="text-right">
                                                <SortHeader column="total_spent" align="right" {...sortProps}>
                                                    Total gasto
                                                </SortHeader>
                                            </TableHead>
                                            <TableHead className="hidden text-right xl:table-cell">Ticket médio</TableHead>
                                            {/* Colunas das extensões (ex.: Cashback), antes de "Cliente desde". */}
                                            <Slot name="customers.columns" part="head" />
                                            <TableHead className="hidden 2xl:table-cell">
                                                <SortHeader column="first_order_at" {...sortProps}>
                                                    Cliente desde
                                                </SortHeader>
                                            </TableHead>
                                            <TableHead>
                                                <SortHeader column="last_order_at" {...sortProps}>
                                                    Último pedido
                                                </SortHeader>
                                            </TableHead>
                                            <TableHead className="w-12 pr-4">
                                                <span className="sr-only">Ações</span>
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {customers.data.map((c) => {
                                            const segs = customerSegments(c);
                                            const away = daysSince(c.last_order_at) > AWAY_AFTER_DAYS;
                                            return (
                                                <TableRow
                                                    key={c.id}
                                                    className="group cursor-pointer hover:bg-accent/60"
                                                    onClick={() => openCustomer(c)}
                                                >
                                                    <TableCell className="pl-5">
                                                        <div className="flex items-center gap-3">
                                                            <Avatar name={c.customer_name || 'Cliente'} size="sm" />
                                                            <div className="min-w-0">
                                                                <Link
                                                                    href={`/dashboard/customers/${c.id}`}
                                                                    onClick={(e) => e.stopPropagation()}
                                                                    className="block max-w-[14rem] truncate font-semibold text-foreground hover:underline focus-visible:underline focus-visible:outline-none"
                                                                >
                                                                    {c.customer_name || 'Cliente sem nome'}
                                                                </Link>
                                                                {segs.length > 0 && (
                                                                    <div className="mt-1 flex flex-wrap gap-1">
                                                                        {segs.map((s) => (
                                                                            <SegmentChip key={s.key} segment={s} size="xs" />
                                                                        ))}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-muted-foreground tabular">{formatPhone(c.customer_phone)}</TableCell>
                                                    <TableCell className="text-center">
                                                        <span className="inline-flex h-6 min-w-6 items-center justify-center rounded-full bg-muted px-2 text-xs font-bold text-foreground tabular">
                                                            {c.total_orders}
                                                        </span>
                                                    </TableCell>
                                                    <TableCell className="text-right font-semibold text-foreground tabular">
                                                        {money(c.total_spent)}
                                                    </TableCell>
                                                    <TableCell className="hidden text-right text-muted-foreground tabular xl:table-cell">
                                                        {money(c.avg_ticket)}
                                                    </TableCell>
                                                    <Slot name="customers.columns" part="cell" customer={c} />
                                                    <TableCell className="hidden text-muted-foreground 2xl:table-cell">
                                                        {formatDateBR(c.first_order_at)}
                                                    </TableCell>
                                                    <TableCell>
                                                        <span
                                                            className={cn(
                                                                'text-sm',
                                                                away ? 'font-medium text-warning-text' : 'text-muted-foreground',
                                                            )}
                                                            title={formatDateBR(c.last_order_at, true)}
                                                        >
                                                            {relativeDays(c.last_order_at)}
                                                        </span>
                                                    </TableCell>
                                                    <TableCell className="pr-4 text-right" onClick={(e) => e.stopPropagation()}>
                                                        <RowMenu c={c} onOpen={openCustomer} onEditPhone={openEditPhone} />
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })}
                                    </TableBody>
                                </Table>
                            </div>

                            {/* Celular: cartões */}
                            <ul className="divide-y divide-border md:hidden">
                                {customers.data.map((c) => {
                                    const segs = customerSegments(c);
                                    const away = daysSince(c.last_order_at) > AWAY_AFTER_DAYS;
                                    return (
                                        <li key={c.id} className="relative">
                                            <Link
                                                href={`/dashboard/customers/${c.id}`}
                                                className="flex w-full items-start gap-3 px-4 py-4 pr-14 text-left transition-colors focus-visible:bg-accent/60 focus-visible:outline-none active:bg-accent/60"
                                            >
                                                <Avatar name={c.customer_name || 'Cliente'} />
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate font-semibold text-foreground">{c.customer_name || 'Cliente sem nome'}</p>
                                                    <p className="text-xs text-muted-foreground tabular">{formatPhone(c.customer_phone)}</p>
                                                    {segs.length > 0 && (
                                                        <div className="mt-1.5 flex flex-wrap gap-1">
                                                            {segs.map((s) => (
                                                                <SegmentChip key={s.key} segment={s} size="xs" />
                                                            ))}
                                                        </div>
                                                    )}
                                                    <dl className="mt-3 grid grid-cols-3 gap-2 text-xs">
                                                        <div>
                                                            <dt className="text-muted-foreground">Pedidos</dt>
                                                            <dd className="mt-0.5 font-bold text-foreground tabular">{c.total_orders}</dd>
                                                        </div>
                                                        <div>
                                                            <dt className="text-muted-foreground">Gastou</dt>
                                                            <dd className="mt-0.5 font-bold text-foreground tabular">{money(c.total_spent)}</dd>
                                                        </div>
                                                        <div>
                                                            <dt className="text-muted-foreground">Último</dt>
                                                            <dd
                                                                className={cn('mt-0.5 font-semibold', away ? 'text-warning-text' : 'text-foreground')}
                                                            >
                                                                {relativeDays(c.last_order_at)}
                                                            </dd>
                                                        </div>
                                                    </dl>
                                                </div>
                                            </Link>
                                            <div className="absolute top-3 right-3">
                                                <RowMenu c={c} onOpen={openCustomer} onEditPhone={openEditPhone} />
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>

                            <div className="border-t border-border px-4 py-3.5 sm:px-5">
                                <Pagination
                                    currentPage={customers.current_page}
                                    lastPage={customers.last_page}
                                    total={customers.total}
                                    from={customers.from}
                                    to={customers.to}
                                    noun={customers.total === 1 ? 'cliente' : 'clientes'}
                                />
                            </div>
                        </>
                    )}
                </Section>
            </div>

            {/* Corrigir telefone */}
            <Dialog open={!!editingPhone} onOpenChange={(open) => !open && !savingPhone && setEditingPhone(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Corrigir telefone</DialogTitle>
                        <DialogDescription>
                            Cliente: <strong className="text-foreground">{editingPhone?.name}</strong> · atual {formatPhone(editingPhone?.old)}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            handleSavePhone();
                        }}
                        className="grid grid-cols-1 gap-5"
                    >
                        <Field
                            label="Novo telefone"
                            htmlFor="new_phone"
                            error={phoneError}
                            hint="Os pedidos deste cliente passam para o número novo. Se o número já tiver cadastro, os dois viram um só."
                        >
                            <PhoneInput
                                id="new_phone"
                                autoFocus
                                value={newPhone}
                                onChange={(v) => {
                                    setNewPhone(v);
                                    setPhoneError(null);
                                }}
                                placeholder="(11) 99999-9999"
                            />
                        </Field>
                        <DialogFooter>
                            <Button type="button" variant="ghost" onClick={() => setEditingPhone(null)} disabled={savingPhone}>
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={savingPhone || !newPhone.trim() || digits(newPhone) === digits(editingPhone?.old)}>
                                {savingPhone ? 'Salvando…' : 'Salvar telefone'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </OwnerLayout>
    );
}
