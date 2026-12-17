import { CalendarRange, CopyCheck, CopyPlus, Moon, MoreHorizontal, Plus, TriangleAlert, X } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';

/*
 * Grade da semana da tela Horários. Lê os horários do mesmo jeito que o
 * servidor (Store\Hours):
 *  - fechar antes de abrir cruza a meia-noite (18:00 até 02:00 vai até as 2h
 *    do dia seguinte, e aparece na barra do dia seguinte);
 *  - 00:00 e 23:59 no fechamento são meia-noite (00:00 até 23:59 = 24 horas);
 *  - abertura igual ao fechamento não vale.
 */

export type DayKey = 'monday' | 'tuesday' | 'wednesday' | 'thursday' | 'friday' | 'saturday' | 'sunday';

export interface TimeSlot {
    open: string;
    close: string;
}

export type BusinessHours = Record<DayKey, TimeSlot[]>;
export type HoursErrors = Record<string, string | undefined>;

export const DAY_KEYS: DayKey[] = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
const WEEKDAYS: DayKey[] = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'];
const WEEKEND: DayKey[] = ['saturday', 'sunday'];

export const DAY_LABELS: Record<DayKey, string> = {
    monday: 'Segunda-feira',
    tuesday: 'Terça-feira',
    wednesday: 'Quarta-feira',
    thursday: 'Quinta-feira',
    friday: 'Sexta-feira',
    saturday: 'Sábado',
    sunday: 'Domingo',
};

/** Nome curto para frases ("madrugada de terça"). */
export const DAY_NAMES: Record<DayKey, string> = {
    monday: 'segunda',
    tuesday: 'terça',
    wednesday: 'quarta',
    thursday: 'quinta',
    friday: 'sexta',
    saturday: 'sábado',
    sunday: 'domingo',
};

/** O mesmo limite do servidor (Hours::MAX_SLOTS_PER_DAY). */
export const MAX_SLOTS_PER_DAY = 6;

const DAY_MINUTES = 1440;

export function emptyHours(): BusinessHours {
    return { monday: [], tuesday: [], wednesday: [], thursday: [], friday: [], saturday: [], sunday: [] };
}

/** Horários vindos do servidor → os sete dias, sempre com lista. */
export function normalizeHours(value: unknown): BusinessHours {
    const out = emptyHours();
    if (!value || typeof value !== 'object') return out;
    for (const day of DAY_KEYS) {
        const slots = (value as Record<string, unknown>)[day];
        if (!Array.isArray(slots)) continue;
        out[day] = slots
            .filter((s): s is Partial<TimeSlot> => !!s && typeof s === 'object')
            .map((s) => ({ open: typeof s.open === 'string' ? s.open : '', close: typeof s.close === 'string' ? s.close : '' }));
    }
    return out;
}

export function nextDay(day: DayKey): DayKey {
    return DAY_KEYS[(DAY_KEYS.indexOf(day) + 1) % 7];
}

function previousDay(day: DayKey): DayKey {
    return DAY_KEYS[(DAY_KEYS.indexOf(day) + 6) % 7];
}

export function toMinutes(time: string | null | undefined): number | null {
    const m = /^(\d{1,2}):(\d{2})(?::\d{2})?$/.exec((time ?? '').trim());
    if (!m) return null;
    const h = Number(m[1]);
    const min = Number(m[2]);
    if (h > 23 || min > 59) return null;
    return h * 60 + min;
}

/** Minutos → "HH:MM" (dá a volta no dia). */
export function formatMinutes(total: number): string {
    const m = ((Math.round(total) % DAY_MINUTES) + DAY_MINUTES) % DAY_MINUTES;
    return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
}

export type SlotInfo =
    | { state: 'incomplete' }
    | { state: 'same' }
    | { state: 'ok'; start: number; end: number; overnight: boolean; untilMidnight: boolean; allDay: boolean };

/** Como o servidor entende um horário. `end` passa de 1440 quando cruza a meia-noite. */
export function readSlot(slot: TimeSlot): SlotInfo {
    const start = toMinutes(slot.open);
    const close = toMinutes(slot.close);
    if (start === null || close === null) return { state: 'incomplete' };
    if (start === close) return { state: 'same' };
    if (close === 0 || close === DAY_MINUTES - 1) {
        return { state: 'ok', start, end: DAY_MINUTES, overnight: false, untilMidnight: true, allDay: start === 0 };
    }
    if (close < start) return { state: 'ok', start, end: DAY_MINUTES + close, overnight: true, untilMidnight: false, allDay: false };
    return { state: 'ok', start, end: close, overnight: false, untilMidnight: false, allDay: false };
}

