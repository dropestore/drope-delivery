/**
 * Peças compartilhadas do gestor de pedidos (quadro, lista e detalhes):
 * rótulos, ícones, urgência por tempo de espera e o cálculo do "próximo status".
 */
import { toast } from '@/components/ui/toast-notification';
import { usePage } from '@inertiajs/react';
import { copyText } from '@/lib/clipboard';
import { useEffect, useState, type CSSProperties, type ElementType } from 'react';
import {
    Banknote,
    Bike,
    CalendarClock,
    Check,
    Clock,
    CreditCard,
    Link2,
    Plug,
    QrCode,
    ShoppingBag,
    Sparkles,
    UtensilsCrossed,
    Wallet,
} from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { toneChip, type Tone } from '@/components/panel';
import { Slot } from '@/app/slots';
import { duration, time, timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';

// ── Urgência (tempo desde que o pedido foi feito) ────────────────────────────

/** A partir de quantos minutos o pedido fica amarelo (atenção). */
export const URGENCY_WARNING_MINUTES = 15;
/** A partir de quantos minutos o pedido fica vermelho (atrasado). */
export const URGENCY_DANGER_MINUTES = 30;
/** Intervalo de atualização do relógio dos cartões. */
export const ELAPSED_TICK_MS = 30_000;

export type Urgency = 'calm' | 'warning' | 'danger';

/** Relógio que atualiza sozinho (um só por tela — passe `now` para os cartões). */
export function useNow(interval = ELAPSED_TICK_MS): number {
    const [now, setNow] = useState(() => Date.now());
    useEffect(() => {
        const id = setInterval(() => setNow(Date.now()), interval);
        return () => clearInterval(id);
    }, [interval]);
    return now;
}

export function minutesSince(iso: string, now: number): number {
    const t = new Date(iso).getTime();
    if (Number.isNaN(t)) return 0;
    return Math.max(0, Math.floor((now - t) / 60_000));
}

export function urgencyFor(minutes: number): Urgency {
    if (minutes >= URGENCY_DANGER_MINUTES) return 'danger';
    if (minutes >= URGENCY_WARNING_MINUTES) return 'warning';
    return 'calm';
}

/** "agora", "12 min", "1h 20min" e, depois de um dia, "há 2 dias". */
export function elapsedLabel(minutes: number, createdAt: string): string {
    if (minutes < 1) return 'agora';
    if (minutes < 60 * 24) return duration(minutes);
    return timeAgo(createdAt);
}

const URGENCY_CHIP: Record<Urgency, string> = {
    calm: 'bg-muted text-muted-foreground',
    warning: toneChip.warning,
    danger: cn(toneChip.danger, 'animate-urgent'),
};

const URGENCY_HINT: Record<Urgency, string> = {
    calm: 'Dentro do tempo',
    warning: `Atenção: mais de ${URGENCY_WARNING_MINUTES} min de espera`,
    danger: `Atrasado: mais de ${URGENCY_DANGER_MINUTES} min de espera`,
};

/**
 * Chip de tempo de espera. Pedidos finalizados/cancelados mostram só o horário
 * (não faz sentido contar espera).
 */
export function ElapsedChip({ createdAt, now, finished, className }: { createdAt: string; now: number; finished?: boolean; className?: string }) {
    if (finished) {
        return (
            <span className={cn('inline-flex h-6 items-center gap-1 rounded-full px-2 text-xs font-medium text-muted-foreground tabular', className)}>
                <Clock className="size-3.5" />
                {time(createdAt)}
            </span>
        );
    }
    const minutes = minutesSince(createdAt, now);
    const urgency = urgencyFor(minutes);
    return (
        <span
            title={`${URGENCY_HINT[urgency]} · feito às ${time(createdAt)}`}
            className={cn(
                'inline-flex h-6 items-center gap-1 rounded-full px-2 text-xs font-semibold whitespace-nowrap tabular',
                URGENCY_CHIP[urgency],
                className,
            )}
        >
            <Clock className="size-3.5" />
            {elapsedLabel(minutes, createdAt)}
        </span>
    );
}

// ── Tipo do pedido ───────────────────────────────────────────────────────────

export type OrderType = 'delivery' | 'pickup' | 'dine_in';

export const ORDER_TYPE_META: Record<OrderType, { label: string; hint: string; icon: ElementType; tone: Tone }> = {
    delivery: { label: 'Entrega', hint: 'Levamos até o cliente', icon: Bike, tone: 'info' },
    pickup: { label: 'Retirada', hint: 'Cliente busca na loja', icon: ShoppingBag, tone: 'brand' },
    dine_in: { label: 'Mesa', hint: 'Consome no local', icon: UtensilsCrossed, tone: 'violet' },
};

export function orderTypeMeta(type: string) {
    return ORDER_TYPE_META[type as OrderType] ?? { label: type, hint: '', icon: ShoppingBag, tone: 'neutral' as Tone };
}

export function OrderTypeChip({ type, tableNumber, className }: { type: string; tableNumber?: string | null; className?: string }) {
    const meta = orderTypeMeta(type);
    const Icon = meta.icon;
    return (
        <span
            className={cn(
                'inline-flex h-6 items-center gap-1 rounded-full px-2 text-xs font-semibold whitespace-nowrap',
                toneChip[meta.tone],
                className,
            )}
        >
            <Icon className="size-3.5" />
            {type === 'dine_in' && tableNumber ? `Mesa ${tableNumber}` : meta.label}
        </span>
    );
}

// ── Pagamento ────────────────────────────────────────────────────────────────

const PAYMENT_METHOD_LABEL: Record<string, string> = {
    pix: 'Pix',
    cash: 'Dinheiro',
    credit_card: 'Cartão de crédito',
    debit_card: 'Cartão de débito',
    card_on_delivery: 'Cartão na entrega',
    pix_on_delivery: 'Pix na entrega',
    store_credit: 'Crédito da loja',
};

/**
 * Nome da forma de pagamento. Use o que veio do servidor (payment_method_label:
 * tem o nome das formas de extensões, como as do WooCommerce); sem ele, o mapa
 * das formas do núcleo.
 */
export function paymentMethodLabel(method: string | null | undefined, serverLabel?: string | null): string {
    if (serverLabel) return serverLabel;
    if (!method) return 'Não informado';
    return PAYMENT_METHOD_LABEL[method] ?? method;
}

const PAYMENT_METHOD_SHORT: Record<string, string> = {
    credit_card: 'Crédito',
    debit_card: 'Débito',
};

/** Rótulo curto para cartões estreitos ("Crédito" em vez de "Cartão de crédito"); as outras formas usam o nome do servidor. */
export function paymentMethodShort(method: string, serverLabel?: string | null): string {
    return PAYMENT_METHOD_SHORT[method] ?? paymentMethodLabel(method, serverLabel);
}

/** Pago pela internet (Pix/cartão no site): desfazer pede confirmação. */
export function isOnlinePayment(method: string, source?: string | null): boolean {
    return source !== 'pos' && (method === 'pix' || method === 'credit_card' || method === 'debit_card');
}

export function paymentMethodIcon(method: string): ElementType {
    if (method === 'cash') return Banknote;
    if (method === 'pix' || method === 'pix_on_delivery') return QrCode;
    if (method.includes('card')) return CreditCard;
    return Wallet;
}

export function PaymentStatusBadge({ status, className }: { status: string; className?: string }) {
    if (status === 'paid') {
        return (
            <Badge variant="success" className={className}>
                <Check />
                Pago
            </Badge>
        );
    }
    if (status === 'failed') {
        return (
            <Badge variant="danger" className={className}>
                Falhou
            </Badge>
        );
    }
    if (status === 'pending') {
        return (
            <Badge variant="warning" className={className}>
                A receber
            </Badge>
        );
    }
    return (
        <Badge variant="secondary" className={className}>
            {status}
        </Badge>
    );
}

// ── Status ───────────────────────────────────────────────────────────────────

export interface StatusLike {
    id: number;
    name: string;
    color: string;
    is_terminal?: boolean;
    is_cancellation?: boolean;
    is_in_delivery?: boolean;
    is_default?: boolean;
    sort_order?: number;
    /** Para que tipo de pedido a etapa serve (calculado no servidor pelo nome/marca da etapa). */
    order_type_scope?: 'delivery' | 'pickup' | 'any';
}

/** Cor do status (vem do banco) com fallback neutro do tema. */
export function statusColor(color?: string | null): string {
    return color || 'var(--muted-foreground)';
}

/** Fundo suave + texto legível a partir da cor do status (funciona no claro e no escuro). */
export function statusTint(color?: string | null, bg = 14, fg = 72): CSSProperties {
    const c = statusColor(color);
    return {
        backgroundColor: `color-mix(in oklab, ${c} ${bg}%, transparent)`,
        color: `color-mix(in oklab, ${c} ${fg}%, var(--foreground))`,
    };
}

export function isFinished(status?: { is_terminal?: boolean; is_cancellation?: boolean } | null): boolean {
    return !!(status?.is_terminal || status?.is_cancellation);
}

/**
 * A etapa serve para este tipo de pedido? "Saiu para entrega" só vale para
 * entrega; "Aguardando retirada" só para retirada e mesa. Mesma regra do
 * servidor (OrderStatus::fitsOrderType), que também decide o WhatsApp.
 */
export function statusFitsOrderType(status: StatusLike, orderType: string): boolean {
    const scope = status.order_type_scope ?? (status.is_in_delivery ? 'delivery' : 'any');
    if (scope === 'delivery') return orderType === 'delivery';
    if (scope === 'pickup') return orderType !== 'delivery';
    return true;
}

/** Sair do status inicial ("Novo") é aceitar o pedido: o botão diz "Confirmar pedido". */
export function advanceLabelIsConfirm(current: StatusLike | null | undefined): boolean {
    return current?.is_default === true;
}

/**
 * Próximo passo natural do pedido: o primeiro status depois do atual (pela ordem
 * cadastrada), ignorando "cancelado", o status inicial e as etapas de outro tipo
 * de pedido (entrega pula "aguardando retirada"; retirada e mesa pulam "em
 * entrega"). Se nenhuma etapa servir, segue a ordem cadastrada.
 */
export function nextStatusFor<S extends StatusLike>(current: StatusLike | null | undefined, orderType: string, statuses: S[]): S | null {
    if (!current || isFinished(current)) return null;
    // Ordem do servidor: posição e, empatado, o id.
    const sorted = [...statuses].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || a.id - b.id);
    const index = sorted.findIndex((s) => s.id === current.id);
    const after = (index >= 0 ? sorted.slice(index + 1) : sorted).filter((s) => s.id !== current.id && !s.is_cancellation && !s.is_default);
    return after.find((s) => statusFitsOrderType(s, orderType)) ?? after[0] ?? null;
}

