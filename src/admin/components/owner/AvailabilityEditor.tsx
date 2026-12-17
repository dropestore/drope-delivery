/**
 * Dias e horários de venda de um produto ou categoria ("Sempre" ou até 4 janelas).
 * Fora da janela o item continua no cardápio, apagado e sem poder ser pedido.
 */
import { useState } from 'react';
import { Clock, Moon, Plus, TriangleAlert, X } from 'lucide-react';
import { Segmented } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { MAX_WINDOWS, WEEKDAYS, availabilityText, clock, isOvernight, windowProblem, type AvailabilityWindow } from '@/lib/catalog';
import { cn } from '@/lib/utils';

type Mode = 'always' | 'custom';

const FIRST_WINDOW: AvailabilityWindow = { days: [1, 2, 3, 4, 5], start: '11:00', end: '15:00' };

export default function AvailabilityEditor({
    value,
    onChange,
    error,
    subject = 'produto',
    inherited,
}: {
    /** null ou [] = sempre. */
    value: AvailabilityWindow[] | null;
    onChange: (windows: AvailabilityWindow[] | null) => void;
    error?: string | null;
    subject?: 'produto' | 'categoria';
    /** Horário da categoria que o produto segue quando não tem horário próprio. */
    inherited?: { name: string; text: string } | null;
}) {
    const windows = value ?? [];
    const [mode, setMode] = useState<Mode>(windows.length > 0 ? 'custom' : 'always');
    // Guarda os horários quando o lojista volta para "Sempre", para não perder o que digitou.
    const [draft, setDraft] = useState<AvailabilityWindow[]>(windows.length > 0 ? windows : [FIRST_WINDOW]);
    const custom = windows.length > 0 || mode === 'custom';
    const summary = availabilityText(windows);

    function changeMode(next: Mode) {
        setMode(next);
        if (next === 'always') {
            if (windows.length > 0) setDraft(windows);
            onChange(null);
        } else {
            onChange(draft.length > 0 ? draft : [FIRST_WINDOW]);
        }
    }

    function update(index: number, patch: Partial<AvailabilityWindow>) {
        onChange(windows.map((w, i) => (i === index ? { ...w, ...patch } : w)));
    }

    function toggleDay(index: number, day: number) {
        const days = windows[index]?.days ?? [];
        update(index, { days: days.includes(day) ? days.filter((d) => d !== day) : [...days, day].sort((a, b) => a - b) });
    }

    function addWindow() {
        const last = windows[windows.length - 1];
        onChange([...windows, { days: last ? [...last.days] : FIRST_WINDOW.days, start: '18:00', end: '23:00' }]);
    }

    function removeWindow(index: number) {
        onChange(windows.filter((_, i) => i !== index));
    }

    const offHoursNote =
        subject === 'categoria'
            ? 'Fora desse horário os produtos da categoria aparecem apagados e não podem ser pedidos. Produto com horário próprio segue o dele.'
            : 'Fora desse horário o produto aparece apagado no cardápio e não pode ser pedido.';

    return (
        <div className="space-y-3">
            <Segmented<Mode>
                value={custom ? 'custom' : 'always'}
                onChange={changeMode}
                options={[
                    { value: 'always', label: inherited ? 'Igual à categoria' : 'Sempre' },
                    { value: 'custom', label: 'Em dias e horários' },
                ]}
            />

            {!custom &&
                (inherited ? (
                    <p className="flex items-start gap-2 rounded-xl bg-info-soft px-3 py-2.5 text-xs leading-relaxed text-info-text">
                        <Clock className="mt-px size-3.5 shrink-0" />
                        <span>
                            Segue a categoria “{inherited.name}”: {inherited.text}. Para mudar só este produto, escolha “Em dias e horários”.
                        </span>
                    </p>
                ) : (
                    <p className="text-xs leading-relaxed text-muted-foreground">
                        {subject === 'categoria'
                            ? 'Os produtos da categoria podem ser pedidos em todo o horário de funcionamento da loja.'
                            : 'Pode ser pedido em todo o horário de funcionamento da loja.'}
                    </p>
                ))}

            {custom && (
                <div className="space-y-2.5 animate-fade-in">
                    {windows.map((w, i) => {
                        const problem = windowProblem(w);
                        return (
                            <div key={i} className="rounded-xl border border-border bg-card p-3">
                                <div className="flex items-start justify-between gap-2">
                                    <div role="group" aria-label={`Dias do horário ${i + 1}`} className="flex flex-wrap gap-1">
                                        {WEEKDAYS.map((d) => {
                                            const on = w.days.includes(d.value);
                                            return (
                                                <button
                                                    key={d.value}
                                                    type="button"
                                                    aria-pressed={on}
                                                    aria-label={d.name}
                                                    title={d.name}
                                                    onClick={() => toggleDay(i, d.value)}
                                                    className={cn(
                                                        'h-8 min-w-9 rounded-lg border px-1.5 text-xs font-semibold transition-colors outline-none focus-visible:ring-4 focus-visible:ring-brand/15',
                                                        on
                                                            ? 'border-primary bg-primary text-primary-foreground'
                                                            : 'border-border bg-card text-muted-foreground hover:border-foreground/20 hover:text-foreground',
                                                    )}
                                                >
                                                    {d.short}
                                                </button>
                                            );
                                        })}
                                    </div>
                                    {windows.length > 1 && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon-sm"
                                            onClick={() => removeWindow(i)}
                                            aria-label={`Remover o horário ${i + 1}`}
                                            className="shrink-0 hover:bg-danger-soft hover:text-danger-text"
                                        >
                                            <X />
                                        </Button>
                                    )}
                                </div>

                                <div className="mt-3 flex flex-wrap items-center gap-2">
                                    <span className="text-xs text-muted-foreground">das</span>
                                    <Input
                                        type="time"
                                        value={w.start}
                                        onChange={(e) => update(i, { start: e.target.value })}
                                        aria-label={`Horário ${i + 1}: começa às`}
                                        className="h-9 w-[7.25rem] px-2.5 tabular"
                                    />
                                    <span className="text-xs text-muted-foreground">às</span>
                                    <Input
                                        type="time"
                                        value={w.end}
                                        onChange={(e) => update(i, { end: e.target.value })}
                                        aria-label={`Horário ${i + 1}: termina às`}
                                        aria-invalid={!!problem || undefined}
                                        className="h-9 w-[7.25rem] px-2.5 tabular"
                                    />
                                </div>

                                {problem ? (
                                    <p className="mt-2 flex items-start gap-1.5 text-xs text-warning-text">
                                        <TriangleAlert className="mt-px size-3.5 shrink-0" />
                                        {problem}
                                    </p>
                                ) : isOvernight(w) ? (
                                    <p className="mt-2 flex items-start gap-1.5 text-xs text-muted-foreground">
                                        <Moon className="mt-px size-3.5 shrink-0" />
                                        Passa da meia-noite: vai até {clock(w.end)} do dia seguinte.
                                    </p>
                                ) : null}
                            </div>
                        );
                    })}

                    {windows.length < MAX_WINDOWS && (
                        <Button type="button" variant="ghost" size="sm" onClick={addWindow} className="-ml-2 text-muted-foreground">
                            <Plus />
                            Adicionar outro horário
                        </Button>
                    )}

                    {summary && (
                        <div className="flex items-start gap-2 rounded-xl bg-info-soft px-3 py-2.5 text-xs leading-relaxed text-info-text">
                            <Clock className="mt-px size-3.5 shrink-0" />
                            <span>
                                <span className="font-semibold">No cardápio: {summary}.</span> {offHoursNote}
                            </span>
                        </div>
                    )}
                </div>
            )}

            {error && <p className="text-xs font-medium text-danger-text">{error}</p>}
        </div>
    );
}
