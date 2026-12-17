import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { CircleAlert, Columns3, List, MousePointerClick, SearchX, Volume2, VolumeX } from 'lucide-react';
import { Slot } from '@/app/slots';
import { EmptyState, SearchInput, Segmented } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { toast } from '@/components/ui/toast-notification';
import OwnerLayout from '@/layouts/OwnerLayout';
import { ShellMenuButton } from '@/layouts/shell/context';
import { ThemeToggle } from '@/layouts/shell/ThemeToggle';
import { csrfFetch } from '@/lib/csrf';
import { number } from '@/lib/format';
import { pluginAsset } from '@/lib/panel';
import { onStoreChange, useOnReconnect, useRealtimeStatus, type PulseData } from '@/lib/realtime';
import { cn } from '@/lib/utils';
import type { Driver, OrderListItem, OrderStatus, OrderWithDetail, ProductOption } from '@/types/orders';
import type { MergedResult } from './MergeOrdersDialog';
import { Kanban } from './Kanban';
import { OrderCard } from './KanbanCard';
import OrderDetailPanel from './OrderDetailPanel';
import { entryStatus, isAwaitingRelease, nextStatusOf, scheduledLabel, statusColor, useNow, withOrderStatuses, type StatusLike } from './OrderShared';

interface DeliveryZoneOption {
    id: number;
    name: string;
    fee: number;
}

/** Lista do gestor. open_total/truncated: em aberto de verdade quando passam do que a lista leva (os mais novos). */
interface ManagerOrders {
    data: OrderListItem[];
    total: number;
    open_total?: number;
    truncated?: boolean;
}

interface Props {
    orders: ManagerOrders;
    /** Agendados esperando a hora de ir para a cozinha (aba "Agendados"). */
    scheduledOrders?: OrderListItem[];
    /** A loja aceita pedidos agendados (mostra a aba mesmo vazia). */
    schedulingEnabled?: boolean;
    statuses: OrderStatus[];
    drivers: Driver[];
    deliveryZones: DeliveryZoneOption[];
    filters: Record<string, string>;
    tenantId: string;
    storeSlug: string;
    storeName?: string;
    storePhone?: string;
    printerSettings?: { paper_width: number; font_size: number; show_service_fee?: string | boolean };
    appName?: string;
    appUrl?: string;
    /** Link de acompanhamento com um token de exemplo (OrderShared troca pelo do pedido). */
    trackingUrl?: string | null;
    /** Configuração da loja: tocar o aviso de pedido novo. */
    soundEnabled?: boolean;
    /** Contador de pedidos novos do pulso quando a página abriu (o alerta toca quando ele sobe). */
    pulseOrders?: number;
}

type ViewMode = 'board' | 'list';
type StatusFilter = number | '' | 'active' | 'scheduled';

/** GET /dashboard/gerenciar-pedidos/live: a mesma lista da página, buscada de novo quando o pulso muda. */
interface LiveData {
    orders: ManagerOrders;
    scheduledOrders?: OrderListItem[];
    /** Etapas de agora (criadas, renomeadas, reordenadas ou excluídas na tela Etapas). */
    statuses?: OrderStatus[];
    pulse_orders?: number;
}

/** Mesmo prazo do comando que libera (ScheduledOrderReleaser::LOOKBACK_DAYS). */
const SCHEDULE_LOOKBACK_MS = 2 * 86_400_000;

/**
 * Agendado esperando a hora: fica fora de "Em andamento" e aparece em "Agendados".
 * Mesmo filtro do comando que libera: sem pagamento online confirmado ou
 * esquecido (horário passou há mais de 2 dias), volta para a lista normal.
 */
function isHeldScheduled(o: OrderListItem): boolean {
    if (!isAwaitingRelease(o) || o.status?.is_terminal || o.status?.is_cancellation) return false;
    if (o.payment_expires_at && o.payment_status === 'pending') return false;
    return scheduledTime(o) >= Date.now() - SCHEDULE_LOOKBACK_MS;
}

/** Junta a lista principal com os agendados (sem repetir pedido). */
function withScheduled(list: OrderListItem[], scheduled?: OrderListItem[]): OrderListItem[] {
    if (!scheduled?.length) return list;
    const ids = new Set(list.map((o) => o.id));
    return [...list, ...scheduled.filter((o) => !ids.has(o.id))];
}

/** Última mudança do pedido no servidor (o pulso mudou: o pedido aberto mudou?). */
const updatedAt = (o: OrderListItem) => (o as OrderListItem & { updated_at?: string }).updated_at ?? '';

const scheduledTime = (o: OrderListItem) => (o.scheduled_for ? new Date(o.scheduled_for).getTime() || 0 : 0);