/**
 * As etapas da tela mais as que chegam nos pedidos e a tela ainda não conhece
 * (criada agora na tela Etapas, por outro painel ou pelo KDS), na ordem do
 * servidor (posição e id). Assim um pedido numa etapa nova nunca some do quadro.
 */
export function withOrderStatuses<S extends StatusLike>(statuses: S[], orders: { status?: StatusLike | null }[]): S[] {
    const known = new Set(statuses.map((s) => s.id));
    const extra: S[] = [];
    for (const o of orders) {
        if (o.status && !known.has(o.status.id)) {
            known.add(o.status.id);
            extra.push(o.status as S);
        }
    }
    if (extra.length === 0) return statuses;
    return [...statuses, ...extra].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || a.id - b.id);
}

/**
 * Etapa em que os pedidos novos entram: a inicial (marca "Inicial"); sem ela,
 * a primeira da lista. A mesma escolha do servidor (Statuses::default).
 */
export function entryStatus<S extends StatusLike>(statuses: S[]): S | null {
    return statuses.find((s) => s.is_default) ?? statuses[0] ?? null;
}

/**
 * Pedidos por etapa (colunas do quadro). Pedido numa etapa que nem o servidor
 * conhece (status null: etapa apagada no meio do caminho, cache velho) fica na
 * etapa de entrada (entryStatus): nunca some do quadro.
 */