/** "18:00 às 02:00 (madrugada de terça)", "11:00 à meia-noite", "24 horas". */
export function slotLabel(slot: TimeSlot, day: DayKey): string {
    const info = readSlot(slot);
    if (info.state !== 'ok') return `${slot.open || '--:--'} às ${slot.close || '--:--'}`;
    if (info.allDay) return '24 horas';
    if (info.untilMidnight) return `${slot.open} à meia-noite`;
    if (info.overnight) return `${slot.open} às ${slot.close} (madrugada de ${DAY_NAMES[nextDay(day)]})`;
    return `${slot.open} às ${slot.close}`;
}

interface Segment {
    start: number;
    end: number;
    /** Continuação de um horário do dia anterior que passou da meia-noite. */
    spill?: boolean;
}

function daySegments(hours: BusinessHours, day: DayKey): Segment[] {
    const segments: Segment[] = [];
    for (const slot of hours[previousDay(day)] ?? []) {
        const info = readSlot(slot);
        if (info.state === 'ok' && info.overnight) segments.push({ start: 0, end: info.end - DAY_MINUTES, spill: true });
    }
    for (const slot of hours[day] ?? []) {
        const info = readSlot(slot);
        if (info.state === 'ok') segments.push({ start: info.start, end: Math.min(info.end, DAY_MINUTES) });
    }
    return segments;
}

/** Até que horas o expediente do dia anterior entra neste dia (ou null). */
function spillUntil(hours: BusinessHours, day: DayKey): string | null {
    let end = -1;
    for (const slot of hours[previousDay(day)] ?? []) {
        const info = readSlot(slot);
        if (info.state === 'ok' && info.overnight) end = Math.max(end, info.end - DAY_MINUTES);
    }
    return end > 0 ? formatMinutes(end) : null;
}

/** Índices dos horários que se sobrepõem a outro do mesmo dia. */
function overlapping(slots: TimeSlot[]): Set<number> {
    const read = slots.map(readSlot);
    const out = new Set<number>();
    read.forEach((a, i) => {
        if (a.state !== 'ok') return;
        read.forEach((b, j) => {
            if (j <= i || b.state !== 'ok') return;
            if (a.start < b.end && b.start < a.end) {
                out.add(i);
                out.add(j);
            }
        });
    });
    return out;
}

/** Um horário novo que não bate nos que já existem no dia. */
function suggestSlot(slots: TimeSlot[]): TimeSlot {
    let lastEnd = -1;
    for (const slot of slots) {
        const info = readSlot(slot);
        if (info.state === 'ok') lastEnd = Math.max(lastEnd, info.end);
    }
    if (lastEnd < 0) return { open: '08:00', close: '22:00' };
    const open = Math.ceil((lastEnd + 60) / 60) * 60;
    if (open >= DAY_MINUTES - 60) return { open: '', close: '' };
    return { open: formatMinutes(open), close: formatMinutes(Math.min(open + 240, DAY_MINUTES - 1)) };
}

export function hasOvernight(hours: BusinessHours): boolean {
    return DAY_KEYS.some((day) =>
        (hours[day] ?? []).some((slot) => {
            const info = readSlot(slot);
            return info.state === 'ok' && info.overnight;
        }),
    );
}

/** Barra de 24h com os períodos em que a loja recebe pedidos. */
function DayBar({ segments, nowMinutes }: { segments: Segment[]; nowMinutes?: number }) {
    return (
        <div className="relative h-2.5 w-full rounded-full bg-muted" aria-hidden>
            {segments.map((s, i) => {
                const left = (s.start / DAY_MINUTES) * 100;
                const width = Math.max(((s.end - s.start) / DAY_MINUTES) * 100, 0.8);
                return (
                    <span
                        key={i}
                        className={cn('absolute inset-y-0 rounded-full transition-all duration-500', s.spill ? 'bg-success/45' : 'bg-success')}
                        style={{
                            left: `${left}%`,
                            width: `${width}%`,
                            ...(s.spill
                                ? { backgroundImage: 'repeating-linear-gradient(135deg, transparent 0 3px, rgb(255 255 255 / 0.4) 3px 6px)' }
                                : {}),
                        }}
                    />
                );
            })}
            {nowMinutes !== undefined && (
                <span
                    className="absolute -top-1 -bottom-1 w-0.5 -translate-x-1/2 rounded-full bg-foreground"
                    style={{ left: `${(nowMinutes / DAY_MINUTES) * 100}%` }}
                />
            )}
        </div>
    );
}

