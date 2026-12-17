/**
 * Blocos do painel de detalhes do pedido (cliente, entrega, itens, pagamento,
 * histórico). O comportamento (chamadas à API) fica no OrderDetailPanel.
 */
import { useMemo, useState, type ElementType, type ReactNode } from 'react';
import { ChevronDown, History, PackagePlus, Pencil, Trash2 } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { money, shortDate, time } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { OrderItem, OrderStatus, OrderWithDetail } from '@/types/orders';
import { toneChip, type Tone } from '@/components/panel';
import { statusColor } from './OrderShared';

// ── Bloco base ───────────────────────────────────────────────────────────────

export function Block({
    icon: Icon,
    title,
    action,
    children,
    className,
    tone = 'neutral',
}: {
    icon: ElementType;
    title: ReactNode;
    action?: ReactNode;
    children: ReactNode;
    className?: string;
    /** Cor do ícone da seção (ajuda a achar cada parte do pedido de relance). */
    tone?: Tone;
}) {
    return (
        <section className={cn('px-4 py-4 text-card-foreground sm:px-5', className)}>
            <header className="mb-3 flex min-h-7 items-center gap-2">
                <span className={cn('flex size-7 shrink-0 items-center justify-center rounded-lg', toneChip[tone])}>
                    <Icon className="size-3.5" />
                </span>
                <h3 className="min-w-0 flex-1 truncate text-sm font-semibold tracking-tight text-foreground">{title}</h3>
                {action}
            </header>
            {children}
        </section>
    );
}

// ── Itens ────────────────────────────────────────────────────────────────────

/**
 * Total da linha: o que o servidor gravou (subtotal) ou, sem ele, a mesma conta
 * do servidor: preço base × quantidade + adicionais por unidade REAL (packs × pack_units).
 */
export function lineTotal(item: OrderItem): number {
    if (typeof item.subtotal === 'number') return item.subtotal;
    const extras: Array<{ price: number; quantity?: number }> = item.extras_snapshot ?? item.extras ?? [];
    const extrasPerUnit = extras.reduce((s, e) => s + (Number(e.price) || 0) * (Number(e.quantity) || 1), 0);
    const qty = Number(item.quantity) || 0;
    const realUnits = item.pricing_kind === 'pack' ? qty * (Number(item.pack_units) || 1) : qty;
    return (Number(item.price) || 0) * qty + extrasPerUnit * realUnits;
}

function QtyBadge({ qty }: { qty: number }) {
    return (
        <span className="flex h-7 min-w-7 shrink-0 items-center justify-center rounded-lg bg-muted px-1.5 text-xs font-bold text-foreground tabular">
            {qty}×
        </span>
    );
}

function FeeTag() {
    return (
        <Badge variant="brand" className="h-5 px-1.5 text-[10px]">
            Taxa
        </Badge>
    );
}