export function groupByStatus<T extends { status?: StatusLike | null }>(
    orders: T[],
    statuses: StatusLike[],
    entryId: number | null,
): Record<number, T[]> {
    const map: Record<number, T[]> = {};
    statuses.forEach((s) => {
        map[s.id] = [];
    });
    orders.forEach((o) => {
        const id = o.status?.id;
        if (id && map[id] !== undefined) {
            map[id].push(o);
        } else if (entryId !== null && map[entryId] !== undefined) {
            map[entryId].push(o);
        }
    });
    return map;
}

/**
 * Etapa do botão "Avançar" de um pedido. Vale a resposta do servidor
 * (next_status_id, de Statuses::next: a mesma regra para o painel, o gestor e
 * a API). Sem ela (pedido que acabou de mudar de etapa na tela) ou quando a
 * etapa não está na lista, a mesma regra calculada aqui (nextStatusFor).
 */
export function nextStatusOf<S extends StatusLike>(
    order: { status?: StatusLike | null; order_type: string; next_status_id?: number | null },
    statuses: S[],
): S | null {
    if (order.next_status_id === null) return null;
    if (typeof order.next_status_id === 'number') {
        const found = statuses.find((s) => s.id === order.next_status_id);
        if (found) return found;
    }
    return nextStatusFor(order.status, order.order_type, statuses);
}

