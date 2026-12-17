import { copyText } from '@/lib/clipboard';
import { useMemo } from 'react';
import { ArrowDownRight, ArrowUpRight, Copy, ExternalLink } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast-notification';
import { AnimatedNumber } from '@/components/panel';
import { cn } from '@/lib/utils';
import { greeting, money, moneyRound, number, parseISODate, weekdayDate } from '@/lib/format';
import type { StoreStatusData } from '@/layouts/shell/StoreStatus';
import type { TodayData } from './types';

/** Variação em texto simples (seta + %), sem "pílula" colorida. */
function Delta({ value, className }: { value: number | null; className?: string }) {
    if (value === null || !Number.isFinite(value)) return null;
    const up = value >= 0;
    const Icon = up ? ArrowUpRight : ArrowDownRight;
    return (
        <span className={cn('inline-flex items-center gap-0.5 text-xs font-semibold tabular-nums', up ? 'text-success-text' : 'text-danger-text', className)}>
            <Icon className="size-3.5" strokeWidth={2.4} />
            {Math.abs(value) >= 10 ? Math.round(Math.abs(value)) : Math.abs(value).toFixed(1).replace('.', ',')}%
        </span>
    );
}

/** Frase-resumo do dia, em linguagem simples. */
function useNarrative(today: TodayData, status: StoreStatusData | null) {
    return useMemo(() => {
        const t = today.totals;
        const d = today.deltas.revenue;
        if (t.orders === 0) {
            if (status && !status.is_open) {
                return (
                    <>
                        Sua loja está <strong className="font-semibold text-foreground">fechada</strong> agora. Quando abrir, os pedidos aparecem aqui em tempo
                        real.
                    </>
                );
            }
            return <>Ainda não entrou nenhum pedido hoje. Que tal divulgar o link da sua loja no Instagram e no WhatsApp?</>;
        }
        return (
            <>
                Hoje você vendeu <strong className="font-semibold text-foreground">{moneyRound(t.revenue)}</strong> em{' '}
                <strong className="font-semibold text-foreground">
                    {number(t.orders)} {t.orders === 1 ? 'pedido' : 'pedidos'}
                </strong>
                {d !== null ? (
                    <>
                        {', '}
                        <strong className={cn('font-semibold', d >= 0 ? 'text-success-text' : 'text-danger-text')}>
                            {Math.round(Math.abs(d))}% {d >= 0 ? 'a mais' : 'a menos'}
                        </strong>{' '}
                        que na {today.weekday} passada até este horário.
                    </>
                ) : (
                    '.'
                )}
            </>
        );
    }, [today, status]);
}

