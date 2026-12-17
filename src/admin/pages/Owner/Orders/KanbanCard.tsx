import { memo, type CSSProperties, type KeyboardEvent } from 'react';
import { useDraggable } from '@dnd-kit/core';
import { ArrowRight, Bot, Loader2, MessageSquareWarning, Store } from 'lucide-react';
import { StatusPill } from '@/components/panel';
import { money } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    CopyTrackLink,
    CustomerOrderTag,
    ElapsedChip,
    McpOriginChip,
    OrderTypeChip,
    PaymentStatusBadge,
    ScheduledChip,
    advanceLabelIsConfirm,
    isAwaitingRelease,
    isFinished,
    itemsSummary,
    kitchenSince,
    paymentMethodIcon,
    paymentMethodShort,
    statusColor,
    statusTint,
    type LineLike,
    type McpOrigin,
    type StatusLike,
} from './OrderShared';

/** Formato usado pela página "Histórico de pedidos" (Index) — mantido para compatibilidade. */
interface Order {
    id: number;
    order_number: number;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    status: { id: number; name: string; color: string; is_terminal: boolean; is_cancellation: boolean } | null;
    subtotal: number;
    delivery_fee: number;
    total: number;
    payment_method: string;
    payment_status: string;
    customer_name: string | null;
    customer_phone: string | null;
    customer: { name: string; phone: string } | null;
    created_at: string;
}

export type { Order };

/** O mínimo que um cartão precisa. Campos extras deixam o cartão mais completo. */
export interface BoardOrder {
    id: number;
    order_number: number;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    status: StatusLike | null;
    total: number;
    payment_method: string;
    /** Nome da forma (servidor, com o das formas de extensões). */
    payment_method_label?: string;
    payment_status: string;
    /** Etapa do "Avançar" pelo tipo do pedido (servidor: Statuses::next). */
    next_status_id?: number | null;
    customer_name: string | null;
    customer_phone?: string | null;
    customer?: { name: string; phone: string } | null;
    created_at: string;
    order_token?: string;
    source?: 'online' | 'pos';
    items?: LineLike[];
    table?: { id: number; number: string; name: string | null } | null;
    created_by?: { id: number; name: string; role: string } | null;
    observations?: string | null;
    customer_order_number?: number | null;
    /** Pedido feito pelo atendente IA no WhatsApp. */
    created_by_ai?: boolean;
    /** Pedido lançado pelo lojista num assistente via MCP (ChatGPT, Claude). */
    created_via_mcp?: McpOrigin | null;
    /** Pedido agendado (ISO 8601). Com released_at vazio ainda não foi para a cozinha. */
    scheduled_for?: string | null;
    released_at?: string | null;
}

export interface OrderCardProps<T extends BoardOrder = BoardOrder> {
    order: T;
    onViewDetail: (order: T) => void;
    /** Relógio compartilhado (ms). */
    now: number;
    /** Próximo status sugerido + ação de avançar com um clique. */
    nextStatus?: StatusLike | null;
    onAdvance?: (order: T, status: StatusLike) => void;
    advancing?: boolean;
    /** Pedido que acabou de chegar (destaque). */
    isNew?: boolean;
    /** Pedido aberto nos detalhes. */
    isSelected?: boolean;
    /** Mostra o status no cartão (útil na lista, onde os status se misturam). */
    showStatus?: boolean;
    /** Slug da loja para o botão "copiar link de acompanhamento". */
    storeSlug?: string;
    /** Cópia que segue o mouse durante o arraste. */
    overlay?: boolean;
    className?: string;
    style?: CSSProperties;
    dragProps?: Record<string, unknown>;
    nodeRef?: (el: HTMLElement | null) => void;
    dragging?: boolean;
}

/**
 * Cartão do pedido (só apresentação). Usado no quadro e na lista.
 *
 * Pouca cor de propósito: o que chama atenção é só o que pede ação — pedido
 * atrasado, observação do cliente, cliente novo e pagamento a receber.
 */
