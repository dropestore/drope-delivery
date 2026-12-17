/**
 * Importar do DROPE Delivery 2.x (/dashboard/importar). Sem item no menu: o
 * aviso do painel (e o do wp-admin) traz o lojista até aqui. O servidor faz
 * tudo em lotes (includes/Import); esta tela escolhe o que importar, mostra o
 * andamento (empurrando os lotes com /continuar) e o resultado.
 */
import { useEffect, useRef, useState, type CSSProperties, type ElementType, type ReactNode } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    ArchiveRestore,
    ArrowRight,
    Check,
    CircleAlert,
    CircleCheck,
    ExternalLink,
    KeyRound,
    LoaderCircle,
    ReceiptText,
    RotateCcw,
    Settings2,
    TicketPercent,
    Undo2,
    Users,
    UtensilsCrossed,
    WifiOff,
} from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { EmptyState } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Switch } from '@/components/ui/switch';
import { toast } from '@/components/ui/toast-notification';
import { longDate, number, plural, time } from '@/lib/format';
import { panelJson } from '@/lib/panel';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

type ImportType = 'settings' | 'menu' | 'coupons' | 'customers' | 'orders';
type SettingStatus = 'import' | 'imported' | 'kept' | 'invalid';

interface Summary {
    categories: number;
    products: number;
    groups: number;
    options: number;
    global_groups: number;
    coupons: number;
    customers: number;
    orders: number;
    /** Em andamento no 2.x. */
    orders_open: number;
    /** Desses, os das últimas 24 h: entram abertos (resumo antigo no cache: sem o campo). */
    orders_open_recent?: number;
    orders_drafts: number;
}

interface SettingRow {
    key: string;
    label: string;
    value: string;
    status: SettingStatus;
    reason: string | null;
}

interface Unmapped {
    label: string;
    reason: string;
}

interface License {
    key_hint: string;
    email_hint: string;
    pro_active: boolean;
    pro_installed: boolean;
    url: string | null;
}

interface Run {
    id: string;
    mode: 'import' | 'undo';
    status: 'running' | 'done' | 'failed';
    types: ImportType[];
    stage: string;
    stage_label: string;
    percent: number;
    started_at: string | null;
    finished_at: string | null;
    updated_at: string | null;
    error: string | null;
    kept: string[];
}

interface CountRow {
    kind: string;
    label: string;
    created: number;
    linked: number;
    skipped: number;
}

interface Note {
    id: number;
    kind: string;
    label: string;
    text: string;
}

interface Result {
    counts: CountRow[];
    problems: Note[];
    problems_total: number;
    warnings: Note[];
    warnings_total: number;
}

interface Live {
    run: Run | null;
    result: Result;
    can_undo: boolean;
}

interface Props extends PageProps {
    found: boolean;
    summary: Summary | null;
    settings: SettingRow[];
    unmapped: Unmapped[];
    license: License | null;
    types: ImportType[];
    run: Run | null;
    result: Result;
    can_undo: boolean;
}

const TYPE_ORDER: ImportType[] = ['settings', 'menu', 'coupons', 'customers', 'orders'];

const TYPE_INFO: Record<ImportType, { title: string; icon: ElementType }> = {
    settings: { title: 'Configurações da loja', icon: Settings2 },
    menu: { title: 'Cardápio', icon: UtensilsCrossed },
    coupons: { title: 'Cupons', icon: TicketPercent },
    customers: { title: 'Clientes', icon: Users },
    orders: { title: 'Pedidos antigos', icon: ReceiptText },
};

/** Etapa do servidor → escolha da tela (para marcar o que já passou). */
const STAGE_TYPE: Record<string, ImportType> = {
    settings: 'settings',
    categories: 'menu',
    products: 'menu',
    globals: 'menu',
    coupons: 'coupons',
    customers: 'customers',
    customers_table: 'customers',
    orders: 'orders',
    stats: 'orders',
};

const SETTING_BADGE: Record<SettingStatus, { label: string; variant: 'brand' | 'success' | 'secondary' | 'warning' }> = {
    import: { label: 'Vai entrar', variant: 'brand' },
    imported: { label: 'Importado', variant: 'success' },
    kept: { label: 'Fica como está', variant: 'secondary' },
    invalid: { label: 'Não dá para importar', variant: 'warning' },
};

/** Quantas linhas de aviso aparecem antes do "Ver todos". */
const NOTES_PREVIEW = 6;

function errorText(e: unknown): string {
    const err = e as { status?: number; message?: string; errors?: Record<string, string | string[]> };
    const first = err?.errors ? Object.values(err.errors)[0] : undefined;
    if (first) return Array.isArray(first) ? (first[0] ?? '') : first;
    if (err?.status === undefined) return 'Sem conexão com o site. Confira a internet e tente de novo.';
    return err.message || 'Algo deu errado. Tente de novo.';
}

