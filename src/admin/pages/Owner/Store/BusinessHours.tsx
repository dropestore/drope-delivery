import { useCallback, useEffect, useMemo, useRef, useState, type CSSProperties, type FormEvent } from 'react';
import { router, usePage } from '@inertiajs/react';
import {
    CalendarClock,
    CalendarDays,
    CircleAlert,
    Clock,
    DoorClosed,
    DoorOpen,
    Globe,
    Loader2,
    Power,
    Save,
    Timer,
    TriangleAlert,
    type LucideIcon,
} from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { Field, PageHeader, Section, StickyActions } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { toast } from '@/components/ui/toast-notification';
import { currentUrl } from '@/lib/inertia';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';
import HoursGrid, {
    DAY_KEYS,
    DAY_LABELS,
    DAY_NAMES,
    formatMinutes,
    normalizeHours,
    readSlot,
    toMinutes,
    type BusinessHours,
    type DayKey,
    type HoursErrors,
} from './hours/HoursGrid';

type ForceStatus = 'open' | 'closed' | null;
type ForceKey = 'auto' | 'open' | 'closed';

interface HoursStatus {
    is_open: boolean;
    force_status: ForceStatus;
    /** "HH:MM" em que para de aceitar pedidos (só quando é nas próximas 24h). */
    closes_at: string | null;
    /** Data e hora (ISO, fuso da loja) em que volta a abrir. */
    opens_at: string | null;
    /** Nenhum horário cadastrado: aceita pedidos a qualquer hora. */
    always_open: boolean;
}

/** Relógio da loja (fuso do WordPress), não o do computador. */
interface StoreClock {
    today: DayKey;
    date: string;
    minutes: number;
    now?: string;
    /** Diferença do fuso para o UTC, em segundos. */
    offset?: number;
    timezone: string;
    settings_url: string | null;
}

interface Props extends PageProps {
    business_hours: Partial<BusinessHours>;
    force_status: ForceStatus;
    is_open_now: boolean;
    close_order_buffer_minutes: number;
    status?: HoursStatus;
    clock?: StoreClock;
}

const FORCE_OPTIONS: { key: ForceKey; value: ForceStatus; title: string; text: string; icon: LucideIcon }[] = [
    { key: 'auto', value: null, title: 'Seguir meus horários', text: 'Abre e fecha sozinha, conforme a tabela abaixo.', icon: CalendarClock },
    { key: 'open', value: 'open', title: 'Abrir agora', text: 'Fica aberta até você mudar de novo, mesmo fora do horário.', icon: DoorOpen },
    { key: 'closed', value: 'closed', title: 'Fechar agora', text: 'Ninguém consegue pedir até você mudar de novo.', icon: DoorClosed },
];

const SELECTED_CLASS: Record<ForceKey, string> = {
    auto: 'border-foreground/60 bg-subtle ring-1 ring-foreground/20',
    open: 'border-success/50 bg-success-soft ring-1 ring-success/30',
    closed: 'border-danger/45 bg-danger-soft ring-1 ring-danger/25',
};

const ICON_CLASS: Record<ForceKey, string> = {
    auto: 'bg-primary text-primary-foreground',
    open: 'bg-success text-success-foreground',
    closed: 'bg-danger text-danger-foreground',
};

/** Campos que a recarga parcial atualiza quando a loja abre ou fecha sozinha. */
const LIVE_PROPS = ['status', 'force_status', 'is_open_now', 'clock'];

const MAX_BUFFER = 240;

function clampBuffer(value: unknown): number {
    const n = typeof value === 'number' ? value : parseInt(String(value ?? ''), 10);
    return Number.isFinite(n) ? Math.max(0, Math.min(MAX_BUFFER, Math.round(n))) : 0;
}

const pad = (n: number) => String(n).padStart(2, '0');

/** "2026-12-16" + minutos → minutos corridos (para comparar datas da loja). */
function absMinutes(date: string, minutes: number): number {
    const [y, m, d] = date.split('-').map(Number);
    return Math.round(Date.UTC(y, (m || 1) - 1, d || 1) / 60000) + minutes;
}

interface StoreNow {
    day: DayKey;
    date: string;
    minutes: number;
}

/**
 * Hora da loja andando sozinha: parte do relógio do servidor e conta os
 * minutos aqui, virando o dia na meia-noite da loja.
 */