// ── Itens (resumo para cartões) ──────────────────────────────────────────────

export interface LineLike {
    product_name?: string | null;
    name?: string | null;
    quantity: number;
    product?: { name: string } | null;
}

export function itemsSummary(items: LineLike[] | undefined | null): { count: number; text: string } | null {
    if (!items || items.length === 0) return null;
    const count = items.reduce((sum, i) => sum + (Number(i.quantity) || 0), 0);
    const text = items.map((i) => `${Number(i.quantity) || 1}× ${i.product_name ?? i.name ?? i.product?.name ?? 'Item'}`).join(' · ');
    return { count, text };
}

// ── Cliente ──────────────────────────────────────────────────────────────────

/** "Cliente novo" no 1º pedido; "12º pedido" depois. Sem telefone, nada. */
export function CustomerOrderTag({ number, className }: { number?: number | null; className?: string }) {
    if (number == null || number < 1) return null;
    if (number === 1) {
        return (
            <span
                title="Primeiro pedido deste cliente na loja"
                className={cn(
                    'inline-flex h-5 items-center gap-1 rounded-full bg-brand-soft px-1.5 text-[11px] font-semibold text-brand-text',
                    className,
                )}
            >
                <Sparkles className="size-3 shrink-0" />
                Cliente novo
            </span>
        );
    }
    return (
        <span title={`Este é o ${number}º pedido deste cliente na loja`} className={cn('tabular', className)}>
            {number}º pedido
        </span>
    );
}

// ── Link de acompanhamento ───────────────────────────────────────────────────

/** Token de exemplo do link que o servidor manda (OrderController::TRACKING_PLACEHOLDER). */
const TRACKING_PLACEHOLDER = '00000000-0000-4000-8000-000000000000';

/**
 * Link de acompanhamento do pedido. A página manda o link da loja com um token
 * de exemplo (prop trackingUrl: página de acompanhamento escolhida nas
 * configurações, ou a loja com ?pedido=); aqui só troca pelo token do pedido.
 */
export function trackingLink(template: string | null | undefined, storeUrl: string | null | undefined, token: string): string {
    if (template && template.includes(TRACKING_PLACEHOLDER)) return template.replace(TRACKING_PLACEHOLDER, encodeURIComponent(token));
    try {
        const url = new URL(storeUrl || '/', window.location.origin);
        url.searchParams.set('pedido', token);
        return url.toString();
    } catch {
        return `${window.location.origin}/?pedido=${encodeURIComponent(token)}`;
    }
}