export function DashboardHero({ userName, today, status }: { userName?: string | null; today: TodayData; status: StoreStatusData | null }) {
    const narrative = useNarrative(today, status);
    const t = today.totals;
    const c = today.compare;
    const storeUrl = status?.public_url || (status?.url ? (typeof window !== 'undefined' ? window.location.origin : '') + status.url : null);

    const target = today.projection ?? today.typical_total ?? 0;
    const progress = target > 0 ? Math.min(100, (t.revenue / target) * 100) : t.revenue > 0 ? 100 : 0;
    const showProjection = today.projection !== null && today.projection_basis !== 'closed';

    const copyLink = async () => {
        if (!storeUrl) return;
        try {
            await copyText(storeUrl);
            toast.success('Link da loja copiado! Cole no Instagram, WhatsApp ou onde quiser.');
        } catch {
            toast.info(storeUrl);
        }
    };

    const tiles = [
        { label: 'Pedidos', value: t.orders, format: (n: number) => number(Math.round(n)), delta: today.deltas.orders, before: number(c.orders) },
        {
            label: 'Ticket médio',
            value: t.avg_ticket,
            format: (n: number) => money(Math.round(n)),
            delta: today.deltas.avg_ticket,
            before: money(c.avg_ticket),
        },
        { label: 'Clientes', value: t.customers, format: (n: number) => number(Math.round(n)), delta: today.deltas.customers, before: number(c.customers) },
    ];

    return (
        <section className="rounded-2xl border border-border bg-card p-5 text-card-foreground sm:p-6 lg:p-7 animate-fade-in">
            <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div className="min-w-0">
                    <p className="text-sm text-muted-foreground first-letter:uppercase">{weekdayDate(parseISODate(today.date))}</p>
                    <h1 className="mt-1 text-2xl leading-tight font-semibold tracking-tight sm:text-[1.85rem]">{greeting(userName)}</h1>
                    <p className="mt-2 max-w-2xl text-[0.95rem] leading-relaxed text-muted-foreground">{narrative}</p>
                </div>
                {storeUrl && (
                    <div className="flex shrink-0 flex-wrap gap-2">
                        <Button variant="outline" onClick={copyLink}>
                            <Copy /> Copiar link
                        </Button>
                        <Button render={<a href={storeUrl} target="_blank" rel="noreferrer" />} nativeButton={false}>
                            Ver minha loja <ExternalLink />
                        </Button>
                    </div>
                )}
            </div>

            <div className="mt-6 grid grid-cols-3 gap-x-4 gap-y-5 border-t border-border pt-6 lg:grid-cols-[minmax(0,1.6fr)_repeat(3,minmax(0,1fr))] lg:gap-0 lg:divide-x lg:divide-border">
                {/* Vendas de hoje + barra de previsão */}
                <div className="col-span-3 min-w-0 lg:col-span-1 lg:pr-7">
                    <p className="text-sm text-muted-foreground">Vendas hoje</p>
                    <div className="mt-1.5 flex flex-wrap items-baseline gap-x-2.5 gap-y-1">
                        <AnimatedNumber
                            value={t.revenue}
                            format={(n) => money(Math.round(n))}
                            className="text-[2rem] leading-none font-semibold tracking-tight tabular-nums"
                        />
                        <Delta value={today.deltas.revenue} />
                    </div>
                    {target > 0 ? (
                        <div className="mt-4">
                            <div
                                className="h-1.5 overflow-hidden rounded-full bg-muted"
                                role="progressbar"
                                aria-valuenow={Math.round(progress)}
                                aria-valuemin={0}
                                aria-valuemax={100}
                                aria-label="Vendas de hoje em relação à previsão"
                            >
                                <div className="h-full rounded-full bg-brand transition-[width] duration-700" style={{ width: `${progress}%` }} />
                            </div>
                            <p className="mt-2 text-xs text-muted-foreground tabular-nums">
                                {Math.round(progress)}% {showProjection ? 'da previsão' : 'de um dia típico'}
                                {showProjection && (
                                    <>
                                        {' · '}
                                        {today.projection_basis === 'pace' ? 'deve fechar em ' : `numa ${today.weekday} típica: `}
                                        <strong className="font-semibold text-foreground">~{moneyRound(today.projection ?? 0)}</strong>
                                    </>
                                )}
                            </p>
                        </div>
                    ) : (
                        <p className="mt-2 text-xs text-muted-foreground">vs. {today.weekday} passada até agora</p>
                    )}
                </div>

                {tiles.map((tile) => (
                    <div key={tile.label} className="min-w-0 lg:px-7 lg:last:pr-0">
                        <p className="truncate text-sm text-muted-foreground">{tile.label}</p>
                        <div className="mt-1.5 flex flex-wrap items-baseline gap-x-2 gap-y-1">
                            <AnimatedNumber
                                value={tile.value}
                                format={tile.format}
                                className="text-xl leading-none font-semibold tracking-tight tabular-nums sm:text-2xl"
                            />
                            <Delta value={tile.delta} />
                        </div>
                        <p className="mt-2 truncate text-xs text-muted-foreground tabular-nums">
                            {today.weekday} passada: {tile.before}
                        </p>
                    </div>
                ))}
            </div>
        </section>
    );
}
