import { useState, type CSSProperties, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import {
    ArrowRight,
    Ban,
    Bike,
    CircleCheck,
    Clock,
    History,
    ListChecks,
    MapPin,
    MessageSquareText,
    Pencil,
    Phone,
    ReceiptText,
    ShoppingBasket,
    Store,
    UserRound,
    UtensilsCrossed,
    Wallet,
} from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { toast } from '@/components/ui/toast-notification';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Avatar } from '@/components/ui/avatar';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Field, PageHeader, Section, StatusPill, type Tone } from '@/components/panel';
import { duration, money } from '@/lib/format';
import { cn } from '@/lib/utils';
import { ORDER_TYPE_ICON, fullDateTime, orderTypeLabel, paymentLabel, paymentStatus } from './history/shared';
import { nextStatusOf } from './OrderShared';
import { Slot, useSlotFilled } from '@/app/slots';
import { ItemHistoryButton } from '@/components/audit/ItemHistoryButton';

interface OrderStatus {
    id: number;
    name: string;
    color: string;
    is_terminal: boolean;
    is_cancellation: boolean;
    is_in_delivery?: boolean;
    is_default?: boolean;
    sort_order?: number;
    order_type_scope?: 'delivery' | 'pickup' | 'any';
}

interface OrderStatusHistory {
    id: number;
    status_id?: number | null;
    status_name: string;
    notes: string | null;
    created_at: string;
    changed_by?: { name: string } | null;
}

interface OrderItem {
    id: number;
    quantity: number;
    price: number;
    pricing_kind?: 'unit' | 'wholesale' | 'pack';
    pack_units?: number | null;
    product_name: string | null;
    observations: string | null;
    product: { id: number; name: string; image: string | null } | null;
    extras_snapshot: Array<{ name: string; price: number; quantity?: number }> | null;
    /** Total da linha calculado pelo servidor (preço + adicionais). */
    subtotal?: number;
    /** Taxa extra: aparece com as taxas, não com os produtos. */
    is_extra_fee?: boolean;
}

/** Linha do retrato do pedido: aqui só as taxas extras (embalagem, taxa de serviço...). */
interface SnapshotLine {
    order_item_id?: number;
    product_name: string | null;
    quantity: number;
    subtotal: number;
    is_extra_fee?: boolean;
}

interface EditHistoryEntry {
    id: number;
    action: string;
    description: string;
    created_at: string;
    user: { name: string } | null;
}

interface OrderWithRelations {
    id: number;
    order_number: number;
    order_type: 'delivery' | 'pickup' | 'dine_in';
    status: OrderStatus | null;
    subtotal: number;
    delivery_fee: number;
    /** Desconto todo: cupom + saldo usado + desconto do caixa. */
    discount: number;
    coupon_discount?: number;
    wallet_discount?: number;
    card_surcharge?: number | null;
    total: number;
    payment_method: string;
    /** Nome da forma (servidor, com o das formas de extensões). */
    payment_method_label?: string;
    payment_status: string;
    /** Etapa do "Avançar" pelo tipo do pedido (servidor: Statuses::next). */
    next_status_id?: number | null;
    troco_amount: number | null;
    observations: string | null;
    customer_name: string | null;
    customer_phone: string | null;
    customer: { name: string; phone: string } | null;
    address_snapshot: {
        street?: string;
        number?: string;
        complement?: string;
        bairro?: string;
        neighborhood?: string;
        city?: string;
        cep?: string;
        state?: string;
        reference?: string;
    } | null;
    items: OrderItem[];
    items_snapshot?: SnapshotLine[];
    status_history: OrderStatusHistory[];
    edit_history: EditHistoryEntry[];
    estimated_delivery_minutes: number | null;
    driver: { id: number; name: string; phone: string; status?: string } | null;
    created_by?: { id: number; name: string; role: string } | null;
    created_at: string;
}

interface Props {
    order: OrderWithRelations;
    statuses: OrderStatus[];
}

const TONE_BADGE: Record<Tone, 'success' | 'warning' | 'danger' | 'violet' | 'info' | 'brand' | 'secondary'> = {
    success: 'success',
    warning: 'warning',
    danger: 'danger',
    violet: 'violet',
    info: 'info',
    brand: 'brand',
    neutral: 'secondary',
};