/** O que dá para dizer de cada escolha, com os números do 2.x. */
function describe(type: ImportType, s: Summary, settings: SettingRow[]): { text: string; empty: boolean } {
    switch (type) {
        case 'settings': {
            const n = settings.filter((r) => r.status === 'import').length;
            if (n === 0) {
                return {
                    text: settings.length > 0 ? 'Nada novo: o que havia no 2.x já está configurado no 3.0.' : 'Nenhuma configuração encontrada.',
                    empty: true,
                };
            }
            return {
                text: `${plural(n, 'configuração entra', 'configurações entram')}: nome, contato, endereço, horários, taxas de entrega, Pix e cores. O que você já mudou no 3.0 fica como está.`,
                empty: false,
            };
        }
        case 'menu': {
            if (s.products + s.categories + s.global_groups === 0) return { text: 'Nenhum produto encontrado.', empty: true };
            const groups = s.groups + s.global_groups;
            const extras =
                groups > 0 ? ` e ${plural(groups, 'grupo de adicionais', 'grupos de adicionais')} (${plural(s.options, 'opção', 'opções')})` : '';
            return {
                text: `${plural(s.products, 'produto', 'produtos')} em ${plural(s.categories, 'categoria', 'categorias')}, com as fotos${extras}.`,
                empty: false,
            };
        }
        case 'coupons':
            if (s.coupons === 0) return { text: 'Nenhum cupom encontrado.', empty: true };
            return { text: `${plural(s.coupons, 'cupom', 'cupons')}, com o limite de uso que ainda resta de cada um.`, empty: false };
        case 'customers':
            if (s.customers === 0) return { text: 'Nenhum cliente encontrado.', empty: true };
            return { text: `${plural(s.customers, 'cliente', 'clientes')} com nome, telefone e endereço. Ninguém recebe mensagem.`, empty: false };
        case 'orders': {
            if (s.orders === 0) return { text: 'Nenhum pedido encontrado.', empty: true };
            const recent = Math.min(s.orders_open_recent ?? 0, s.orders_open, s.orders);
            const closed = s.orders - recent;
            const stale = s.orders_open - recent;
            let text =
                closed > 0
                    ? `${plural(closed, 'pedido entra', 'pedidos entram')} como histórico fechado: não vão para a fila, não tocam, não imprimem e não mandam WhatsApp.`
                    : '';
            if (recent > 0) {
                text += `${text ? ' ' : ''}${
                    recent === 1
                        ? 'Um pedido das últimas 24 h ainda estava em andamento: entra aberto, na mesma etapa, para você terminar de atender (sem tocar nem imprimir de novo).'
                        : `${number(recent)} pedidos das últimas 24 h ainda estavam em andamento: entram abertos, na mesma etapa, para você terminar de atender (sem tocar nem imprimir de novo).`
                }`;
            }
            if (stale > 0) {
                text += ` ${stale === 1 ? 'Um ficou aberto no 2.x há mais de 24 h e entra como finalizado.' : `${number(stale)} ficaram abertos no 2.x há mais de 24 h e entram como finalizados.`}`;
            }
            if (s.orders_drafts > 0) text += ' Carrinhos que não viraram pedido ficam de fora.';
            return { text, empty: false };
        }
    }
}

function defaultTypes(summary: Summary | null, settings: SettingRow[], skip: ImportType[] = []): ImportType[] {
    if (!summary) return [];
    const usable = TYPE_ORDER.filter((t) => !describe(t, summary, settings).empty);
    const fresh = usable.filter((t) => !skip.includes(t));
    // Primeira vez: tudo menos os pedidos (opcionais). "Importar mais": o que ficou de fora.
    if (skip.length === 0) return fresh.filter((t) => t !== 'orders');
    return fresh;
}

function whenText(iso: string | null): string {
    if (!iso) return '';
    return `${longDate(iso)}, às ${time(iso)}`;
}

/** ['a', 'b', 'c'] → "a, b e c" */
function joinList(items: string[]): string {
    return items.length <= 1 ? (items[0] ?? '') : `${items.slice(0, -1).join(', ')} e ${items[items.length - 1]}`;
}

// ─── Peças ──────────────────────────────────────────────────────────────────

function Hero({ badge, title, children, index = 0 }: { badge: ReactNode; title: ReactNode; children?: ReactNode; index?: number }) {
    return (
        <header className="animate-fade-up stagger rounded-2xl border border-border bg-card p-6 sm:p-8" style={{ '--i': index } as CSSProperties}>
            {badge}
            <h1 className="mt-4 text-2xl font-semibold tracking-tight text-foreground sm:text-[1.85rem] sm:leading-tight">{title}</h1>
            {children}
        </header>
    );
}