function useStoreClock(clock?: StoreClock): StoreNow {
    const base = useMemo(() => {
        const server = clock?.now ? Date.parse(clock.now) : NaN;
        if (!Number.isFinite(server) || typeof clock?.offset !== 'number') return null;
        return { skew: server - Date.now(), offset: clock.offset * 1000 };
    }, [clock?.now, clock?.offset]);

    const read = useCallback((): StoreNow => {
        if (!base) {
            if (clock) return { day: clock.today, date: clock.date, minutes: clock.minutes };
            const d = new Date();
            return {
                day: DAY_KEYS[(d.getDay() + 6) % 7],
                date: `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`,
                minutes: d.getHours() * 60 + d.getMinutes(),
            };
        }
        const local = new Date(Date.now() + base.skew + base.offset);
        return {
            day: DAY_KEYS[(local.getUTCDay() + 6) % 7],
            date: `${local.getUTCFullYear()}-${pad(local.getUTCMonth() + 1)}-${pad(local.getUTCDate())}`,
            minutes: local.getUTCHours() * 60 + local.getUTCMinutes(),
        };
    }, [base, clock]);

    const [now, setNow] = useState(read);

    useEffect(() => {
        const update = () => {
            const next = read();
            setNow((prev) => (prev.date === next.date && prev.minutes === next.minutes && prev.day === next.day ? prev : next));
        };
        update();
        let timer: ReturnType<typeof setTimeout>;
        const schedule = () => {
            // Acerta o passo na virada do minuto do relógio da loja.
            const wait = 60_000 - ((Date.now() + (base?.skew ?? 0)) % 60_000) + 150;
            timer = setTimeout(() => {
                update();
                schedule();
            }, wait);
        };
        schedule();
        const onVisible = () => document.visibilityState === 'visible' && update();
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [read, base]);

    return now;
}

/** "hoje às 18:00", "amanhã às 08:00", "sábado às 18:00". */
function opensLabel(iso: string, today: string): string {
    const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(iso);
    if (!m) return '';
    const time = `${m[4]}:${m[5]}`;
    const days = Math.round((absMinutes(`${m[1]}-${m[2]}-${m[3]}`, 0) - absMinutes(today, 0)) / 1440);
    if (days <= 0) return `hoje às ${time}`;
    if (days === 1) return `amanhã às ${time}`;
    const weekday = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]))).getUTCDay();
    return `${DAY_NAMES[DAY_KEYS[(weekday + 6) % 7]]} às ${time}`;
}

/** Nome do fuso para pessoas ("Horário Padrão de Brasília"). */
function timezoneLabel(tz: string): string {
    if (!tz) return 'UTC';
    try {
        const parts = new Intl.DateTimeFormat('pt-BR', { timeZone: tz, timeZoneName: 'long' }).formatToParts(new Date());
        const name = parts.find((p) => p.type === 'timeZoneName')?.value;
        if (name) return name;
    } catch {
        /* fuso que o navegador não conhece: mostra como veio */
    }
    return /^[+-]\d{2}:\d{2}$/.test(tz) ? `UTC${tz}` : tz;
}

function isUtc(tz: string): boolean {
    return ['', 'UTC', 'Etc/UTC', 'GMT', 'Etc/GMT', '+00:00', '-00:00', 'UTC+0', 'UTC+00:00'].includes(tz);
}

/** Fechamento usado no exemplo do aviso: o de hoje, ou o do primeiro dia aberto. */
function sampleClose(hours: BusinessHours, today: DayKey): number {
    const start = DAY_KEYS.indexOf(today);
    for (let i = 0; i < 7; i++) {
        const day = DAY_KEYS[(start + i) % 7];
        let end = -1;
        for (const slot of hours[day] ?? []) {
            const info = readSlot(slot);
            if (info.state === 'ok') end = Math.max(end, info.end);
        }
        if (end >= 0) return end;
    }
    return 22 * 60;
}

function atTime(minutes: number): string {
    const m = ((minutes % 1440) + 1440) % 1440;
    if (m === 0) return 'à meia-noite';
    return `${m < 120 ? 'à' : 'às'} ${formatMinutes(m)}`;
}

