import { useEffect, useState } from 'react';
import { CircleAlert, Combine, Loader2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { toast } from '@/components/ui/toast-notification';
import { csrfFetch } from '@/lib/csrf';
import { money, time } from '@/lib/format';
import { cn } from '@/lib/utils';
import { orderTypeMeta, statusColor } from './OrderShared';

interface Candidate {
    id: number;
    order_number: number;
    created_at: string | null;
    status: string | null;
    status_color: string | null;
    order_type: string;
    payment_method: string;
    payment_status: string;
    subtotal: number;
    delivery_fee: number;
    discount: number;
    total: number;
    items: Array<{ quantity: number; name: string; extras: string[] }>;
    /** Nome no pedido, quando não é o mesmo do pedido que fica (o telefone é igual). */
    other_name: string | null;
    problem: string | null;
}

export interface MergedResult {
    order: Record<string, unknown> & { id: number; total: number };
    removed_order_id: number;
    removed_order_number: number;
}

interface Props {
    order: { id: number; order_number: number; order_type: string; delivery_fee?: number | null; total: number };
    /** Pedido para já vir marcado (ex.: o aviso "este cliente tem outro pedido em aberto"). */
    preselectId?: number | null;
    onClose: () => void;
    onMerged: (result: MergedResult) => void;
}

/**
 * Juntar pedidos do mesmo cliente: os itens do outro pedido vêm para este,
 * fica uma taxa de entrega só e o outro sai da lista. Caso real: o cliente
 * pediu as bebidas depois e entraram como um 2º pedido, com outra taxa.
 */
export function MergeOrdersDialog({ order, preselectId = null, onClose, onMerged }: Props) {
    const [loading, setLoading] = useState(true);
    const [candidates, setCandidates] = useState<Candidate[]>([]);
    const [selected, setSelected] = useState<number | null>(preselectId);
    const [saving, setSaving] = useState(false);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        let alive = true;
        (async () => {
            try {
                const res = await fetch(`/dashboard/orders/${order.id}/merge-candidates`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const data = (await res.json()) as { candidates: Candidate[] };
                if (!alive) return;
                setCandidates(data.candidates ?? []);
                const usable = (data.candidates ?? []).filter((c) => !c.problem);
                setSelected((cur) => (cur && usable.some((c) => c.id === cur) ? cur : usable.length === 1 ? usable[0].id : null));
            } catch {
                if (alive) setFailed(true);
            } finally {
                if (alive) setLoading(false);
            }
        })();
        return () => {
            alive = false;
        };
    }, [order.id]);

    const chosen = candidates.find((c) => c.id === selected) ?? null;
    const newTotal = chosen ? order.total + chosen.subtotal - chosen.discount : order.total;
    const saved = chosen && order.order_type === 'delivery' ? chosen.delivery_fee : 0;

    async function confirm() {
        if (!chosen) return;
        setSaving(true);
        try {
            const res = await csrfFetch(`/dashboard/orders/${order.id}/merge`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ source_order_id: chosen.id }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                toast.error((data as { message?: string }).message ?? 'Não foi possível juntar os pedidos.');
                return;
            }
            toast.success(`Pedido #${chosen.order_number} juntado ao #${order.order_number}.`);
            onMerged(data as MergedResult);
            onClose();
        } catch {
            toast.error('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setSaving(false);
        }
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !saving) onClose();
            }}
        >
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <span className="mb-1 flex size-11 items-center justify-center rounded-2xl bg-info-soft text-info-text">
                        <Combine className="size-5" />
                    </span>
                    <DialogTitle>Juntar com o pedido #{order.order_number}</DialogTitle>
                    <DialogDescription>
                        Os itens do pedido escolhido vêm para o #{order.order_number}. Fica uma taxa de entrega só, e o outro pedido sai da lista.
                    </DialogDescription>
                </DialogHeader>

                <div className="max-h-[50vh] space-y-2 overflow-y-auto overscroll-contain">
                    {loading ? (
                        <div className="flex items-center justify-center gap-2 py-8 text-sm text-muted-foreground">
                            <Loader2 className="size-4 animate-spin" />
                            Procurando outros pedidos deste cliente
                        </div>
                    ) : failed ? (
                        <p className="rounded-xl bg-danger-soft px-3.5 py-3 text-sm font-medium text-danger-text">
                            Não foi possível carregar os pedidos. Feche e tente de novo.
                        </p>
                    ) : candidates.length === 0 ? (
                        <p className="rounded-xl bg-subtle px-3.5 py-3 text-sm text-muted-foreground">
                            Este cliente não tem outro pedido em aberto nos últimos 2 dias.
                        </p>
                    ) : (
                        candidates.map((c) => {
                            const disabled = !!c.problem;
                            const active = c.id === selected;
                            const TypeIcon = orderTypeMeta(c.order_type).icon;
                            return (
                                <button
                                    key={c.id}
                                    type="button"
                                    disabled={disabled}
                                    onClick={() => setSelected(c.id)}
                                    aria-pressed={active}
                                    className={cn(
                                        'w-full rounded-xl border px-3.5 py-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                        active ? 'border-info bg-info-soft' : 'border-border bg-card hover:bg-subtle',
                                        disabled && 'cursor-not-allowed opacity-60 hover:bg-card',
                                    )}
                                >
                                    <div className="flex items-center gap-2">
                                        <span className="text-[0.95rem] font-bold tabular">#{c.order_number}</span>
                                        {c.status && (
                                            <span className="inline-flex items-center gap-1 text-xs font-medium text-muted-foreground">
                                                <span className="size-2 rounded-full" style={{ backgroundColor: statusColor(c.status_color ?? '') }} />
                                                {c.status}
                                            </span>
                                        )}
                                        <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                                            <TypeIcon className="size-3.5" />
                                            {orderTypeMeta(c.order_type).label}
                                        </span>
                                        {c.created_at && <span className="text-xs text-muted-foreground">às {time(c.created_at)}</span>}
                                        <span className="ml-auto text-[0.95rem] font-bold tabular">{money(c.total)}</span>
                                    </div>
                                    <ul className="mt-1.5 space-y-0.5 text-sm">
                                        {c.items.map((i, idx) => (
                                            <li key={idx} className="text-foreground/85">
                                                <span className="font-semibold tabular">{i.quantity}x</span> {i.name}
                                                {i.extras.length > 0 && <span className="text-muted-foreground"> ({i.extras.join(', ')})</span>}
                                            </li>
                                        ))}
                                    </ul>
                                    {c.other_name && (
                                        <p className="mt-2 flex items-start gap-1.5 text-xs font-medium text-warning-text">
                                            <CircleAlert className="mt-px size-3.5 shrink-0" />
                                            <span className="min-w-0 break-words">
                                                Este pedido está no nome de {c.other_name}. Confirme que é a mesma pessoa antes de juntar.
                                            </span>
                                        </p>
                                    )}
                                    {c.problem && (
                                        <p className="mt-2 inline-flex items-center gap-1.5 text-xs font-medium text-warning-text">
                                            <CircleAlert className="size-3.5 shrink-0" />
                                            {c.problem}
                                        </p>
                                    )}
                                </button>
                            );
                        })
                    )}
                </div>

                {chosen && (
                    <div className="rounded-xl bg-success-soft px-3.5 py-3 text-sm text-success-text">
                        <p className="font-semibold">
                            Pedido #{order.order_number} fica com <span className="tabular">{money(newTotal)}</span>
                        </p>
                        <p className="mt-0.5">
                            {saved > 0 ? (
                                <>
                                    A taxa de entrega do #{chosen.order_number} (<span className="tabular">{money(saved)}</span>) deixa de ser cobrada.
                                </>
                            ) : (
                                <>Os itens do #{chosen.order_number} entram com o preço que já tinham.</>
                            )}
                        </p>
                    </div>
                )}

                <div className="-mx-6 -mb-6 flex flex-col-reverse gap-2 rounded-b-3xl border-t border-border bg-subtle px-6 py-4 sm:flex-row sm:justify-end">
                    <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
                        Voltar
                    </Button>
                    <Button type="button" variant="brand" onClick={confirm} disabled={!chosen || saving}>
                        {saving ? <Loader2 className="animate-spin" /> : <Combine />}
                        {saving ? 'Juntando…' : chosen ? `Juntar o #${chosen.order_number}` : 'Escolha um pedido'}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
