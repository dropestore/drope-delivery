import { useMemo, useState, type ReactNode } from 'react';
import { DndContext, DragOverlay, PointerSensor, useDroppable, useSensor, useSensors, type DragEndEvent, type DragStartEvent } from '@dnd-kit/core';
import { router } from '@inertiajs/react';
import { Inbox } from 'lucide-react';
import { cn } from '@/lib/utils';
import { KanbanCard, OrderCard, type BoardOrder } from './KanbanCard';
import {
    entryStatus,
    groupByStatus,
    isFinished,
    nextStatusOf,
    statusColor,
    statusTint,
    useNow,
    withOrderStatuses,
    type StatusLike,
} from './OrderShared';

interface BoardStatus extends StatusLike {
    slug?: string;
}

interface Props<T extends BoardOrder> {
    statuses: BoardStatus[];
    orders: T[];
    onViewDetail: (order: T) => void;
    /** Colunas a mostrar. Padrão: todos os status, menos "cancelado". */
    columns?: BoardStatus[];
    /**
     * Mudança de status ao soltar o cartão em outra coluna.
     * Padrão (página de histórico): PATCH via Inertia.
     */
    onMove?: (order: T, status: BoardStatus) => void;
    /** Ativa o botão "Mover para …" em cada cartão. */
    onAdvance?: (order: T, status: StatusLike) => void;
    advancingId?: number | null;
    newOrderIds?: Set<number>;
    selectedId?: number | null;
    storeSlug?: string;
    /** Ocupa toda a altura disponível; cada coluna rola sozinha. */
    fill?: boolean;
    /** Pedidos em andamento: mais antigo primeiro (o mais urgente fica no topo). */
    prioritizeOldest?: boolean;
    className?: string;
}

const time = (iso: string) => new Date(iso).getTime() || 0;

/** Ordem na coluna: desde quando está na cozinha; agendado esperando a hora vai para o fim, pelo horário marcado. */
const kitchenKey = (o: BoardOrder) => (o.scheduled_for && !o.released_at ? 1e13 + time(o.scheduled_for) : time(o.released_at ?? o.created_at));

function Column({
    status,
    count,
    fill,
    droppable,
    children,
}: {
    status: BoardStatus;
    count: number;
    fill?: boolean;
    droppable: boolean;
    children: ReactNode;
}) {
    const { setNodeRef, isOver } = useDroppable({ id: `status-${status.id}`, disabled: !droppable });
    const color = statusColor(status.color);

    return (
        <section
            aria-label={`${status.name}: ${count} ${count === 1 ? 'pedido' : 'pedidos'}`}
            className={cn(
                // Cada coluna tem a cor do seu status: faixa no topo + fundo levemente tingido.
                'relative flex shrink-0 snap-start flex-col overflow-hidden rounded-2xl transition-[box-shadow,background-color] duration-200',
                fill
                    ? 'h-full w-[min(86vw,21rem)] lg:w-auto lg:max-w-[26rem] lg:min-w-[17.5rem] lg:flex-1'
                    : 'min-h-[420px] w-[min(86vw,20rem)] sm:w-80',
                isOver && 'ring-2 ring-brand/60',
            )}
            style={{ backgroundColor: `color-mix(in oklab, ${color} ${isOver ? 16 : 8}%, var(--muted))` }}
        >
            <span aria-hidden className="absolute inset-x-0 top-0 h-1" style={{ backgroundColor: color }} />
            <header className="flex items-center gap-2 px-3 pt-3.5 pb-2">
                <span aria-hidden className="size-2.5 shrink-0 rounded-full" style={{ backgroundColor: color }} />
                <h3 className="min-w-0 flex-1 truncate text-sm font-semibold tracking-tight text-foreground">{status.name}</h3>
                <span
                    key={count}
                    className="inline-flex h-6 min-w-6 animate-pop items-center justify-center rounded-full px-2 text-xs font-bold tabular"
                    style={statusTint(status.color, 22, 78)}
                >
                    {count}
                </span>
            </header>
            <div ref={setNodeRef} className={cn('flex flex-col gap-2 px-2 pb-2', fill && 'min-h-0 flex-1 overflow-y-auto overscroll-contain')}>
                {children}
            </div>
        </section>
    );
}

/** Coluna vazia. `entry`: é a etapa em que os pedidos novos entram (a inicial). */
function ColumnEmpty({ entry }: { entry: boolean }) {
    return (
        <div className="flex flex-col items-center gap-1.5 rounded-xl border border-dashed border-border/80 px-3 py-8 text-center">
            <Inbox className="size-5 text-muted-foreground/70" strokeWidth={1.75} />
            <p className="text-xs font-medium text-muted-foreground">{entry ? 'Novos pedidos aparecem aqui sozinhos' : 'Nenhum pedido aqui'}</p>
        </div>
    );
}