interface Props {
    value: BusinessHours;
    onChange: (hours: BusinessHours) => void;
    /** Erros do servidor: "business_hours.monday.0.close", "business_hours.monday". */
    errors?: HoursErrors;
    /** Dia e minuto de agora no relógio da loja. */
    today: DayKey;
    nowMinutes: number;
}

export default function HoursGrid({ value, onChange, errors = {}, today, nowMinutes }: Props) {
    function setDay(day: DayKey, slots: TimeSlot[]) {
        onChange({ ...value, [day]: slots });
    }

    function addSlot(day: DayKey) {
        const slots = value[day] ?? [];
        if (slots.length >= MAX_SLOTS_PER_DAY) return;
        setDay(day, [...slots, suggestSlot(slots)]);
    }

    function removeSlot(day: DayKey, index: number) {
        setDay(
            day,
            (value[day] ?? []).filter((_, i) => i !== index),
        );
    }

    function updateSlot(day: DayKey, index: number, field: keyof TimeSlot, time: string) {
        const slots = [...(value[day] ?? [])];
        slots[index] = { ...slots[index], [field]: time };
        setDay(day, slots);
    }

    /** Ligar um dia repete o dia aberto mais próximo antes dele (ou 08:00 até 22:00). */
    function setOpen(day: DayKey, open: boolean) {
        if (!open) {
            setDay(day, []);
            return;
        }
        if ((value[day] ?? []).length > 0) return;
        let source: TimeSlot[] = [];
        for (let i = 1; i < 7 && source.length === 0; i++) {
            const other = DAY_KEYS[(DAY_KEYS.indexOf(day) + 7 - i) % 7];
            source = (value[other] ?? []).filter((s) => readSlot(s).state === 'ok');
        }
        setDay(day, source.length ? source.map((s) => ({ ...s })) : [{ open: '08:00', close: '22:00' }]);
    }

    function copyDayTo(source: DayKey, targets: DayKey[]) {
        const slots = value[source] ?? [];
        const next = { ...value };
        for (const day of targets) {
            if (day !== source) next[day] = slots.map((s) => ({ ...s }));
        }
        onChange(next);
    }

    const showSpillLegend = hasOvernight(value);

    return (
        <div className="space-y-3">
            {/* Atalho principal */}
            <div className="flex flex-col gap-2 rounded-xl bg-subtle p-3 sm:flex-row sm:items-center sm:justify-between">
                <p className="text-xs leading-relaxed text-muted-foreground">
                    Dica: acerte a segunda-feira e copie para os outros dias. No menu{' '}
                    <MoreHorizontal className="inline size-3.5" aria-label="Mais opções" /> de cada dia dá para copiar para a semana toda.
                </p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => copyDayTo('monday', WEEKDAYS)}
                    disabled={(value.monday ?? []).length === 0}
                    className="shrink-0"
                >
                    <CopyPlus />
                    Copiar segunda para terça a sexta
                </Button>
            </div>

            {/* Escala de horas (computador), alinhada com as barras */}
            <div className="hidden border border-transparent px-4 sm:grid sm:grid-cols-[13.5rem_1fr] sm:gap-5" aria-hidden>
                <span />
                <div className="flex items-center gap-2">
                    <div className="relative h-3.5 flex-1 text-[10px] font-medium text-muted-foreground tabular">
                        {[0, 6, 12, 18, 24].map((h) => (
                            <span
                                key={h}
                                className={cn('absolute top-0', h === 0 ? '' : h === 24 ? '-translate-x-full' : '-translate-x-1/2')}
                                style={{ left: `${(h / 24) * 100}%` }}
                            >
                                {h}h
                            </span>
                        ))}
                    </div>
                    <span className="w-8 shrink-0" />
                </div>
            </div>

            <ul className="space-y-2.5">
                {DAY_KEYS.map((day) => {
                    const slots = value[day] ?? [];
                    const open = slots.length > 0;
                    const isToday = day === today;
                    const spill = spillUntil(value, day);
                    const overlaps = overlapping(slots);
                    const dayError = errors[`business_hours.${day}`];
                    const atLimit = slots.length >= MAX_SLOTS_PER_DAY;
                    const summary = open
                        ? slots.map((s) => slotLabel(s, day)).join(' e ')
                        : spill
                          ? `Fechado. Até ${spill} vale o horário de ${DAY_NAMES[previousDay(day)]}.`
                          : 'Fechado o dia todo';

                    const menu = (className: string) => (
                        <DropdownMenu>
                            <DropdownMenuTrigger
                                render={
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon-sm"
                                        className={className}
                                        aria-label={`Mais opções de ${DAY_LABELS[day]}`}
                                    />
                                }
                            >
                                <MoreHorizontal />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-64">
                                <DropdownMenuLabel>{DAY_LABELS[day]}</DropdownMenuLabel>
                                <DropdownMenuItem onClick={() => (open ? addSlot(day) : setOpen(day, true))} disabled={atLimit}>
                                    <Plus />
                                    {open ? 'Adicionar outro horário' : 'Abrir neste dia'}
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onClick={() => copyDayTo(day, DAY_KEYS)} disabled={!open}>
                                    <CopyCheck />
                                    Copiar para todos os dias
                                </DropdownMenuItem>
                                <DropdownMenuItem onClick={() => copyDayTo(day, WEEKDAYS)} disabled={!open}>
                                    <CopyPlus />
                                    Copiar para segunda a sexta
                                </DropdownMenuItem>
                                <DropdownMenuItem onClick={() => copyDayTo(day, WEEKEND)} disabled={!open}>
                                    <CalendarRange />
                                    Copiar para sábado e domingo
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    );

                    return (
                        <li
                            key={day}
                            data-day={day}
                            className={cn(
                                'rounded-2xl border p-4 transition-colors sm:grid sm:grid-cols-[13.5rem_1fr] sm:items-start sm:gap-5',
                                open ? 'border-border bg-card' : 'border-dashed border-border bg-subtle',
                                isToday && 'ring-1 ring-brand/30',
                                dayError && 'border-danger/45',
                            )}
                        >
                            {/* Dia + aberto/fechado */}
                            <div className="flex items-start justify-between gap-3">
                                <div className="flex min-w-0 items-start gap-3">
                                    <Switch
                                        checked={open}
                                        onCheckedChange={(checked) => setOpen(day, checked)}
                                        aria-label={`${DAY_LABELS[day]}: loja abre neste dia`}
                                        className="mt-0.5"
                                    />
                                    <span className="min-w-0">
                                        <span className="flex items-center gap-2 text-sm font-semibold text-foreground">
                                            {DAY_LABELS[day]}
                                            {isToday && <Badge variant="brand">Hoje</Badge>}
                                        </span>
                                        <span
                                            className={cn(
                                                'mt-0.5 block text-xs leading-relaxed tabular',
                                                open ? 'text-success-text' : 'text-muted-foreground',
                                            )}
                                        >
                                            {summary}
                                        </span>
                                    </span>
                                </div>
                                {menu('-mt-1 -mr-1 shrink-0 sm:hidden')}
                            </div>

                            {/* Barra + horários */}
                            <div className="mt-3 min-w-0 sm:mt-0">
                                <div className="flex items-center gap-2">
                                    <div className="flex-1 py-1.5">
                                        <DayBar segments={daySegments(value, day)} nowMinutes={isToday ? nowMinutes : undefined} />
                                    </div>
                                    {menu('hidden shrink-0 sm:inline-flex')}
                                </div>

                                {dayError && (
                                    <p className="mt-2 text-xs font-medium text-danger-text" data-hours-error>
                                        {dayError}
                                    </p>
                                )}

                                {open && (
                                    <div className="mt-3 space-y-2.5">
                                        {slots.map((slot, idx) => {
                                            const info = readSlot(slot);
                                            const openError = errors[`business_hours.${day}.${idx}.open`];
                                            const closeError = errors[`business_hours.${day}.${idx}.close`];
                                            const serverError = openError ?? closeError;
                                            const problem = info.state === 'same' || info.state === 'incomplete';
                                            return (
                                                <div key={idx}>
                                                    <div className="flex items-center gap-2">
                                                        <Input
                                                            type="time"
                                                            value={slot.open}
                                                            onChange={(e) => updateSlot(day, idx, 'open', e.target.value)}
                                                            aria-label={`${DAY_LABELS[day]}, horário ${idx + 1}: abre às`}
                                                            aria-invalid={
                                                                !!openError ||
                                                                (info.state === 'incomplete' && toMinutes(slot.open) === null) ||
                                                                undefined
                                                            }
                                                            data-hours-error={openError ? '' : undefined}
                                                            className="h-9 min-w-0 flex-1 px-2.5 tabular sm:w-[7.25rem] sm:flex-none"
                                                        />
                                                        <span className="shrink-0 text-xs text-muted-foreground">até</span>
                                                        <Input
                                                            type="time"
                                                            value={slot.close}
                                                            onChange={(e) => updateSlot(day, idx, 'close', e.target.value)}
                                                            aria-label={`${DAY_LABELS[day]}, horário ${idx + 1}: fecha às`}
                                                            aria-invalid={
                                                                !!closeError ||
                                                                info.state === 'same' ||
                                                                (info.state === 'incomplete' && toMinutes(slot.close) === null) ||
                                                                undefined
                                                            }
                                                            data-hours-error={closeError ? '' : undefined}
                                                            className="h-9 min-w-0 flex-1 px-2.5 tabular sm:w-[7.25rem] sm:flex-none"
                                                        />
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon-sm"
                                                            onClick={() => removeSlot(day, idx)}
                                                            className="shrink-0 hover:bg-danger-soft hover:text-danger-text"
                                                            aria-label={`Remover o horário ${idx + 1} de ${DAY_LABELS[day]}`}
                                                        >
                                                            <X />
                                                        </Button>
                                                    </div>
                                                    {serverError ? (
                                                        <p className="mt-1.5 text-xs font-medium text-danger-text">{serverError}</p>
                                                    ) : problem ? (
                                                        <p className="mt-1.5 flex items-start gap-1.5 text-xs text-warning-text">
                                                            <TriangleAlert className="mt-px size-3.5 shrink-0" />
                                                            {info.state === 'same'
                                                                ? 'A abertura e o fechamento estão iguais. Para abrir o dia todo, use 00:00 até 23:59.'
                                                                : 'Preencha a hora de abrir e a de fechar.'}
                                                        </p>
                                                    ) : info.state === 'ok' && info.overnight ? (
                                                        <p className="mt-1.5 flex items-start gap-1.5 text-xs text-muted-foreground">
                                                            <Moon className="mt-px size-3.5 shrink-0" />
                                                            Passa da meia-noite: fecha às {slot.close} de {DAY_NAMES[nextDay(day)]}.
                                                        </p>
                                                    ) : overlaps.has(idx) ? (
                                                        <p className="mt-1.5 flex items-start gap-1.5 text-xs text-muted-foreground">
                                                            <TriangleAlert className="mt-px size-3.5 shrink-0" />
                                                            Este horário encavala com outro do mesmo dia. A loja fica aberta direto nesse trecho.
                                                        </p>
                                                    ) : null}
                                                </div>
                                            );
                                        })}

                                        {atLimit ? (
                                            <p className="text-xs text-muted-foreground">Limite de {MAX_SLOTS_PER_DAY} horários por dia.</p>
                                        ) : (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => addSlot(day)}
                                                className="-ml-2 text-muted-foreground"
                                            >
                                                <Plus />
                                                Adicionar outro horário
                                            </Button>
                                        )}
                                    </div>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ul>

            {/* Legenda */}
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 px-1 text-[11px] text-muted-foreground" aria-hidden>
                <span className="inline-flex items-center gap-1.5">
                    <span className="h-2 w-4 rounded-full bg-success" />
                    Aberta
                </span>
                {showSpillLegend && (
                    <span className="inline-flex items-center gap-1.5">
                        <span
                            className="h-2 w-4 rounded-full bg-success/45"
                            style={{ backgroundImage: 'repeating-linear-gradient(135deg, transparent 0 3px, rgb(255 255 255 / 0.4) 3px 6px)' }}
                        />
                        Madrugada do dia anterior
                    </span>
                )}
                <span className="inline-flex items-center gap-1.5">
                    <span className="h-3 w-0.5 rounded-full bg-foreground" />
                    Agora
                </span>
            </div>
        </div>
    );
}