/**
 * Conta às extensões o que mudou no gestor (ex.: a impressão automática do PRO),
 * uma vez por mudança, em cada aba aberta do gestor. Contrato em docs/extensoes.md:
 *   drope-delivery:order-arrived   {order, held}      pedido entrou na lista (held = agendado esperando a hora)
 *   drope-delivery:order-released  {order}            agendado foi para a cozinha
 *   drope-delivery:order-status    {order, from, to}  mudou de etapa
 */
function notifyExtensions(name: 'order-arrived' | 'order-released' | 'order-status', detail: Record<string, unknown>) {
    try {
        window.dispatchEvent(new CustomEvent(`drope-delivery:${name}`, { detail }));
    } catch {
        /* uma extensão com erro não para o gestor */
    }
}

/** Por quanto tempo o pedido recém-chegado fica destacado. */
const NEW_ORDER_HIGHLIGHT_MS = 8_000;
const VIEW_STORAGE_KEY = 'orders_view';

function readView(): ViewMode {
    try {
        return localStorage.getItem(VIEW_STORAGE_KEY) === 'list' ? 'list' : 'board';
    } catch {
        return 'board';
    }
}

// ── Peças da tela ────────────────────────────────────────────────────────────

function DetailSkeleton() {
    return (
        <div className="flex h-full flex-col" aria-busy="true" aria-label="Carregando pedido">
            <div className="space-y-2.5 border-b border-border px-5 py-4">
                <Skeleton className="h-6 w-40" />
                <Skeleton className="h-4 w-56" />
            </div>
            <div className="flex-1 space-y-3 bg-subtle p-4">
                <Skeleton className="h-20 w-full rounded-2xl" />
                <Skeleton className="h-28 w-full rounded-2xl" />
                <Skeleton className="h-44 w-full rounded-2xl" />
                <Skeleton className="h-24 w-full rounded-2xl" />
            </div>
            <div className="border-t border-border p-4">
                <Skeleton className="h-12 w-full rounded-2xl" />
            </div>
        </div>
    );
}

function DetailError({ onRetry }: { onRetry: () => void }) {
    return (
        <div className="flex h-full items-center justify-center">
            <EmptyState
                icon={CircleAlert}
                title="Não foi possível abrir o pedido"
                description="Verifique a internet e tente de novo."
                action={
                    <Button type="button" variant="outline" onClick={onRetry}>
                        Tentar de novo
                    </Button>
                }
            />
        </div>
    );
}

function StatusFilterChips({
    value,
    onChange,
    statuses,
    counts,
    activeCount,
    scheduledCount,
    showScheduled,
    total,
}: {
    value: StatusFilter;
    onChange: (v: StatusFilter) => void;
    statuses: OrderStatus[];
    counts: Map<number, number>;
    activeCount: number;
    scheduledCount: number;
    showScheduled: boolean;
    total: number;
}) {
    const options: Array<{ value: StatusFilter; label: string; count: number; color?: string }> = [
        { value: 'active', label: 'Em andamento', count: activeCount },
        ...(showScheduled ? [{ value: 'scheduled' as StatusFilter, label: 'Agendados', count: scheduledCount, color: 'var(--violet)' }] : []),
        ...statuses.map((s) => ({ value: s.id as StatusFilter, label: s.name, count: counts.get(s.id) ?? 0, color: s.color })),
        { value: '', label: 'Todos', count: total },
    ];

    return (
        <div
            role="group"
            aria-label="Filtrar pedidos por status"
            className="-mx-3 flex min-w-0 gap-1.5 overflow-x-auto px-3 pb-0.5 scrollbar-hide sm:mx-0 sm:px-0"
        >
            {options.map((o) => {
                const selected = value === o.value;
                return (
                    <button
                        key={String(o.value)}
                        type="button"
                        aria-pressed={selected}
                        onClick={() => onChange(o.value)}
                        className={cn(
                            'inline-flex h-9 shrink-0 items-center gap-2 rounded-full px-3.5 text-[0.8rem] font-semibold whitespace-nowrap transition-[background-color,color,box-shadow] duration-200 outline-none focus-visible:ring-3 focus-visible:ring-ring',
                            selected ? 'bg-primary text-primary-foreground' : 'bg-card text-foreground ring-1 ring-border hover:bg-muted',
                        )}
                    >
                        {o.color && <span aria-hidden className="size-2 shrink-0 rounded-full" style={{ backgroundColor: statusColor(o.color) }} />}
                        {o.label}
                        <span
                            className={cn(
                                'min-w-5 rounded-full px-1.5 text-center text-[11px] leading-5 font-bold tabular',
                                selected ? 'bg-primary-foreground/15' : 'bg-muted text-muted-foreground',
                            )}
                        >
                            {o.count}
                        </span>
                    </button>
                );
            })}
        </div>
    );
}

// ── Página ───────────────────────────────────────────────────────────────────