export function CopyTrackLink({ token, className }: { slug?: string; token: string; className?: string }) {
    const [copied, setCopied] = useState(false);
    const { trackingUrl, tenant } = usePage<{ trackingUrl?: string | null; tenant?: { store_url?: string | null } | null }>().props;
    const label = copied ? 'Link copiado!' : 'Copiar link de acompanhamento';
    return (
        <Tooltip>
            <TooltipTrigger
                render={
                    <button
                        type="button"
                        aria-label={label}
                        onPointerDown={(e) => e.stopPropagation()}
                        onClick={(e) => {
                            e.stopPropagation();
                            const url = trackingLink(trackingUrl, tenant?.store_url, token);
                            copyText(url).then(
                                () => {
                                    setCopied(true);
                                    setTimeout(() => setCopied(false), 1500);
                                    toast.success('Link de acompanhamento copiado. É só colar e enviar para o cliente.');
                                },
                                () => toast.error('Não foi possível copiar o link.'),
                            );
                        }}
                        className={cn(
                            'flex size-7 shrink-0 items-center justify-center rounded-lg transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring',
                            copied ? 'bg-success-soft text-success-text' : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                            className,
                        )}
                    />
                }
            >
                {copied ? <Check className="size-3.5" /> : <Link2 className="size-3.5" />}
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

// ── Origem MCP (ChatGPT, Claude) ─────────────────────────────────────────────

/** Assistente do outro lado da conexão MCP (o MCP é do PRO): "openai" = ChatGPT, "claude" = Claude. */
export type McpBrand = 'openai' | 'claude' | null;

/** Pedido lançado pelo lojista num assistente via MCP (Order::created_via_mcp). */
export type McpOrigin = { brand: McpBrand; label: string };

const MCP_CHIP: Record<string, string> = {
    openai: 'bg-success-soft text-success-text',
    claude: 'bg-brand-soft text-brand-text',
};

/** Etiqueta do pedido lançado pelo MCP, com o logo do assistente que lançou. */
export function McpOriginChip({ origin, className }: { origin: McpOrigin; className?: string }) {
    const title = origin.brand ? `Pedido lançado pelo ${origin.label}, via MCP` : 'Pedido lançado por uma integração MCP';
    return (
        <span
            title={title}
            className={cn(
                'inline-flex h-5 items-center gap-0.5 rounded-full px-1.5 text-[10px] font-semibold',
                (origin.brand && MCP_CHIP[origin.brand]) || 'border border-border text-muted-foreground',
                className,
            )}
        >
            {/* Logo do assistente: encaixe do PRO (orders.mcp-brand-icon); sem ele, ícone de tomada. */}
            <Slot name="orders.mcp-brand-icon" brand={origin.brand} className="size-3" fallback={<Plug className="size-3" aria-hidden />} />
            {origin.label}
        </span>
    );
}

// ── Pedido agendado ──────────────────────────────────────────────────────────

/** Campos do pedido agendado (App\Services\Order\SchedulingService). */
export interface ScheduledLike {
    /** Quando o cliente quer receber/retirar (ISO 8601). */
    scheduled_for?: string | null;
    /** Quando foi para a cozinha (KDS e impressão). Vazio = ainda esperando a hora. */
    released_at?: string | null;
}

const WEEKDAYS_SHORT = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];

/** Agendado e ainda fora da cozinha. */
export function isAwaitingRelease(order: ScheduledLike): boolean {
    return !!order.scheduled_for && !order.released_at;
}

/** Desde quando o pedido está na cozinha: liberação do agendado ou a criação. */
export function kitchenSince(order: ScheduledLike & { created_at: string }): string {
    return order.released_at ?? order.created_at;
}

/** "hoje às 19:30", "amanhã às 19:30" ou "sáb, 19/12 às 19:30". */
export function scheduledLabel(iso: string, now: number = Date.now()): string {
    const at = new Date(iso);
    const day = new Date(at);
    day.setHours(0, 0, 0, 0);
    const today = new Date(now);
    today.setHours(0, 0, 0, 0);
    const diff = Math.round((day.getTime() - today.getTime()) / 86_400_000);
    const hhmm = time(at);
    if (diff === 0) return `hoje às ${hhmm}`;
    if (diff === 1) return `amanhã às ${hhmm}`;
    const ddmm = at.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' });
    return `${WEEKDAYS_SHORT[at.getDay()]}, ${ddmm} às ${hhmm}`;
}

/** Etiqueta "Agendado para sáb, 19/12 às 19:30" (cartão, detalhes e PDV). */
export function ScheduledChip({
    scheduledFor,
    releasedAt,
    now,
    className,
}: {
    scheduledFor: string;
    releasedAt?: string | null;
    now?: number;
    className?: string;
}) {
    return (
        <span
            title={releasedAt ? 'Pedido agendado, já liberado para a cozinha' : 'Pedido agendado: vai para a cozinha perto do horário'}
            className={cn(
                'inline-flex h-6 max-w-full items-center gap-1 rounded-full px-2 text-xs font-semibold whitespace-nowrap',
                toneChip.violet,
                className,
            )}
        >
            <CalendarClock className="size-3.5 shrink-0" />
            <span className="truncate">Agendado para {scheduledLabel(scheduledFor, now)}</span>
        </span>
    );
}