function LivePill({ status, today }: { status: HoursStatus; today: string }) {
    const open = status.is_open;
    let detail: string | null = null;
    if (status.force_status === 'open') detail = 'aberta manualmente';
    else if (status.force_status === 'closed') detail = 'fechada manualmente';
    else if (open && status.always_open) detail = 'sem horários cadastrados';
    else if (open && status.closes_at) detail = `pedidos até ${status.closes_at}`;
    else if (!open && status.opens_at) detail = `abre ${opensLabel(status.opens_at, today)}`;

    return (
        <span
            role="status"
            className={cn(
                'inline-flex min-h-10 items-center gap-2 rounded-xl border px-3.5 py-1.5 text-sm font-semibold',
                open ? 'border-success/30 bg-success-soft text-success-text' : 'border-danger/25 bg-danger-soft text-danger-text',
            )}
        >
            <span className={cn('live-dot shrink-0', open ? 'text-success' : 'text-danger')} />
            <span>
                {open ? 'Aberta agora' : 'Fechada agora'}
                {detail && <span className="font-normal opacity-85"> · {detail}</span>}
            </span>
        </span>
    );
}

export default function BusinessHoursPage() {
    const props = usePage<Props>().props;
    const { force_status, is_open_now, clock } = props;
    const status: HoursStatus = props.status ?? { is_open: is_open_now, force_status, closes_at: null, opens_at: null, always_open: false };

    const [data, setData] = useState<BusinessHours>(() => normalizeHours(props.business_hours));
    const [buffer, setBuffer] = useState<number>(() => clampBuffer(props.close_order_buffer_minutes));
    const [baseline, setBaseline] = useState(() => ({
        hours: normalizeHours(props.business_hours),
        buffer: clampBuffer(props.close_order_buffer_minutes),
    }));
    const [errors, setErrors] = useState<HoursErrors>({});
    const [saving, setSaving] = useState(false);
    const [forcePending, setForcePending] = useState<ForceKey | null>(null);
    const [focusErrors, setFocusErrors] = useState(0);

    const dirty = buffer !== baseline.buffer || JSON.stringify(data) !== JSON.stringify(baseline.hours);
    const now = useStoreClock(clock);

    // ─── A loja abriu/fechou sozinha enquanto a tela está aberta ──────────
    const transitionAt = useMemo(() => {
        if (!clock || status.force_status) return null;
        if (status.is_open && status.closes_at) {
            const close = toMinutes(status.closes_at);
            if (close === null) return null;
            return absMinutes(clock.date, clock.minutes) + ((close - clock.minutes + 1440) % 1440 || 1440);
        }
        if (!status.is_open && status.opens_at) {
            const m = /^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})/.exec(status.opens_at);
            return m ? absMinutes(m[1], Number(m[2]) * 60 + Number(m[3])) : null;
        }
        return null;
    }, [clock, status.force_status, status.is_open, status.closes_at, status.opens_at]);

    const refreshedFor = useRef<number | null>(null);
    useEffect(() => {
        if (transitionAt === null || refreshedFor.current === transitionAt) return;
        if (absMinutes(now.date, now.minutes) < transitionAt) return;
        refreshedFor.current = transitionAt;
        void router.reload({ only: LIVE_PROPS, preserveScroll: true, preserveState: true });
    }, [now, transitionAt]);

    // ─── Erros ────────────────────────────────────────────────────────────
    useEffect(() => {
        if (!focusErrors) return;
        const el = document.querySelector<HTMLElement>('[data-hours-error], [aria-invalid="true"]');
        if (!el) return;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (el instanceof HTMLInputElement) el.focus({ preventScroll: true });
    }, [focusErrors]);

    function changeHours(next: BusinessHours) {
        const changed = DAY_KEYS.filter((d) => JSON.stringify(next[d]) !== JSON.stringify(data[d]));
        if (changed.length) {
            setErrors((prev) => {
                const out: HoursErrors = {};
                for (const [key, message] of Object.entries(prev)) {
                    const hit = changed.some((d) => key === `business_hours.${d}` || key.startsWith(`business_hours.${d}.`));
                    if (!hit) out[key] = message;
                }
                return out;
            });
        }
        setData(next);
    }

    function changeBuffer(raw: string) {
        setBuffer(clampBuffer(raw === '' ? 0 : raw));
        if (errors.close_order_buffer_minutes) {
            setErrors((prev) => {
                const out = { ...prev };
                delete out.close_order_buffer_minutes;
                return out;
            });
        }
    }

    // ─── Salvar ───────────────────────────────────────────────────────────
    const hasProblems = DAY_KEYS.some((d) => (data[d] ?? []).some((s) => readSlot(s).state !== 'ok'));

    function save(e?: FormEvent) {
        e?.preventDefault();
        if (saving) return;
        if (hasProblems) {
            toast.error('Tem horário incompleto ou com abertura igual ao fechamento. Confira os campos marcados.');
            setFocusErrors((n) => n + 1);
            return;
        }

        const submitted = { hours: data, buffer };
        setSaving(true);
        void router.patch(
            '/dashboard/store/hours',
            { business_hours: data, close_order_buffer_minutes: buffer },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: (page) => {
                    const fresh = page.props as unknown as Props;
                    const hours = normalizeHours(fresh.business_hours);
                    const freshBuffer = clampBuffer(fresh.close_order_buffer_minutes);
                    setBaseline({ hours, buffer: freshBuffer });
                    // O servidor organiza os horários (ordem, 24:00 → 23:59): adota o
                    // que voltou, a não ser que a pessoa tenha mexido enquanto salvava.
                    setData((cur) => (JSON.stringify(cur) === JSON.stringify(submitted.hours) ? hours : cur));
                    setBuffer((cur) => (cur === submitted.buffer ? freshBuffer : cur));
                    setErrors({});
                },
                onError: (errs) => {
                    const real: HoursErrors = { ...(errs as HoursErrors) };
                    const generic = '_error' in real;
                    delete real._error;
                    setErrors(real);
                    if (!generic) {
                        toast.error('Alguns horários não foram aceitos. Confira os campos marcados.');
                        setFocusErrors((n) => n + 1);
                    }
                },
                onFinish: () => setSaving(false),
            },
        );
    }

    function discard() {
        toast.confirm('Descartar as mudanças nos horários?', () => {
            setData(baseline.hours);
            setBuffer(baseline.buffer);
            setErrors({});
        });
    }

    function applyForce(option: (typeof FORCE_OPTIONS)[number]) {
        if (forcePending) return;
        setForcePending(option.key);
        void router.patch(
            '/dashboard/store/force-status',
            { force_status: option.value },
            { preserveScroll: true, preserveState: true, onFinish: () => setForcePending(null) },
        );
    }

    // ─── Proteções: sair sem salvar e Ctrl/⌘+S ────────────────────────────
    const saveRef = useRef(save);
    saveRef.current = save;
    const dirtyRef = useRef(dirty);
    dirtyRef.current = dirty;
    const leaveAllowed = useRef(false);

    useEffect(() => {
        // A tela onde o efeito nasceu: no Voltar do navegador, o endereço já é o do destino.
        const herePath = currentUrl().split('#')[0].split('?')[0];
        const offBefore = router.on('before', (event) => {
            const visit = (event.detail as { visit?: { url?: string; method?: string } }).visit;
            if (!visit?.url || leaveAllowed.current || visit.method !== 'get' || !dirtyRef.current) return;
            event.preventDefault();
            const target = visit.url.split('#')[0].split('?')[0];
            if (target === herePath) return; // já está aqui
            toast.confirm('Você mudou os horários e não salvou. Sair sem salvar?', () => {
                leaveAllowed.current = true;
                void router.visit(visit.url as string);
            });
        });
        const onBeforeUnload = (e: BeforeUnloadEvent) => {
            if (!dirtyRef.current || leaveAllowed.current) return;
            e.preventDefault();
            e.returnValue = '';
        };
        const onKeyDown = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 's') {
                e.preventDefault();
                if (dirtyRef.current) saveRef.current();
            }
        };
        window.addEventListener('beforeunload', onBeforeUnload);
        window.addEventListener('keydown', onKeyDown);
        return () => {
            offBefore();
            window.removeEventListener('beforeunload', onBeforeUnload);
            window.removeEventListener('keydown', onKeyDown);
        };
    }, []);

    // ─── Tela ─────────────────────────────────────────────────────────────
    const currentForce: ForceKey = force_status ?? 'auto';
    const openDays = DAY_KEYS.filter((d) => (data[d] ?? []).length > 0).length;
    const serverHoursError = Object.keys(errors).some((k) => k.startsWith('business_hours'));
    const tz = clock?.timezone ?? '';
    const closing = sampleClose(data, now.day);
    const settingsUrl = clock?.settings_url ? `${clock.settings_url}#timezone_string` : null;

    return (
        <OwnerLayout title="Horários">
            <PageHeader
                icon={Clock}
                title="Horários de funcionamento"
                description="Escolha os dias e horários em que a loja recebe pedidos. Fora desses horários, a loja aparece como fechada para os clientes."
                actions={<LivePill status={status} today={now.date} />}
            />

            <div className="space-y-5">
                {/* Abrir / fechar na hora */}
                <Section
                    icon={Power}
                    title="Abrir ou fechar agora"
                    description="Para abrir fora do horário ou fechar mais cedo. O botão de status no topo da tela faz a mesma coisa."
                    className="animate-fade-up stagger"
                    style={{ '--i': 0 } as CSSProperties}
                >
                    <div role="radiogroup" aria-label="Como a loja abre e fecha" className="grid gap-2.5 sm:grid-cols-3">
                        {FORCE_OPTIONS.map((o) => {
                            const selected = currentForce === o.key;
                            const pending = forcePending === o.key;
                            return (
                                <button
                                    key={o.key}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected}
                                    aria-busy={pending || undefined}
                                    disabled={forcePending !== null}
                                    onClick={() => !selected && applyForce(o)}
                                    className={cn(
                                        'flex items-start gap-3 rounded-xl border p-3.5 text-left transition-all outline-none focus-visible:ring-3 focus-visible:ring-ring disabled:cursor-wait',
                                        selected ? SELECTED_CLASS[o.key] : 'border-border bg-card hover:border-foreground/20 hover:bg-subtle',
                                        forcePending !== null && !pending && 'opacity-60',
                                    )}
                                >
                                    <span
                                        className={cn(
                                            'flex size-9 shrink-0 items-center justify-center rounded-xl transition-colors',
                                            selected ? ICON_CLASS[o.key] : 'bg-muted text-muted-foreground',
                                        )}
                                    >
                                        {pending ? <Loader2 className="size-4 animate-spin" /> : <o.icon className="size-4" />}
                                    </span>
                                    <span className="min-w-0">
                                        <span className="block text-sm font-semibold text-foreground">{pending ? 'Aplicando…' : o.title}</span>
                                        <span className="mt-0.5 block text-xs leading-relaxed text-muted-foreground">{o.text}</span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>

                    {force_status !== null && (
                        <p className="mt-4 flex items-start gap-2 rounded-xl bg-warning-soft p-3 text-sm text-warning-text">
                            <CircleAlert className="mt-0.5 size-4 shrink-0" />
                            <span>
                                A loja está <strong>{force_status === 'open' ? 'aberta' : 'fechada'} manualmente</strong> e não está seguindo os
                                horários abaixo. Escolha “Seguir meus horários” para voltar ao normal.
                            </span>
                        </p>
                    )}
                </Section>

                <form onSubmit={save} className="space-y-5" noValidate>
                    {/* Tabela da semana */}
                    <Section
                        icon={CalendarDays}
                        title="Horários da semana"
                        description={
                            openDays === 0
                                ? 'Nenhum dia com horário. Ligue os dias em que a loja funciona e ajuste os horários.'
                                : `Aberta ${openDays === 7 ? 'todos os dias' : `${openDays} ${openDays === 1 ? 'dia' : 'dias'} por semana`}. Tem pausa no meio do dia? Adicione outro horário no mesmo dia. Passa da meia-noite? Ponha o fechamento do dia seguinte (ex.: 18:00 até 02:00).`
                        }
                        className="animate-fade-up stagger"
                        contentClassName="px-3 sm:px-5"
                        style={{ '--i': 1 } as CSSProperties}
                    >
                        <div className="space-y-3">
                            {/* Relógio da loja */}
                            <p className="flex flex-wrap items-center gap-x-1.5 gap-y-1 px-1 text-xs text-muted-foreground">
                                <Globe className="size-3.5 shrink-0" />
                                <span>
                                    Agora são <strong className="font-semibold text-foreground tabular">{formatMinutes(now.minutes)}</strong> de{' '}
                                    {DAY_LABELS[now.day].toLowerCase()} no relógio da loja ({timezoneLabel(tz)}).
                                </span>
                                {settingsUrl && (
                                    <a href={settingsUrl} className="font-semibold text-brand-text hover:underline">
                                        Mudar o fuso
                                    </a>
                                )}
                            </p>

                            {isUtc(tz) && (
                                <div className="flex items-start gap-2 rounded-xl bg-warning-soft p-3 text-sm text-warning-text">
                                    <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                                    <span>
                                        O WordPress está no fuso UTC. Se a loja fica no Brasil, os horários não vão bater com o seu relógio.{' '}
                                        {settingsUrl ? (
                                            <a href={settingsUrl} className="font-semibold underline">
                                                Escolha a sua cidade (ex.: São Paulo) em Configurações › Geral.
                                            </a>
                                        ) : (
                                            'Peça ao administrador do site para escolher a cidade (ex.: São Paulo) em Configurações › Geral.'
                                        )}
                                    </span>
                                </div>
                            )}

                            {openDays === 0 && (
                                <div className="flex items-start gap-2 rounded-xl bg-info-soft p-3 text-sm text-info-text">
                                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                                    <span>
                                        Sem nenhum horário, a loja aceita pedidos <strong>a qualquer hora, todos os dias</strong>. Para parar de
                                        receber pedidos, use “Fechar agora” acima.
                                    </span>
                                </div>
                            )}

                            {serverHoursError && (
                                <p className="flex items-start gap-2 rounded-xl bg-danger-soft p-3 text-sm text-danger-text">
                                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                                    Alguns horários não foram aceitos. Confira os campos marcados.
                                </p>
                            )}

                            <HoursGrid value={data} onChange={changeHours} errors={errors} today={now.day} nowMinutes={now.minutes} />
                        </div>
                    </Section>

                    {/* Margem antes de fechar */}
                    <Section
                        icon={Timer}
                        title="Parar de aceitar pedidos antes de fechar"
                        description="Evita receber pedido em cima da hora, quando a cozinha já está fechando."
                        className="animate-fade-up stagger"
                        style={{ '--i': 2 } as CSSProperties}
                    >
                        <Field
                            label="Minutos antes do fechamento"
                            htmlFor="close-buffer"
                            error={errors.close_order_buffer_minutes}
                            hint={`Deixe em 0 para aceitar pedidos até o último minuto. Máximo de ${MAX_BUFFER} minutos (4 horas).`}
                        >
                            <div className="flex flex-wrap items-center gap-3">
                                <div className="flex items-center gap-2">
                                    <Input
                                        id="close-buffer"
                                        type="number"
                                        inputMode="numeric"
                                        min={0}
                                        max={MAX_BUFFER}
                                        step={5}
                                        value={buffer}
                                        onChange={(e) => changeBuffer(e.target.value)}
                                        aria-invalid={!!errors.close_order_buffer_minutes || undefined}
                                        className="w-24 tabular"
                                    />
                                    <span className="text-sm text-muted-foreground">minutos</span>
                                </div>
                                {buffer > 0 && (
                                    <span className="inline-flex items-center rounded-full bg-warning-soft px-3 py-1 text-xs font-medium text-warning-text tabular">
                                        Ex.: se fecha {atTime(closing)}, para de aceitar pedidos {atTime(closing - buffer)}.
                                    </span>
                                )}
                            </div>
                        </Field>
                    </Section>

                    <StickyActions
                        show={dirty}
                        message={
                            // No celular a frase quebra em duas linhas em vez de virar reticências.
                            <span className="block whitespace-normal max-sm:leading-tight sm:truncate">
                                <span className="font-semibold text-foreground">Alterações não salvas</span>
                                <span className="max-sm:hidden"> nos horários</span>
                            </span>
                        }
                    >
                        <Button type="button" variant="ghost" size="sm" onClick={discard} disabled={saving}>
                            Descartar
                        </Button>
                        <Button type="submit" variant="brand" size="sm" disabled={saving}>
                            {saving ? <Loader2 className="animate-spin" /> : <Save />}
                            {saving ? (
                                'Salvando…'
                            ) : (
                                <>
                                    <span className="sm:hidden">Salvar</span>
                                    <span className="max-sm:hidden">Salvar horários</span>
                                </>
                            )}
                        </Button>
                    </StickyActions>
                </form>
            </div>
        </OwnerLayout>
    );
}
