import { useState } from 'react';
import {
    ArrowRight,
    CalendarClock,
    Check,
    ChevronLeft,
    ChevronRight,
    CircleCheck,
    CircleDashed,
    CircleX,
    Combine,
    EllipsisVertical,
    HandCoins,
    Loader2,
    MapPin,
    MessageSquareWarning,
    Pencil,
    Phone,
    Printer,
    RotateCcw,
    ShoppingBasket,
    Sparkles,
    TriangleAlert,
    Undo2,
    X,
} from 'lucide-react';
import { Slot, useSlotFilled } from '@/app/slots';
import { Field, LockedFeature, StatusPill } from '@/components/panel';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { toast } from '@/components/ui/toast-notification';
import { csrfFetch } from '@/lib/csrf';
import { money, time } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { Driver, OrderEditHistoryEntry, OrderItem, OrderStatus, OrderWithDetail, ProductOption } from '@/types/orders';
import { CustomerQuickView } from './CustomerQuickView';
import { AddItemButton, Block, HistoryBlock, ItemsList, Totals } from './OrderDetailSections';
import { AddProductModal, ChangeOrderTypeModal, ExtraFeeControl, ItemNoteEditControl, PhoneEditControl } from './OrderEditControls';
import { MergeOrdersDialog, type MergedResult } from './MergeOrdersDialog';
import { printReceipt } from './OrderPrintReceipt';
import {
    CopyTrackLink,
    ElapsedChip,
    advanceLabelIsConfirm,
    isAwaitingRelease,
    isFinished,
    isOnlinePayment,
    kitchenSince,
    nextStatusOf,
    orderTypeMeta,
    paymentMethodIcon,
    paymentMethodLabel,
    scheduledLabel,
    statusColor,
    statusFitsOrderType,
    useNow,
} from './OrderShared';

interface DeliveryZoneOption {
    id: number;
    name: string;
    fee: number;
}

interface Props {
    order: OrderWithDetail;
    statuses: OrderStatus[];
    products: ProductOption[];
    drivers?: Driver[];
    deliveryZones?: DeliveryZoneOption[];
    onStatusChange: (orderId: number, newStatus: OrderStatus) => void;
    /** Botão "voltar" (celular, na visão de lista). */
    onBack?: () => void;
    /** Botão "fechar" (quando o painel abre como gaveta lateral). */
    onClose?: () => void;
    onOrderEdit?: (updated: Partial<OrderWithDetail>) => void;
    /** Slug da loja — para copiar o link de acompanhamento do cliente. */
    storeSlug?: string;
    storeName?: string;
    storePhone?: string;
    printerSettings?: { paper_width: number; font_size: number; show_service_fee?: string | boolean };
    appName?: string;
    appUrl?: string;
    /** Outros pedidos em aberto do mesmo cliente (aviso "juntar pedidos"). */
    sameCustomerOpen?: Array<{ id: number; order_number: number }>;
    /** Pedidos juntados: o gestor atualiza a lista e recarrega este pedido. */
    onMerged?: (result: MergedResult) => void;
}

/**
 * Pagamento online que pode ser devolvido pelo gateway (só existe com um
 * gateway do PRO conectado; o servidor manda em `order.online_refund`).
 */
interface OnlineRefund {
    gateway: string;
    label: string;
    /** Centavos que ainda dá para devolver. */
    amount: number;
    /** O gateway aceita a devolução. */
    can: boolean;
    /** Quem está logado pode devolver (dono e gerente; filtro drope_delivery_can_refund). */
    allowed?: boolean;
    refunded: boolean;
    /** O pagamento chegou com o pedido já cancelado. */
    paid_after_cancel: boolean;
    /** Contestação no cartão (o gateway devolveu ao cliente) ou disputa aberta, feitas fora do DROPE Delivery. */
    reversal?: 'charged_back' | 'disputed' | null;
}

/**
 * Pagamento online a mais num pedido que já estava pago (servidor: `order.paid_twice`,
 * OrderService::paidTwice): pago na loja e online (`store`) ou por duas cobranças online
 * (`online`). Some quando a cobrança é devolvida no painel do gateway.
 */
interface PaidTwice {
    kind: 'store' | 'online';
    gateway: string;
    label: string;
    /** "pelo Mercado Pago", "pela Stripe". */
    by: string;
    /** "do Mercado Pago", "da Stripe". */
    panel: string;
    reference: string;
    amount: number;
    at: string | null;
}

type OrderWithRefund = OrderWithDetail & { online_refund?: OnlineRefund | null; paid_twice?: PaidTwice[] };

/** "pela Stripe", "pelo Mercado Pago". */
function byGateway(info: OnlineRefund): string {
    return `${['stripe', 'efi'].includes(info.gateway) ? 'pela' : 'pelo'} ${info.label}`;
}

/** "da Stripe", "do Mercado Pago". */
function ofGateway(info: OnlineRefund): string {
    return `${['stripe', 'efi'].includes(info.gateway) ? 'da' : 'do'} ${info.label}`;
}

/** Todos os status para onde o pedido pode ir (menos o atual, o cancelamento e o inicial). */
function getActionButtons(order: OrderWithDetail, statuses: OrderStatus[]): OrderStatus[] {
    const currentStatus = order.status;
    if (!currentStatus || currentStatus.is_terminal || currentStatus.is_cancellation) return [];
    return statuses
        .filter((s) => s.id !== currentStatus.id && !s.is_cancellation && !s.is_default)
        .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
}

const TYPE_TITLE: Record<string, string> = {
    delivery: 'Entrega',
    pickup: 'Retirada na loja',
    dine_in: 'Consumo no local',
};

const MONTH_YEAR = new Intl.DateTimeFormat('pt-BR', { month: 'short', year: 'numeric' });

/** Mensagem que o servidor mandou com a recusa (ex.: "pedido esperando o pagamento online"). */
async function errorMessage(res: Response): Promise<string | null> {
    const data = (await res.json().catch(() => null)) as { message?: string } | null;
    return typeof data?.message === 'string' && data.message !== '' ? data.message : null;
}

