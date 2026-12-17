import type { CSSProperties } from 'react';
import { Clock3, PlayCircle, Trash2 } from 'lucide-react';
import type { HeldCart, PosTable } from '@/types/pos';
import { EmptyState } from '@/components/panel';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { toast } from '@/components/ui/toast-notification';
import { money, plural, timeAgo, ORDER_TYPE_LABEL } from '@/lib/format';
import { cartSubtotal } from './cart';

interface PosHeldCartsProps {
    open: boolean;
    heldCarts: HeldCart[];
    onClose: () => void;
    onRestore: (id: string) => void;
    onDiscard: (id: string) => void;
    /** Para mostrar a mesa de cada pedido guardado. */
    tables?: PosTable[];
}

/**
 * Valor dos itens guardados (com preço de pack/atacado, igual ao carrinho) menos
 * o desconto manual. Cupom, taxa de entrega e taxa do cartão o servidor confere
 * ao finalizar.
 */
function heldTotal(held: HeldCart): number {
    const items = cartSubtotal(held.items);
    const value = held.discount_value ?? 0;
    const discount = held.discount_type === 'percent' ? Math.round((items * Math.min(100, value)) / 100) : Math.round(value * 100);
    return Math.max(0, items - discount);
}

export default function PosHeldCarts({ open, heldCarts, onClose, onRestore, onDiscard, tables = [] }: PosHeldCartsProps) {
    return (
        <Sheet open={open} onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right" className="w-full gap-0 p-0 sm:max-w-md">
                <SheetHeader className="border-b pr-14">
                    <SheetTitle className="flex items-center gap-2">
                        Pedidos em espera
                        {heldCarts.length > 0 && <Badge variant="brand">{heldCarts.length}</Badge>}
                    </SheetTitle>
                    <SheetDescription>Pedidos guardados para continuar depois. Retome para editar ou finalizar.</SheetDescription>
                </SheetHeader>

                <div className="min-h-0 flex-1 overflow-y-auto p-4">
                    {heldCarts.length === 0 ? (
                        <EmptyState
                            icon={Clock3}
                            title="Nenhum pedido em espera"
                            description="Use “Guardar pedido” para deixar um pedido de lado e atender outro cliente."
                        />
                    ) : (
                        <ul className="space-y-3">
                            {heldCarts.map((held, i) => {
                                const itemCount = held.items.reduce((sum, item) => sum + item.quantity, 0);
                                const preview = held.items.map((it) => `${it.quantity}× ${it.name}`);
                                const table = held.order_type === 'dine_in' && held.table_id ? tables.find((t) => t.id === held.table_id) : null;
                                const meta = [
                                    plural(itemCount, 'item', 'itens'),
                                    held.order_type ? ORDER_TYPE_LABEL[held.order_type] : null,
                                    table && !held.label.includes(`Mesa ${table.number}`) ? `Mesa ${table.number}` : null,
                                    held.coupon_code ? `Cupom ${held.coupon_code}` : null,
                                    timeAgo(new Date(held.created_at)),
                                ].filter(Boolean);
                                return (
                                    <li
                                        key={held.id}
                                        className="animate-fade-up stagger rounded-2xl border bg-card p-4 shadow-card"
                                        style={{ '--i': i } as CSSProperties}
                                    >
                                        <div className="flex items-start gap-3">
                                            <Avatar name={held.label} size="sm" />
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-semibold">{held.label}</p>
                                                <p className="text-xs text-muted-foreground">{meta.join(' · ')}</p>
                                            </div>
                                            <p className="text-base font-bold tracking-tight tabular-nums">{money(heldTotal(held))}</p>
                                        </div>
                                        <p className="mt-2 line-clamp-2 text-xs leading-relaxed text-muted-foreground">
                                            {preview.slice(0, 4).join(' · ')}
                                            {preview.length > 4 ? ` · +${preview.length - 4}` : ''}
                                        </p>
                                        <div className="mt-3 flex gap-2">
                                            <Button type="button" className="flex-1 rounded-full" onClick={() => onRestore(held.id)}>
                                                <PlayCircle />
                                                Retomar
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="destructive"
                                                size="icon"
                                                className="rounded-full"
                                                aria-label={`Descartar ${held.label}`}
                                                title="Descartar"
                                                onClick={() =>
                                                    toast.confirm(`Descartar “${held.label}”? Os itens guardados serão apagados.`, () => onDiscard(held.id))
                                                }
                                            >
                                                <Trash2 />
                                            </Button>
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