function Card({
    title,
    description,
    children,
    index,
    className,
}: {
    title: ReactNode;
    description?: ReactNode;
    children: ReactNode;
    index: number;
    className?: string;
}) {
    return (
        <section
            className={cn('animate-fade-up stagger overflow-hidden rounded-2xl border border-border bg-card', className)}
            style={{ '--i': index } as CSSProperties}
        >
            <header className="px-5 pt-5 pb-3 sm:px-6">
                <h2 className="text-[0.95rem] font-semibold tracking-tight text-foreground">{title}</h2>
                {description && <p className="mt-0.5 text-[0.8rem] leading-relaxed text-muted-foreground">{description}</p>}
            </header>
            {children}
        </section>
    );
}

function Stats({ summary }: { summary: Summary }) {
    const items: [string, number][] = [
        ['Produtos', summary.products],
        ['Categorias', summary.categories],
        ['Adicionais', summary.groups + summary.global_groups],
        ['Cupons', summary.coupons],
        ['Clientes', summary.customers],
        ['Pedidos', summary.orders],
    ];
    return (
        <dl className="mt-6 grid grid-cols-3 gap-px overflow-hidden rounded-xl border border-border bg-border sm:grid-cols-6">
            {items.map(([label, n]) => (
                <div key={label} className="bg-card px-3 py-3 sm:px-4">
                    <dt className="text-xs text-muted-foreground">{label}</dt>
                    <dd className="tabular mt-0.5 text-lg font-semibold text-foreground">{number(n)}</dd>
                </div>
            ))}
        </dl>
    );
}

function ProgressBar({ percent, label }: { percent: number; label: string }) {
    return (
        <div
            className="mt-2 h-2 overflow-hidden rounded-full bg-muted"
            role="progressbar"
            aria-valuenow={percent}
            aria-valuemin={0}
            aria-valuemax={100}
            aria-label={label}
        >
            <div className="h-full rounded-full bg-foreground transition-[width] duration-700" style={{ width: `${percent}%` }} />
        </div>
    );
}

/** Escolha do que importar (+ botão). */
function TypePicker({
    summary,
    settings,
    selected,
    onChange,
    onStart,
    busy,
    index,
    again,
}: {
    summary: Summary;
    settings: SettingRow[];
    selected: ImportType[];
    onChange: (next: ImportType[]) => void;
    onStart: () => void;
    busy: boolean;
    index: number;
    again: boolean;
}) {
    const ordersOn = selected.includes('orders');

    function toggle(type: ImportType, on: boolean) {
        const next = on ? [...selected, type] : selected.filter((t) => t !== type);
        onChange(TYPE_ORDER.filter((t) => next.includes(t)));
    }

    const count = TYPE_ORDER.filter((t) => selected.includes(t) || (t === 'customers' && ordersOn)).length;

    return (
        <Card
            index={index}
            title={again ? 'Importar mais' : 'O que importar'}
            description={
                again
                    ? 'Rodar de novo não duplica nada: o que já entrou é reconhecido e fica como está.'
                    : 'É uma cópia: nada do 2.x é apagado. O que já existe no 3.0 com o mesmo nome ou código é aproveitado, sem duplicar.'
            }
        >
            <ul className="divide-y divide-border border-t border-border">
                {TYPE_ORDER.map((type) => {
                    const info = TYPE_INFO[type];
                    const Icon = info.icon;
                    const { text, empty } = describe(type, summary, settings);
                    const forced = type === 'customers' && ordersOn && !empty;
                    const on = !empty && (selected.includes(type) || forced);
                    return (
                        <li key={type} className={cn('flex items-start gap-3 px-5 py-4 sm:gap-4 sm:px-6', empty && 'opacity-60')}>
                            <span className="hidden size-9 shrink-0 items-center justify-center rounded-xl bg-muted text-foreground sm:flex">
                                <Icon className="size-4.5" />
                            </span>
                            <div className="min-w-0 flex-1">
                                <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-foreground">
                                    {info.title}
                                    {type === 'orders' && !empty && <Badge variant="secondary">Opcional</Badge>}
                                </p>
                                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">{text}</p>
                                {forced && <p className="mt-1 text-xs font-medium text-foreground">Vêm junto com os pedidos antigos.</p>}
                            </div>
                            <Switch
                                className="mt-0.5"
                                checked={on}
                                disabled={empty || forced || busy}
                                onCheckedChange={(v: boolean) => toggle(type, v)}
                                aria-label={`Importar: ${info.title}`}
                            />
                        </li>
                    );
                })}
            </ul>
            <footer className="flex flex-col gap-3 border-t border-border bg-muted/40 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                <p className="text-xs leading-relaxed text-muted-foreground">
                    {count === 0
                        ? 'Ligue pelo menos uma opção.'
                        : 'Leva alguns minutos. Dá para sair desta tela: a importação continua sozinha. E dá para desfazer depois.'}
                </p>
                <Button variant="brand" size="lg" className="w-full sm:w-auto" disabled={count === 0 || busy} onClick={onStart}>
                    {busy ? <LoaderCircle className="animate-spin" /> : <ArchiveRestore />}
                    {busy ? 'Começando…' : 'Importar agora'}
                </Button>
            </footer>
        </Card>
    );
}