/** "Cliente novo · primeiro pedido" ou "12º pedido · cliente desde ago. de 2026". */
function CustomerHistoryLine({ history }: { history: OrderWithDetail['customer_history'] }) {
    if (!history) return null;
    if (history.number <= 1) {
        return (
            <p className="mt-1 inline-flex items-center gap-1 text-xs font-semibold text-brand-text">
                <Sparkles className="size-3.5 shrink-0" />
                Cliente novo · primeiro pedido na loja
            </p>
        );
    }
    const since = history.first_at ? new Date(history.first_at) : null;
    return (
        <p className="mt-1 text-xs text-muted-foreground">
            <strong className="font-semibold text-foreground tabular">{history.number}º pedido</strong>
            {since && !Number.isNaN(since.getTime()) && <> · cliente desde {MONTH_YEAR.format(since)}</>}
        </p>
    );
}

/**
 * Situação do pagamento + a ação certa: "Marcar como pago" ou "Desfazer".
 * Fica no topo do pedido, sem precisar rolar.
 */
function PaymentToggle({
    status,
    busy,
    canUndo = true,
    onMarkPaid,
    onUndo,
}: {
    status: string;
    busy: boolean;
    /** Pago por gateway online: não se desfaz à mão (o servidor recusa); devolve pelo botão do gateway. */
    canUndo?: boolean;
    onMarkPaid: () => void;
    onUndo: () => void;
}) {
    const paid = status === 'paid';
    const label = paid ? 'Pago' : status === 'failed' ? 'Falhou' : status === 'refunded' ? 'Reembolsado' : 'A receber';
    return (
        <div
            role="group"
            aria-label={`Pagamento: ${label}`}
            className={cn(
                'flex h-9 basis-full items-center gap-1.5 rounded-lg border pr-1 pl-2.5 transition-colors sm:min-w-[15rem] sm:flex-[1_1_15rem]',
                paid ? 'border-success/30 bg-success-soft' : 'border-border bg-card',
            )}
        >
            {paid ? <CircleCheck className="size-4 shrink-0 text-success-text" /> : <CircleDashed className="size-4 shrink-0 text-warning-text" />}
            <span
                className={cn('text-sm font-semibold', paid ? 'text-success-text' : status === 'failed' ? 'text-danger-text' : 'text-warning-text')}
            >
                {label}
            </span>
            {paid ? (
                canUndo && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="xs"
                        className="ml-auto text-success-text hover:bg-success/15 hover:text-success-text"
                        onClick={onUndo}
                        disabled={busy}
                        title="Clicou sem querer? Volta o pedido para 'a receber'."
                    >
                        {busy ? <Loader2 className="animate-spin" /> : <Undo2 />}
                        Desfazer
                    </Button>
                )
            ) : (
                <Button type="button" variant="secondary" size="xs" className="ml-auto" onClick={onMarkPaid} disabled={busy}>
                    {busy ? <Loader2 className="animate-spin" /> : <Check className="text-success-text" />}
                    {busy ? 'Salvando…' : 'Marcar como pago'}
                </Button>
            )}
        </div>
    );
}

