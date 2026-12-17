/**
 * Ficha rápida do cliente: gaveta lateral aberta pelo nome do cliente no pedido.
 * Mostra o essencial para atender (quanto pede, quanto gasta, o que mais pede,
 * endereços e últimos pedidos) e leva à ficha completa em /dashboard/customers/detail.
 */
import { useEffect, useState, type ElementType } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowUpRight, CalendarClock, MapPin, MessageCircle, Receipt, RefreshCw, ShoppingBag, Star, Wallet } from 'lucide-react';
import { StatusPill, toneChip, type Tone } from '@/components/panel';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { money, plural, shortDate, timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { orderTypeMeta, paymentMethodLabel } from './OrderShared';

interface CustomerSummary {
    phone: string;
    name: string;
    total_orders: number;
    cancelled_orders: number;
    paid_orders: number;
    total_spent: number;
    avg_ticket: number;
    first_order_at: string | null;
    last_order_at: string | null;
    avg_frequency_days: number | null;
    favourite_payment: string | null;
    /** Nome da forma preferida (servidor, com o das formas de extensões). */
    favourite_payment_label?: string | null;
    credit_balance: number;
    /** Ficha completa (null quando o usuário não pode abrir clientes). */
    detail_url?: string | null;
    favourites: { name: string; qty: number }[];
    addresses: {
        id: number;
        label: string | null;
        street: string | null;
        number: string | null;
        complement: string | null;
        bairro: string | null;
        city: string | null;
        is_default: boolean;
    }[];
    recent_orders: {
        id: number;
        order_number: number | string;
        order_type: string;
        total: number;
        payment_status: string;
        status: { name: string; color: string | null } | null;
        created_at: string | null;
    }[];
}

/** Guarda a última ficha de cada telefone: reabrir é instantâneo e atualiza por trás. */
const cache = new Map<string, CustomerSummary>();

const MONTH_YEAR = new Intl.DateTimeFormat('pt-BR', { month: 'short', year: 'numeric' });

function frequencyLabel(days: number | null): string {
    if (days === null) return 'Primeiro pedido';
    if (days < 1) return 'Mais de 1 por dia';
    if (days < 1.5) return 'Todo dia';
    if (days <= 10) return `A cada ${Math.round(days)} dias`;
    if (days <= 45) return `A cada ${Math.round(days / 7)} sem.`;
    return `A cada ${Math.round(days / 30)} meses`;
}

function whatsappLink(phone: string): string {
    const digits = phone.replace(/\D/g, '');
    return `https://wa.me/${digits.length <= 11 ? `55${digits}` : digits}`;
}

function Stat({ icon: Icon, tone, label, value, hint }: { icon: ElementType; tone: Tone; label: string; value: string; hint?: string | null }) {
    return (
        <div className="rounded-xl border bg-card p-3">
            <div className="flex items-center gap-2">
                <span className={cn('flex size-7 shrink-0 items-center justify-center rounded-lg', toneChip[tone])}>
                    <Icon className="size-3.5" />
                </span>
                <span className="text-xs text-muted-foreground">{label}</span>
            </div>
            <p className="mt-2 text-lg leading-tight font-bold tracking-tight tabular">{value}</p>
            {hint && <p className="mt-0.5 truncate text-xs text-muted-foreground">{hint}</p>}
        </div>
    );
}

function SectionTitle({ children }: { children: React.ReactNode }) {
    return <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">{children}</h3>;
}

function LoadingState() {
    return (
        <div className="space-y-4 p-5">
            <div className="flex items-center gap-3">
                <Skeleton className="size-14 rounded-2xl" />
                <div className="flex-1 space-y-2">
                    <Skeleton className="h-5 w-40" />
                    <Skeleton className="h-4 w-28" />
                </div>
            </div>
            <div className="grid grid-cols-2 gap-2.5">
                {[0, 1, 2, 3].map((i) => (
                    <Skeleton key={i} className="h-[5.5rem] rounded-xl" />
                ))}
            </div>
            <Skeleton className="h-24 rounded-xl" />
            <Skeleton className="h-40 rounded-xl" />
        </div>
    );
}

export function CustomerQuickView({
    phone,
    fallbackName,
    currentOrderId,
    open,
    onOpenChange,
}: {
    phone: string | null;
    fallbackName?: string | null;
    currentOrderId?: number;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [data, setData] = useState<CustomerSummary | null>(phone ? (cache.get(phone) ?? null) : null);
    const [error, setError] = useState(false);
    const [reloadKey, setReloadKey] = useState(0);

    useEffect(() => {
        if (!open || !phone) return;
        const controller = new AbortController();
        setData(cache.get(phone) ?? null);
        setError(false);
        fetch(`/dashboard/customers/summary?phone=${encodeURIComponent(phone)}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
            .then((json: CustomerSummary) => {
                cache.set(phone, json);
                setData(json);
            })
            .catch((e: unknown) => {
                if ((e as Error)?.name !== 'AbortError' && !cache.has(phone)) setError(true);
            });
        return () => controller.abort();
    }, [open, phone, reloadKey]);

    const name = data?.name ?? fallbackName ?? 'Cliente';
    const since = data?.first_order_at ? new Date(data.first_order_at) : null;

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full gap-0 overflow-hidden p-0 data-[side=right]:w-full data-[side=right]:sm:max-w-md">
                <SheetHeader className="sr-only">
                    <SheetTitle>Ficha de {name}</SheetTitle>
                    <SheetDescription>Resumo do cliente com pedidos, gastos e endereços.</SheetDescription>
                </SheetHeader>

                {!data && !error && <LoadingState />}

                {!data && error && (
                    <div className="flex flex-1 flex-col items-center justify-center gap-3 p-8 text-center">
                        <p className="text-sm text-muted-foreground">Não foi possível carregar a ficha deste cliente.</p>
                        <Button variant="outline" size="sm" onClick={() => setReloadKey((k) => k + 1)}>
                            <RefreshCw />
                            Tentar de novo
                        </Button>
                    </div>
                )}

                {data && (
                    <>
                        <div className="min-h-0 flex-1 overflow-y-auto">
                            {/* Cabeçalho */}
                            <div className="border-b px-5 pt-5 pb-4">
                                <div className="flex items-center gap-3 pr-8">
                                    <Avatar name={name} size="lg" />
                                    <div className="min-w-0">
                                        <p className="truncate text-lg leading-tight font-semibold">{name}</p>
                                        <p className="mt-0.5 text-sm text-muted-foreground tabular">{data.phone}</p>
                                    </div>
                                </div>
                                <p className="mt-3 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-muted-foreground">
                                    {data.total_orders <= 1 ? (
                                        <span className={cn('rounded-full px-2 py-0.5 font-semibold', toneChip.brand)}>Cliente novo</span>
                                    ) : (
                                        since && !Number.isNaN(since.getTime()) && <span>Cliente desde {MONTH_YEAR.format(since)}</span>
                                    )}
                                    {data.last_order_at && data.total_orders > 1 && (
                                        <>
                                            <span aria-hidden="true">·</span>
                                            <span>último pedido {timeAgo(data.last_order_at)}</span>
                                        </>
                                    )}
                                    {data.favourite_payment && (
                                        <>
                                            <span aria-hidden="true">·</span>
                                            <span>costuma pagar com {paymentMethodLabel(data.favourite_payment, data.favourite_payment_label)}</span>
                                        </>
                                    )}
                                </p>
                                {data.credit_balance > 0 && (
                                    <p className={cn('mt-3 flex items-center gap-2 rounded-lg px-3 py-2 text-sm', toneChip.success)}>
                                        <Wallet className="size-4 shrink-0" />
                                        Tem <strong className="tabular">{money(data.credit_balance)}</strong> de saldo para usar
                                    </p>
                                )}
                            </div>

                            {/* Números */}
                            <div className="grid grid-cols-2 gap-2.5 px-5 py-4">
                                <Stat
                                    icon={ShoppingBag}
                                    tone="brand"
                                    label="Pedidos"
                                    value={String(data.total_orders)}
                                    hint={data.cancelled_orders > 0 ? plural(data.cancelled_orders, 'cancelado', 'cancelados') : null}
                                />
                                <Stat
                                    icon={Wallet}
                                    tone="success"
                                    label="Gasto total"
                                    value={money(data.total_spent)}
                                    hint={plural(data.paid_orders, 'pedido pago', 'pedidos pagos')}
                                />
                                <Stat icon={Receipt} tone="info" label="Ticket médio" value={data.avg_ticket > 0 ? money(data.avg_ticket) : '-'} />
                                <Stat icon={CalendarClock} tone="violet" label="Frequência" value={frequencyLabel(data.avg_frequency_days)} />
                            </div>

                            {/* Mais pedidos */}
                            {data.favourites.length > 0 && (
                                <section className="border-t px-5 py-4">
                                    <SectionTitle>O que mais pede</SectionTitle>
                                    <ul className="mt-3 space-y-2">
                                        {data.favourites.map((f, i) => (
                                            <li key={f.name} className="flex items-center gap-2.5 text-sm">
                                                <span
                                                    className={cn(
                                                        'flex size-6 shrink-0 items-center justify-center rounded-md text-xs font-bold',
                                                        i === 0 ? toneChip.warning : 'bg-muted text-muted-foreground',
                                                    )}
                                                >
                                                    {i === 0 ? <Star className="size-3.5" /> : i + 1}
                                                </span>
                                                <span className="min-w-0 flex-1 truncate">{f.name}</span>
                                                <span className="shrink-0 text-xs text-muted-foreground tabular">{f.qty}×</span>
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                            )}

                            {/* Endereços */}
                            {data.addresses.length > 0 && (
                                <section className="border-t px-5 py-4">
                                    <SectionTitle>Endereços salvos</SectionTitle>
                                    <ul className="mt-3 space-y-2.5">
                                        {data.addresses.map((a) => (
                                            <li key={a.id} className="flex gap-2.5 text-sm">
                                                <MapPin className="mt-0.5 size-4 shrink-0 text-info-text" />
                                                <span className="min-w-0">
                                                    <span className="block truncate">
                                                        {[a.street, a.number].filter(Boolean).join(', ')}
                                                        {a.complement ? ` (${a.complement})` : ''}
                                                    </span>
                                                    <span className="block truncate text-xs text-muted-foreground">
                                                        {[a.label, a.bairro, a.city].filter(Boolean).join(' · ')}
                                                        {a.is_default && ' · principal'}
                                                    </span>
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                            )}

                            {/* Últimos pedidos */}
                            <section className="border-t px-5 py-4">
                                <SectionTitle>Últimos pedidos</SectionTitle>
                                <ul className="mt-3 divide-y rounded-xl border">
                                    {data.recent_orders.map((o) => {
                                        const type = orderTypeMeta(o.order_type);
                                        const TypeIcon = type.icon;
                                        const current = o.id === currentOrderId;
                                        return (
                                            <li key={o.id} className={cn('flex items-center gap-3 px-3 py-2.5', current && 'bg-brand-soft/60')}>
                                                <span
                                                    className={cn('flex size-8 shrink-0 items-center justify-center rounded-lg', toneChip[type.tone])}
                                                >
                                                    <TypeIcon className="size-4" />
                                                </span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="flex items-center gap-1.5 text-sm font-semibold">
                                                        #{o.order_number}
                                                        {current && <span className="text-xs font-medium text-brand-text">este pedido</span>}
                                                    </span>
                                                    <span className="block text-xs text-muted-foreground">
                                                        {o.created_at ? `${shortDate(o.created_at)} · ${timeAgo(o.created_at)}` : type.label}
                                                    </span>
                                                </span>
                                                <span className="flex shrink-0 flex-col items-end gap-1">
                                                    <span className="text-sm font-semibold tabular">{money(o.total)}</span>
                                                    {o.status && (
                                                        <StatusPill color={o.status.color} label={o.status.name} className="h-5 px-2 text-[11px]" />
                                                    )}
                                                </span>
                                            </li>
                                        );
                                    })}
                                </ul>
                                {data.total_orders > data.recent_orders.length && (
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        Mostrando os {data.recent_orders.length} mais recentes de {data.total_orders}.
                                    </p>
                                )}
                            </section>
                        </div>

                        {/* Ações */}
                        <div className="flex gap-2 border-t bg-background p-4">
                            <Button
                                variant="outline"
                                className="flex-1"
                                render={<a href={whatsappLink(data.phone)} target="_blank" rel="noopener noreferrer" />}
                                nativeButton={false}
                            >
                                <MessageCircle />
                                WhatsApp
                            </Button>
                            {data.detail_url && (
                                <Button className="flex-1" render={<Link href={data.detail_url} />} nativeButton={false}>
                                    Ficha completa
                                    <ArrowUpRight />
                                </Button>
                            )}
                        </div>
                    </>
                )}
            </SheetContent>
        </Sheet>
    );
}
