import { useEffect, useMemo, useRef, useState, type CSSProperties, type MouseEvent } from 'react';
import { Link, router } from '@inertiajs/react';
import { currentUrl } from '@/lib/inertia';
import { ArrowRight, Ban, Columns3, Eye, FilterX, History, List, MoreHorizontal, ReceiptText, SlidersHorizontal, Trash2, X } from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { toast } from '@/components/ui/toast-notification';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Avatar } from '@/components/ui/avatar';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { EmptyState, PageHeader, Pagination, SearchInput, Section, Segmented, StatusPill, StickyActions } from '@/components/panel';
import { money, plural } from '@/lib/format';
import { cn } from '@/lib/utils';
import { Kanban } from './Kanban';
import { nextStatusOf } from './OrderShared';
import { ORDER_TYPE_ICON, PeriodFilter, friendlyDateTime, orderTypeLabel, paymentLabel } from './history/shared';

interface OrderStatus {
    id: number;
    name: string;
    slug?: string;
    color: string;
    /** O controller do histórico hoje não envia estas flags; elas são completadas com os dados dos pedidos. */
    is_terminal?: boolean;
    is_cancellation?: boolean;
    sort_order?: number;
}

interface HistoryOrder {
    id: number;
    order_number: number;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    status: { id: number; name: string; color: string; is_terminal: boolean; is_cancellation: boolean } | null;
    subtotal: number;
    delivery_fee: number;
    total: number;
    payment_method: string;
    /** Nome da forma (servidor, com o das formas de extensões). */
    payment_method_label?: string;
    payment_status: string;
    /** Etapa do "Avançar" pelo tipo do pedido (servidor: Statuses::next). */
    next_status_id?: number | null;
    customer_name: string | null;
    customer_phone: string | null;
    customer: { name: string; phone: string } | null;
    created_at: string;
    created_by?: { id: number; name: string; role: string } | null;
    table?: { id: number; number: string; name: string | null } | null;
}

interface FilterState {
    status_id?: number | string;
    order_type?: string;
    payment_method?: string;
    date_from?: string;
    date_to?: string;
    search?: string;
}

type Filters = Record<'status_id' | 'order_type' | 'payment_method' | 'date_from' | 'date_to' | 'search', string>;

