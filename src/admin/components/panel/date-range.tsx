import { useMemo, useState } from 'react';
import { CalendarDays, ChevronDown } from 'lucide-react';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';
import { parseISODate } from '@/lib/format';

function iso(d: Date) {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

export interface RangePreset {
    key: string;
    label: string;
    range: () => [string, string];
}

export const RANGE_PRESETS: RangePreset[] = [
    { key: 'today', label: 'Hoje', range: () => { const t = new Date(); return [iso(t), iso(t)]; } },
    { key: 'yesterday', label: 'Ontem', range: () => { const t = new Date(); t.setDate(t.getDate() - 1); return [iso(t), iso(t)]; } },
    { key: '7d', label: 'Últimos 7 dias', range: () => { const t = new Date(); const f = new Date(); f.setDate(t.getDate() - 6); return [iso(f), iso(t)]; } },
    { key: '30d', label: 'Últimos 30 dias', range: () => { const t = new Date(); const f = new Date(); f.setDate(t.getDate() - 29); return [iso(f), iso(t)]; } },
    { key: 'month', label: 'Este mês', range: () => { const t = new Date(); return [iso(new Date(t.getFullYear(), t.getMonth(), 1)), iso(t)]; } },
    { key: 'last_month', label: 'Mês passado', range: () => { const t = new Date(); return [iso(new Date(t.getFullYear(), t.getMonth() - 1, 1)), iso(new Date(t.getFullYear(), t.getMonth(), 0))]; } },
    { key: '90d', label: 'Últimos 90 dias', range: () => { const t = new Date(); const f = new Date(); f.setDate(t.getDate() - 89); return [iso(f), iso(t)]; } },
    { key: 'year', label: 'Este ano', range: () => { const t = new Date(); return [iso(new Date(t.getFullYear(), 0, 1)), iso(t)]; } },
];

function describe(from: string, to: string): string {
    for (const p of RANGE_PRESETS) {
        const [f, t] = p.range();
        if (f === from && t === to) return p.label;
    }
    const fmt = (s: string) => parseISODate(s).toLocaleDateString('pt-BR', { day: '2-digit', month: 'short' });
    return from === to ? fmt(from) : `${fmt(from)} a ${fmt(to)}`;
}

/** Seletor de período com atalhos ("Hoje", "Últimos 7 dias"...) e datas personalizadas. */
export function DateRangeFilter({
    from, to, onChange, className, presets = RANGE_PRESETS,
}: {
    from: string;
    to: string;
    onChange: (from: string, to: string) => void;
    className?: string;
    presets?: RangePreset[];
}) {
    const [open, setOpen] = useState(false);
    const [customFrom, setCustomFrom] = useState(from);
    const [customTo, setCustomTo] = useState(to);
    const label = useMemo(() => describe(from, to), [from, to]);

    return (
        <Popover open={open} onOpenChange={(o) => { setOpen(o); if (o) { setCustomFrom(from); setCustomTo(to); } }}>
            <PopoverTrigger render={<Button variant="outline" className={cn('justify-between gap-2', className)} />}>
                <CalendarDays className="text-muted-foreground" />
                <span>{label}</span>
                <ChevronDown className="text-muted-foreground" />
            </PopoverTrigger>
            <PopoverContent align="end" className="w-80 p-2">
                <div className="grid grid-cols-2 gap-1">
                    {presets.map((p) => {
                        const [f, t] = p.range();
                        const active = f === from && t === to;
                        return (
                            <button
                                key={p.key}
                                type="button"
                                onClick={() => { onChange(f, t); setOpen(false); }}
                                className={cn(
                                    'rounded-xl px-3 py-2 text-left text-sm font-medium transition-colors',
                                    active ? 'bg-primary text-primary-foreground' : 'text-foreground hover:bg-muted',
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
                        <Input type="date" value={customFrom} max={customTo} onChange={(e) => setCustomFrom(e.target.value)} className="h-9 px-2 text-xs" aria-label="De" />
                        <span className="text-xs text-muted-foreground">até</span>
                        <Input type="date" value={customTo} min={customFrom} onChange={(e) => setCustomTo(e.target.value)} className="h-9 px-2 text-xs" aria-label="Até" />
                    </div>
                    <Button
                        size="sm"
                        className="mt-2.5 w-full"
                        disabled={!customFrom || !customTo || customFrom > customTo}
                        onClick={() => { onChange(customFrom, customTo); setOpen(false); }}
                    >
                        Aplicar
                    </Button>
                </div>
            </PopoverContent>
        </Popover>
    );
}