export default function OrdersIndex({
    orders: initialOrders,
    scheduledOrders,
    schedulingEnabled = false,
    statuses: initialStatuses,
    drivers,
    deliveryZones,
    storeSlug,
    storeName,
    storePhone,
    printerSettings,
    appName,
    appUrl,
    soundEnabled = true,
    pulseOrders = 0,
}: Props) {
    // --- State ---
    const [orders, setOrders] = useState<OrderListItem[]>(() => withScheduled(initialOrders.data, scheduledOrders));
    // Rajada maior que a lista: quantos estão em aberto de verdade (os mais antigos ficaram de fora do quadro).
    const [openTotal, setOpenTotal] = useState<number | null>(() => (initialOrders.truncated ? (initialOrders.open_total ?? null) : null));
    // Etapas: as da página, trocadas pelas que vêm a cada busca do pulso (/live), mais as que chegam
    // nos pedidos e a lista ainda não tem. Etapa nova aparece sem recarregar e nenhum pedido some.
    const [serverStatuses, setServerStatuses] = useState<OrderStatus[]>(initialStatuses);
    const statuses = useMemo(() => withOrderStatuses(serverStatuses, orders), [serverStatuses, orders]);
    const [selectedOrder, setSelectedOrder] = useState<OrderWithDetail | null>(null);
    const [loadingDetail, setLoadingDetail] = useState(false);
    const [detailFailedId, setDetailFailedId] = useState<number | null>(null);
    const [activeId, setActiveId] = useState<number | null>(null);
    const [detailOpen, setDetailOpen] = useState(false);
    const [view, setView] = useState<ViewMode>(readView);
    const [muted, setMuted] = useState<boolean>(() => {
        if (typeof window !== 'undefined') {
            return localStorage.getItem('orders_muted') === 'true';
        }
        return false;
    });
    const [searchTerm, setSearchTerm] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState<StatusFilter>('active');
    const [newOrderIds, setNewOrderIds] = useState<Set<number>>(new Set());
    const [mobileView, setMobileView] = useState<'list' | 'detail'>('list');
    const [products, setProducts] = useState<ProductOption[]>([]);
    const [advancingId, setAdvancingId] = useState<number | null>(null);
    // Última etapa que o lojista mudou pelo quadro ou pela lista (encaixe orders.status-changed; ex.: o PRO pergunta quem leva).
    const [statusChange, setStatusChange] = useState<{ order: OrderListItem; from: OrderStatus | null; to: OrderStatus; at: number } | null>(null);
    const now = useNow();
    const live = useRealtimeStatus() === 'connected';

    // Guarda a preferência de som
    useEffect(() => {
        localStorage.setItem('orders_muted', String(muted));
    }, [muted]);

    // Guarda a visão escolhida (quadro ou lista)
    useEffect(() => {
        try {
            localStorage.setItem(VIEW_STORAGE_KEY, view);
        } catch {}
    }, [view]);

    // --- Derivados ---
    // Mesma regra do filtro "Em andamento" (pedido sem etapa conhecida também conta: está no quadro).
    const activeCount = useMemo(() => {
        return orders.filter((o) => !o.status?.is_terminal && !o.status?.is_cancellation && !isHeldScheduled(o)).length;
    }, [orders]);
    // No topo, o número de verdade (com os que ficaram de fora do quadro numa rajada).
    const inProgress = openTotal ?? activeCount;

    const scheduledCount = useMemo(() => orders.filter(isHeldScheduled).length, [orders]);

    // Pedido sem etapa conhecida conta na etapa inicial, como no quadro (groupByStatus): o chip e o filtro dela o mostram.
    const entryId = useMemo(() => entryStatus(statuses)?.id ?? null, [statuses]);

    const countsByStatus = useMemo(() => {
        const map = new Map<number, number>();
        for (const o of orders) {
            const id = o.status?.id ?? entryId;
            if (id !== null) map.set(id, (map.get(id) ?? 0) + 1);
        }
        return map;
    }, [orders, entryId]);

    const filteredOrders = useMemo(() => {
        const term = debouncedSearch.toLowerCase().trim();
        const list = orders.filter((o) => {
            // Filtro de status
            if (statusFilter === 'active') {
                if (o.status?.is_terminal || o.status?.is_cancellation) return false;
                // Agendado esperando a hora fica em "Agendados" até ir para a cozinha
                if (isHeldScheduled(o)) return false;
            } else if (statusFilter === 'scheduled') {
                if (!isHeldScheduled(o)) return false;
            } else if (statusFilter !== '' && (o.status?.id ?? entryId) !== statusFilter) return false;
            // Busca
            if (term) {
                const num = String(o.order_number).includes(term);
                const name = (o.customer_name ?? '').toLowerCase().includes(term);
                const phone = (o.customer_phone ?? '').toLowerCase().includes(term);
                if (!num && !name && !phone) return false;
            }
            return true;
        });
        // Agendados: o mais próximo da hora primeiro
        return statusFilter === 'scheduled' ? list.sort((a, b) => scheduledTime(a) - scheduledTime(b)) : list;
    }, [orders, debouncedSearch, statusFilter, entryId]);

    // A etapa escolhida no filtro foi excluída: volta para "Em andamento".
    useEffect(() => {
        if (typeof statusFilter === 'number' && !statuses.some((s) => s.id === statusFilter)) setStatusFilter('active');
    }, [statuses, statusFilter]);

    const boardColumns = useMemo(() => {
        if (statusFilter === 'active' || statusFilter === 'scheduled') return statuses.filter((s) => !s.is_terminal && !s.is_cancellation);
        if (statusFilter === '') return statuses;
        return statuses.filter((s) => s.id === statusFilter);
    }, [statuses, statusFilter]);

    // --- Detalhes do pedido (endpoint JSON) ---
    // Só a última abertura vale (evita que uma resposta atrasada mostre o pedido errado)
    const detailRequestRef = useRef(0);
    // silent: atualização em segundo plano do pedido aberto (o pulso avisou que ele mudou),
    // sem esqueleto; se falhar, fica o que já está na tela.
    const fetchDetail = useCallback(async (orderId: number, silent = false) => {
        const request = silent ? detailRequestRef.current : ++detailRequestRef.current;
        if (!silent) {
            setLoadingDetail(true);
            setSelectedOrder(null);
            setDetailFailedId(null);
        }
        try {
            const res = await fetch(`/dashboard/orders/${orderId}/detail`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const data = await res.json();
            if (request !== detailRequestRef.current) return;
            if (silent && selectedIdRef.current !== orderId) return;
            setSelectedOrder(data.order as OrderWithDetail);
            setProducts((data.products ?? []) as ProductOption[]);
        } catch (e) {
            if (silent) return;
            console.warn('Não foi possível abrir o pedido', e);
            if (request === detailRequestRef.current) setDetailFailedId(orderId);
        } finally {
            if (!silent && request === detailRequestRef.current) setLoadingDetail(false);
        }
    }, []);

    // Para o tempo real (o efeito do canal não depende do pedido aberto).
    const fetchDetailRef = useRef(fetchDetail);
    fetchDetailRef.current = fetchDetail;
    const selectedIdRef = useRef<number | null>(null);
    selectedIdRef.current = selectedOrder?.id ?? null;

    const openOrder = useCallback(
        (order: { id: number }) => {
            setActiveId(order.id);
            setMobileView('detail');
            setDetailOpen(true);
            fetchDetail(order.id);
        },
        [fetchDetail],
    );

    // --- Edições feitas no painel de detalhes (e pelas extensões, no encaixe orders.status-changed) ---
    function handleOrderEdit(updated: Partial<OrderWithDetail>) {
        const id = selectedOrder?.id;
        if (!id) return;
        applyOrderEdit(id, updated);
    }

    function applyOrderEdit(id: number, updated: Partial<OrderWithDetail>) {
        // Espelha na lista/quadro (Pago, tipo, mesa, cliente, entregador) sem recarregar a página.
        const listFields: Array<keyof OrderListItem> = [
            'payment_status',
            'payment_method',
            'order_type',
            'customer_name',
            'customer_phone',
            'total',
            'table',
            'driver_id',
            'released_at',
        ];
        const listPatch: Partial<OrderListItem> = {};
        for (const k of listFields) {
            if (k in updated) (listPatch as Record<string, unknown>)[k] = (updated as Record<string, unknown>)[k];
        }
        setSelectedOrder((prev) => (prev && prev.id === id ? { ...prev, ...updated } : prev));
        if (Object.keys(listPatch).length > 0) {
            setOrders((list) => list.map((o) => (o.id === id ? { ...o, ...listPatch } : o)));
        }
    }

    // --- Juntar pedidos ---
    // Outros pedidos em aberto do mesmo cliente (telefone pelos 8 últimos dígitos: com ou sem o 9).
    const sameCustomerOpen = useMemo(() => {
        const tail = (selectedOrder?.customer_phone ?? '').replace(/\D/g, '').slice(-8);
        if (!selectedOrder || tail.length < 8) return [];
        return orders
            .filter(
                (o) =>
                    o.id !== selectedOrder.id &&
                    (o.customer_phone ?? '').replace(/\D/g, '').slice(-8) === tail &&
                    !o.status?.is_terminal &&
                    !o.status?.is_cancellation,
            )
            .map((o) => ({ id: o.id, order_number: o.order_number }));
    }, [orders, selectedOrder]);

    function removeOrderFromList(removedId: number) {
        setOrders((list) => list.filter((o) => o.id !== removedId));
    }

    function handleMerged(result: MergedResult) {
        // O servidor devolve o pedido inteiro, no formato da lista (itens, total, observação).
        const target = result.order as unknown as Partial<OrderListItem> & { id: number };
        removeOrderFromList(result.removed_order_id);
        setOrders((list) => list.map((o) => (o.id === target.id ? { ...o, ...target } : o)));
        // Itens, totais e histórico novos: recarrega o pedido aberto.
        fetchDetail(target.id);
    }

    // --- Mudança de status ---
    const handleStatusChange = useCallback((orderId: number, newStatus: OrderStatus) => {
        // Agendado esperando a hora que mudou de etapa: o servidor já mandou para a cozinha.
        const release = (o: { scheduled_for?: string | null; released_at?: string | null }) =>
            isAwaitingRelease(o) && !newStatus.is_default && !newStatus.is_terminal && !newStatus.is_cancellation
                ? { released_at: new Date().toISOString() }
                : {};
        // next_status_id do servidor era da etapa anterior: sem ele, o "Avançar" calcula pela mesma regra até a próxima busca.
        setOrders((prev) =>
            prev.map((o) => (o.id === orderId ? { ...o, status: newStatus, status_id: newStatus.id, next_status_id: undefined, ...release(o) } : o)),
        );
        setSelectedOrder((prev) =>
            prev?.id === orderId ? { ...prev, status: newStatus, status_id: newStatus.id, next_status_id: undefined, ...release(prev) } : prev,
        );
    }, []);

    /** Avançar com um clique (botão do cartão) ou arrastando para outra coluna. */
    const advanceOrder = useCallback(
        async (order: OrderListItem, target: StatusLike) => {
            const status = statuses.find((s) => s.id === target.id);
            if (!status || status.is_cancellation || order.status?.id === status.id) return;
            setAdvancingId(order.id);
            try {
                const res = await csrfFetch(`/dashboard/orders/${order.id}/status`, {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ status_id: status.id }),
                });
                if (!res.ok) {
                    // Ex.: pedido esperando o pagamento online, ou juntado a outro em outra tela.
                    const data = (await res.json().catch(() => null)) as { message?: string } | null;
                    toast.error(data?.message || `Não foi possível mover o pedido #${order.order_number}. Tente de novo.`);
                    return;
                }
                handleStatusChange(order.id, status);
                setSelectedOrder((prev) =>
                    prev?.id === order.id
                        ? {
                              ...prev,
                              status_history: [
                                  ...(prev.status_history ?? prev.statusHistory ?? []),
                                  {
                                      id: -Date.now(),
                                      status_id: status.id,
                                      status_name: status.name,
                                      notes: null,
                                      created_at: new Date().toISOString(),
                                      changed_by: null,
                                  },
                              ],
                          }
                        : prev,
                );
                // Conta às extensões (ex.: entregadores do PRO, ao entrar em "em entrega"; igual ao painel de detalhes).
                setStatusChange({ order, from: order.status ?? null, to: status, at: Date.now() });
            } catch {
                toast.error('Sem conexão. Verifique a internet e tente de novo.');
            } finally {
                setAdvancingId(null);
            }
        },
        [statuses, handleStatusChange],
    );

    // --- Tempo real (pulso da loja) ---
    // Cada pedido novo ou mudança regrava o pulso; quando ele muda, a tela busca a
    // lista de novo e compara com a última que veio do servidor: destaca e avisa os
    // pedidos novos, avisa o agendado que foi para a cozinha e conta às extensões
    // (eventos drope-delivery:order-*, ex.: a impressão automática do PRO). O aviso
    // sonoro toca quando o contador de pedidos novos do pulso sobe (também com a
    // aba em segundo plano).
    const serverOrdersRef = useRef<Map<number, OrderListItem> | null>(null);
    if (serverOrdersRef.current === null) {
        serverOrdersRef.current = new Map(withScheduled(initialOrders.data, scheduledOrders).map((o) => [o.id, o]));
    }
    const ordersRef = useRef(orders);
    ordersRef.current = orders;
    const detailVisibleRef = useRef(false);
    detailVisibleRef.current = view === 'list' || detailOpen;
    const pulseOrdersRef = useRef(pulseOrders);
    const settingsRef = useRef({ muted, soundEnabled });
    settingsRef.current = { muted, soundEnabled };

    function playAlert() {
        const s = settingsRef.current;
        if (!s.soundEnabled || s.muted) return;
        try {
            new Audio(pluginAsset('assets/sounds/new-order.mp3')).play().catch(() => {});
        } catch {}
    }

    function highlight(id: number) {
        setNewOrderIds((prev) => new Set([...prev, id]));
        setTimeout(() => {
            setNewOrderIds((prev) => {
                const next = new Set(prev);
                next.delete(id);
                return next;
            });
        }, NEW_ORDER_HIGHLIGHT_MS);
    }

    const liveBusyRef = useRef(false);
    const liveAgainRef = useRef(false);
    async function refreshOrders() {
        // Mudança no meio de uma busca: busca de novo quando ela terminar.
        if (liveBusyRef.current) {
            liveAgainRef.current = true;
            return;
        }
        liveBusyRef.current = true;
        try {
            const res = await fetch('/dashboard/gerenciar-pedidos/live', { headers: { Accept: 'application/json' } });
            if (!res.ok) return;
            const data = (await res.json()) as LiveData;
            if (!Array.isArray(data?.orders?.data)) return;

            const next = withScheduled(data.orders.data, data.scheduledOrders);
            const before = serverOrdersRef.current ?? new Map<number, OrderListItem>();
            const local = new Map(ordersRef.current.map((o) => [o.id, o]));

            const arrived: OrderListItem[] = [];
            for (const o of next) {
                const old = before.get(o.id);
                if (!old) {
                    arrived.push(o);
                    highlight(o.id);
                    // held: agendado esperando a hora (vai para a cozinha depois: "order-released").
                    notifyExtensions('order-arrived', { order: o, held: isAwaitingRelease(o) });
                    continue;
                }
                // Agendado que foi para a cozinha (na hora marcada ou por outra tela).
                if (isAwaitingRelease(old) && !isAwaitingRelease(o)) {
                    if (!local.get(o.id)?.released_at) {
                        toast.info(`Hora de preparar o pedido agendado #${o.order_number}${o.customer_name ? ` · ${o.customer_name}` : ''}`);
                    }
                    notifyExtensions('order-released', { order: o });
                }
                // Mudou de etapa (nesta tela ou em outra).
                if ((old.status?.id ?? null) !== (o.status?.id ?? null)) {
                    notifyExtensions('order-status', { order: o, from: old.status ?? null, to: o.status ?? null });
                }
            }

            if (arrived.length > 3) {
                toast.info(`${arrived.length} pedidos novos chegaram.`);
            } else {
                for (const o of arrived) {
                    toast.info(
                        o.scheduled_for && isAwaitingRelease(o)
                            ? `Novo pedido agendado #${o.order_number} para ${scheduledLabel(o.scheduled_for)}`
                            : `Novo pedido #${o.order_number}${o.customer_name ? ` · ${o.customer_name}` : ''}`,
                    );
                }
            }

            serverOrdersRef.current = new Map(next.map((o) => [o.id, o]));
            setOrders(next);
            setOpenTotal(data.orders.truncated ? (data.orders.open_total ?? null) : null);
            if (Array.isArray(data.statuses)) setServerStatuses(data.statuses);

            // Pedido aberto: mudou em outra tela, busca de novo; saiu da lista (juntado ou excluído), fecha.
            const openId = selectedIdRef.current;
            if (openId !== null) {
                const fresh = serverOrdersRef.current.get(openId);
                const old = before.get(openId);
                if (!fresh && old) {
                    if (detailVisibleRef.current) {
                        toast.info(`O pedido #${old.order_number} saiu da lista: foi juntado a outro ou excluído.`);
                    }
                    setDetailOpen(false);
                    setMobileView('list');
                    setActiveId(null);
                    setSelectedOrder(null);
                } else if (fresh && (!old || updatedAt(fresh) !== updatedAt(old))) {
                    fetchDetailRef.current(openId, true);
                }
            }
        } catch {
            /* sem rede: a próxima mudança do pulso (ou a volta da conexão) busca de novo */
        } finally {
            liveBusyRef.current = false;
            if (liveAgainRef.current) {
                liveAgainRef.current = false;
                void refreshRef.current();
            }
        }
    }
    const refreshRef = useRef(refreshOrders);
    refreshRef.current = refreshOrders;
    const playAlertRef = useRef(playAlert);
    playAlertRef.current = playAlert;

    useEffect(() => {
        let t: ReturnType<typeof setTimeout> | undefined;
        const off = onStoreChange((pulse: PulseData) => {
            // Pedido novo entrou no fluxo: o contador do pulso subiu.
            if (typeof pulse.orders === 'number') {
                if (pulse.orders > pulseOrdersRef.current) playAlertRef.current();
                pulseOrdersRef.current = pulse.orders;
            }
            // Rajada de mudanças vira uma busca só.
            if (!t) {
                t = setTimeout(() => {
                    t = undefined;
                    void refreshRef.current();
                }, 400);
            }
        });
        return () => {
            clearTimeout(t);
            off();
        };
    }, []);

    // A conexão voltou: pode ter perdido mudanças.
    useOnReconnect(() => void refreshRef.current());

    // Bloqueia Ctrl+P nesta tela para evitar impressão acidental
    useEffect(() => {
        function handleKeyDown(e: KeyboardEvent) {
            if ((e.ctrlKey || e.metaKey) && e.key === 'p') {
                e.preventDefault();
            }
        }
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, []);

    function changeView(next: ViewMode) {
        setView(next);
        setDetailOpen(false);
        setMobileView('list');
    }

    const soundOff = muted || !soundEnabled;
    const searching = debouncedSearch.trim().length > 0;
    const showDetailOnMobile = view === 'list' && mobileView === 'detail';

    const detailContent = (opts: { onBack?: () => void; onClose?: () => void }) =>
        loadingDetail ? (
            <DetailSkeleton />
        ) : selectedOrder ? (
            <OrderDetailPanel
                order={selectedOrder}
                statuses={statuses}
                products={products}
                drivers={drivers}
                deliveryZones={deliveryZones}
                storeSlug={storeSlug}
                storeName={storeName}
                storePhone={storePhone}
                printerSettings={printerSettings}
                appName={appName}
                appUrl={appUrl}
                onStatusChange={handleStatusChange}
                onBack={opts.onBack}
                onClose={opts.onClose}
                onOrderEdit={handleOrderEdit}
                sameCustomerOpen={sameCustomerOpen}
                onMerged={handleMerged}
            />
        ) : detailFailedId ? (
            <DetailError onRetry={() => fetchDetail(detailFailedId)} />
        ) : null;

    const noResults = (
        <EmptyState
            icon={SearchX}
            title={searching ? 'Nenhum pedido encontrado' : 'Nenhum pedido aqui'}
            description={
                searching
                    ? 'Confira o número, o nome ou o telefone digitado.'
                    : statusFilter === 'active'
                      ? 'Quando um cliente fizer um pedido, ele aparece aqui na hora, com aviso sonoro.'
                      : statusFilter === 'scheduled'
                        ? 'Os pedidos agendados ficam aqui até a hora de preparar. Aí entram em "Em andamento" com aviso sonoro.'
                        : 'Escolha outro filtro acima para ver mais pedidos.'
            }
            action={
                searching ? (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                            setSearchTerm('');
                            setDebouncedSearch('');
                        }}
                    >
                        Limpar busca
                    </Button>
                ) : undefined
            }
        />
    );

    return (
        <OwnerLayout fullWidth title="Pedidos">
            <div className="flex h-full min-h-0 flex-col">
                {/* Barra superior */}
                <header className="shrink-0 border-b border-border bg-background">
                    <div className="flex items-center gap-2 px-3 pt-3 pb-2.5 sm:px-5">
                        <ShellMenuButton className="-ml-1" />
                        <div className="min-w-0 flex-1">
                            <div className="flex items-center gap-2">
                                <h1 className="text-lg font-semibold tracking-tight text-foreground sm:text-xl">Pedidos</h1>
                                {live && (
                                    <span
                                        title="Os pedidos chegam e mudam sozinhos, sem precisar atualizar a página."
                                        className="inline-flex h-6 items-center gap-1.5 rounded-full bg-success-soft px-2 text-[11px] font-semibold text-success-text"
                                    >
                                        <span className="live-dot size-1.5" />
                                        Ao vivo
                                    </span>
                                )}
                            </div>
                            <p className="hidden truncate text-xs text-muted-foreground sm:block">
                                {inProgress > 0
                                    ? `${number(inProgress)} ${inProgress === 1 ? 'pedido em andamento' : 'pedidos em andamento'}. Toque num pedido para ver tudo.`
                                    : 'Nenhum pedido em andamento. Os novos chegam aqui sozinhos, com aviso sonoro.'}
                            </p>
                        </div>

                        <Segmented<ViewMode>
                            size="sm"
                            value={view}
                            onChange={changeView}
                            options={[
                                { value: 'board', label: <span className="max-sm:sr-only">Quadro</span>, icon: Columns3 },
                                { value: 'list', label: <span className="max-sm:sr-only">Lista</span>, icon: List },
                            ]}
                        />

                        {/* Extensões (ex.: a impressão automática do PRO) */}
                        <Slot name="orders.manager.toolbar" statuses={statuses} />

                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            aria-pressed={!soundOff}
                            disabled={!soundEnabled}
                            onClick={() => setMuted((m) => !m)}
                            title={
                                !soundEnabled
                                    ? 'O aviso sonoro de novos pedidos está desligado nas configurações da loja.'
                                    : muted
                                      ? 'Ligar o aviso sonoro de novos pedidos'
                                      : 'Desligar o aviso sonoro de novos pedidos'
                            }
                            className={cn('h-9', soundOff && 'border-warning/40 bg-warning-soft text-warning-text hover:bg-warning-soft/80')}
                        >
                            {soundOff ? <VolumeX /> : <Volume2 className="text-success" />}
                            <span className="max-md:sr-only">{soundOff ? 'Som desligado' : 'Som ligado'}</span>
                        </Button>

                        <ThemeToggle className="hidden sm:flex" />
                    </div>

                    <div className={cn('flex flex-col gap-2.5 px-3 pb-3 sm:flex-row sm:items-center sm:px-5', showDetailOnMobile && 'max-lg:hidden')}>
                        <SearchInput
                            value={searchTerm}
                            onChange={setSearchTerm}
                            onSearch={setDebouncedSearch}
                            debounce={300}
                            placeholder="Buscar por número, nome ou telefone…"
                            aria-label="Buscar pedidos"
                            className="sm:max-w-xs sm:shrink-0"
                        />
                        <StatusFilterChips
                            value={statusFilter}
                            onChange={setStatusFilter}
                            statuses={statuses}
                            counts={countsByStatus}
                            activeCount={activeCount}
                            scheduledCount={scheduledCount}
                            showScheduled={schedulingEnabled || scheduledCount > 0}
                            total={orders.length}
                        />
                    </div>
                </header>

                {/* Mais pedidos em aberto que a lista leva: os mais antigos não estão no quadro. */}
                {openTotal !== null && (
                    <p role="status" className="shrink-0 border-b border-warning/40 bg-warning-soft px-3 py-2 text-xs text-warning-text sm:px-5">
                        <CircleAlert className="mr-1.5 inline size-3.5 align-[-2px]" />
                        {number(openTotal)} pedidos em andamento, mais do que o quadro mostra de uma vez: aqui estão os mais recentes. Os mais antigos
                        estão no{' '}
                        <Link href="/dashboard/orders" className="font-semibold underline underline-offset-2">
                            Histórico
                        </Link>
                        ; encerre os já entregues para eles voltarem ao quadro.
                    </p>
                )}

                {/* Conteúdo */}
                {view === 'board' ? (
                    <main className="min-h-0 flex-1 pt-3 sm:pt-4">
                        {searching && filteredOrders.length === 0 ? (
                            noResults
                        ) : (
                            <Kanban
                                fill
                                prioritizeOldest
                                statuses={statuses}
                                columns={boardColumns}
                                orders={filteredOrders}
                                onViewDetail={openOrder}
                                onMove={advanceOrder}
                                onAdvance={advanceOrder}
                                advancingId={advancingId}
                                newOrderIds={newOrderIds}
                                selectedId={detailOpen ? activeId : null}
                                storeSlug={storeSlug}
                                className="px-3 sm:px-5"
                            />
                        )}
                    </main>
                ) : (
                    <main className="flex min-h-0 flex-1 gap-4 px-3 pt-3 pb-3 sm:px-5 sm:pt-4 sm:pb-4">
                        {/* Lista */}
                        <div
                            className={cn(
                                'min-h-0 w-full flex-col lg:w-[24rem] lg:shrink-0 xl:w-[26rem]',
                                showDetailOnMobile ? 'hidden lg:flex' : 'flex',
                            )}
                        >
                            <div className="min-h-0 flex-1 space-y-2.5 overflow-y-auto overscroll-contain pb-2 lg:pr-1">
                                {filteredOrders.length === 0
                                    ? noResults
                                    : filteredOrders.map((order) => (
                                          <OrderCard
                                              key={order.id}
                                              order={order}
                                              now={now}
                                              onViewDetail={openOrder}
                                              nextStatus={nextStatusOf(order, statuses)}
                                              onAdvance={advanceOrder}
                                              advancing={advancingId === order.id}
                                              isNew={newOrderIds.has(order.id)}
                                              isSelected={activeId === order.id}
                                              showStatus
                                              storeSlug={storeSlug}
                                          />
                                      ))}
                            </div>
                        </div>

                        {/* Detalhes */}
                        <section
                            aria-label="Detalhes do pedido"
                            className={cn(
                                'min-h-0 min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-border bg-card',
                                showDetailOnMobile ? 'flex' : 'hidden lg:flex',
                            )}
                        >
                            {detailContent({ onBack: () => setMobileView('list') }) ?? (
                                <div className="flex h-full items-center justify-center">
                                    <EmptyState
                                        icon={MousePointerClick}
                                        title="Escolha um pedido"
                                        description="Toque em um pedido da lista para ver os itens, o cliente e mudar o status."
                                    />
                                </div>
                            )}
                        </section>
                    </main>
                )}
            </div>

            {/* Detalhes no quadro: gaveta lateral */}
            {view === 'board' && (
                <Sheet open={detailOpen} onOpenChange={setDetailOpen}>
                    <SheetContent
                        side="right"
                        showCloseButton={false}
                        className="gap-0 p-0 data-[side=right]:w-full data-[side=right]:sm:max-w-[34rem]"
                    >
                        <SheetTitle className="sr-only">{selectedOrder ? `Pedido #${selectedOrder.order_number}` : 'Detalhes do pedido'}</SheetTitle>
                        {detailContent({ onClose: () => setDetailOpen(false) })}
                    </SheetContent>
                </Sheet>
            )}

            {/* Etapa mudada pelo quadro ou pela lista: as extensões reagem (ex.: o PRO pergunta quem leva ao entrar em "em entrega") */}
            <Slot
                name="orders.status-changed"
                change={statusChange}
                drivers={drivers}
                onOrderEdit={applyOrderEdit}
                onDone={() => setStatusChange(null)}
                place="manager"
            />
        </OwnerLayout>
    );
}