interface PaginatedOrders {
    data: HistoryOrder[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: { url: string | null; label: string; active: boolean }[];
}

interface Props {
    orders: PaginatedOrders;
    statuses: OrderStatus[];
    filters: FilterState;
    /** Formas do filtro (servidor: as do núcleo e as de extensões que já têm pedidos). */
    paymentMethods?: { value: string; label: string }[];
}

const TYPE_OPTIONS: Record<string, string> = {
    all: 'Todos os tipos',
    delivery: 'Entrega',
    pickup: 'Retirada',
    dine_in: 'No local / mesa',
};

const PAYMENT_OPTIONS: Record<string, string> = {
    all: 'Todos os pagamentos',
    pix: 'PIX',
    cash: 'Dinheiro',
    credit_card: 'Cartão de crédito',
    debit_card: 'Cartão de débito',
    card_on_delivery: 'Cartão na entrega',
    pix_on_delivery: 'PIX na entrega',
    store_credit: 'Crédito da loja',
};

const EMPTY_FILTERS: Filters = { status_id: '', order_type: '', payment_method: '', date_from: '', date_to: '', search: '' };

function customerName(order: HistoryOrder): string | null {
    return order.customer_name ?? order.customer?.name ?? null;
}

/** Menu "⋯" de cada pedido. */
function OrderActions({
    order,
    nextName,
    canCancel,
    onOpen,
    onAdvance,
    onCancel,
}: {
    order: HistoryOrder;
    nextName?: string;
    canCancel: boolean;
    onOpen: () => void;
    onAdvance: () => void;
    onCancel: () => void;
}) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger render={<Button variant="ghost" size="icon-sm" aria-label={`Ações do pedido #${order.order_number}`} />}>
                <MoreHorizontal />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onClick={onOpen}>
                    <Eye />
                    Ver detalhes
                </DropdownMenuItem>
                {nextName && (
                    <DropdownMenuItem onClick={onAdvance}>
                        <ArrowRight />
                        Mover para “{nextName}”
                    </DropdownMenuItem>
                )}
                {canCancel && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem variant="destructive" onClick={onCancel}>
                            <Ban />
                            Cancelar pedido
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Endereço de outra página do histórico, com os filtros de agora (o painel vive depois do # no WordPress). */
function pageUrl(page: number): string {
    const [path, qs = ''] = currentUrl().split('?', 2);
    const params = new URLSearchParams(qs);
    if (page > 1) params.set('page', String(page));
    else params.delete('page');
    const query = params.toString();
    return `${path}${query ? `?${query}` : ''}`;
}

export default function OrdersIndex({ orders, statuses, filters, paymentMethods }: Props) {
    // Modo de visualização salvo no navegador
    const [viewMode, setViewMode] = useState<'list' | 'kanban'>(() => {
        if (typeof window !== 'undefined') {
            return (localStorage.getItem('orders_view_mode') as 'list' | 'kanban') ?? 'list';
        }
        return 'list';
    });

    useEffect(() => {
        localStorage.setItem('orders_view_mode', viewMode);
    }, [viewMode]);

    // Filtros (aplicados na hora em que mudam)
    const [form, setForm] = useState<Filters>({
        status_id: filters?.status_id ? String(filters.status_id) : '',
        order_type: filters?.order_type ?? '',
        payment_method: filters?.payment_method ?? '',
        date_from: filters?.date_from ?? '',
        date_to: filters?.date_to ?? '',
        search: filters?.search ?? '',
    });
    const [showFilters, setShowFilters] = useState(false);
    // Sempre lê os filtros mais recentes (a busca é aplicada com atraso e não pode desfazer outro filtro).
    const formRef = useRef(form);
    formRef.current = form;

    function applyFilters(patch: Partial<Filters>) {
        const next = { ...formRef.current, ...patch };
        formRef.current = next;
        setForm(next);
        const params: Record<string, string> = {};
        (Object.keys(next) as (keyof Filters)[]).forEach((key) => {
            if (next[key]) params[key] = next[key];
        });
        router.get('/dashboard/orders', params, { preserveState: true, preserveScroll: true });
    }

    function handleClearFilters() {
        formRef.current = EMPTY_FILTERS;
        setForm(EMPTY_FILTERS);
        router.get('/dashboard/orders', {}, { preserveState: true, preserveScroll: true });
    }

    // Formas do filtro: as do servidor (com as de extensões); sem elas, as do núcleo. A forma escolhida
    // aparece mesmo fora da lista (link antigo).
    const paymentOptions = useMemo<Record<string, string>>(() => {
        const base: Record<string, string> = paymentMethods?.length
            ? { all: PAYMENT_OPTIONS.all, ...Object.fromEntries(paymentMethods.map((m) => [m.value, m.label])) }
            : PAYMENT_OPTIONS;
        return form.payment_method && !(form.payment_method in base) ? { ...base, [form.payment_method]: form.payment_method } : base;
    }, [paymentMethods, form.payment_method]);

    const hasActiveFilters = !!(
        filters?.status_id ||
        filters?.order_type ||
        filters?.payment_method ||
        filters?.date_from ||
        filters?.date_to ||
        filters?.search
    );
    const activeFilterCount = [form.status_id, form.order_type, form.payment_method, form.date_from || form.date_to].filter(Boolean).length;

    // O controller só manda id/nome/cor das etapas. Completa as flags (final/cancelamento)
    // com o que vem junto dos pedidos, para nunca "avançar" um pedido para o cancelamento.
    const statusList = useMemo(() => {
        const known = new Map<number, { is_terminal: boolean; is_cancellation: boolean }>();
        for (const o of orders.data) {
            if (o.status) known.set(o.status.id, { is_terminal: !!o.status.is_terminal, is_cancellation: !!o.status.is_cancellation });
        }
        return statuses.map((s) => ({
            ...s,
            is_terminal: s.is_terminal ?? known.get(s.id)?.is_terminal ?? false,
            is_cancellation: s.is_cancellation ?? known.get(s.id)?.is_cancellation ?? false,
        }));
    }, [statuses, orders.data]);

    // Próximo passo pelo tipo do pedido (entrega pula "aguardando retirada"): a regra do servidor.
    function getNextStatus(order: HistoryOrder) {
        return nextStatusOf(order, statusList) ?? undefined;
    }

    const cancelStatus = statusList.find((s) => s.is_cancellation);

    function handleAdvance(order: HistoryOrder) {
        const next = getNextStatus(order);
        if (!next) return;
        router.patch(`/dashboard/orders/${order.id}/status`, { status_id: next.id }, { preserveScroll: true });
    }

    function handleCancel(order: HistoryOrder) {
        if (!cancelStatus) return;
        toast.confirm(`Cancelar o pedido #${order.order_number}? Isso não pode ser desfeito.`, () => {
            router.patch(`/dashboard/orders/${order.id}/status`, { status_id: cancelStatus.id }, { preserveScroll: true });
        });
    }

    // Seleção para exclusão em massa
    const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
    const [deleting, setDeleting] = useState(false);

    // Ao trocar de página/filtro, mantém selecionados só os pedidos que continuam visíveis.
    useEffect(() => {
        setSelectedIds((prev) => {
            if (prev.size === 0) return prev;
            const visible = new Set(orders.data.map((o) => o.id));
            const next = new Set([...prev].filter((id) => visible.has(id)));
            return next.size === prev.size ? prev : next;
        });
    }, [orders.data]);

    function toggleSelect(id: number) {
        setSelectedIds((prev) => {
            const next = new Set(prev);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });
    }

    function toggleSelectAll() {
        if (selectedIds.size === orders.data.length) {
            setSelectedIds(new Set());
        } else {
            setSelectedIds(new Set(orders.data.map((o) => o.id)));
        }
    }

    function handleBulkDelete() {
        if (selectedIds.size === 0) return;
        const count = selectedIds.size;
        toast.confirm(`Excluir ${plural(count, 'pedido', 'pedidos')}? Eles somem do histórico e dos relatórios. Isso não pode ser desfeito.`, () => {
            setDeleting(true);
            fetch('/dashboard/orders/bulk-delete', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content ?? '',
                    Accept: 'application/json',
                },
                body: JSON.stringify({ ids: Array.from(selectedIds) }),
            })
                .then(async (res) => {
                    if (res.ok) {
                        toast.success(count === 1 ? 'Pedido excluído.' : `${count} pedidos excluídos.`);
                        setSelectedIds(new Set());
                        router.reload();
                    } else {
                        const data = (await res.json().catch(() => null)) as { message?: string } | null;
                        toast.error(data?.message ?? 'Não foi possível excluir os pedidos. Tente de novo.');
                    }
                })
                .catch(() => toast.error('Sem conexão. Verifique sua internet e tente de novo.'))
                .finally(() => setDeleting(false));
        });
    }

    function openOrder(order: HistoryOrder) {
        router.visit(`/dashboard/orders/${order.id}`);
    }

    function handleRowClick(e: MouseEvent, order: HistoryOrder) {
        if ((e.target as HTMLElement).closest('a, button, input, label, [role="menuitem"], [role="menu"]')) return;
        openOrder(order);
    }

    const allSelected = orders.data.length > 0 && selectedIds.size === orders.data.length;
    const someSelected = selectedIds.size > 0 && !allSelected;

    const statusItems = useMemo(() => ({ all: 'Todas as etapas', ...Object.fromEntries(statuses.map((s) => [String(s.id), s.name])) }), [statuses]);

    function renderActions(order: HistoryOrder) {
        return (
            <OrderActions
                order={order}
                nextName={getNextStatus(order)?.name}
                canCancel={!!cancelStatus && !!order.status && !order.status.is_cancellation && !order.status.is_terminal}
                onOpen={() => openOrder(order)}
                onAdvance={() => handleAdvance(order)}
                onCancel={() => handleCancel(order)}
            />
        );
    }

    const isEmpty = orders.data.length === 0;

    return (
        <OwnerLayout title="Histórico de pedidos">
            <PageHeader
                icon={History}
                title="Histórico de pedidos"
                description={
                    <>
                        Todos os pedidos já feitos na loja, do mais novo para o mais antigo. Para acompanhar os pedidos de agora, em tempo real, use a
                        tela{' '}
                        <Link
                            href="/dashboard/gerenciar-pedidos"
                            className="font-medium text-foreground underline underline-offset-3 hover:text-brand-text"
                        >
                            Pedidos
                        </Link>
                        .
                    </>
                }
                actions={
                    <Segmented
                        value={viewMode}
                        onChange={setViewMode}
                        options={[
                            { value: 'list', label: 'Lista', icon: List },
                            { value: 'kanban', label: 'Quadro', icon: Columns3 },
                        ]}
                    />
                }
            />

            {/* Filtros */}
            <div className="mb-5 flex flex-col gap-2.5 animate-fade-up stagger lg:flex-row lg:items-center" style={{ '--i': 1 } as CSSProperties}>
                <div className="flex gap-2 lg:w-80 lg:shrink-0">
                    <SearchInput
                        value={form.search}
                        onChange={(v) => setForm((f) => ({ ...f, search: v }))}
                        onSearch={(v) => applyFilters({ search: v })}
                        debounce={450}
                        placeholder="Buscar nº do pedido ou cliente"
                        aria-label="Buscar pedido"
                    />
                    <Button
                        type="button"
                        variant="outline"
                        className="shrink-0 lg:hidden"
                        onClick={() => setShowFilters((v) => !v)}
                        aria-expanded={showFilters}
                    >
                        <SlidersHorizontal />
                        Filtros
                        {activeFilterCount > 0 && (
                            <span className="flex size-5 items-center justify-center rounded-full bg-brand text-[10px] font-bold text-brand-foreground tabular">
                                {activeFilterCount}
                            </span>
                        )}
                    </Button>
                </div>

                <div className={cn('grid-cols-2 gap-2 sm:grid-cols-4 lg:flex lg:flex-wrap lg:items-center', showFilters ? 'grid' : 'hidden lg:flex')}>
                    <PeriodFilter
                        from={form.date_from}
                        to={form.date_to}
                        onChange={(from, to) => applyFilters({ date_from: from, date_to: to })}
                        className="col-span-2 w-full sm:col-span-1 lg:w-auto"
                    />

                    <Select
                        items={statusItems}
                        value={form.status_id || 'all'}
                        onValueChange={(v) => applyFilters({ status_id: !v || v === 'all' ? '' : String(v) })}
                    >
                        <SelectTrigger
                            aria-label="Filtrar por etapa"
                            className={cn('w-full lg:w-auto lg:min-w-40', form.status_id && 'border-brand/40 bg-brand-soft/60')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Todas as etapas</SelectItem>
                            {statuses.map((s) => (
                                <SelectItem key={s.id} value={String(s.id)}>
                                    <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: s.color }} />
                                    {s.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        items={TYPE_OPTIONS}
                        value={form.order_type || 'all'}
                        onValueChange={(v) => applyFilters({ order_type: !v || v === 'all' ? '' : String(v) })}
                    >
                        <SelectTrigger
                            aria-label="Filtrar por tipo de pedido"
                            className={cn('w-full lg:w-auto lg:min-w-36', form.order_type && 'border-brand/40 bg-brand-soft/60')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {Object.entries(TYPE_OPTIONS).map(([value, label]) => (
                                <SelectItem key={value} value={value}>
                                    {label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        items={paymentOptions}
                        value={form.payment_method || 'all'}
                        onValueChange={(v) => applyFilters({ payment_method: !v || v === 'all' ? '' : String(v) })}
                    >
                        <SelectTrigger
                            aria-label="Filtrar por forma de pagamento"
                            className={cn('w-full lg:w-auto lg:min-w-44', form.payment_method && 'border-brand/40 bg-brand-soft/60')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {Object.entries(paymentOptions).map(([value, label]) => (
                                <SelectItem key={value} value={value}>
                                    {label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    {hasActiveFilters && (
                        <Button type="button" variant="ghost" onClick={handleClearFilters} className="col-span-2 sm:col-span-1">
                            <X />
                            Limpar filtros
                        </Button>
                    )}
                </div>
            </div>

            {isEmpty ? (
                <Section className="animate-fade-up stagger" style={{ '--i': 2 } as CSSProperties}>
                    {hasActiveFilters ? (
                        <EmptyState
                            icon={FilterX}
                            title="Nenhum pedido com esses filtros"
                            description="Tente outro período, outra etapa ou apague a busca para ver mais pedidos."
                            action={
                                <Button type="button" variant="outline" onClick={handleClearFilters}>
                                    <X />
                                    Limpar filtros
                                </Button>
                            }
                        />
                    ) : (
                        <EmptyState
                            icon={ReceiptText}
                            title="Nenhum pedido ainda"
                            description="Assim que sua loja receber pedidos (pelo site, pelo PDV ou nas mesas), eles aparecem aqui para consulta."
                            action={
                                <Button render={<Link href="/dashboard/pos" />} nativeButton={false}>
                                    Lançar uma venda no PDV
                                </Button>
                            }
                        />
                    )}
                </Section>
            ) : viewMode === 'list' ? (
                <Section
                    flush
                    title={plural(orders.total, 'pedido encontrado', 'pedidos encontrados')}
                    description={
                        hasActiveFilters ? 'Mostrando só os pedidos que batem com os filtros.' : 'Toque em um pedido para ver todos os detalhes.'
                    }
                    action={
                        <label className="flex cursor-pointer items-center gap-2 rounded-lg px-1 py-1 text-xs font-medium text-muted-foreground md:hidden">
                            <input
                                type="checkbox"
                                checked={allSelected}
                                ref={(el) => {
                                    if (el) el.indeterminate = someSelected;
                                }}
                                onChange={toggleSelectAll}
                                className="size-4 rounded border-border"
                            />
                            Selecionar todos
                        </label>
                    }
                    className="animate-fade-up stagger overflow-hidden"
                    style={{ '--i': 2 } as CSSProperties}
                >
                    {/* Tabela (computador) */}
                    <div className="hidden md:block">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-10 pr-0 pl-5">
                                        <input
                                            type="checkbox"
                                            aria-label="Selecionar todos os pedidos desta página"
                                            checked={allSelected}
                                            ref={(el) => {
                                                if (el) el.indeterminate = someSelected;
                                            }}
                                            onChange={toggleSelectAll}
                                            className="size-4 rounded border-border align-middle"
                                        />
                                    </TableHead>
                                    <TableHead>Pedido</TableHead>
                                    <TableHead>Cliente</TableHead>
                                    <TableHead>Tipo</TableHead>
                                    <TableHead className="hidden lg:table-cell">Pagamento</TableHead>
                                    <TableHead>Etapa</TableHead>
                                    <TableHead className="hidden xl:table-cell">Lançado por</TableHead>
                                    <TableHead className="text-right">Total</TableHead>
                                    <TableHead className="w-12 pr-5">
                                        <span className="sr-only">Ações</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {orders.data.map((order) => {
                                    const TypeIcon = ORDER_TYPE_ICON[order.order_type] ?? ReceiptText;
                                    const name = customerName(order);
                                    const selected = selectedIds.has(order.id);
                                    const cancelled = !!order.status?.is_cancellation;
                                    return (
                                        <TableRow
                                            key={order.id}
                                            onClick={(e) => handleRowClick(e, order)}
                                            data-state={selected ? 'selected' : undefined}
                                            className={cn('cursor-pointer hover:bg-accent/60', cancelled && 'text-muted-foreground')}
                                        >
                                            <TableCell className="pr-0 pl-5" onClick={(e) => e.stopPropagation()}>
                                                <input
                                                    type="checkbox"
                                                    aria-label={`Selecionar pedido #${order.order_number}`}
                                                    checked={selected}
                                                    onChange={() => toggleSelect(order.id)}
                                                    className="size-4 rounded border-border align-middle"
                                                />
                                            </TableCell>
                                            <TableCell>
                                                <Link
                                                    href={`/dashboard/orders/${order.id}`}
                                                    className={cn(
                                                        'font-bold text-foreground tabular hover:text-brand-text',
                                                        cancelled && 'line-through decoration-muted-foreground/50',
                                                    )}
                                                >
                                                    #{order.order_number}
                                                </Link>
                                                <p className="mt-0.5 text-xs text-muted-foreground tabular">{friendlyDateTime(order.created_at)}</p>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex max-w-56 items-center gap-2.5">
                                                    <Avatar name={name ?? '?'} size="sm" />
                                                    <span
                                                        className={cn(
                                                            'truncate font-medium',
                                                            name ? 'text-foreground' : 'text-muted-foreground italic',
                                                        )}
                                                    >
                                                        {name ?? 'Sem nome'}
                                                    </span>
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center gap-1.5 text-muted-foreground">
                                                    <TypeIcon className="size-4 shrink-0" />
                                                    <span className="text-foreground">{orderTypeLabel(order.order_type)}</span>
                                                    {order.table && (
                                                        <Badge variant="violet" className="ml-1">
                                                            Mesa {order.table.number}
                                                        </Badge>
                                                    )}
                                                </div>
                                            </TableCell>
                                            <TableCell className="hidden text-muted-foreground lg:table-cell">
                                                {paymentLabel(order.payment_method, order.payment_method_label)}
                                            </TableCell>
                                            <TableCell>
                                                {order.status ? (
                                                    <StatusPill color={order.status.color} label={order.status.name} />
                                                ) : (
                                                    <span className="text-muted-foreground">-</span>
                                                )}
                                            </TableCell>
                                            <TableCell className="hidden xl:table-cell">
                                                {order.created_by ? (
                                                    <span className="inline-flex items-center gap-1.5 text-muted-foreground">
                                                        {order.created_by.name}
                                                        {order.created_by.role === 'employee' && <Badge variant="secondary">Funcionário</Badge>}
                                                    </span>
                                                ) : (
                                                    <span className="text-muted-foreground/70">-</span>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right font-semibold text-foreground tabular">{money(order.total)}</TableCell>
                                            <TableCell className="pr-5" onClick={(e) => e.stopPropagation()}>
                                                {renderActions(order)}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>

                    {/* Cartões (celular) */}
                    <ul className="divide-y divide-border border-t border-border md:hidden">
                        {orders.data.map((order) => {
                            const TypeIcon = ORDER_TYPE_ICON[order.order_type] ?? ReceiptText;
                            const name = customerName(order);
                            const selected = selectedIds.has(order.id);
                            const cancelled = !!order.status?.is_cancellation;
                            return (
                                <li
                                    key={order.id}
                                    onClick={(e) => handleRowClick(e, order)}
                                    className={cn(
                                        'flex cursor-pointer gap-3 px-4 py-3.5 transition-colors active:bg-accent/60',
                                        selected && 'bg-brand-soft/60',
                                    )}
                                >
                                    <input
                                        type="checkbox"
                                        aria-label={`Selecionar pedido #${order.order_number}`}
                                        checked={selected}
                                        onChange={() => toggleSelect(order.id)}
                                        onClick={(e) => e.stopPropagation()}
                                        className="mt-1 size-4 shrink-0 rounded border-border"
                                    />
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-baseline justify-between gap-3">
                                            <Link
                                                href={`/dashboard/orders/${order.id}`}
                                                className={cn(
                                                    'font-bold text-foreground tabular',
                                                    cancelled && 'line-through decoration-muted-foreground/50',
                                                )}
                                            >
                                                #{order.order_number}
                                            </Link>
                                            <span className={cn('font-bold tabular', cancelled ? 'text-muted-foreground' : 'text-foreground')}>
                                                {money(order.total)}
                                            </span>
                                        </div>
                                        <p className={cn('mt-0.5 truncate text-sm', name ? 'text-foreground' : 'text-muted-foreground italic')}>
                                            {name ?? 'Sem nome'}
                                        </p>
                                        <div className="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1.5">
                                            {order.status && <StatusPill color={order.status.color} label={order.status.name} />}
                                            <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                                                <TypeIcon className="size-3.5" />
                                                {orderTypeLabel(order.order_type)}
                                                {order.table && ` · Mesa ${order.table.number}`}
                                            </span>
                                        </div>
                                        <p className="mt-1.5 text-xs text-muted-foreground tabular">
                                            {friendlyDateTime(order.created_at)} · {paymentLabel(order.payment_method, order.payment_method_label)}
                                        </p>
                                    </div>
                                    <div className="-mr-1.5 shrink-0" onClick={(e) => e.stopPropagation()}>
                                        {renderActions(order)}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </Section>
            ) : (
                <div className="animate-fade-up stagger" style={{ '--i': 2 } as CSSProperties}>
                    <Kanban statuses={statusList} orders={orders.data} onViewDetail={(order) => router.visit(`/dashboard/orders/${order.id}`)} />
                </div>
            )}

            <StickyActions show={selectedIds.size > 0} message={`${plural(selectedIds.size, 'pedido selecionado', 'pedidos selecionados')}`}>
                <Button type="button" variant="ghost" size="sm" onClick={() => setSelectedIds(new Set())}>
                    Limpar seleção
                </Button>
                <Button type="button" variant="destructive" size="sm" disabled={deleting} onClick={handleBulkDelete}>
                    <Trash2 />
                    {deleting ? 'Excluindo…' : 'Excluir'}
                </Button>
            </StickyActions>

            {!isEmpty && (
                <Pagination
                    className="mt-5"
                    currentPage={orders.current_page}
                    lastPage={orders.last_page}
                    total={orders.total}
                    from={orders.from}
                    to={orders.to}
                    noun="pedidos"
                    buildUrl={pageUrl}
                />
            )}
        </OwnerLayout>
    );
}