function OrderCardInner<T extends BoardOrder>({
    order,
    onViewDetail,
    now,
    nextStatus,
    onAdvance,
    advancing,
    isNew,
    isSelected,
    showStatus,
    storeSlug,
    overlay,
    className,
    style,
    dragProps,
    nodeRef,
    dragging,
}: OrderCardProps<T>) {
    const finished = isFinished(order.status);
    const name = order.customer_name ?? order.customer?.name ?? null;
    const summary = itemsSummary(order.items);
    const PayIcon = paymentMethodIcon(order.payment_method);
    const launchedBy = order.created_by?.name?.split(' ')[0] ?? null;

    function handleKeyDown(e: KeyboardEvent<HTMLElement>) {
        if (e.target !== e.currentTarget) return;
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            onViewDetail(order);
        }
    }

    return (
        <article
            ref={nodeRef}
            style={style}
            {...dragProps}
            role="button"
            tabIndex={0}
            aria-label={`Pedido #${order.order_number}${name ? `, ${name}` : ''}. Abrir detalhes`}
            onClick={() => onViewDetail(order)}
            onKeyDown={handleKeyDown}
            className={cn(
                'group/card relative cursor-pointer rounded-xl border border-border bg-card p-3 text-card-foreground outline-none select-none',
                'transition-[border-color,opacity,transform] duration-200 hover:border-foreground/25 focus-visible:ring-3 focus-visible:ring-ring',
                isSelected && 'border-brand ring-1 ring-brand hover:border-brand',
                isNew && 'animate-scale-in border-brand ring-2 ring-brand/25',
                dragging && 'opacity-40',
                overlay && 'rotate-[1.5deg] cursor-grabbing shadow-float',
                className,
            )}
        >
            {/* Número + tempo de espera */}
            <div className="flex items-center gap-1.5">
                <span className="text-[0.95rem] font-bold tracking-tight tabular">#{order.order_number}</span>
                {isNew && (
                    <span className="inline-flex h-5 items-center rounded-full bg-brand px-1.5 text-[10px] font-bold tracking-wide text-brand-foreground uppercase animate-pop">
                        Novo
                    </span>
                )}
                {order.source === 'pos' && (
                    <span
                        title={order.created_by ? `Lançado no caixa por ${order.created_by.name}` : 'Lançado no caixa (PDV)'}
                        className="inline-flex h-5 items-center gap-0.5 rounded-full border border-border px-1.5 text-[10px] font-semibold text-muted-foreground"
                    >
                        <Store className="size-3" />
                        PDV
                    </span>
                )}
                {order.created_by_ai && (
                    <span
                        title="Pedido feito pelo atendente IA no WhatsApp"
                        className="inline-flex h-5 items-center gap-0.5 rounded-full bg-violet-soft px-1.5 text-[10px] font-semibold text-violet-text"
                    >
                        <Bot className="size-3" />
                        IA
                    </span>
                )}
                {order.created_via_mcp && <McpOriginChip origin={order.created_via_mcp} />}
                <div className="ml-auto flex items-center gap-0.5">
                    {!isAwaitingRelease(order) && (
                        <ElapsedChip createdAt={finished ? order.created_at : kitchenSince(order)} now={now} finished={finished} />
                    )}
                    {storeSlug && order.order_token && !overlay && <CopyTrackLink slug={storeSlug} token={order.order_token} />}
                </div>
            </div>

            {/* Cliente */}
            <p className={cn('mt-1 truncate text-sm font-semibold', name ? 'text-foreground' : 'font-medium text-muted-foreground italic')}>
                {name ?? 'Cliente sem nome'}
            </p>
            <p className="mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-muted-foreground">
                <OrderTypeChip type={order.order_type} tableNumber={order.table?.number} className="h-5 px-1.5 text-[11px] [&_svg]:size-3" />
                {order.customer_order_number != null && (
                    <>
                        <span aria-hidden>·</span>
                        <CustomerOrderTag number={order.customer_order_number} />
                    </>
                )}
                {launchedBy && order.source !== 'pos' && (
                    <>
                        <span aria-hidden>·</span>
                        <span className="truncate">por {launchedBy}</span>
                    </>
                )}
                {showStatus && order.status && (
                    <span className="ml-auto">
                        <StatusPill color={order.status.color} label={order.status.name} />
                    </span>
                )}
            </p>

            {/* Pedido agendado: dia e hora que o cliente escolheu */}
            {order.scheduled_for && (
                <div className="mt-2">
                    <ScheduledChip scheduledFor={order.scheduled_for} releasedAt={order.released_at} now={now} />
                </div>
            )}

            {/* Itens */}
            {summary && (
                <p className="mt-2 line-clamp-2 text-xs leading-relaxed text-muted-foreground">
                    <span className="font-semibold text-foreground">
                        {summary.count} {summary.count === 1 ? 'item' : 'itens'}
                    </span>
                    <span aria-hidden> · </span>
                    {summary.text}
                </p>
            )}

            {/* Observação do cliente — não pode passar despercebida */}
            {order.observations && (
                <p className="mt-2 flex items-start gap-1.5 rounded-lg bg-warning-soft px-2 py-1.5 text-xs font-medium text-warning-text">
                    <MessageSquareWarning className="mt-px size-3.5 shrink-0" aria-label="Observação do cliente" />
                    <span className="line-clamp-2 break-words">{order.observations}</span>
                </p>
            )}

            {/* Total + pagamento */}
            <div className="mt-2.5 flex items-center justify-between gap-2 border-t border-border pt-2.5">
                <span className="text-base leading-none font-bold tracking-tight tabular">{money(order.total)}</span>
                <span className="flex min-w-0 items-center gap-1 text-xs text-muted-foreground">
                    <PayIcon className="size-3.5 shrink-0" />
                    <span className="truncate">{paymentMethodShort(order.payment_method, order.payment_method_label)}</span>
                    <PaymentStatusBadge status={order.payment_status} className="ml-0.5 shrink-0" />
                </span>
            </div>

            {/* Avançar com um clique */}
            {nextStatus && onAdvance && !overlay && (
                <button
                    type="button"
                    disabled={advancing}
                    onPointerDown={(e) => e.stopPropagation()}
                    onKeyDown={(e) => e.stopPropagation()}
                    onClick={(e) => {
                        e.stopPropagation();
                        onAdvance(order, nextStatus);
                    }}
                    style={statusTint(nextStatus.color, 16, 74)}
                    className="group/adv relative mt-2.5 flex h-9 w-full items-center justify-center gap-1.5 overflow-hidden rounded-lg px-3 text-[0.8rem] font-semibold transition-transform outline-none focus-visible:ring-3 focus-visible:ring-ring active:scale-[0.98] disabled:cursor-wait disabled:opacity-70"
                >
                    <span aria-hidden className="absolute inset-0 bg-foreground/0 transition-colors group-hover/adv:bg-foreground/6" />
                    {advancing ? (
                        <Loader2 className="relative size-4 animate-spin" />
                    ) : (
                        <span
                            aria-hidden
                            className="relative size-2 shrink-0 rounded-full"
                            style={{ backgroundColor: statusColor(nextStatus.color) }}
                        />
                    )}
                    <span className="relative truncate">
                        {advancing ? (
                            'Mudando…'
                        ) : advanceLabelIsConfirm(order.status) ? (
                            <strong className="font-bold">Confirmar pedido</strong>
                        ) : (
                            <>
                                Mover para <strong className="font-bold">{nextStatus.name}</strong>
                            </>
                        )}
                    </span>
                    {!advancing && <ArrowRight className="relative size-4 shrink-0 transition-transform group-hover/adv:translate-x-0.5" />}
                </button>
            )}
        </article>
    );
}

export const OrderCard = memo(OrderCardInner) as typeof OrderCardInner;

/** Cartão arrastável do quadro (arraste para outra coluna para mudar o status). */
function KanbanCardInner<T extends BoardOrder>(
    props: Omit<OrderCardProps<T>, 'now' | 'dragProps' | 'nodeRef' | 'dragging'> & { now?: number; draggable?: boolean },
) {
    const { draggable = true, now, ...rest } = props;
    const { listeners, setNodeRef, isDragging } = useDraggable({ id: props.order.id, disabled: !draggable });
    // Só os eventos do mouse: o arraste é um atalho no computador. No teclado/toque,
    // o cartão abre os detalhes e o botão "Mover para …" muda o status.
    return (
        <OrderCard
            {...rest}
            now={now ?? Date.now()}
            nodeRef={setNodeRef}
            dragProps={draggable ? { ...listeners } : undefined}
            dragging={isDragging}
        />
    );
}

export const KanbanCard = memo(KanbanCardInner) as typeof KanbanCardInner;
