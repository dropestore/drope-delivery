import { useState } from 'react';
import { CalendarDays, ChevronDown, ShoppingBag, Truck, UtensilsCrossed, type LucideIcon } from 'lucide-react';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { RANGE_PRESETS } from '@/components/panel';
import { ORDER_TYPE_LABEL, parseISODate, paymentName, shortDate, time } from '@/lib/format';
import type { Tone } from '@/components/panel';
import { cn } from '@/lib/utils';

/* ─── Rótulos e ícones usados no histórico e no detalhe do pedido ─────────── */

export const ORDER_TYPE_ICON: Record<string, LucideIcon> = {
    delivery: Truck,
    pickup: ShoppingBag,
    dine_in: UtensilsCrossed,
};

export function orderTypeLabel(type: string): string {
    return ORDER_TYPE_LABEL[type] ?? type;
}

/** Nome da forma: o do servidor (payment_method_label); sem ele, o mapa do núcleo. */
export function paymentLabel(method: string | null | undefined, serverLabel?: string | null): string {
    return paymentName(method, serverLabel);
}

export const PAYMENT_STATUS: Record<string, { label: string; tone: Tone }> = {
    paid: { label: 'Pago', tone: 'success' },
    pending: { label: 'Aguardando pagamento', tone: 'warning' },
    failed: { label: 'Pagamento falhou', tone: 'danger' },
    refunded: { label: 'Reembolsado', tone: 'violet' },
};

export function paymentStatus(status: string | null | undefined): { label: string; tone: Tone } {
    return (status && PAYMENT_STATUS[status]) || { label: status || '-', tone: 'neutral' };
}

/** "Hoje, 14:32" · "Ontem, 09:10" · "08/12, 19:45" */
export function friendlyDateTime(date: string): string {
    const d = new Date(date);
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);
    const sameDay = (a: Date, b: Date) => a.toDateString() === b.toDateString();
    const prefix = sameDay(d, today)
        ? 'Hoje'
        : sameDay(d, yesterday)
          ? 'Ontem'
          : d.getFullYear() === today.getFullYear()
            ? shortDate(d)
            : d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: '2-digit' });
    return `${prefix}, ${time(d)}`;
}

/** "11/12/2026 às 14:32" */
export function fullDateTime(date: string): string {
    const d = new Date(date);
    return `${d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric' })} às ${time(d)}`;
}

/* ─── Filtro de período (aceita "todo o período") ─────────────────────────── */

function describePeriod(from: string, to: string): string {
    if (!from && !to) return 'Todo o período';
    if (from && to) {
        for (const p of RANGE_PRESETS) {
            const [f, t] = p.range();
            if (f === from && t === to) return p.label;
        }
    }
    const fmt = (s: string) => parseISODate(s).toLocaleDateString('pt-BR', { day: '2-digit', month: 'short' });
    if (from && !to) return `Desde ${fmt(from)}`;
    if (!from && to) return `Até ${fmt(to)}`;
    return from === to ? fmt(from) : `${fmt(from)} a ${fmt(to)}`;
}

/**
 * Seletor de período com atalhos. Diferente do DateRangeFilter do painel, permite ficar
 * sem período ("Todo o período"), que é o padrão do histórico.
 */
export function PeriodFilter({
    from,
    to,
    onChange,
    className,
}: {
    from: string;
    to: string;
    onChange: (from: string, to: string) => void;
    className?: string;
}) {
    const [open, setOpen] = useState(false);
    const [customFrom, setCustomFrom] = useState(from);
    const [customTo, setCustomTo] = useState(to);
    const active = !!(from || to);

    function pick(f: string, t: string) {
        onChange(f, t);
        setOpen(false);
    }

    return (
        <Popover
            open={open}
            onOpenChange={(o) => {
                setOpen(o);
                if (o) {
                    setCustomFrom(from);
                    setCustomTo(to);
                }
            }}
        >
            <PopoverTrigger
                render={<Button variant="outline" className={cn('justify-between gap-2', active && 'border-brand/40 bg-brand-soft/60', className)} />}
            >
                <CalendarDays className={active ? 'text-brand-text' : 'text-muted-foreground'} />
                <span className="truncate">{describePeriod(from, to)}</span>
                <ChevronDown className="text-muted-foreground" />
            </PopoverTrigger>
            <PopoverContent align="start" className="w-80 p-2">
                <div className="grid grid-cols-2 gap-1">
                    <button
                        type="button"
                        onClick={() => pick('', '')}
                        className={cn(
                            'col-span-2 rounded-xl px-3 py-2 text-left text-sm font-medium transition-colors',
                            !active ? 'bg-primary text-primary-foreground' : 'text-foreground hover:bg-muted',
                        )}
                    >
                        Todo o período
                    </button>
                    {RANGE_PRESETS.map((p) => {
                        const [f, t] = p.range();
                        const selected = f === from && t === to;
                        return (
                            <button
                                key={p.key}
                                type="button"
                                onClick={() => pick(f, t)}
                                className={cn(
                                    'rounded-xl px-3 py-2 text-left text-sm font-medium transition-colors',
                                    selected ? 'bg-primary text-primary-foreground' : 'text-foreground hover:bg-muted',
                                )}
                            >
                                {p.label}
                            </button>
                        );
                    })}
                </div>
                <div className="mt-2 border-t border-border p-2 pt-3">
                    <p className="mb-2 text-xs font-semibold text-muted-foreground">Escolher datas</p>
                    <div className="flex items-center gap-2">
                        <Input
                            type="date"
                            value={customFrom}
                            max={customTo || undefined}
                            onChange={(e) => setCustomFrom(e.target.value)}
                            className="h-9 px-2 text-xs"
                            aria-label="Data inicial"
                        />
                        <span className="text-xs text-muted-foreground">até</span>
                        <Input
                            type="date"
                            value={customTo}
                            min={customFrom || undefined}
                            onChange={(e) => setCustomTo(e.target.value)}
                            className="h-9 px-2 text-xs"
                            aria-label="Data final"
                        />
                    </div>
                    <Button
                        type="button"
                        size="sm"
                        className="mt-2.5 w-full"
                        disabled={(!customFrom && !customTo) || (!!customFrom && !!customTo && customFrom > customTo)}
                        onClick={() => pick(customFrom, customTo)}
                    >
                        Aplicar
                    </Button>
                </div>
            </PopoverContent>
        </Popover>
    );
}