/**
 * Quadro de pedidos por status. Clique no cartão para ver detalhes; arraste
 * (no computador) ou use o botão "Mover para …" para mudar o status.
 */
export function Kanban<T extends BoardOrder>({
    statuses,
    orders,
    onViewDetail,
    columns,
    onMove,
    onAdvance,
    advancingId,
    newOrderIds,
    selectedId,
    storeSlug,
    fill = false,
    prioritizeOldest = false,
    className,
}: Props<T>) {
    const now = useNow();
    const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 8 } }));
    const [activeOrder, setActiveOrder] = useState<T | null>(null);

    // Etapas do quadro: as da tela mais as que chegam nos pedidos e a tela ainda não conhece.
    const boardStatuses = useMemo(() => withOrderStatuses(statuses, orders), [statuses, orders]);
    const visibleStatuses = useMemo(() => columns ?? boardStatuses.filter((s) => !s.is_cancellation), [columns, boardStatuses]);
    // O aviso da coluna vazia fica onde os pedidos novos entram (a etapa inicial), não na primeira coluna.
    const entryId = useMemo(() => entryStatus(boardStatuses)?.id ?? null, [boardStatuses]);

    // Agrupa por etapa (pedido sem etapa conhecida fica na de entrada: nunca some).
    const ordersByStatus = useMemo(() => {
        const map = groupByStatus(orders, boardStatuses, entryId);
        if (prioritizeOldest) {
            boardStatuses.forEach((s) => {
                const finished = isFinished(s);
                map[s.id].sort((a, b) => (finished ? time(b.created_at) - time(a.created_at) : kitchenKey(a) - kitchenKey(b)));
            });
        }
        return map;
    }, [orders, boardStatuses, prioritizeOldest, entryId]);

    function handleDragStart(event: DragStartEvent) {
        const found = orders.find((o) => o.id === event.active.id);
        setActiveOrder(found ?? null);
    }

    function handleDragEnd(event: DragEndEvent) {
        const { active, over } = event;
        setActiveOrder(null);
        if (!over || active.id === over.id) return;

        // over.id é "status-{id}" (coluna) ou o id de um pedido
        let targetStatusId: number | undefined;
        if (typeof over.id === 'string' && over.id.startsWith('status-')) {
            targetStatusId = parseInt(over.id.replace('status-', ''), 10);
        } else {
            targetStatusId = orders.find((o) => o.id === over.id)?.status?.id;
        }

        if (!targetStatusId) return;

        const orderId = active.id as number;
        const currentOrder = orders.find((o) => o.id === orderId);
        if (!currentOrder || currentOrder.status?.id === targetStatusId) return;

        const target = boardStatuses.find((s) => s.id === targetStatusId);
        if (onMove) {
            if (target && !target.is_cancellation) onMove(currentOrder, target);
            return;
        }

        router.patch(`/dashboard/orders/${orderId}/status`, { status_id: targetStatusId }, { preserveScroll: true });
    }

    return (
        <DndContext sensors={sensors} onDragStart={handleDragStart} onDragEnd={handleDragEnd} onDragCancel={() => setActiveOrder(null)}>
            <div
                className={cn(
                    'flex gap-3 overflow-x-auto overscroll-x-contain pb-3 snap-x snap-mandatory scroll-px-3 lg:snap-none',
                    fill && 'h-full',
                    className,
                )}
            >
                {visibleStatuses.map((status) => {
                    const list = ordersByStatus[status.id] ?? [];
                    return (
                        <Column key={status.id} status={status} count={list.length} fill={fill} droppable={!status.is_cancellation}>
                            {list.length === 0 ? (
                                <ColumnEmpty entry={status.id === entryId && !isFinished(status)} />
                            ) : (
                                list.map((order) => (
                                    <KanbanCard
                                        key={order.id}
                                        order={order}
                                        now={now}
                                        onViewDetail={onViewDetail}
                                        nextStatus={onAdvance ? nextStatusOf(order, boardStatuses) : null}
                                        onAdvance={onAdvance}
                                        advancing={advancingId === order.id}
                                        isNew={newOrderIds?.has(order.id)}
                                        isSelected={selectedId === order.id}
                                        storeSlug={storeSlug}
                                    />
                                ))
                            )}
                        </Column>
                    );
                })}
            </div>

            <DragOverlay dropAnimation={{ duration: 180, easing: 'cubic-bezier(0.16, 1, 0.3, 1)' }}>
                {activeOrder && <OrderCard order={activeOrder} now={now} onViewDetail={() => {}} overlay className="w-[min(86vw,20rem)]" />}
            </DragOverlay>
        </DndContext>
    );
}
