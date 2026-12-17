import { useMemo } from 'react';
import { Link } from '@inertiajs/react';
import { AlarmClock, ArrowRight, Bike, ChefHat, Clock3, Store, Utensils } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { EmptyState, HelpTip, Section, StatusPill } from '@/components/panel';
import { AreaTrend, ChartLegend } from '@/components/panel/charts';
import { cn } from '@/lib/utils';
import { money, moneyCompact, moneyRound, ORDER_TYPE_LABEL, timeAgo } from '@/lib/format';
import type { LiveData, TodayData } from './types';

const TYPE_ICON: Record<string, typeof Bike> = {
    delivery: Bike,
    pickup: Store,
    dine_in: Utensils,
};

/** "Seu dia, hora a hora": faturamento acumulado de hoje × uma {dia} típica. */
export function DayPaceChart({ today }: { today: TodayData }) {
    const nowHour = new Date(today.now).getHours();

    const data = useMemo(() => {
        // Recorta para o horário em que a loja costuma ter movimento (com 1h de folga)
        const firstActive = today.hourly.findIndex((h) => (h.typical ?? 0) > 0 || (h.today ?? 0) > 0);
        const first = firstActive >= 0 ? Math.max(0, Math.min(firstActive - 1, nowHour)) : Math.min(8, nowHour);
        return today.hourly.slice(first);
    }, [today.hourly, nowHour]);

    const typicalNow = today.hourly[nowHour]?.typical ?? null;
    const hasTypical = today.typical_samples > 0;
    const diff = typicalNow ? today.totals.revenue - typicalNow : null;

    return (
        <Section
            title="Seu dia, hora a hora"
            description={
                hasTypical
                    ? `Vendas acumuladas de hoje comparadas com uma ${today.weekday} típica (média das últimas ${today.typical_samples}).`
                    : 'Vendas acumuladas ao longo do dia.'
            }
            action={
                <HelpTip>
                    A linha tracejada mostra quanto você costuma ter vendido em cada horário, numa {today.weekday} normal. Se a linha laranja está acima dela, o
                    dia está melhor que o normal.
                </HelpTip>
            }
            className="h-full"
            contentClassName="flex flex-col"
        >
            <div className="mb-4 flex flex-wrap items-end gap-x-8 gap-y-3">
                <div>
                    <p className="text-xs font-medium text-muted-foreground">Até agora</p>
                    <p className="text-xl font-semibold tracking-tight tabular-nums">{money(today.totals.revenue)}</p>
                </div>
                {hasTypical && typicalNow !== null && (
                    <div>
                        <p className="text-xs font-medium text-muted-foreground">Normal até este horário</p>
                        <p className="text-xl font-semibold tracking-tight text-muted-foreground tabular-nums">{money(typicalNow)}</p>
                    </div>
                )}
                {diff !== null && typicalNow !== null && typicalNow > 0 && (
                    <span
                        className={cn(
                            'mb-1 rounded-full px-2.5 py-1 text-xs font-semibold',
                            diff >= 0 ? 'bg-success-soft text-success-text' : 'bg-warning-soft text-warning-text',
                        )}
                    >
                        {diff >= 0 ? `${moneyRound(diff)} acima do normal` : `${moneyRound(-diff)} abaixo do normal`}
                    </span>
                )}
                <ChartLegend
                    className="ml-auto"
                    items={[
                        { label: 'Hoje', color: 'var(--chart-1)' },
                        ...(hasTypical
                            ? [
                                  {
                                      label: `${today.weekday} típica`,
                                      color: 'var(--chart-2)',
                                      dashed: true,
                                  },
                              ]
                            : []),
                    ]}
                />
            </div>
            {/* O gráfico cresce para acompanhar a altura do card ao lado (mínimo 250px). */}
            <div className="relative min-h-[250px] flex-1">
                <div className="absolute inset-0">
                    <AreaTrend
                        data={data}
                        xKey="label"
                        height="100%"
                        series={[
                            {
                                key: 'today',
                                label: 'Hoje',
                                color: 'var(--chart-1)',
                            },
                            ...(hasTypical
                                ? [
                                      {
                                          key: 'typical',
                                          label: `${today.weekday[0].toUpperCase()}${today.weekday.slice(1)} típica`,
                                          color: 'var(--chart-2)',
                                          dashed: true,
                                      },
                                  ]
                                : []),
                        ]}
                        valueFormat={(n) => money(n)}
                        axisFormat={(n) => moneyCompact(n)}
                        tooltipTitle={(row) => `Até as ${String(row.hour).padStart(2, '0')}:59`}
                        referenceX={today.hourly[nowHour]?.label}
                        referenceLabel="agora"
                    />
                </div>
            </div>
        </Section>
    );
}