function SettingsPreview({ settings, index }: { settings: SettingRow[]; index: number }) {
    return (
        <Card
            index={index}
            title="Configurações encontradas"
            description="Com “Configurações da loja” ligado, entra o que está marcado como “Vai entrar”. O que você já mudou no 3.0 não é trocado."
        >
            <ul className="divide-y divide-border border-t border-border">
                {settings.map((row) => {
                    const badge = SETTING_BADGE[row.status];
                    return (
                        <li key={row.key} className="flex flex-col gap-2 px-5 py-3.5 sm:flex-row sm:items-center sm:gap-4 sm:px-6">
                            <div className="min-w-0 flex-1">
                                <p className="text-sm font-medium text-foreground">{row.label}</p>
                                {row.value && (
                                    <p className="mt-0.5 line-clamp-2 text-xs leading-relaxed break-words text-muted-foreground" title={row.value}>
                                        {row.value}
                                    </p>
                                )}
                                {row.reason && <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground italic">{row.reason}</p>}
                            </div>
                            <Badge variant={badge.variant}>{badge.label}</Badge>
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}

function UnmappedList({ items, index }: { items: Unmapped[]; index: number }) {
    return (
        <Card index={index} title="Sem equivalente no 3.0" description="Estas configurações do 2.x não são copiadas. O motivo de cada uma:">
            <ul className="divide-y divide-border border-t border-border">
                {items.map((item) => (
                    <li key={item.label} className="flex flex-col gap-0.5 px-5 py-3 sm:flex-row sm:gap-4 sm:px-6">
                        <p className="shrink-0 text-sm font-medium text-foreground sm:w-56">{item.label}</p>
                        <p className="min-w-0 flex-1 text-sm leading-relaxed text-muted-foreground">{item.reason}</p>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function Cell({ n, label, warn }: { n: number; label: string; warn?: boolean }) {
    return (
        <div className="flex flex-col sm:items-end">
            <span
                className={cn('tabular text-sm font-semibold', n === 0 ? 'text-muted-foreground/60' : warn ? 'text-warning-text' : 'text-foreground')}
            >
                {number(n)}
            </span>
            <span className="text-[0.7rem] text-muted-foreground sm:hidden">{label}</span>
        </div>
    );
}

function Counts({ rows, index }: { rows: CountRow[]; index: number }) {
    return (
        <Card
            index={index}
            title="O que entrou"
            description="“Já existiam” são os que estavam no 3.0 com o mesmo nome ou código: foram aproveitados, sem mudar nada neles."
        >
            <div className="hidden grid-cols-[minmax(0,1fr)_repeat(3,7.5rem)] gap-4 border-t border-border px-6 py-2.5 text-xs font-medium text-muted-foreground sm:grid">
                <span>O quê</span>
                <span className="text-right">Importados</span>
                <span className="text-right">Já existiam</span>
                <span className="text-right">Ficaram de fora</span>
            </div>
            <ul className="divide-y divide-border border-t border-border">
                {rows.map((row) => (
                    <li
                        key={row.kind}
                        className="grid grid-cols-3 gap-x-3 gap-y-2 px-5 py-3.5 sm:grid-cols-[minmax(0,1fr)_repeat(3,7.5rem)] sm:items-center sm:gap-4 sm:px-6"
                    >
                        <p className="col-span-3 text-sm font-semibold text-foreground sm:col-span-1">{row.label}</p>
                        <Cell n={row.created} label="Importados" />
                        <Cell n={row.linked} label="Já existiam" />
                        <Cell n={row.skipped} label="Ficaram de fora" warn />
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function Notes({
    title,
    description,
    notes,
    total,
    index,
    tone,
}: {
    title: string;
    description: string;
    notes: Note[];
    total: number;
    index: number;
    tone: 'warning' | 'secondary';
}) {
    const [all, setAll] = useState(false);
    if (total === 0) return null;
    const shown = all ? notes : notes.slice(0, NOTES_PREVIEW);
    return (
        <Card
            index={index}
            title={
                <span className="flex items-center gap-2">
                    {title} <Badge variant={tone}>{number(total)}</Badge>
                </span>
            }
            description={description}
        >
            <ul className="divide-y divide-border border-t border-border">
                {shown.map((note) => (
                    <li key={note.id} className="flex flex-col gap-0.5 px-5 py-3 sm:flex-row sm:gap-4 sm:px-6">
                        <span className="shrink-0 text-xs font-medium text-muted-foreground sm:w-40 sm:pt-0.5">{note.label}</span>
                        <p className="min-w-0 flex-1 text-sm leading-relaxed break-words text-foreground">{note.text}</p>
                    </li>
                ))}
            </ul>
            {(notes.length > NOTES_PREVIEW || total > notes.length) && (
                <footer className="flex flex-wrap items-center justify-between gap-2 border-t border-border px-5 py-3 sm:px-6">
                    {notes.length > NOTES_PREVIEW ? (
                        <Button type="button" variant="ghost" size="sm" onClick={() => setAll(!all)}>
                            {all ? 'Mostrar menos' : `Ver todos (${number(notes.length)})`}
                        </Button>
                    ) : (
                        <span />
                    )}
                    {total > notes.length && (
                        <p className="text-xs text-muted-foreground">
                            Mostrando {number(notes.length)} de {number(total)}.
                        </p>
                    )}
                </footer>
            )}
        </Card>
    );
}

function LicenseCard({ license, index }: { license: License; index: number }) {
    return (
        <section className="animate-fade-up stagger rounded-2xl border border-border bg-card p-5 sm:p-6" style={{ '--i': index } as CSSProperties}>
            <div className="flex items-start gap-4">
                <span className="hidden size-10 shrink-0 items-center justify-center rounded-xl bg-muted text-foreground sm:flex">
                    <KeyRound className="size-5" />
                </span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="text-[1.05rem] font-semibold tracking-tight text-foreground">Sua licença do 2.x</h2>
                        {license.pro_active && <Badge variant="success">PRO ativo</Badge>}
                    </div>
                    <p className="mt-1 text-sm leading-relaxed text-muted-foreground">
                        {license.pro_active
                            ? 'Os recursos pagos do 2.x agora ficam no DROPE Delivery PRO, que já está ativo neste site e usa a mesma licença.'
                            : 'Os recursos pagos do 2.x agora ficam no DROPE Delivery PRO, que usa a mesma licença.'}
                    </p>
                    {(license.key_hint || license.email_hint) && (
                        <dl className="mt-3 grid gap-3 rounded-xl bg-muted/50 px-4 py-3 text-sm sm:grid-cols-2">
                            {license.key_hint && (
                                <div className="min-w-0">
                                    <dt className="text-xs text-muted-foreground">Chave</dt>
                                    <dd className="mt-0.5 truncate font-mono text-foreground">{license.key_hint}</dd>
                                </div>
                            )}
                            {license.email_hint && (
                                <div className="min-w-0">
                                    <dt className="text-xs text-muted-foreground">E-mail</dt>
                                    <dd className="mt-0.5 truncate text-foreground">{license.email_hint}</dd>
                                </div>
                            )}
                        </dl>
                    )}
                    {!license.pro_active && license.url && (
                        <Button
                            variant="outline"
                            className="mt-4 w-full sm:w-auto"
                            nativeButton={false}
                            render={license.pro_installed ? <a href={license.url} /> : <a href={license.url} target="_blank" rel="noreferrer" />}
                        >
                            {license.pro_installed ? 'Ativar o PRO' : 'Baixar o PRO'} <ExternalLink />
                        </Button>
                    )}
                </div>
            </div>
        </section>
    );
}

// ─── Tela ───────────────────────────────────────────────────────────────────

export default function ImportPage() {
    const props = usePage<Props>().props;
    const { found, summary, settings, unmapped, license } = props;

    const [live, setLive] = useState<Live>({ run: props.run, result: props.result, can_undo: props.can_undo });
    const [busy, setBusy] = useState(false);
    const [offline, setOffline] = useState(false);
    const [confirmUndo, setConfirmUndo] = useState(false);
    const [again, setAgain] = useState(false);
    const [selected, setSelected] = useState<ImportType[]>(() => defaultTypes(summary, settings));

    // Quando o Inertia recarrega a página, as props novas mandam.
    useEffect(() => {
        setLive({ run: props.run, result: props.result, can_undo: props.can_undo });
    }, [props.run, props.result, props.can_undo]);

    const run = live.run;
    const running = run?.status === 'running';
    const runKey = run ? `${run.id}:${run.mode}` : '';

    // Enquanto roda, a tela empurra os lotes (cada chamada trabalha ~6 s no servidor).
    const mounted = useRef(true);
    useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
        };
    }, []);

    useEffect(() => {
        if (!running) return;
        let alive = true;
        let timer: number | undefined;
        let fails = 0;

        const tick = async () => {
            try {
                const next = await panelJson<Live>('POST', '/dashboard/importar/continuar');
                if (!alive) return;
                fails = 0;
                setOffline(false);
                setLive(next);
                if (next.run?.status === 'running') {
                    timer = window.setTimeout(tick, 400);
                    return;
                }
                if (next.run?.status === 'failed')
                    toast.error(next.run.mode === 'undo' ? 'O desfazer parou no meio. Veja o motivo.' : 'A importação parou no meio. Veja o motivo.');
                else if (next.run?.mode === 'undo') toast.success('Importação desfeita.');
                else toast.success('Importação concluída!');
                router.reload({ only: ['found', 'summary', 'settings', 'unmapped', 'license', 'run', 'result', 'can_undo'] });
            } catch (e) {
                if (!alive) return;
                const status = (e as { status?: number }).status;
                if (status === 403) {
                    toast.error(errorText(e));
                    return;
                }
                fails += 1;
                setOffline(true);
                timer = window.setTimeout(tick, Math.min(15000, 2000 * fails));
            }
        };
        tick();
        return () => {
            alive = false;
            window.clearTimeout(timer);
        };
    }, [running, runKey]);

    async function send(url: string, data?: Record<string, unknown>, after?: () => void) {
        setBusy(true);
        try {
            const next = await panelJson<Live>('POST', url, data);
            if (!mounted.current) return;
            setLive(next);
            after?.();
            window.scrollTo({ top: 0, behavior: 'instant' as ScrollBehavior });
        } catch (e) {
            toast.error(errorText(e));
        } finally {
            if (mounted.current) setBusy(false);
        }
    }

    const start = () => send('/dashboard/importar', { types: selected }, () => setAgain(false));
    const resume = () => send('/dashboard/importar/tentar-de-novo');
    const undo = () => send('/dashboard/importar/desfazer', undefined, () => setConfirmUndo(false));

    function openAgain() {
        setSelected(defaultTypes(summary, settings, run?.mode === 'import' ? run.types : []));
        setAgain(true);
    }

    const view: 'pick' | 'progress' | 'failed' | 'done' | 'undone' = !run
        ? 'pick'
        : run.status === 'running'
          ? 'progress'
          : run.status === 'failed'
            ? 'failed'
            : run.mode === 'undo'
              ? 'undone'
              : 'done';

    // O que tinha dado para importar e ficou de fora da última importação.
    const leftOut = run && summary ? TYPE_ORDER.filter((t) => !run.types.includes(t) && !describe(t, summary, settings).empty) : [];

    let i = 0;
    const next = () => ++i;

    const picker =
        found && summary ? (
            <>
                <TypePicker
                    summary={summary}
                    settings={settings}
                    selected={selected}
                    onChange={setSelected}
                    onStart={start}
                    busy={busy}
                    index={next()}
                    again={view === 'done'}
                />
                {settings.length > 0 && <SettingsPreview settings={settings} index={next()} />}
                {unmapped.length > 0 && <UnmappedList items={unmapped} index={next()} />}
            </>
        ) : null;

    const results =
        live.result.counts.length > 0 || live.result.problems_total > 0 ? (
            <>
                {live.result.counts.length > 0 && <Counts rows={live.result.counts} index={next()} />}
                <Notes
                    title="O que não deu para importar"
                    description="Ficou de fora, com o motivo. Dá para cadastrar à mão no painel."
                    notes={live.result.problems}
                    total={live.result.problems_total}
                    index={next()}
                    tone="warning"
                />
                <Notes
                    title="Entrou com ressalva"
                    description="Foi importado, mas vale conferir."
                    notes={live.result.warnings}
                    total={live.result.warnings_total}
                    index={next()}
                    tone="secondary"
                />
            </>
        ) : null;

    return (
        <OwnerLayout title="Importar do 2.x">
            <div className="mx-auto grid max-w-4xl grid-cols-1 gap-5">
                {view === 'pick' &&
                    (found && summary ? (
                        <>
                            <Hero
                                badge={
                                    <Badge variant="brand" className="h-7 px-3">
                                        <ArchiveRestore /> DROPE Delivery 2.x
                                    </Badge>
                                }
                                title="Traga seus dados do DROPE Delivery 2.x"
                            >
                                <p className="mt-2 max-w-2xl text-sm leading-relaxed text-muted-foreground">
                                    Encontramos o cardápio, os clientes e as configurações da versão antiga. Escolha o que trazer para o 3.0: nada do
                                    2.x é apagado e dá para desfazer depois.
                                </p>
                                <Stats summary={summary} />
                            </Hero>
                            {picker}
                        </>
                    ) : (
                        <section className="animate-fade-up rounded-2xl border border-border bg-card">
                            <EmptyState
                                icon={ArchiveRestore}
                                title="Nenhum dado do DROPE Delivery 2.x neste site"
                                description="Quando o 3.0 é instalado num site que usava o 2.x, o cardápio, os clientes e as configurações aparecem aqui para importar."
                                action={
                                    <Button variant="outline" nativeButton={false} render={<Link href="/dashboard" />}>
                                        Ir para o Início <ArrowRight />
                                    </Button>
                                }
                            />
                        </section>
                    ))}

                {view === 'progress' && run && (
                    <Hero
                        badge={
                            <Badge variant="brand" className="h-7 px-3">
                                <LoaderCircle className="animate-spin" /> Em andamento
                            </Badge>
                        }
                        title={run.mode === 'undo' ? 'Desfazendo a importação' : 'Importando os dados do 2.x'}
                    >
                        <p className="mt-2 max-w-2xl text-sm leading-relaxed text-muted-foreground">
                            Pode sair desta tela: o trabalho continua sozinho, e o aviso no topo do painel traz você de volta.
                        </p>
                        <div className="mt-6 max-w-xl" aria-live="polite">
                            <div className="flex items-center justify-between gap-3 text-xs font-medium text-muted-foreground">
                                <span className="truncate">{run.stage_label ? `Agora: ${run.stage_label}` : 'Preparando…'}</span>
                                <span className="tabular">{run.percent}%</span>
                            </div>
                            <ProgressBar percent={run.percent} label={run.mode === 'undo' ? 'Andamento do desfazer' : 'Andamento da importação'} />
                        </div>
                        {run.mode === 'import' && (
                            <ol className="mt-5 flex flex-wrap gap-2">
                                {TYPE_ORDER.filter((t) => run.types.includes(t)).map((type) => {
                                    const current = STAGE_TYPE[run.stage];
                                    const pos = current ? TYPE_ORDER.indexOf(current) : -1;
                                    const done = pos > TYPE_ORDER.indexOf(type);
                                    const now = current === type;
                                    return (
                                        <li
                                            key={type}
                                            className={cn(
                                                'inline-flex h-7 items-center gap-1.5 rounded-full border px-3 text-xs font-medium',
                                                done && 'border-transparent bg-success-soft text-success-text',
                                                now && 'border-foreground/25 text-foreground',
                                                !done && !now && 'border-border text-muted-foreground',
                                            )}
                                        >
                                            {done ? (
                                                <Check className="size-3.5" strokeWidth={3} />
                                            ) : now ? (
                                                <LoaderCircle className="size-3.5 animate-spin" />
                                            ) : null}
                                            {TYPE_INFO[type].title}
                                        </li>
                                    );
                                })}
                            </ol>
                        )}
                        {offline && (
                            <p className="mt-4 flex items-center gap-1.5 text-xs font-medium text-warning-text">
                                <WifiOff className="size-3.5" /> Sem conexão com o site. Tentando de novo…
                            </p>
                        )}
                    </Hero>
                )}

                {view === 'failed' && run && (
                    <>
                        <Hero
                            badge={
                                <Badge variant="danger" className="h-7 px-3">
                                    <CircleAlert /> Parou no meio
                                </Badge>
                            }
                            title={run.mode === 'undo' ? 'O desfazer parou no meio' : 'A importação parou no meio'}
                        >
                            <p className="mt-2 max-w-2xl text-sm leading-relaxed text-foreground">{run.error || 'Algo deu errado.'}</p>
                            <p className="mt-1 max-w-2xl text-sm leading-relaxed text-muted-foreground">
                                Nada se perdeu: o que já foi feito fica, e tentar de novo continua de onde parou.
                            </p>
                            <div className="mt-6 flex flex-col gap-2 sm:flex-row sm:items-center">
                                <Button variant="brand" size="lg" disabled={busy} onClick={resume}>
                                    {busy ? <LoaderCircle className="animate-spin" /> : <RotateCcw />} Tentar de novo
                                </Button>
                                {run.mode === 'import' && live.can_undo && (
                                    <Button variant="ghost" size="lg" disabled={busy} onClick={() => setConfirmUndo(true)}>
                                        <Undo2 /> Desfazer o que já entrou
                                    </Button>
                                )}
                            </div>
                        </Hero>
                        {results}
                    </>
                )}

                {view === 'done' && run && (
                    <>
                        <Hero
                            badge={
                                <Badge variant="success" className="h-7 px-3">
                                    <CircleCheck /> Importação concluída
                                </Badge>
                            }
                            title="Seus dados do 2.x estão no 3.0"
                        >
                            <p className="mt-2 max-w-2xl text-sm leading-relaxed text-muted-foreground">
                                {run.finished_at ? `Terminou em ${whenText(run.finished_at)}. ` : ''}Confira o cardápio, os preços e os cupons antes
                                de divulgar a loja.
                            </p>
                            <div className="mt-6 flex flex-col gap-2 sm:flex-row sm:items-center">
                                <Button variant="default" size="lg" nativeButton={false} render={<Link href="/dashboard/products" />}>
                                    Ver o cardápio <ArrowRight />
                                </Button>
                                <Button variant="ghost" size="lg" nativeButton={false} render={<Link href="/dashboard" />}>
                                    Ir para o Início
                                </Button>
                            </div>
                        </Hero>
                        {results}
                        {again ? (
                            picker
                        ) : (
                            <section
                                className="animate-fade-up stagger flex flex-col gap-4 rounded-2xl bg-muted/60 p-5 sm:flex-row sm:items-center sm:p-6"
                                style={{ '--i': next() } as CSSProperties}
                            >
                                <div className="min-w-0 flex-1">
                                    <p className="text-sm font-semibold text-foreground">Quer mudar alguma coisa?</p>
                                    <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                                        {leftOut.length > 0
                                            ? `Dá para importar o que ficou de fora (${joinList(leftOut.map((t) => TYPE_INFO[t].title.toLowerCase()))}) ou desfazer tudo: só o que veio do 2.x é apagado.`
                                            : 'Rodar de novo não duplica nada. E dá para desfazer tudo: só o que veio do 2.x é apagado.'}
                                    </p>
                                </div>
                                <div className="flex flex-col gap-2 sm:flex-row">
                                    {found && summary && (
                                        <Button variant="outline" onClick={openAgain}>
                                            <ArchiveRestore /> Importar mais
                                        </Button>
                                    )}
                                    {live.can_undo && (
                                        <Button variant="destructive" onClick={() => setConfirmUndo(true)}>
                                            <Undo2 /> Desfazer importação
                                        </Button>
                                    )}
                                </div>
                            </section>
                        )}
                    </>
                )}

                {view === 'undone' && run && (
                    <>
                        <Hero
                            badge={
                                <Badge variant="secondary" className="h-7 px-3">
                                    <Undo2 /> Importação desfeita
                                </Badge>
                            }
                            title="A importação foi desfeita"
                        >
                            <p className="mt-2 max-w-2xl text-sm leading-relaxed text-muted-foreground">
                                Apagamos o que tinha vindo do 2.x{run.finished_at ? ` (${whenText(run.finished_at)})` : ''}. Os dados do 2.x continuam
                                guardados: dá para importar de novo quando quiser.
                            </p>
                            {run.kept.length > 0 && (
                                <div className="mt-5 rounded-xl bg-muted/60 p-4">
                                    <p className="text-sm font-semibold text-foreground">O que ficou, e por quê</p>
                                    <ul className="mt-2 grid gap-1.5 text-sm leading-relaxed text-muted-foreground">
                                        {run.kept.map((note, k) => (
                                            <li key={k} className="break-words">
                                                {note}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </Hero>
                        {found && summary ? (
                            picker
                        ) : (
                            <p className="px-1 text-sm text-muted-foreground">Não há mais dados do DROPE Delivery 2.x neste site para importar.</p>
                        )}
                    </>
                )}

                {license && <LicenseCard license={license} index={next()} />}
            </div>

            <Dialog open={confirmUndo} onOpenChange={(open) => !busy && setConfirmUndo(open)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Desfazer a importação?</DialogTitle>
                        <DialogDescription>
                            Apagamos só o que veio do 2.x: cardápio, cupons, clientes, pedidos antigos e zonas de entrega. O que já existia no 3.0
                            fica. As configurações voltam a ser como eram, menos as que você mudou depois, e clientes com pedidos feitos no 3.0
                            continuam cadastrados. Os dados do 2.x seguem guardados.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose render={<Button type="button" variant="outline" disabled={busy} />}>Cancelar</DialogClose>
                        <Button type="button" variant="destructive" disabled={busy} onClick={undo}>
                            {busy ? <LoaderCircle className="animate-spin" /> : <Undo2 />}
                            {busy ? 'Desfazendo…' : 'Desfazer importação'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </OwnerLayout>
    );
}