export function ItemsList({
    order,
    renderNote,
    onRemove,
}: {
    order: OrderWithDetail;
    renderNote: (item: OrderItem) => ReactNode;
    onRemove: (item: OrderItem) => void;
}) {
    const hasItems = order.items && order.items.length > 0;
    const products = (order.items ?? []).filter((item) => !item.is_extra_fee);
    const snapshot = order.items_snapshot ?? [];
    const fees = snapshot.filter((s) => s.is_extra_fee);

    if (!hasItems && snapshot.length === 0) {
        return (
            <p className="rounded-xl border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground">
                Nenhum item neste pedido.
            </p>
        );
    }

    return (
        <ul className="divide-y divide-border">
            {hasItems &&
                products.map((item) => {
                    const kindLabel =
                        item.pricing_kind === 'pack' ? `Pack ${item.pack_units ?? ''}un` : item.pricing_kind === 'wholesale' ? 'Atacado' : null;
                    const extras: Array<{ id?: number; name: string; price: number; quantity?: number }> = item.extras_snapshot ?? item.extras ?? [];
                    return (
                        <li key={item.id} className="group/item flex gap-3 py-3 first:pt-0 last:pb-0">
                            <QtyBadge qty={item.quantity} />
                            <div className="min-w-0 flex-1">
                                <p className="text-sm leading-snug font-medium text-foreground">
                                    {kindLabel && <span className="mr-1 text-muted-foreground">{kindLabel}</span>}
                                    {item.product_name ?? item.product?.name ?? 'Produto'}
                                </p>
                                {extras.length > 0 && (
                                    <ul className="mt-1 space-y-0.5">
                                        {extras.map((extra, ei) => (
                                            <li key={extra.id ?? ei} className="text-xs text-muted-foreground">
                                                + {(extra.quantity ?? 1) > 1 ? `${extra.quantity}× ` : ''}
                                                {extra.name}
                                                {extra.price > 0 && <span className="tabular"> ({money(extra.price * (extra.quantity ?? 1))})</span>}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {renderNote(item)}
                            </div>
                            <div className="flex shrink-0 items-start gap-0.5">
                                <span className="pt-1 text-sm font-semibold text-foreground tabular">{money(lineTotal(item))}</span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-xs"
                                    onClick={() => onRemove(item)}
                                    aria-label={`Remover ${item.product_name ?? item.product?.name ?? 'item'}`}
                                    title="Remover item"
                                    className="hover:bg-danger-soft hover:text-danger-text"
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                        </li>
                    );
                })}

            {/* Taxas extras: vêm do retrato (marcadas), sempre mostradas, mesmo com itens. A linha do pedido
                da taxa (order_item_id) deixa remover como um item. */}
            {hasItems &&
                fees.map((snap, i) => {
                    const feeItem = order.items.find((item) => item.id === snap.order_item_id);
                    const name = snap.product_name ?? snap.name ?? 'Taxa';
                    return (
                        <li key={`fee-${snap.order_item_id ?? i}`} className="flex items-center gap-3 py-3 last:pb-0">
                            <QtyBadge qty={snap.quantity} />
                            <p className="flex min-w-0 flex-1 items-center gap-1.5 text-sm font-medium text-foreground">
                                <span className="truncate">{name}</span>
                                <FeeTag />
                            </p>
                            <div className="flex shrink-0 items-center gap-0.5">
                                <span className={cn('text-sm font-semibold text-foreground tabular', !feeItem && 'pr-8')}>
                                    {money(snap.subtotal)}
                                </span>
                                {feeItem && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon-xs"
                                        onClick={() => onRemove(feeItem)}
                                        aria-label={`Remover ${name}`}
                                        title="Remover taxa"
                                        className="hover:bg-danger-soft hover:text-danger-text"
                                    >
                                        <Trash2 />
                                    </Button>
                                )}
                            </div>
                        </li>
                    );
                })}

            {/* Pedidos sem linhas de item: usa o retrato */}
            {!hasItems &&
                snapshot.map((snap, i) => (
                    <li key={i} className="flex gap-3 py-3 first:pt-0 last:pb-0">
                        <QtyBadge qty={snap.quantity} />
                        <div className="min-w-0 flex-1">
                            <p className="flex items-center gap-1.5 text-sm font-medium text-foreground">
                                <span>{snap.product_name ?? snap.name ?? 'Item'}</span>
                                {snap.is_extra_fee && <FeeTag />}
                            </p>
                            {snap.extras_snapshot && snap.extras_snapshot.length > 0 && (
                                <ul className="mt-1 space-y-0.5">
                                    {snap.extras_snapshot.map((e, ei) => (
                                        <li key={ei} className="text-xs text-muted-foreground">
                                            + {e.name}
                                            {e.price > 0 && <span className="tabular"> ({money(e.price)})</span>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {snap.observations && (
                                <p className="mt-1.5 inline-flex rounded-lg bg-warning-soft px-2 py-1 text-xs font-medium text-warning-text">
                                    Obs.: {snap.observations}
                                </p>
                            )}
                        </div>
                        <span className="shrink-0 text-sm font-semibold text-foreground tabular">{money(snap.subtotal)}</span>
                    </li>
                ))}
        </ul>
    );
}

export function Totals({ order }: { order: OrderWithDetail }) {
    // Desconto = cupom + saldo do cliente (cashback, prêmios, crédito da loja) + desconto dado no caixa.
    const wallet = Number(order.wallet_discount) || 0;
    const manual = Math.max(0, order.discount - (order.coupon_discount || 0) - wallet);
    return (
        <dl className="space-y-1.5 rounded-xl bg-muted/60 p-3.5 text-sm">
            <div className="flex justify-between text-muted-foreground">
                <dt>Subtotal</dt>
                <dd className="tabular">{money(order.subtotal)}</dd>
            </div>
            {(order.order_type === 'delivery' || order.delivery_fee > 0) && (
                <div className="flex justify-between text-muted-foreground">
                    <dt>Taxa de entrega</dt>
                    <dd className="tabular">{order.delivery_fee > 0 ? money(order.delivery_fee) : 'Grátis'}</dd>
                </div>
            )}
            {order.coupon_discount > 0 && (
                <div className="flex justify-between text-success-text">
                    <dt>Desconto (cupom)</dt>
                    <dd className="tabular">− {money(order.coupon_discount)}</dd>
                </div>
            )}
            {wallet > 0 && (
                <div className="flex justify-between text-success-text">
                    <dt>Saldo usado</dt>
                    <dd className="tabular">− {money(wallet)}</dd>
                </div>
            )}
            {manual > 0 && (
                <div className="flex justify-between text-success-text">
                    <dt>Desconto</dt>
                    <dd className="tabular">− {money(manual)}</dd>
                </div>
            )}
            {order.card_surcharge > 0 && (
                <div className="flex justify-between text-muted-foreground">
                    <dt>Taxa do cartão</dt>
                    <dd className="tabular">{money(order.card_surcharge)}</dd>
                </div>
            )}
            <div className="mt-2 flex items-baseline justify-between border-t border-border pt-2.5 text-foreground">
                <dt className="font-semibold">Total</dt>
                <dd className="text-xl font-bold tracking-tight tabular">{money(order.total)}</dd>
            </div>
        </dl>
    );
}

export function AddItemButton({ onClick, className, label = 'Adicionar produto' }: { onClick: () => void; className?: string; label?: string }) {
    return (
        <Button type="button" variant="outline" size="sm" className={cn('h-9', className)} onClick={onClick}>
            <PackagePlus />
            {label}
        </Button>
    );
}

// ── Histórico ────────────────────────────────────────────────────────────────

interface TimelineEntry {
    key: string;
    kind: 'status' | 'edit';
    at: string;
    title: string;
    by?: string | null;
    notes?: string | null;
    color?: string;
}

function stamp(iso: string): string {
    return `${shortDate(iso)} às ${time(iso)}`;
}

/** Histórico do pedido — fechado por padrão (pouco usado no dia a dia). */
export function HistoryBlock({ order, statuses }: { order: OrderWithDetail; statuses: OrderStatus[] }) {
    const [open, setOpen] = useState(false);
    const entries = useMemo<TimelineEntry[]>(() => {
        const statusEntries = (order.status_history ?? order.statusHistory ?? []).map((h) => {
            const st = statuses.find((s) => (h.status_id != null ? s.id === h.status_id : s.name === h.status_name));
            return {
                key: `s-${h.id}`,
                kind: 'status' as const,
                at: h.created_at,
                title: h.status_name,
                by: h.changed_by?.name ?? h.changedBy?.name ?? null,
                notes: h.notes,
                color: statusColor(st?.color),
            };
        });
        const editEntries = (order.edit_history ?? order.editHistory ?? []).map((e) => ({
            key: `e-${e.id}`,
            kind: 'edit' as const,
            at: e.created_at,
            title: e.description,
            by: e.user?.name ?? null,
        }));
        return [...statusEntries, ...editEntries].sort((a, b) => new Date(a.at).getTime() - new Date(b.at).getTime());
    }, [order.status_history, order.statusHistory, order.edit_history, order.editHistory, statuses]);

    return (
        <section className="px-4 py-2 sm:px-5">
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen((v) => !v)}
                className="-mx-2 flex w-[calc(100%+1rem)] items-center gap-2 rounded-lg px-2 py-2 text-left transition-colors outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring"
            >
                <span className="flex size-7 shrink-0 items-center justify-center rounded-lg bg-muted text-muted-foreground">
                    <History className="size-3.5" />
                </span>
                <span className="flex-1 text-sm font-semibold tracking-tight text-foreground">Histórico</span>
                <span className="text-xs text-muted-foreground tabular">
                    {entries.length} {entries.length === 1 ? 'registro' : 'registros'}
                </span>
                <ChevronDown className={cn('size-4 text-muted-foreground transition-transform duration-200', open && 'rotate-180')} />
            </button>
            {open && (
                <div className="pt-2 pb-2 animate-fade-in">
                    {entries.length === 0 ? (
                        <p className="text-sm text-muted-foreground">Ainda não há registros neste pedido.</p>
                    ) : (
                        <ol className="relative">
                            {entries.map((entry, index) => (
                                <li key={entry.key} className="relative flex gap-3 pb-4 last:pb-0">
                                    {index < entries.length - 1 && <span aria-hidden className="absolute top-5 bottom-0 left-[9px] w-px bg-border" />}
                                    {entry.kind === 'status' ? (
                                        <span className="relative mt-1 flex size-[19px] shrink-0 items-center justify-center">
                                            <span className="size-2.5 rounded-full" style={{ backgroundColor: entry.color }} />
                                        </span>
                                    ) : (
                                        <span className="relative mt-0.5 flex size-[19px] shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground">
                                            <Pencil className="size-2.5" />
                                        </span>
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm leading-snug text-foreground">
                                            {entry.kind === 'status' ? (
                                                <>
                                                    Mudou para <strong className="font-semibold">{entry.title}</strong>
                                                </>
                                            ) : (
                                                entry.title
                                            )}
                                        </p>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {stamp(entry.at)}
                                            {entry.by ? ` · ${entry.by}` : ''}
                                        </p>
                                        {entry.notes && (
                                            <p className="mt-1 rounded-lg bg-muted/60 px-2.5 py-1.5 text-xs text-muted-foreground italic">
                                                {entry.notes}
                                            </p>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ol>
                    )}
                </div>
            )}
        </section>
    );
}