/** "Agora na loja": pedidos em andamento por etapa, alerta do mais antigo e últimos pedidos. */
export function LiveBoard({ live }: { live: LiveData }) {
    const { board, recent } = live;
    const late = board.oldest && board.oldest.minutes >= 40;

    return (
        <Section
            title="Agora na loja"
            description="Pedidos em andamento neste momento."
            action={
                <span className="flex items-center gap-1.5 rounded-full bg-success-soft px-2.5 py-1 text-[11px] font-semibold text-success-text">
                    <span className="live-dot text-success" /> ao vivo
                </span>
            }
            className="h-full"
        >
            <div className="flex items-end justify-between gap-3">
                <div>
                    <p className="text-4xl font-semibold tracking-tight tabular-nums">{board.total}</p>
                    <p className="text-sm text-muted-foreground">{board.total === 1 ? 'pedido em andamento' : 'pedidos em andamento'}</p>
                </div>
                <Button variant="default" size="sm" render={<Link href="/dashboard/gerenciar-pedidos" />} nativeButton={false}>
                    Gerenciar <ArrowRight />
                </Button>
            </div>

            {board.total > 0 ? (
                <>
                    {/* Barra de etapas (proporcional) */}
                    <div className="mt-4 flex h-2.5 w-full gap-0.5 overflow-hidden rounded-full">
                        {board.by_status.map((s) => (
                            <span
                                key={s.name}
                                className="h-full transition-[width] duration-700 first:rounded-l-full last:rounded-r-full"
                                style={{
                                    width: `${(s.count / board.total) * 100}%`,
                                    background: s.color,
                                }}
                                title={`${s.name}: ${s.count}`}
                            />
                        ))}
                    </div>
                    <ul className="mt-3 flex flex-wrap gap-1.5">
                        {board.by_status.map((s) => (
                            <li key={s.name}>
                                <StatusPill color={s.color} label={`${s.name} · ${s.count}`} />
                            </li>
                        ))}
                    </ul>
                    {board.oldest && (
                        <Link
                            href="/dashboard/gerenciar-pedidos"
                            className={cn(
                                'mt-4 flex items-center gap-3 rounded-xl p-3 text-sm transition-colors',
                                late ? 'bg-danger-soft text-danger-text hover:bg-danger-soft/80' : 'bg-muted text-muted-foreground hover:bg-accent',
                            )}
                        >
                            <AlarmClock className={cn('size-4 shrink-0', late && 'animate-wiggle')} />
                            <span className="min-w-0 flex-1">
                                Mais antigo: <strong className="font-semibold">#{board.oldest.order_number}</strong>
                                {board.oldest.customer ? ` · ${board.oldest.customer.split(' ')[0]}` : ''}, esperando há{' '}
                                <strong className="font-semibold tabular-nums">{board.oldest.minutes} min</strong>
                            </span>
                        </Link>
                    )}
                </>
            ) : (
                <div className="mt-4 flex items-center gap-3 rounded-xl bg-muted p-3 text-sm text-muted-foreground">
                    <ChefHat className="size-4 shrink-0" />
                    Tudo em dia! Novos pedidos aparecem aqui na hora.
                </div>
            )}

            <div className="mt-5 border-t border-border pt-4">
                <p className="mb-2 text-xs font-medium text-muted-foreground">Últimos pedidos</p>
                {recent.length === 0 ? (
                    <EmptyState compact icon={Clock3} title="Nenhum pedido ainda" description="Quando chegarem, eles aparecem aqui." />
                ) : (
                    <ul className="-mx-2 flex flex-col">
                        {recent.slice(0, 5).map((o) => {
                            const Icon = TYPE_ICON[o.order_type ?? ''] ?? Store;
                            return (
                                <li key={o.id}>
                                    <Link
                                        href={`/dashboard/orders/${o.id}`}
                                        className="flex items-center gap-3 rounded-xl px-2 py-2 transition-colors hover:bg-accent"
                                    >
                                        <span
                                            className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted text-muted-foreground"
                                            title={ORDER_TYPE_LABEL[o.order_type ?? ''] ?? ''}
                                        >
                                            <Icon className="size-4" />
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-sm font-medium">
                                                #{o.order_number} · {o.customer_name ?? 'Cliente'}
                                            </span>
                                            <span className="block text-xs text-muted-foreground">{timeAgo(o.created_at)}</span>
                                        </span>
                                        <span className="flex flex-col items-end gap-1">
                                            <span className="text-sm font-semibold tabular-nums">{money(o.total)}</span>
                                            <StatusPill color={o.status.color} label={o.status.name} className="text-[10px]" />
                                        </span>
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </Section>
    );
}