function kindLabel(item: OrderItem): string | null {
    if (item.pricing_kind === 'pack') return `Pacote ${item.pack_units ?? ''} un.`.replace('  ', ' ');
    if (item.pricing_kind === 'wholesale') return 'Atacado';
    return null;
}

function TotalRow({ label, value, className }: { label: string; value: string; className?: string }) {
    return (
        <div className={cn('flex items-center justify-between gap-3 text-sm', className)}>
            <span>{label}</span>
            <span className="tabular">{value}</span>
        </div>
    );
}

function InfoLine({ icon: Icon, label, children }: { icon: typeof Clock; label: string; children: ReactNode }) {
    return (
        <div className="flex items-start gap-3">
            <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                <Icon className="size-4" />
            </span>
            <div className="min-w-0">
                <p className="text-xs text-muted-foreground">{label}</p>
                <div className="text-sm font-medium text-foreground">{children}</div>
            </div>
        </div>
    );
}

export default function OrderShow({ order, statuses }: Props) {
    const [advanceStatusId, setAdvanceStatusId] = useState<string>('');
    const [isAdvancing, setIsAdvancing] = useState(false);

    const cancelStatus = statuses.find((s) => s.is_cancellation);
    const isCancelled = !!order.status?.is_cancellation;
    const isTerminal = !!order.status?.is_terminal;

    const availableStatuses = statuses.filter((s) => s.id !== order.status?.id && !s.is_cancellation);

    // Etapa seguinte (atalho de um toque): a regra do servidor (next_status_id), a mesma do gestor —
    // entrega pula "aguardando retirada"; retirada e mesa pulam "em entrega".
    const nextStatus = nextStatusOf(order, statuses) ?? undefined;
    const detailSlot = useSlotFilled('order.detail.after');

    const statusHistory = order.status_history ?? [];
    const editHistory = order.edit_history ?? [];

    // Desconto = cupom + saldo do cliente (cashback, prêmios, crédito da loja) + desconto dado no caixa.
    const couponDiscount = Number(order.coupon_discount) || 0;
    const walletDiscount = Number(order.wallet_discount) || 0;
    const otherDiscount = Math.max(0, order.discount - couponDiscount - walletDiscount);

    function changeStatus(statusId: number) {
        setIsAdvancing(true);
        router.patch(
            `/dashboard/orders/${order.id}/status`,
            { status_id: statusId },
            {
                preserveScroll: true,
                onSuccess: () => setAdvanceStatusId(''),
                onFinish: () => setIsAdvancing(false),
            },
        );
    }

    function handleAdvance() {
        if (!advanceStatusId) return;
        changeStatus(parseInt(advanceStatusId, 10));
    }

    function handleCancel() {
        if (!cancelStatus) return;
        toast.confirm(`Cancelar o pedido #${order.order_number}? Isso não pode ser desfeito.`, () => {
            router.patch(`/dashboard/orders/${order.id}/status`, { status_id: cancelStatus.id }, { preserveScroll: true });
        });
    }

    const customerName = order.customer_name ?? order.customer?.name ?? null;
    const customerPhone = order.customer_phone ?? order.customer?.phone ?? null;
    const address = order.address_snapshot;
    const neighborhood = address?.bairro || address?.neighborhood;
    const pay = paymentStatus(order.payment_status);
    const TypeIcon = ORDER_TYPE_ICON[order.order_type] ?? ReceiptText;
    const products = order.items.filter((i) => !i.is_extra_fee);
    const itemCount = products.reduce((sum, i) => sum + (i.quantity || 0), 0);
    const fees = (order.items_snapshot ?? []).filter((line) => line.is_extra_fee);
    const statusColor = new Map(statuses.map((s) => [s.id, s.color]));

    const stagger = (i: number) => ({ '--i': i }) as CSSProperties;

    return (
        <OwnerLayout title={`Pedido #${order.order_number}`}>
            <PageHeader
                back={{ href: '/dashboard/orders', label: 'Voltar ao histórico' }}
                icon={ReceiptText}
                title={`Pedido #${order.order_number}`}
                description={
                    <>
                        Feito em {fullDateTime(order.created_at)}
                        {order.created_by && <> · lançado por {order.created_by.name}</>}
                    </>
                }
                actions={<ItemHistoryButton type="order" id={order.id} title={`Histórico do pedido #${order.order_number}`} />}
            >
                <div className="flex flex-wrap items-center gap-2">
                    {order.status ? (
                        <StatusPill color={order.status.color} label={order.status.name} className="h-7 px-3 text-[0.8rem]" />
                    ) : (
                        <Badge variant="secondary">Sem etapa</Badge>
                    )}
                    <Badge variant={TONE_BADGE[pay.tone]} className="h-7 px-3">
                        <Wallet />
                        {pay.label}
                    </Badge>
                    <Badge variant="outline" className="h-7 px-3">
                        <TypeIcon />
                        {orderTypeLabel(order.order_type)}
                    </Badge>
                </div>
            </PageHeader>

            <div className="grid items-start gap-5 lg:grid-cols-3">
                {/* ── Coluna principal ───────────────────────────────────── */}
                <div className="min-w-0 space-y-5 lg:col-span-2">
                    {/* Itens + totais (estilo comprovante) */}
                    <Section
                        icon={ShoppingBasket}
                        title="Itens do pedido"
                        description={itemCount === 1 ? '1 item' : `${itemCount} itens`}
                        className="animate-fade-up stagger"
                        style={stagger(0)}
                    >
                        {products.length === 0 && fees.length === 0 ? (
                            <p className="py-6 text-center text-sm text-muted-foreground">Este pedido não tem itens.</p>
                        ) : (
                            <ul className="-mt-1 divide-y divide-dashed divide-border">
                                {products.map((item) => {
                                    const kind = kindLabel(item);
                                    const extras = item.extras_snapshot ?? [];
                                    return (
                                        <li key={item.id} className="flex gap-3 py-3.5 first:pt-1">
                                            <span className="flex h-8 min-w-8 shrink-0 items-center justify-center rounded-lg bg-muted px-1.5 text-sm font-bold text-foreground tabular">
                                                {item.quantity}×
                                            </span>
                                            <div className="min-w-0 flex-1">
                                                <p className="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-foreground">
                                                    {item.product?.name ?? item.product_name ?? 'Produto removido'}
                                                    {kind && <Badge variant="info">{kind}</Badge>}
                                                </p>
                                                {extras.length > 0 && (
                                                    <ul className="mt-1 space-y-0.5">
                                                        {extras.map((extra, i) => (
                                                            <li key={i} className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                                                <span className="text-brand">+</span>
                                                                {extra.quantity && extra.quantity > 1 ? `${extra.quantity}× ` : ''}
                                                                {extra.name}
                                                                {extra.price > 0 && <span className="tabular">({money(extra.price)})</span>}
                                                            </li>
                                                        ))}
                                                    </ul>
                                                )}
                                                {item.observations && (
                                                    <p className="mt-2 inline-flex items-start gap-1.5 rounded-lg bg-warning-soft px-2.5 py-1.5 text-xs font-medium text-warning-text">
                                                        <MessageSquareText className="mt-px size-3.5 shrink-0" />
                                                        {item.observations}
                                                    </p>
                                                )}
                                            </div>
                                            <span className="shrink-0 text-sm font-semibold text-foreground tabular">
                                                {money(item.subtotal ?? item.price * item.quantity)}
                                            </span>
                                        </li>
                                    );
                                })}
                                {fees.map((fee, i) => (
                                    <li key={`fee-${fee.order_item_id ?? i}`} className="flex items-center gap-3 py-3.5">
                                        <span className="flex h-8 min-w-8 shrink-0 items-center justify-center rounded-lg bg-muted px-1.5 text-sm font-bold text-foreground tabular">
                                            {fee.quantity}×
                                        </span>
                                        <p className="flex min-w-0 flex-1 flex-wrap items-center gap-1.5 text-sm font-semibold text-foreground">
                                            {fee.product_name ?? 'Taxa'}
                                            <Badge variant="brand">Taxa</Badge>
                                        </p>
                                        <span className="shrink-0 text-sm font-semibold text-foreground tabular">{money(fee.subtotal)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}

                        <div className="mt-2 space-y-2 rounded-xl bg-subtle p-4 text-muted-foreground">
                            <TotalRow label="Subtotal" value={money(order.subtotal)} />
                            {order.delivery_fee > 0 && <TotalRow label="Taxa de entrega" value={money(order.delivery_fee)} />}
                            {!!order.card_surcharge && order.card_surcharge > 0 && (
                                <TotalRow label="Acréscimo do cartão" value={money(order.card_surcharge)} />
                            )}
                            {couponDiscount > 0 && (
                                <TotalRow label="Desconto (cupom)" value={`− ${money(couponDiscount)}`} className="text-success-text" />
                            )}
                            {walletDiscount > 0 && (
                                <TotalRow label="Saldo usado" value={`− ${money(walletDiscount)}`} className="text-success-text" />
                            )}
                            {otherDiscount > 0 && <TotalRow label="Desconto" value={`− ${money(otherDiscount)}`} className="text-success-text" />}
                            <div className="flex items-end justify-between gap-3 border-t border-dashed border-border pt-3">
                                <span className="text-sm font-semibold text-foreground">Total</span>
                                <span className="text-2xl font-bold tracking-tight text-foreground tabular">{money(order.total)}</span>
                            </div>
                        </div>
                    </Section>

                    {/* Observação geral */}
                    {order.observations && (
                        <div className="flex gap-3 rounded-2xl bg-warning-soft p-4 text-warning-text animate-fade-up stagger" style={stagger(1)}>
                            <MessageSquareText className="mt-0.5 size-5 shrink-0" />
                            <div>
                                <p className="text-sm font-semibold">Observação do cliente</p>
                                <p className="mt-0.5 text-sm leading-relaxed">{order.observations}</p>
                            </div>
                        </div>
                    )}

                    {/* Cliente + entrega */}
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Section icon={UserRound} title="Cliente" className="min-w-0 animate-fade-up stagger" style={stagger(2)}>
                            <div className="flex items-center gap-3">
                                <Avatar name={customerName ?? '?'} size="lg" />
                                <div className="min-w-0">
                                    <p className={cn('truncate font-semibold', customerName ? 'text-foreground' : 'text-muted-foreground italic')}>
                                        {customerName ?? 'Cliente sem nome'}
                                    </p>
                                    {customerPhone ? (
                                        <a
                                            href={`tel:${customerPhone.replace(/\D/g, '')}`}
                                            className="mt-0.5 inline-flex items-center gap-1.5 text-sm text-muted-foreground transition-colors hover:text-foreground"
                                        >
                                            <Phone className="size-3.5" />
                                            {customerPhone}
                                        </a>
                                    ) : (
                                        <p className="mt-0.5 text-sm text-muted-foreground">Telefone não informado</p>
                                    )}
                                </div>
                            </div>
                        </Section>

                        <Section
                            icon={TypeIcon}
                            title={order.order_type === 'delivery' ? 'Entrega' : order.order_type === 'pickup' ? 'Retirada' : 'Consumo no local'}
                            className="min-w-0 animate-fade-up stagger"
                            style={stagger(3)}
                        >
                            <div className="space-y-4">
                                {order.order_type === 'delivery' ? (
                                    address ? (
                                        <InfoLine icon={MapPin} label="Endereço">
                                            <p>
                                                {address.street}
                                                {address.number ? `, ${address.number}` : ''}
                                            </p>
                                            {address.complement && <p className="font-normal text-muted-foreground">{address.complement}</p>}
                                            {neighborhood && <p className="font-normal text-muted-foreground">{neighborhood}</p>}
                                            {address.city && (
                                                <p className="font-normal text-muted-foreground">
                                                    {address.city}
                                                    {address.state ? ` - ${address.state}` : ''}
                                                </p>
                                            )}
                                            {address.reference && <p className="font-normal text-muted-foreground">Ref.: {address.reference}</p>}
                                            {address.cep && <p className="text-xs font-normal text-muted-foreground tabular">CEP {address.cep}</p>}
                                        </InfoLine>
                                    ) : (
                                        <p className="text-sm text-muted-foreground">Endereço não informado.</p>
                                    )
                                ) : order.order_type === 'pickup' ? (
                                    <InfoLine icon={Store} label="Como o cliente recebe">
                                        Vai retirar no balcão da loja
                                    </InfoLine>
                                ) : (
                                    <InfoLine icon={UtensilsCrossed} label="Como o cliente recebe">
                                        Consome no próprio local
                                    </InfoLine>
                                )}

                                {order.estimated_delivery_minutes ? (
                                    <InfoLine icon={Clock} label="Previsão">
                                        {duration(order.estimated_delivery_minutes)}
                                    </InfoLine>
                                ) : null}

                                {order.driver && (
                                    <InfoLine icon={Bike} label="Entregador">
                                        {order.driver.name}
                                        {order.driver.phone && <p className="font-normal text-muted-foreground">{order.driver.phone}</p>}
                                    </InfoLine>
                                )}
                            </div>
                        </Section>
                    </div>

                    {/* Histórico de edições */}
                    {editHistory.length > 0 && (
                        <Section
                            icon={Pencil}
                            title="Alterações feitas no pedido"
                            description="Tudo o que foi mudado depois que o pedido chegou."
                            className="animate-fade-up stagger"
                            style={stagger(4)}
                        >
                            <ul className="divide-y divide-border">
                                {editHistory.map((entry) => (
                                    <li
                                        key={entry.id}
                                        className="flex flex-col gap-0.5 py-2.5 first:pt-0 last:pb-0 sm:flex-row sm:items-baseline sm:gap-4"
                                    >
                                        <span className="shrink-0 text-xs text-muted-foreground tabular sm:w-36">
                                            {fullDateTime(entry.created_at)}
                                        </span>
                                        <span className="text-sm text-foreground">
                                            {entry.description}
                                            {entry.user && <span className="text-muted-foreground"> · por {entry.user.name}</span>}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </Section>
                    )}
                </div>

                {/* ── Coluna lateral ─────────────────────────────────────── */}
                <div className="min-w-0 space-y-5">
                    {/* Etapa atual + ações */}
                    <Section icon={ListChecks} title="Etapa do pedido" className="animate-fade-up stagger" style={stagger(1)}>
                        <div className="flex flex-col items-center gap-2 rounded-xl bg-subtle px-4 py-5 text-center">
                            <p className="text-xs font-medium text-muted-foreground">Agora o pedido está em</p>
                            {order.status ? (
                                <StatusPill
                                    color={order.status.color}
                                    label={order.status.name}
                                    className="h-8 px-3.5 text-sm"
                                    pulse={!isCancelled && !isTerminal}
                                />
                            ) : (
                                <Badge variant="secondary">Sem etapa</Badge>
                            )}
                        </div>

                        {isCancelled ? (
                            <p className="mt-4 flex items-start gap-2 rounded-xl bg-danger-soft p-3 text-sm text-danger-text">
                                <Ban className="mt-0.5 size-4 shrink-0" />
                                Este pedido foi cancelado. Não há mais nada a fazer nele.
                            </p>
                        ) : isTerminal ? (
                            <p className="mt-4 flex items-start gap-2 rounded-xl bg-success-soft p-3 text-sm text-success-text">
                                <CircleCheck className="mt-0.5 size-4 shrink-0" />
                                Pedido concluído. Nenhuma ação pendente.
                            </p>
                        ) : (
                            <div className="mt-4 space-y-4">
                                {nextStatus && (
                                    <Button
                                        type="button"
                                        variant="brand"
                                        size="lg"
                                        className="w-full"
                                        disabled={isAdvancing}
                                        onClick={() => changeStatus(nextStatus.id)}
                                    >
                                        {isAdvancing ? 'Atualizando…' : <>Mover para “{nextStatus.name}”</>}
                                        {!isAdvancing && <ArrowRight />}
                                    </Button>
                                )}

                                {availableStatuses.length > 0 && (
                                    <Field label={nextStatus ? 'Ou escolha outra etapa' : 'Mudar para a etapa'} htmlFor="advance-status">
                                        <div className="flex gap-2">
                                            <Select
                                                items={Object.fromEntries(availableStatuses.map((s) => [String(s.id), s.name]))}
                                                value={advanceStatusId || null}
                                                onValueChange={(v) => setAdvanceStatusId(v ? String(v) : '')}
                                            >
                                                <SelectTrigger id="advance-status" className="w-full min-w-0 flex-1">
                                                    <SelectValue placeholder="Escolher etapa" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {availableStatuses.map((s) => (
                                                        <SelectItem key={s.id} value={String(s.id)}>
                                                            <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: s.color }} />
                                                            {s.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={handleAdvance}
                                                disabled={!advanceStatusId || isAdvancing}
                                            >
                                                Mudar
                                            </Button>
                                        </div>
                                    </Field>
                                )}

                                {cancelStatus && (
                                    <Button type="button" variant="destructive" className="w-full" onClick={handleCancel}>
                                        <Ban />
                                        Cancelar pedido
                                    </Button>
                                )}
                            </div>
                        )}
                    </Section>

                    {/* Pagamento */}
                    <Section icon={Wallet} title="Pagamento" className="animate-fade-up stagger" style={stagger(2)}>
                        <dl className="space-y-3 text-sm">
                            <div className="flex items-center justify-between gap-3">
                                <dt className="text-muted-foreground">Forma</dt>
                                <dd className="font-medium text-foreground">{paymentLabel(order.payment_method, order.payment_method_label)}</dd>
                            </div>
                            <div className="flex items-center justify-between gap-3">
                                <dt className="text-muted-foreground">Situação</dt>
                                <dd>
                                    <Badge variant={TONE_BADGE[pay.tone]}>{pay.label}</Badge>
                                </dd>
                            </div>
                            {order.troco_amount != null && order.troco_amount > 0 && (
                                <div className="flex items-center justify-between gap-3">
                                    <dt className="text-muted-foreground">Troco para</dt>
                                    <dd className="font-medium text-foreground tabular">{money(order.troco_amount)}</dd>
                                </div>
                            )}
                            <div className="flex items-center justify-between gap-3 border-t border-border pt-3">
                                <dt className="font-semibold text-foreground">Valor do pedido</dt>
                                <dd className="font-bold text-foreground tabular">{money(order.total)}</dd>
                            </div>
                        </dl>
                    </Section>

                    {/* Linha do tempo */}
                    <Section
                        icon={History}
                        title="Linha do tempo"
                        description="Cada mudança de etapa, com horário e quem fez."
                        className="animate-fade-up stagger"
                        style={stagger(3)}
                    >
                        {statusHistory.length === 0 ? (
                            <p className="text-sm text-muted-foreground">Ainda não houve mudança de etapa neste pedido.</p>
                        ) : (
                            <ol className="relative">
                                {statusHistory.map((h, index) => {
                                    const color = (h.status_id && statusColor.get(h.status_id)) || 'var(--brand)';
                                    const last = index === statusHistory.length - 1;
                                    return (
                                        <li key={h.id} className="relative flex gap-3 pb-4 last:pb-0">
                                            {!last && <span aria-hidden className="absolute top-4 bottom-0 left-[5px] w-px bg-border" />}
                                            <span
                                                aria-hidden
                                                className="relative mt-1 size-[11px] shrink-0 rounded-full ring-4 ring-card"
                                                style={{ backgroundColor: color }}
                                            />
                                            <div className="min-w-0">
                                                <p className="text-sm font-semibold text-foreground">{h.status_name}</p>
                                                <p className="text-xs text-muted-foreground tabular">
                                                    {fullDateTime(h.created_at)}
                                                    {h.changed_by && <> · por {h.changed_by.name}</>}
                                                </p>
                                                {h.notes && <p className="mt-1 text-xs text-muted-foreground italic">{h.notes}</p>}
                                            </div>
                                        </li>
                                    );
                                })}
                            </ol>
                        )}
                    </Section>

                    {/* Encaixe das extensões: um cartão no fim da coluna (a extensão desenha só o conteúdo) */}
                    {detailSlot && (
                        <Section className="animate-fade-up stagger" style={stagger(4)}>
                            <Slot name="order.detail.after" order={order} place="page" />
                        </Section>
                    )}
                </div>
            </div>
        </OwnerLayout>
    );
}