export default function OrderDetailPanel({
    order,
    statuses,
    products,
    drivers,
    deliveryZones = [],
    onStatusChange,
    onBack,
    onClose,
    onOrderEdit,
    storeSlug,
    storeName = 'Loja',
    storePhone,
    printerSettings,
    appName,
    appUrl,
    sameCustomerOpen = [],
    onMerged,
}: Props) {
    const now = useNow();
    const [showCancelModal, setShowCancelModal] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [showAddProduct, setShowAddProduct] = useState(false);
    const [showChangeType, setShowChangeType] = useState(false);
    // Última etapa que o lojista mudou aqui (encaixe orders.status-changed; ex.: o PRO pergunta quem leva).
    const [statusChange, setStatusChange] = useState<{ from: OrderStatus | null; to: OrderStatus; at: number } | null>(null);
    const [paymentBusy, setPaymentBusy] = useState(false);
    const [customerOpen, setCustomerOpen] = useState(false);
    const [mergeOpen, setMergeOpen] = useState<{ preselect: number | null } | null>(null);
    const [refundOpen, setRefundOpen] = useState(false);
    const [refunding, setRefunding] = useState(false);
    const [refundOnCancel, setRefundOnCancel] = useState(true);

    const onlineRefund = (order as OrderWithRefund).online_refund ?? null;
    const canRefund = !!onlineRefund?.can && onlineRefund.allowed !== false;
    // O atendente vê que foi pago online, mas a devolução é do gerente ou do dono.
    const refundLocked = !!onlineRefund?.can && onlineRefund.allowed === false;
    const paidAfterCancel = !!onlineRefund?.paid_after_cancel && !!order.status?.is_cancellation && order.payment_status === 'paid';
    // Chegou mais um pagamento online com o pedido já pago: a loja confere e devolve pelo painel do gateway.
    const paidTwice = (order as OrderWithRefund).paid_twice ?? [];
    // Reabrir: só etapas de preparo que servem para este tipo de pedido (nem "cancelado", nem "finalizado").
    const reopenStatuses = statuses
        .filter((s) => !s.is_cancellation && !s.is_terminal && statusFitsOrderType(s, order.order_type))
        .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));

    const actionButtons = getActionButtons(order, statuses);
    // Próximo passo pelo tipo do pedido: o do servidor (next_status_id), ou a mesma regra aqui.
    const nextStatus = nextStatusOf(order, statuses);
    const otherStatuses = actionButtons.filter((s) => s.id !== nextStatus?.id);
    const cancelStatus = statuses.find((s) => s.is_cancellation);
    const showActions = !order.status?.is_terminal && !order.status?.is_cancellation;
    const finished = isFinished(order.status);
    const typeMeta = orderTypeMeta(order.order_type);
    const TypeIcon = typeMeta.icon;
    const PayIcon = paymentMethodIcon(order.payment_method);
    const customerName = order.customer_name ?? order.customer?.name ?? null;
    const detailSlot = useSlotFilled('order.detail.after');
    const reasonLength = cancelReason.trim().length;

    /** Registra a mudança no histórico local (o servidor já gravou). */
    function appendStatusHistory(status: OrderStatus, notes: string | null = null) {
        const current = order.status_history ?? order.statusHistory ?? [];
        onOrderEdit?.({
            status_history: [
                ...current,
                { id: -Date.now(), status_id: status.id, status_name: status.name, notes, created_at: new Date().toISOString(), changed_by: null },
            ],
        });
    }

    async function handleAdvance(target: OrderStatus) {
        setIsSubmitting(true);
        try {
            const res = await csrfFetch(`/dashboard/orders/${order.id}/status`, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ status_id: target.id }),
            });
            if (res.ok) {
                onStatusChange(order.id, target);
                appendStatusHistory(target);
                // Conta às extensões (ex.: entregadores do PRO, ao entrar em "em entrega").
                setStatusChange({ from: order.status ?? null, to: target, at: Date.now() });
            } else {
                toast.error((await errorMessage(res)) ?? 'Não foi possível mudar o status. Tente de novo.');
            }
        } catch {
            toast.error('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setIsSubmitting(false);
        }
    }

    function closeCancelModal() {
        setShowCancelModal(false);
        setCancelReason('');
        setRefundOnCancel(true);
    }

    async function handleCancelConfirm() {
        if (!cancelStatus || cancelReason.trim().length < 10) return;
        // Pago online: devolve junto (o servidor cancela e depois devolve pelo gateway).
        const refund = canRefund && refundOnCancel;
        setIsSubmitting(true);
        try {
            const res = await csrfFetch(`/dashboard/orders/${order.id}/status`, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ status_id: cancelStatus.id, notes: cancelReason.trim(), ...(refund ? { refund: true } : {}) }),
            });
            if (res.ok) {
                onStatusChange(order.id, cancelStatus);
                appendStatusHistory(cancelStatus, cancelReason.trim());
                closeCancelModal();
                if (refund) {
                    const data = (await res.json().catch(() => null)) as { message?: string; refund?: { ok: boolean; error?: string | null } } | null;
                    if (data?.refund?.ok) {
                        const patch: Partial<OrderWithRefund> = {
                            payment_status: 'refunded',
                            online_refund: onlineRefund ? { ...onlineRefund, amount: 0, can: false, refunded: true } : null,
                        };
                        onOrderEdit?.(patch);
                        toast.success(data.message ?? 'Pedido cancelado e pagamento devolvido ao cliente.');
                    } else {
                        toast.error(data?.message ?? 'Pedido cancelado, mas o pagamento não foi devolvido. Use "Devolver pagamento" no pedido.');
                    }
                }
            } else {
                toast.error((await errorMessage(res)) ?? 'Não foi possível cancelar o pedido. Tente de novo.');
            }
        } catch {
            toast.error('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setIsSubmitting(false);
        }
    }

    /** Marca como pago ou desfaz (volta para "a receber"). */
    async function setPaymentStatus(next: 'paid' | 'pending') {
        setPaymentBusy(true);
        try {
            const res = await csrfFetch(`/dashboard/orders/${order.id}/payment-status`, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ payment_status: next }),
            });
            if (!res.ok) {
                toast.error(
                    (await errorMessage(res)) ?? (next === 'paid' ? 'Não foi possível marcar como pago.' : 'Não foi possível desfazer o pagamento.'),
                );
                return;
            }
            const data = (await res.json().catch(() => null)) as { history?: OrderEditHistoryEntry | null } | null;
            const history = data?.history;
            onOrderEdit?.({
                payment_status: next,
                ...(history ? { edit_history: [...(order.edit_history ?? order.editHistory ?? []), history] } : {}),
            });
            toast.success(
                next === 'paid'
                    ? `Pedido #${order.order_number} marcado como pago.`
                    : `Pronto: o pedido #${order.order_number} voltou para "a receber".`,
            );
        } catch {
            toast.error('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setPaymentBusy(false);
        }
    }

    /** "Devolver pagamento": devolve o valor todo pelo gateway que cobrou (depois da confirmação). */
    async function handleRefund() {
        if (!onlineRefund?.can) return;
        setRefunding(true);
        try {
            const res = await csrfFetch(`/dashboard/orders/${order.id}/refund`, { method: 'POST' });
            const data = (await res.json().catch(() => null)) as {
                message?: string;
                payment_status?: string;
                history?: OrderEditHistoryEntry | null;
                online_refund?: OnlineRefund | null;
            } | null;
            const history = data?.history;
            const edits = history ? { edit_history: [...(order.edit_history ?? order.editHistory ?? []), history] } : {};
            if (!res.ok) {
                onOrderEdit?.(edits);
                toast.error(data?.message ?? 'Não foi possível devolver o pagamento. Tente de novo.');
                return;
            }
            const patch: Partial<OrderWithRefund> = {
                payment_status: data?.payment_status ?? 'refunded',
                online_refund: data?.online_refund ?? { ...onlineRefund, amount: 0, can: false, refunded: true },
                ...edits,
            };
            onOrderEdit?.(patch);
            setRefundOpen(false);
            toast.success(data?.message ?? 'Pagamento devolvido ao cliente.');
        } catch {
            toast.error('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setRefunding(false);
        }
    }

    function handleUndoPaid() {
        // Pago pela internet: o dinheiro já entrou pelo site — confirma antes.
        if (isOnlinePayment(order.payment_method, order.source)) {
            toast.confirm('Este pedido foi pago pela internet. Quer mesmo voltar para "a receber"?', () => setPaymentStatus('pending'));
            return;
        }
        setPaymentStatus('pending');
    }

    function handleRemoveItem(item: OrderItem) {
        toast.confirm(`Remover "${item.product_name ?? item.product?.name ?? 'item'}" do pedido?`, async () => {
            const res = await csrfFetch(`/dashboard/orders/${order.id}/items/${item.id}`, {
                method: 'DELETE',
            });
            if (res.ok) {
                const data = await res.json();
                onOrderEdit?.({
                    items: order.items.filter((i) => i.id !== item.id),
                    // Mantém o retrato em dia — impressão e cozinha leem dele.
                    ...(Array.isArray(data.items_snapshot) ? { items_snapshot: data.items_snapshot } : {}),
                    subtotal: data.order_totals?.subtotal,
                    total: data.order_totals?.total,
                    ...(typeof data.order_totals?.card_surcharge === 'number' ? { card_surcharge: data.order_totals.card_surcharge } : {}),
                } as Partial<OrderWithDetail>);
            } else {
                const data = await res.json().catch(() => null);
                toast.error(data?.message ?? 'Não foi possível remover o item.');
            }
        });
    }

    const itemCount = (order.items ?? []).reduce((s, i) => s + (Number(i.quantity) || 0), 0);
    const dineInText = (
        <p className="text-sm text-muted-foreground">
            {order.table ? `Mesa ${order.table.number}${order.table.name ? ` · ${order.table.name}` : ''}` : 'O cliente consome no local.'}
        </p>
    );
    const address = order.address_snapshot;
    const changeDue = order.troco_amount != null && order.troco_amount > order.total ? order.troco_amount - order.total : 0;
    const phone = order.customer_phone ?? order.customer?.phone ?? null;

    return (
        <div className="flex h-full min-h-0 flex-col bg-card">
            {/* Cabeçalho + resumo: o que a equipe mais usa fica sempre à vista, sem rolar */}
            <header className="relative shrink-0 border-b border-border bg-card px-4 pt-4 pb-3.5 sm:px-5">
                {/* Faixa com a cor do status atual */}
                <span
                    aria-hidden
                    className="absolute inset-x-0 top-0 h-1 transition-colors duration-300"
                    style={{ backgroundColor: statusColor(order.status?.color) }}
                />
                <div className="flex items-start gap-2">
                    {onBack && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            className="-ml-1.5 lg:hidden"
                            onClick={onBack}
                            aria-label="Voltar para a lista"
                        >
                            <ChevronLeft className="size-5" />
                        </Button>
                    )}
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1.5">
                            <h2 className="text-xl leading-tight font-bold tracking-tight tabular">Pedido #{order.order_number}</h2>
                            {order.status && <StatusPill color={order.status.color} label={order.status.name} pulse={!finished} />}
                        </div>
                        <div className="mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-muted-foreground">
                            {!finished && !isAwaitingRelease(order) && <ElapsedChip createdAt={kitchenSince(order)} now={now} className="-ml-1" />}
                            <span>Feito às {time(order.created_at)}</span>
                            <span aria-hidden>·</span>
                            <span className="inline-flex items-center gap-1">
                                <TypeIcon className="size-3.5" />
                                {order.order_type === 'dine_in' && order.table ? `Mesa ${order.table.number}` : typeMeta.label}
                            </span>
                            {order.created_by && (
                                <span>
                                    · por <span className="font-medium text-foreground/80">{order.created_by.name}</span>
                                    {order.created_by.role === 'employee' && ' (funcionário)'}
                                </span>
                            )}
                        </div>
                    </div>
                    <div className="flex shrink-0 items-center gap-0.5">
                        {storeSlug && order.order_token && <CopyTrackLink slug={storeSlug} token={order.order_token} className="size-8" />}
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            onClick={() => printReceipt(order, storeName, storePhone, printerSettings, { appName, appUrl })}
                            aria-label="Imprimir comanda"
                            title="Imprimir comanda"
                        >
                            <Printer />
                        </Button>
                        {onClose && (
                            <Button type="button" variant="ghost" size="icon-sm" onClick={onClose} aria-label="Fechar detalhes" title="Fechar (Esc)">
                                <X />
                            </Button>
                        )}
                    </div>
                </div>

                {/* Pedido agendado: o dia e a hora que o cliente escolheu ficam em destaque */}
                {order.scheduled_for && (
                    <div className="mt-3 flex items-center gap-2.5 rounded-xl bg-violet-soft px-3 py-2.5 text-violet-text">
                        <CalendarClock className="size-5 shrink-0" />
                        <div className="min-w-0">
                            <p className="text-sm leading-tight font-bold">Agendado para {scheduledLabel(order.scheduled_for, now)}</p>
                            <p className="mt-0.5 text-xs font-medium">
                                {order.released_at
                                    ? `Na cozinha desde as ${time(order.released_at)}.`
                                    : 'Vai para a cozinha e para a impressora perto do horário.'}
                            </p>
                        </div>
                        {/* "Preparar agora" (agendamento do PRO): manda para a cozinha antes da hora */}
                        {showActions && isAwaitingRelease(order) && <Slot name="order.detail.release" order={order} onOrderEdit={onOrderEdit} />}
                    </div>
                )}

                {/* Cliente e total */}
                <div className="mt-3.5 flex items-start gap-3">
                    {phone ? (
                        <button
                            type="button"
                            onClick={() => setCustomerOpen(true)}
                            className="shrink-0 rounded-xl transition-opacity hover:opacity-80 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            aria-label={`Abrir a ficha de ${customerName ?? 'cliente'}`}
                            tabIndex={-1}
                        >
                            <Avatar name={customerName ?? '?'} />
                        </button>
                    ) : (
                        <Avatar name={customerName ?? '?'} />
                    )}
                    <div className="min-w-0 flex-1">
                        {phone ? (
                            <button
                                type="button"
                                onClick={() => setCustomerOpen(true)}
                                title="Ver ficha do cliente"
                                className={cn(
                                    'group/customer inline-flex max-w-full items-center gap-1 rounded-md text-left text-[0.95rem] leading-tight font-semibold underline-offset-4 hover:text-brand-text hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                    customerName ? 'text-foreground' : 'text-muted-foreground italic',
                                )}
                            >
                                <span className="truncate">{customerName ?? 'Cliente sem nome'}</span>
                                <ChevronRight className="size-4 shrink-0 text-muted-foreground transition-transform group-hover/customer:translate-x-0.5 group-hover/customer:text-brand-text" />
                            </button>
                        ) : (
                            <p
                                className={cn(
                                    'truncate text-[0.95rem] leading-tight font-semibold',
                                    customerName ? 'text-foreground' : 'text-muted-foreground italic',
                                )}
                            >
                                {customerName ?? 'Cliente sem nome'}
                            </p>
                        )}
                        <div className="mt-0.5 flex items-center gap-1.5 text-muted-foreground">
                            <Phone className="size-3.5 shrink-0" />
                            <PhoneEditControl orderId={order.id} currentPhone={phone} onSaved={(p) => onOrderEdit?.({ customer_phone: p })} />
                        </div>
                        <CustomerHistoryLine history={order.customer_history} />
                    </div>
                    <div className="shrink-0 text-right">
                        <p className="text-xl leading-tight font-bold tracking-tight tabular">{money(order.total)}</p>
                        <p className="mt-1 inline-flex items-center gap-1 text-xs text-muted-foreground">
                            <PayIcon className="size-3.5" />
                            {paymentMethodLabel(order.payment_method, order.payment_method_label)}
                        </p>
                    </div>
                </div>

                {order.troco_amount != null && order.troco_amount > 0 && (
                    <p className="mt-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 rounded-lg bg-info-soft px-3 py-2 text-sm text-info-text">
                        <span>
                            Troco para <strong className="tabular">{money(order.troco_amount)}</strong>
                        </span>
                        {changeDue > 0 && (
                            <span className="font-semibold">
                                Levar <span className="tabular">{money(changeDue)}</span> de troco
                            </span>
                        )}
                    </p>
                )}

                {/* Ações rápidas: pagamento e correções do pedido */}
                <div className="mt-3 flex flex-wrap items-center gap-2">
                    <PaymentToggle
                        status={order.payment_status}
                        busy={paymentBusy}
                        onMarkPaid={() => setPaymentStatus('paid')}
                        onUndo={handleUndoPaid}
                        canUndo={!onlineRefund}
                    />
                    <AddItemButton onClick={() => setShowAddProduct(true)} label="Item" className="flex-1 sm:flex-none" />
                    <ExtraFeeControl
                        orderId={order.id}
                        triggerLabel="Taxa"
                        triggerClassName="flex-1 sm:flex-none"
                        onAdded={(totals, itemsSnapshot) => {
                            onOrderEdit?.({
                                items_snapshot: itemsSnapshot as OrderWithDetail['items_snapshot'],
                                subtotal: totals.subtotal,
                                total: totals.total,
                                ...(typeof totals.card_surcharge === 'number' ? { card_surcharge: totals.card_surcharge } : {}),
                            });
                        }}
                    />
                </div>

                {/* Pagou depois do cancelamento: reabrir o pedido ou devolver o valor */}
                {paidAfterCancel && onlineRefund && (
                    <div role="alert" className="mt-3 rounded-xl bg-warning-soft px-3 py-2.5 text-warning-text">
                        <div className="flex gap-2.5">
                            <TriangleAlert className="mt-0.5 size-4.5 shrink-0" />
                            <div className="min-w-0">
                                <p className="text-sm leading-tight font-bold">O pagamento chegou depois do cancelamento</p>
                                <p className="mt-0.5 text-xs font-medium">
                                    O cliente pagou {money(onlineRefund.amount)} {byGateway(onlineRefund)} com o pedido já cancelado. Reabra o pedido
                                    para preparar ou devolva o valor.
                                </p>
                            </div>
                        </div>
                        <div className="mt-2.5 flex flex-wrap gap-2 pl-7">
                            {reopenStatuses.length > 0 && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger
                                        render={<Button type="button" variant="outline" size="xs" className="bg-card" disabled={isSubmitting} />}
                                    >
                                        {isSubmitting ? <Loader2 className="animate-spin" /> : <RotateCcw />}
                                        Reabrir pedido
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="start" className="min-w-56">
                                        <DropdownMenuLabel>Reabrir em qual etapa?</DropdownMenuLabel>
                                        {reopenStatuses.map((s) => (
                                            <DropdownMenuItem key={s.id} onClick={() => handleAdvance(s)}>
                                                <span className="size-2.5 shrink-0 rounded-full" style={{ backgroundColor: statusColor(s.color) }} />
                                                <span className="flex-1">{s.name}</span>
                                            </DropdownMenuItem>
                                        ))}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                            {canRefund && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="xs"
                                    className="bg-card"
                                    onClick={() => setRefundOpen(true)}
                                    disabled={refunding}
                                >
                                    <HandCoins />
                                    Devolver pagamento
                                </Button>
                            )}
                        </div>
                    </div>
                )}

                {/* Contestação no cartão ou disputa aberta no gateway (fora do DROPE Delivery) */}
                {onlineRefund?.reversal && (
                    <div role="alert" className="mt-3 flex gap-2.5 rounded-xl bg-danger-soft px-3 py-2.5 text-danger-text">
                        <TriangleAlert className="mt-0.5 size-4.5 shrink-0" />
                        <div className="min-w-0">
                            <p className="text-sm leading-tight font-bold">
                                {onlineRefund.reversal === 'charged_back' ? 'Contestação no cartão (chargeback)' : 'Pagamento em disputa'}
                            </p>
                            <p className="mt-0.5 text-xs font-medium">
                                {onlineRefund.reversal === 'charged_back'
                                    ? `O cliente contestou a compra no cartão e o dinheiro voltou para ele ${byGateway(onlineRefund)}. Se o pedido foi entregue, responda a contestação no painel ${ofGateway(onlineRefund)}.`
                                    : `O cliente abriu uma disputa do pagamento ${byGateway(onlineRefund)}. Responda no painel ${ofGateway(onlineRefund)}. Enquanto a disputa corre, não dá para devolver o pagamento por aqui.`}
                            </p>
                        </div>
                    </div>
                )}

                {/* Mais um pagamento online com o pedido já pago (na loja ou por outra cobrança) */}
                {paidTwice.length > 0 && (
                    <div role="alert" className="mt-3 flex gap-2.5 rounded-xl bg-warning-soft px-3 py-2.5 text-warning-text">
                        <TriangleAlert className="mt-0.5 size-4.5 shrink-0" />
                        <div className="min-w-0">
                            <p className="text-sm leading-tight font-bold">O cliente pode ter pago duas vezes</p>
                            {paidTwice.map((p) => (
                                <p key={p.reference} className="mt-0.5 text-xs font-medium">
                                    Chegou um pagamento online de <strong className="font-semibold tabular">{money(p.amount)}</strong> {p.by} com o
                                    pedido já pago{p.kind === 'store' ? ' na loja' : ''}. Se o cliente pagou duas vezes, devolva este valor pelo
                                    painel {p.panel}.
                                </p>
                            ))}
                            {canRefund && (
                                <p className="mt-0.5 text-xs font-medium">
                                    Não use o botão “Devolver pagamento” para isso: ele devolve o pagamento principal e marca o pedido como devolvido.
                                </p>
                            )}
                        </div>
                    </div>
                )}

                {/* Pago online: a devolução sai pelo próprio gateway */}
                {canRefund && !paidAfterCancel && onlineRefund && (
                    <div className="mt-3 flex items-center gap-2.5 rounded-lg border border-border bg-subtle px-3 py-2">
                        <HandCoins className="size-4 shrink-0 text-muted-foreground" />
                        <p className="min-w-0 flex-1 text-xs text-muted-foreground">
                            Pago online {byGateway(onlineRefund)}:{' '}
                            <strong className="font-semibold text-foreground tabular">{money(onlineRefund.amount)}</strong>
                        </p>
                        <Button type="button" variant="ghost" size="xs" className="shrink-0" onClick={() => setRefundOpen(true)} disabled={refunding}>
                            {refunding ? <Loader2 className="animate-spin" /> : <Undo2 />}
                            Devolver pagamento
                        </Button>
                    </div>
                )}
                {refundLocked && !paidAfterCancel && onlineRefund && (
                    <div className="mt-3 flex items-center gap-2.5 rounded-lg border border-border bg-subtle px-3 py-2">
                        <HandCoins className="size-4 shrink-0 text-muted-foreground" />
                        <p className="min-w-0 flex-1 text-xs text-muted-foreground">
                            Pago online {byGateway(onlineRefund)}:{' '}
                            <strong className="font-semibold text-foreground tabular">{money(onlineRefund.amount)}</strong>. Só o gerente ou o dono
                            pode devolver.
                        </p>
                    </div>
                )}

                {/* Mesmo cliente com outro pedido em aberto: juntar evita duas entregas e duas taxas */}
                {showActions && onMerged && sameCustomerOpen.length > 0 && (
                    <div className="mt-3 flex items-center gap-2.5 rounded-xl bg-info-soft px-3 py-2.5 text-info-text">
                        <Combine className="size-4.5 shrink-0" />
                        <p className="min-w-0 flex-1 text-sm leading-snug font-medium">
                            {sameCustomerOpen.length === 1
                                ? 'Este cliente tem outro pedido em aberto: '
                                : 'Este cliente tem outros pedidos em aberto: '}
                            <strong className="tabular">{sameCustomerOpen.map((o) => `#${o.order_number}`).join(', ')}</strong>
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            size="xs"
                            className="shrink-0"
                            onClick={() => setMergeOpen({ preselect: sameCustomerOpen.length === 1 ? sameCustomerOpen[0].id : null })}
                        >
                            Juntar
                        </Button>
                    </div>
                )}
            </header>

            {/* Conteúdo */}
            <div className="min-h-0 flex-1 divide-y divide-border overflow-y-auto overscroll-contain">
                {/* Observação do cliente — em destaque, para ninguém deixar passar */}
                {order.observations && (
                    <div className="border-b-0 px-4 pt-4 sm:px-5">
                        <section className="flex gap-2.5 rounded-xl bg-warning-soft px-3.5 py-3 text-warning-text">
                            <MessageSquareWarning className="mt-0.5 size-4.5 shrink-0" />
                            <div className="min-w-0">
                                <p className="text-[11px] font-semibold tracking-wider uppercase">Observação do cliente</p>
                                <p className="mt-0.5 text-sm font-medium break-words whitespace-pre-line">{order.observations}</p>
                            </div>
                        </section>
                    </div>
                )}

                {/* Itens + totais */}
                <Block
                    icon={ShoppingBasket}
                    tone="brand"
                    title="Itens"
                    action={
                        itemCount > 0 && (
                            <span className="text-xs font-medium text-muted-foreground tabular">
                                {itemCount} {itemCount === 1 ? 'item' : 'itens'}
                            </span>
                        )
                    }
                >
                    <ItemsList
                        order={order}
                        onRemove={handleRemoveItem}
                        renderNote={(item) => (
                            <ItemNoteEditControl
                                orderId={order.id}
                                itemId={item.id}
                                currentNote={item.observations}
                                onSaved={(note, itemsSnapshot) => {
                                    onOrderEdit?.({
                                        items: order.items.map((i) => (i.id === item.id ? { ...i, observations: note } : i)),
                                        ...(itemsSnapshot ? { items_snapshot: itemsSnapshot } : {}),
                                    } as Partial<OrderWithDetail>);
                                }}
                            />
                        )}
                    />

                    <div className="mt-4">
                        <Totals order={order} />
                    </div>
                </Block>

                {/* Entrega / retirada / mesa */}
                <Block
                    icon={TypeIcon}
                    tone={typeMeta.tone}
                    title={TYPE_TITLE[order.order_type] ?? typeMeta.label}
                    action={
                        showActions && (
                            <Button type="button" variant="ghost" size="xs" onClick={() => setShowChangeType(true)}>
                                <Pencil />
                                Mudar tipo
                            </Button>
                        )
                    }
                >
                    {order.order_type === 'delivery' &&
                        (address && (address.street || address.neighborhood || address.bairro) ? (
                            <div className="flex items-start gap-2.5">
                                <MapPin className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                <div className="min-w-0 text-sm">
                                    <p className="font-medium text-foreground">
                                        {address.street}
                                        {address.number ? `, ${address.number}` : ''}
                                    </p>
                                    {(address.neighborhood || address.bairro) && (
                                        <p className="text-muted-foreground">{address.neighborhood || address.bairro}</p>
                                    )}
                                    {address.complement && <p className="text-muted-foreground">{address.complement}</p>}
                                    {address.reference && <p className="text-muted-foreground">Referência: {address.reference}</p>}
                                </div>
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">Endereço não informado.</p>
                        ))}
                    {order.order_type === 'pickup' && <p className="text-sm text-muted-foreground">O cliente vai buscar o pedido na loja.</p>}
                    {/* Consumo no local: a extensão Mesas põe aqui a troca de mesa (encaixe "order.detail.table");
                        sem ela (ou com a loja sem mesas), o texto de sempre. Retirada e entrega não têm mesa. */}
                    {order.order_type === 'dine_in' && (
                        <Slot name="order.detail.table" order={order} onOrderEdit={onOrderEdit} plain={dineInText} fallback={dineInText} />
                    )}

                    {order.order_type === 'delivery' && (
                        <LockedFeature
                            module="drivers"
                            compact
                            title="Entregador"
                            description="Escolha quem leva o pedido e avise o entregador no WhatsApp."
                            className="mt-3"
                            slot="order.detail.driver"
                            slotProps={{ order, drivers: drivers ?? [], onOrderEdit }}
                        />
                    )}
                </Block>

                {/* Histórico (fechado por padrão) */}
                <HistoryBlock order={order} statuses={statuses} />

                {/* Encaixe das extensões: um bloco no fim do detalhe (a extensão desenha só o conteúdo) */}
                {detailSlot && (
                    <section className="px-4 py-4 sm:px-5">
                        <Slot name="order.detail.after" order={order} place="panel" />
                    </section>
                )}
            </div>

            {/* Ações — fixas embaixo */}
            {showActions && (nextStatus || otherStatuses.length > 0 || cancelStatus) && (
                <footer className="shrink-0 border-t border-border bg-card px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-5">
                    <div className="flex items-center gap-2">
                        {nextStatus && (
                            <Button
                                type="button"
                                variant="brand"
                                size="lg"
                                className="min-w-0 flex-1"
                                onClick={() => handleAdvance(nextStatus)}
                                disabled={isSubmitting}
                            >
                                {isSubmitting ? <Loader2 className="animate-spin" /> : null}
                                <span className="truncate">
                                    {isSubmitting ? (
                                        'Mudando…'
                                    ) : advanceLabelIsConfirm(order.status) ? (
                                        'Confirmar pedido'
                                    ) : (
                                        <>Mover para {nextStatus.name}</>
                                    )}
                                </span>
                                {!isSubmitting && <ArrowRight />}
                            </Button>
                        )}
                        <DropdownMenu>
                            <DropdownMenuTrigger
                                render={
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="lg"
                                        className={cn(nextStatus ? 'px-4 max-sm:w-12 max-sm:px-0' : 'flex-1')}
                                        disabled={isSubmitting}
                                        aria-label="Mais ações: outro status ou cancelar"
                                    />
                                }
                            >
                                <EllipsisVertical />
                                <span className={cn(nextStatus && 'max-sm:sr-only')}>{nextStatus ? 'Mais' : 'Mudar status'}</span>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent side="top" align="end" className="min-w-60">
                                {otherStatuses.length > 0 && (
                                    <>
                                        <DropdownMenuLabel>Mudar para outro status</DropdownMenuLabel>
                                        {otherStatuses.map((s) => (
                                            <DropdownMenuItem key={s.id} onClick={() => handleAdvance(s)}>
                                                <span className="size-2.5 shrink-0 rounded-full" style={{ backgroundColor: statusColor(s.color) }} />
                                                <span className="flex-1">{s.name}</span>
                                            </DropdownMenuItem>
                                        ))}
                                    </>
                                )}
                                {onMerged && (
                                    <>
                                        {otherStatuses.length > 0 && <DropdownMenuSeparator />}
                                        <DropdownMenuItem onClick={() => setMergeOpen({ preselect: null })}>
                                            <Combine />
                                            Juntar com outro pedido
                                        </DropdownMenuItem>
                                    </>
                                )}
                                {cancelStatus && (
                                    <>
                                        {(otherStatuses.length > 0 || onMerged) && <DropdownMenuSeparator />}
                                        <DropdownMenuItem variant="destructive" onClick={() => setShowCancelModal(true)}>
                                            <CircleX />
                                            Cancelar pedido
                                        </DropdownMenuItem>
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                </footer>
            )}

            {/* Ficha rápida do cliente (clique no nome) */}
            {phone && (
                <CustomerQuickView
                    phone={phone}
                    fallbackName={customerName}
                    currentOrderId={order.id}
                    open={customerOpen}
                    onOpenChange={setCustomerOpen}
                />
            )}

            {/* Adicionar produto */}
            {showAddProduct && (
                <AddProductModal
                    orderId={order.id}
                    products={products}
                    onAdded={(item, totals, itemsSnapshot, added) => {
                        onOrderEdit?.({
                            items: [...order.items, ...(added?.length ? added : [item])],
                            items_snapshot: itemsSnapshot,
                            subtotal: totals.subtotal,
                            total: totals.total,
                            ...(typeof totals.card_surcharge === 'number' ? { card_surcharge: totals.card_surcharge } : {}),
                        } as Partial<OrderWithDetail>);
                    }}
                    onClose={() => setShowAddProduct(false)}
                />
            )}

            {/* Mudar tipo do pedido */}
            {showChangeType && (
                <ChangeOrderTypeModal
                    orderId={order.id}
                    currentType={order.order_type}
                    currentPhone={phone}
                    deliveryZones={deliveryZones}
                    context="owner"
                    onSaved={(data) => {
                        onOrderEdit?.({
                            order_type: data.order_type,
                            delivery_fee: data.delivery_fee,
                            address_snapshot: data.address_snapshot,
                            table_id: data.table_id,
                            table: data.table,
                            card_surcharge: data.card_surcharge,
                            ...(typeof data.subtotal === 'number' ? { subtotal: data.subtotal } : {}),
                            total: data.total,
                        } as Partial<OrderWithDetail>);
                    }}
                    onClose={() => setShowChangeType(false)}
                />
            )}

            {/* Cancelar pedido */}
            <Dialog
                open={showCancelModal}
                onOpenChange={(open) => {
                    if (!open && !isSubmitting) closeCancelModal();
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <span className="mb-1 flex size-11 items-center justify-center rounded-2xl bg-danger-soft text-danger-text">
                            <CircleX className="size-5" />
                        </span>
                        <DialogTitle>Cancelar o pedido #{order.order_number}?</DialogTitle>
                        <DialogDescription>O pedido sai da lista de pedidos em andamento. Isso não pode ser desfeito.</DialogDescription>
                    </DialogHeader>

                    <Field
                        label="Por que está cancelando?"
                        htmlFor="cancel-reason"
                        required
                        error={cancelReason.length > 0 && reasonLength < 10 ? `Escreva pelo menos 10 letras (${reasonLength}/10).` : null}
                        hint="O motivo fica salvo no histórico do pedido."
                    >
                        <Textarea
                            id="cancel-reason"
                            value={cancelReason}
                            onChange={(e) => setCancelReason(e.target.value)}
                            placeholder="Ex.: cliente desistiu, produto acabou…"
                            rows={4}
                            className="resize-none"
                            autoFocus
                        />
                    </Field>

                    {/* Pago online: devolver junto com o cancelamento */}
                    {canRefund && onlineRefund && (
                        <label
                            htmlFor="cancel-refund"
                            className="flex cursor-pointer items-start gap-3 rounded-xl border border-border bg-subtle px-3.5 py-3"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block text-sm font-semibold">
                                    Devolver <span className="tabular">{money(onlineRefund.amount)}</span> ao cliente
                                </span>
                                <span className="mt-0.5 block text-xs text-muted-foreground">
                                    Este pedido foi pago online. O valor volta {byGateway(onlineRefund)} para quem pagou.
                                </span>
                            </span>
                            <Switch
                                id="cancel-refund"
                                className="mt-0.5"
                                checked={refundOnCancel}
                                onCheckedChange={(checked: boolean) => setRefundOnCancel(checked)}
                                disabled={isSubmitting}
                            />
                        </label>
                    )}
                    {refundLocked && onlineRefund && (
                        <div className="flex items-start gap-3 rounded-xl border border-border bg-subtle px-3.5 py-3">
                            <HandCoins className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                            <p className="min-w-0 flex-1 text-xs text-muted-foreground">
                                Este pedido foi pago online (
                                <strong className="font-semibold text-foreground tabular">{money(onlineRefund.amount)}</strong>{' '}
                                {byGateway(onlineRefund)}). Cancelar não devolve o valor: peça ao gerente ou ao dono para devolver.
                            </p>
                        </div>
                    )}

                    <div className="-mx-6 -mb-6 flex flex-col-reverse gap-2 rounded-b-3xl border-t border-border bg-subtle px-6 py-4 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" onClick={closeCancelModal} disabled={isSubmitting}>
                            Voltar
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={handleCancelConfirm}
                            disabled={reasonLength < 10 || isSubmitting}
                            className="bg-danger text-danger-foreground hover:bg-danger/90 hover:text-danger-foreground"
                        >
                            {isSubmitting ? <Loader2 className="animate-spin" /> : <CircleX />}
                            {isSubmitting ? 'Cancelando…' : 'Cancelar pedido'}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>

            {/* Devolver pagamento (confirmação com o valor) */}
            {onlineRefund && (
                <Dialog
                    open={refundOpen}
                    onOpenChange={(open) => {
                        if (!open && !refunding) setRefundOpen(false);
                    }}
                >
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <span className="mb-1 flex size-11 items-center justify-center rounded-2xl bg-warning-soft text-warning-text">
                                <HandCoins className="size-5" />
                            </span>
                            <DialogTitle>Devolver o pagamento do pedido #{order.order_number}?</DialogTitle>
                            <DialogDescription>
                                <strong className="font-semibold text-foreground tabular">{money(onlineRefund.amount)}</strong> voltam{' '}
                                {byGateway(onlineRefund)} para quem pagou (no cartão ou na conta do Pix). Isso não pode ser desfeito.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="-mx-6 -mb-6 flex flex-col-reverse gap-2 rounded-b-3xl border-t border-border bg-subtle px-6 py-4 sm:flex-row sm:justify-end">
                            <Button type="button" variant="outline" onClick={() => setRefundOpen(false)} disabled={refunding}>
                                Voltar
                            </Button>
                            <Button type="button" variant="brand" onClick={handleRefund} disabled={refunding || !canRefund}>
                                {refunding ? <Loader2 className="animate-spin" /> : <HandCoins />}
                                {refunding ? 'Devolvendo…' : `Devolver ${money(onlineRefund.amount)}`}
                            </Button>
                        </div>
                    </DialogContent>
                </Dialog>
            )}

            {/* Juntar pedidos do mesmo cliente */}
            {mergeOpen && onMerged && (
                <MergeOrdersDialog order={order} preselectId={mergeOpen.preselect} onClose={() => setMergeOpen(null)} onMerged={onMerged} />
            )}

            {/* Etapa mudada aqui: as extensões reagem (ex.: o PRO pergunta quem leva ao entrar em "em entrega") */}
            <Slot
                name="orders.status-changed"
                change={statusChange && { ...statusChange, order }}
                drivers={drivers ?? []}
                onOrderEdit={(_orderId: number, updated: Partial<OrderWithDetail>) => onOrderEdit?.(updated)}
                onDone={() => setStatusChange(null)}
                place="panel"
            />
        </div>
    );
}
