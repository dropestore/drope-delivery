import { useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import {
    ArrowDownRight,
    ArrowRight,
    ArrowUpRight,
    CalendarRange,
    Clock,
    CreditCard,
    Lightbulb,
    Package,
    Repeat,
    Star,
    Target,
    Trophy,
    UserPlus,
    Users,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { DeltaPill, EmptyState, HelpTip, InsightList, Section, type Insight } from '@/components/panel';
import { AreaTrend, BarList, ChartLegend, ColumnChart, Donut } from '@/components/panel/charts';
import { cn } from '@/lib/utils';
import { duration, money, moneyCompact, moneyRound, number, ORDER_TYPE_LABEL, PAYMENT_LABEL, parseISODate, percent, shortDate } from '@/lib/format';
import type { Features, HistoryData } from './types';

const WEEKDAYS = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
const WEEKDAYS_LONG = ['segundas', 'terças', 'quartas', 'quintas', 'sextas', 'sábados', 'domingos'];

// ─── Dicas ──────────────────────────────────────────────────────────────────

export function InsightsPanel({ insights }: { insights: Insight[] }) {
    return (
        <Section
            title="Dicas para você vender mais"
            description="Analisamos seus números e separamos o que merece sua atenção agora."
            icon={Lightbulb}
            className="h-full"
        >
            {insights.length === 0 ? (
                <EmptyState
                    compact
                    icon={Trophy}
                    title="Tudo certo por aqui!"
                    description="Não encontramos nada que precise da sua atenção agora. Continue acompanhando. Novas dicas aparecem conforme suas vendas."
                />
            ) : (
                <InsightList
                    insights={insights}
                    className="grid gap-x-8 xl:grid-cols-2 xl:[&>li:nth-child(2)]:border-t-0 xl:[&>li:nth-child(2)]:pt-0"
                />
            )}
        </Section>
    );
}

// ─── Mês ────────────────────────────────────────────────────────────────────

export function MonthCard({ h }: { h: HistoryData }) {
    const m = h.month;
    const target = m.prev_total;
    const pct = target > 0 ? Math.min(100, (m.revenue / target) * 100) : 0;
    const surpassed = target > 0 && m.revenue >= target;
    const missing = Math.max(0, target - m.revenue);
    const perDay = m.days_left > 0 ? Math.ceil(missing / m.days_left) : missing;
    const monthName = parseISODate(m.start).toLocaleDateString('pt-BR', { month: 'long' });

    return (
        <Section
            title={`Seu mês de ${monthName}`}
            description={`Dia ${m.day} de ${m.days_in_month}`}
            icon={CalendarRange}
            className="h-full"
            action={
                <HelpTip>Comparamos com o mesmo período de {m.prev_name} (do dia 1º até hoje). A previsão usa sua média dos últimos 28 dias.</HelpTip>
            }
        >
            <div className="flex flex-wrap items-center gap-2">
                <span className="text-3xl font-semibold tracking-tight tabular-nums">{moneyRound(m.revenue)}</span>
                <DeltaPill delta={m.growth_same_period} />
            </div>
            <p className="mt-1 text-sm text-muted-foreground">
                {number(m.orders)} pedidos · vs. {moneyRound(m.prev_same)} no mesmo período de {m.prev_name}
            </p>

            {target > 0 && (
                <div className="mt-5">
                    <div className="mb-2 flex items-center justify-between gap-2 text-xs">
                        <span className="flex items-center gap-1.5 font-semibold text-foreground">
                            <Target className="size-3.5 text-brand" /> Meta: superar {m.prev_name}
                        </span>
                        <span className="text-muted-foreground tabular-nums">{moneyRound(target)}</span>
                    </div>
                    <Progress value={pct} indicatorClassName={surpassed ? 'bg-success' : 'bg-brand'} />
                    <p className="mt-2 text-xs leading-relaxed text-muted-foreground">
                        {surpassed ? (
                            <span className="font-semibold text-success-text">Meta batida! Você já vendeu mais que em {m.prev_name} inteiro.</span>
                        ) : (
                            <>
                                Faltam <strong className="font-semibold text-foreground">{moneyRound(missing)}</strong>
                                {m.days_left > 0 && (
                                    <>
                                        {', '}
                                        cerca de <strong className="font-semibold text-foreground">{moneyRound(perDay)}/dia</strong> nos {m.days_left}{' '}
                                        dias restantes
                                    </>
                                )}
                                .
                            </>
                        )}
                    </p>
                </div>
            )}

            <div className="mt-5 grid grid-cols-2 gap-3">
                <div className="rounded-xl bg-muted/70 p-3">
                    <p className="text-[11px] font-medium text-muted-foreground">Previsão do mês</p>
                    <p className="mt-0.5 text-base font-semibold tabular-nums">~{moneyRound(m.projection)}</p>
                </div>
                <div className="rounded-xl bg-muted/70 p-3">
                    <p className="text-[11px] font-medium text-muted-foreground">Média por dia</p>
                    <p className="mt-0.5 text-base font-semibold tabular-nums">{moneyRound(m.avg_daily_28)}</p>
                </div>
            </div>
        </Section>
    );
}

// ─── 30 dias ────────────────────────────────────────────────────────────────

export function Trend30({ h }: { h: HistoryData }) {
    const data = useMemo(
        () =>
            h.daily.map((d, i) => ({
                date: d.date,
                label: shortDate(parseISODate(d.date)),
                revenue: d.revenue,
                previous: h.prev_daily[i] ?? null,
                orders: d.orders,
            })),
        [h.daily, h.prev_daily],
    );
    const best = useMemo(() => [...h.daily].sort((a, b) => b.revenue - a.revenue)[0], [h.daily]);
    const growth = h.prev30.revenue > 0 ? ((h.last30.revenue - h.prev30.revenue) / h.prev30.revenue) * 100 : null;

    return (
        <Section
            title="Vendas dos últimos 30 dias"
            description="Cada ponto é um dia. A linha tracejada mostra os 30 dias anteriores, para comparar."
            className="h-full"
            action={
                <Button variant="ghost" size="sm" render={<Link href="/dashboard/reports" />} nativeButton={false}>
                    Relatórios <ArrowRight />
                </Button>
            }
        >
            <div className="mb-4 flex flex-wrap items-end gap-x-8 gap-y-3">
                <div>
                    <p className="text-xs font-medium text-muted-foreground">Total</p>
                    <div className="flex items-center gap-2">
                        <p className="text-xl font-semibold tracking-tight tabular-nums">{moneyRound(h.last30.revenue)}</p>
                        <DeltaPill delta={growth} />
                    </div>
                </div>
                <div>
                    <p className="text-xs font-medium text-muted-foreground">Pedidos</p>
                    <p className="text-xl font-semibold tracking-tight tabular-nums">{number(h.last30.orders)}</p>
                </div>
                <div>
                    <p className="text-xs font-medium text-muted-foreground">Ticket médio</p>
                    <p className="text-xl font-semibold tracking-tight tabular-nums">{money(h.last30.avg_ticket)}</p>
                </div>
                {best && best.revenue > 0 && (
                    <div className="hidden sm:block">
                        <p className="text-xs font-medium text-muted-foreground">Melhor dia</p>
                        <p className="text-xl font-semibold tracking-tight tabular-nums">
                            {moneyRound(best.revenue)}{' '}
                            <span className="text-sm font-medium text-muted-foreground">em {shortDate(parseISODate(best.date))}</span>
                        </p>
                    </div>
                )}
                <ChartLegend
                    className="ml-auto"
                    items={[
                        { label: 'Últimos 30 dias', color: 'var(--chart-1)' },
                        { label: '30 dias anteriores', color: 'var(--chart-2)', dashed: true },
                    ]}
                />
            </div>
            <AreaTrend
                data={data}
                xKey="label"
                height={240}
                series={[
                    { key: 'revenue', label: 'Vendas', color: 'var(--chart-1)' },
                    { key: 'previous', label: '30 dias antes', color: 'var(--chart-2)', dashed: true },
                ]}
                valueFormat={(n) => money(n)}
                axisFormat={(n) => moneyCompact(n)}
                tooltipTitle={(row) => parseISODate(row.date).toLocaleDateString('pt-BR', { weekday: 'long', day: '2-digit', month: '2-digit' })}
            />
        </Section>
    );
}

// ─── Canais ─────────────────────────────────────────────────────────────────

export function ChannelsCard({ h }: { h: HistoryData }) {
    const items = h.by_type.map((t, i) => ({
        label: ORDER_TYPE_LABEL[t.key] ?? t.key,
        value: t.revenue,
        color: `var(--chart-${i + 1})`,
    }));
    const delivery = h.by_type.find((t) => t.key === 'delivery');
    const total = h.by_type.reduce((s, t) => s + t.revenue, 0);

    return (
        <Section title="Como seus clientes compram" description="Vendas por tipo de pedido nos últimos 30 dias." className="h-full">
            {items.length === 0 ? (
                <EmptyState compact icon={Package} title="Sem vendas no período" />
            ) : (
                <>
                    <Donut items={items} height={150} valueFormat={(n) => moneyCompact(n)} centerLabel="30 dias" />
                    {delivery && total > 0 && (
                        <p className="mt-4 rounded-xl bg-muted/70 p-3 text-xs leading-relaxed text-muted-foreground">
                            <strong className="font-semibold text-foreground">{percent((delivery.revenue / total) * 100, 0)}</strong> do faturamento
                            vem de entregas. Taxas de entrega somaram{' '}
                            <strong className="font-semibold text-foreground">{moneyRound(h.last30.delivery_fees)}</strong>.
                        </p>
                    )}
                </>
            )}
        </Section>
    );
}

// ─── Mais vendidos ──────────────────────────────────────────────────────────

export function TopProducts({ h }: { h: HistoryData }) {
    return (
        <Section
            title="Seus campeões de venda"
            description="Produtos que mais faturaram nos últimos 30 dias."
            icon={Trophy}
            className="h-full"
            action={
                <Button variant="ghost" size="sm" render={<Link href="/dashboard/products" />} nativeButton={false}>
                    Cardápio <ArrowRight />
                </Button>
            }
        >
            {h.top.length === 0 ? (
                <EmptyState
                    compact
                    icon={Package}
                    title="Nenhuma venda nos últimos 30 dias"
                    description="Assim que vender, seus produtos favoritos aparecem aqui."
                />
            ) : (
                <>
                    <BarList
                        showRank
                        items={h.top.slice(0, 6).map((p) => ({
                            label: p.name,
                            value: p.revenue,
                            display: moneyRound(p.revenue),
                            sublabel: (
                                <span className="inline-flex items-center gap-1.5">
                                    {number(p.qty)} vendidos · {percent(p.share, p.share >= 10 ? 0 : 1)} das vendas
                                    {p.qty_growth !== null && Math.abs(p.qty_growth) >= 5 && (
                                        <span
                                            className={cn(
                                                'inline-flex items-center font-semibold',
                                                p.qty_growth > 0 ? 'text-success-text' : 'text-danger-text',
                                            )}
                                        >
                                            {p.qty_growth > 0 ? <ArrowUpRight className="size-3" /> : <ArrowDownRight className="size-3" />}
                                            {Math.round(Math.abs(p.qty_growth))}%
                                        </span>
                                    )}
                                </span>
                            ),
                        }))}
                    />
                    {h.stagnant.count > 0 && (
                        <Link
                            href="/dashboard/products"
                            className="mt-3 flex items-center gap-3 rounded-xl border border-dashed border-border p-3 text-xs text-muted-foreground transition-colors hover:bg-accent"
                        >
                            <Package className="size-4 shrink-0" />
                            <span className="min-w-0 flex-1">
                                <strong className="font-semibold text-foreground">
                                    {h.stagnant.count} {h.stagnant.count === 1 ? 'produto parado' : 'produtos parados'}
                                </strong>{' '}
                                (sem vendas há 30 dias):{' '}
                                {h.stagnant.items
                                    .slice(0, 3)
                                    .map((p) => p.name)
                                    .join(', ')}
                                {h.stagnant.count > 3 ? '…' : ''}
                            </span>
                            <ArrowRight className="size-3.5 shrink-0" />
                        </Link>
                    )}
                </>
            )}
        </Section>
    );
}

// ─── Horários de pico ───────────────────────────────────────────────────────

/** Melhor janela de `size` horas seguidas dentro de uma linha de 24h. */
function bestWindow(row: number[], size = 3) {
    let best = { start: 0, sum: -1 };
    for (let h = 0; h + size <= 24; h++) {
        const sum = row.slice(h, h + size).reduce((s, v) => s + v, 0);
        if (sum > best.sum) best = { start: h, sum };
    }
    return best;
}

const hourLabel = (h: number) => `${h}h`;
const avgLabel = (n: number) => (n >= 10 ? String(Math.round(n)) : n.toFixed(1).replace('.0', '').replace('.', ','));

/**
 * Quando os clientes pedem: horário de ouro em destaque, dias da semana clicáveis (barras)
 * e gráfico hora a hora do dia escolhido. Números são MÉDIAS por semana (últimas N semanas).
 */
export function PeakHeatmap({ h }: { h: HistoryData }) {
    const weeks = Math.max(1, h.heatmap_weeks);
    const [day, setDay] = useState<number | 'all'>('all');

    const stats = useMemo(() => {
        const dayTotals = h.heatmap.map((row) => row.reduce((s, v) => s + v, 0));
        const total = dayTotals.reduce((s, v) => s + v, 0);
        const allHours = Array.from({ length: 24 }, (_, hr) => h.heatmap.reduce((s, row) => s + (row[hr] ?? 0), 0));
        // Faixa de horário em que a loja costuma ter pedidos (evita um gráfico cheio de horas vazias)
        const active = allHours.map((v, hr) => (v > 0 ? hr : -1)).filter((hr) => hr >= 0);
        const first = active.length ? active[0] : 10;
        const last = active.length ? active[active.length - 1] : 23;
        // Horário de ouro: melhor janela de 3h entre todos os dias
        let golden = { day: 0, start: 0, sum: 0 };
        h.heatmap.forEach((row, d) => {
            const w = bestWindow(row);
            if (w.sum > golden.sum) golden = { day: d, start: w.start, sum: w.sum };
        });
        return { dayTotals, total, allHours, first, last, golden };
    }, [h.heatmap]);

    const row = day === 'all' ? stats.allHours : h.heatmap[day];
    const divisor = day === 'all' ? weeks * 7 : weeks;
    const series = useMemo(() => {
        const out = [];
        for (let hr = stats.first; hr <= stats.last; hr++) out.push({ hour: hourLabel(hr), hr, avg: (row[hr] ?? 0) / divisor });
        return out;
    }, [row, divisor, stats.first, stats.last]);

    const win = bestWindow(row);
    const winIdx = [0, 1, 2].map((i) => win.start + i - stats.first).filter((i) => i >= 0 && i < series.length);
    const dayTotal = row.reduce((s, v) => s + v, 0);
    const winShare = dayTotal > 0 ? (win.sum / dayTotal) * 100 : 0;
    // Hora mais calma DENTRO do expediente: ignora horas sem pedido e a primeira/última hora do dia (abertura e fechamento)
    const open = series.filter((p) => p.avg > 0);
    const calm = open.slice(1, -1).reduce<(typeof series)[number] | null>((m, p) => (!m || p.avg < m.avg ? p : m), null);
    const maxDay = Math.max(1, ...stats.dayTotals);
    const goldenShare = stats.total > 0 ? (stats.golden.sum / stats.total) * 100 : 0;
    const dayName = (d: number) => WEEKDAYS_LONG[d].charAt(0).toUpperCase() + WEEKDAYS_LONG[d].slice(1);

    return (
        <Section
            title="Quando seus clientes pedem"
            description={`Média por semana nas últimas ${weeks} semanas. Toque num dia para ver as horas.`}
            className="h-full"
        >
            {stats.total === 0 ? (
                <EmptyState
                    compact
                    icon={Clock}
                    title="Ainda sem dados suficientes"
                    description="Este quadro aparece conforme você recebe pedidos."
                />
            ) : (
                <div className="flex flex-col gap-5">
                    {/* Horário de ouro */}
                    <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-2">
                        <div>
                            <p className="text-sm text-muted-foreground">Seu horário mais forte</p>
                            <p className="mt-0.5 text-2xl font-semibold tracking-tight">
                                {dayName(stats.golden.day)}, das {stats.golden.start}h às {stats.golden.start + 3}h
                            </p>
                        </div>
                        <p className="max-w-xs text-sm text-muted-foreground">
                            Em média <strong className="font-semibold text-foreground">{avgLabel(stats.golden.sum / weeks)} pedidos</strong> saem
                            nessas 3 horas ({percent(goldenShare, 0)} da semana). Deixe a equipe completa e o estoque em dia.
                        </p>
                    </div>

                    {/* Dias da semana (clicáveis) */}
                    <div className="grid grid-cols-8 gap-1 sm:gap-1.5" role="tablist" aria-label="Escolha o dia da semana">
                        <DayButton
                            label="Todos"
                            sub={avgLabel(stats.total / weeks / 7)}
                            ratio={null}
                            active={day === 'all'}
                            onClick={() => setDay('all')}
                        />
                        {WEEKDAYS.map((label, d) => (
                            <DayButton
                                key={label}
                                label={label}
                                sub={avgLabel(stats.dayTotals[d] / weeks)}
                                ratio={stats.dayTotals[d] / maxDay}
                                strongest={stats.dayTotals[d] === maxDay}
                                active={day === d}
                                onClick={() => setDay(d)}
                            />
                        ))}
                    </div>

                    {/* Hora a hora do dia escolhido */}
                    <div>
                        <div className="mb-2 flex flex-wrap items-baseline justify-between gap-2">
                            <p className="text-sm font-medium">
                                {day === 'all' ? 'Um dia médio' : `${dayName(day)}`}
                                <span className="font-normal text-muted-foreground"> · pedidos por hora</span>
                            </p>
                            {dayTotal > 0 && (
                                <p className="text-xs text-muted-foreground">
                                    Pico das{' '}
                                    <strong className="font-semibold text-foreground">
                                        {win.start}h às {win.start + 3}h
                                    </strong>{' '}
                                    ({percent(winShare, 0)} do dia)
                                </p>
                            )}
                        </div>
                        {dayTotal === 0 ? (
                            <p className="flex h-[180px] items-center justify-center rounded-xl bg-muted/60 text-sm text-muted-foreground">
                                Nenhum pedido {WEEKDAYS_LONG[day as number].replace(/s$/, '')} nas últimas {weeks} semanas. A loja costuma estar
                                fechada?
                            </p>
                        ) : (
                            <ColumnChart
                                key={String(day)}
                                data={series}
                                xKey="hour"
                                yKey="avg"
                                height={180}
                                highlight={winIdx}
                                color="var(--brand)"
                                valueLabel="Média de pedidos"
                                valueFormat={(n) => avgLabel(n)}
                                axisFormat={(n) => avgLabel(n)}
                                tooltipTitle={(p) => `${day === 'all' ? 'Num dia médio' : dayName(day)} às ${p.hr}h`}
                            />
                        )}
                    </div>

                    {calm && dayTotal > 0 && calm.avg < (win.sum / divisor / 3) * 0.5 && (
                        <p className="flex items-start gap-2 rounded-xl bg-muted/60 p-3 text-xs leading-relaxed text-muted-foreground">
                            <Lightbulb className="mt-0.5 size-3.5 shrink-0 text-foreground" />
                            <span>
                                Horário mais calmo{day === 'all' ? '' : ` na ${WEEKDAYS_LONG[day].replace(/s$/, '')}`}:{' '}
                                <strong className="font-semibold text-foreground">{calm.hr}h</strong>. Bom momento para um cupom relâmpago ou combo
                                especial e atrair mais pedidos.
                            </span>
                        </p>
                    )}
                </div>
            )}
        </Section>
    );
}

function DayButton({
    label,
    sub,
    ratio,
    active,
    strongest,
    onClick,
}: {
    label: string;
    sub: string;
    ratio: number | null;
    active: boolean;
    strongest?: boolean;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            role="tab"
            aria-selected={active}
            onClick={onClick}
            className={cn(
                'group/day flex min-w-0 flex-col items-center gap-1.5 rounded-xl border px-0 pt-2 pb-1.5 transition-colors sm:px-1 outline-none focus-visible:ring-3 focus-visible:ring-ring',
                active ? 'border-foreground bg-foreground text-background' : 'border-border bg-card hover:border-foreground/30',
            )}
        >
            <span className="flex h-10 w-full items-end justify-center" aria-hidden>
                {ratio === null ? (
                    <span className={cn('flex h-full items-end gap-[2px]')}>
                        {[0.55, 0.8, 1, 0.7].map((r, i) => (
                            <span
                                key={i}
                                className={cn('w-1.5 rounded-full', active ? 'bg-background/70' : 'bg-muted-foreground/35')}
                                style={{ height: `${r * 100}%` }}
                            />
                        ))}
                    </span>
                ) : (
                    <span
                        className={cn(
                            'w-3.5 rounded-full transition-[height] duration-500',
                            active ? 'bg-background' : strongest ? 'bg-brand' : 'bg-muted-foreground/35 group-hover/day:bg-muted-foreground/55',
                        )}
                        style={{ height: `${Math.max(8, ratio * 100)}%` }}
                    />
                )}
            </span>
            <span className="text-[11px] font-semibold tracking-tight sm:text-xs sm:tracking-normal">{label}</span>
            <span
                className={cn('text-[10px] tracking-tight tabular-nums sm:tracking-normal', active ? 'text-background/70' : 'text-muted-foreground')}
            >
                {sub}/dia
            </span>
        </button>
    );
}

// ─── Clientes ───────────────────────────────────────────────────────────────

export function CustomersCard({ h, features }: { h: HistoryData; features: Features }) {
    const c = h.customers;
    const newPct = c.total > 0 ? (c.new / c.total) * 100 : 0;
    const href = features.campaigns ? '/dashboard/campaigns/create' : features.coupons ? '/dashboard/coupons/create' : '/dashboard/customers';

    return (
        <Section
            title="Clientes do mês"
            icon={Users}
            className="h-full"
            action={
                <Button variant="ghost" size="sm" render={<Link href="/dashboard/customers" />} nativeButton={false}>
                    Ver todos <ArrowRight />
                </Button>
            }
        >
            <div className="flex items-baseline gap-2">
                <span className="text-3xl font-semibold tracking-tight tabular-nums">{number(c.total)}</span>
                <span className="text-sm text-muted-foreground">{c.total === 1 ? 'cliente comprou' : 'clientes compraram'}</span>
            </div>

            <div className="mt-4 flex h-2.5 w-full gap-0.5 overflow-hidden rounded-full bg-muted">
                <span className="h-full rounded-l-full bg-chart-3 transition-[width] duration-700" style={{ width: `${newPct}%` }} />
                <span className="h-full flex-1 rounded-r-full bg-chart-2" />
            </div>
            <div className="mt-2.5 grid grid-cols-2 gap-2 text-xs">
                <span className="flex items-center gap-1.5 text-muted-foreground">
                    <span className="size-2.5 rounded-full bg-chart-3" /> <UserPlus className="size-3.5" /> Novos:{' '}
                    <strong className="font-semibold text-foreground tabular-nums">{number(c.new)}</strong>
                </span>
                <span className="flex items-center gap-1.5 text-muted-foreground">
                    <span className="size-2.5 rounded-full bg-chart-2" /> <Repeat className="size-3.5" /> Voltaram:{' '}
                    <strong className="font-semibold text-foreground tabular-nums">{number(c.returning)}</strong>
                </span>
            </div>

            <div className="mt-4 rounded-xl bg-muted/70 p-3 text-xs leading-relaxed text-muted-foreground">
                <strong className="font-semibold text-foreground">{percent(c.repeat_rate, 0)}</strong> dos clientes do mês já pediram mais de uma vez.
            </div>

            {h.inactive.count > 0 && (
                <Link
                    href={href}
                    className="mt-2.5 flex items-center gap-3 rounded-xl bg-brand-soft p-3 text-xs text-brand-text transition-colors hover:bg-brand-soft/70"
                >
                    <Repeat className="size-4 shrink-0" />
                    <span className="min-w-0 flex-1">
                        <strong className="font-semibold">{number(h.inactive.count)} clientes fiéis</strong> não pedem há mais de 30 dias. Traga eles
                        de volta.
                    </span>
                    <ArrowRight className="size-3.5 shrink-0" />
                </Link>
            )}
        </Section>
    );
}

// ─── Pagamentos ─────────────────────────────────────────────────────────────

export function PaymentsCard({ h }: { h: HistoryData }) {
    const total = h.by_payment.reduce((s, p) => s + p.revenue, 0);
    return (
        <Section title="Formas de pagamento" description="Como seus clientes pagaram (30 dias)." icon={CreditCard} className="h-full">
            {h.by_payment.length === 0 ? (
                <EmptyState compact icon={CreditCard} title="Sem vendas no período" />
            ) : (
                <>
                    <BarList
                        color="var(--chart-2)"
                        items={h.by_payment.slice(0, 5).map((p) => ({
                            label: p.label || (PAYMENT_LABEL[p.key] ?? p.key),
                            value: p.revenue,
                            display: total > 0 ? percent((p.revenue / total) * 100, 0) : '-',
                            sublabel: `${number(p.orders)} pedidos · ${moneyRound(p.revenue)}`,
                        }))}
                    />
                    <div className="mt-3 grid grid-cols-2 gap-2">
                        <div className="rounded-xl bg-muted/70 p-3">
                            <p className="text-[11px] font-medium text-muted-foreground">Tempo médio de preparo</p>
                            <p className="mt-0.5 text-base font-semibold tabular-nums">{duration(h.prep30)}</p>
                        </div>
                        <div className="rounded-xl bg-muted/70 p-3">
                            <p className="text-[11px] font-medium text-muted-foreground">Itens por pedido</p>
                            <p className="mt-0.5 text-base font-semibold tabular-nums">
                                {h.items_per_order ? String(h.items_per_order).replace('.', ',') : '-'}
                            </p>
                        </div>
                    </div>
                </>
            )}
        </Section>
    );
}

// ─── Avaliações ─────────────────────────────────────────────────────────────

export function ReviewsCard({ h }: { h: HistoryData }) {
    const r = h.reviews;
    const max = Math.max(1, ...Object.values(r.distribution));
    return (
        <Section
            title="Avaliações"
            icon={Star}
            className="h-full"
            action={
                <Button variant="ghost" size="sm" render={<Link href="/dashboard/reviews" />} nativeButton={false}>
                    Ver <ArrowRight />
                </Button>
            }
        >
            {r.total === 0 ? (
                <EmptyState
                    compact
                    icon={Star}
                    title="Nenhuma avaliação ainda"
                    description="Depois de cada pedido, o cliente pode avaliar sua loja."
                />
            ) : (
                <div className="flex items-center gap-5">
                    <div className="text-center">
                        <p className="text-4xl font-semibold tracking-tight tabular-nums">{r.avg?.toFixed(1).replace('.', ',')}</p>
                        <div className="mt-1 flex justify-center gap-0.5">
                            {[1, 2, 3, 4, 5].map((s) => (
                                <Star
                                    key={s}
                                    className={cn('size-3.5', (r.avg ?? 0) >= s - 0.25 ? 'fill-warning text-warning' : 'text-muted-foreground/40')}
                                />
                            ))}
                        </div>
                        <p className="mt-1 text-[11px] text-muted-foreground">{number(r.total)} avaliações</p>
                    </div>
                    <ul className="flex flex-1 flex-col gap-1.5">
                        {[5, 4, 3, 2, 1].map((star) => {
                            const v = r.distribution[String(star)] ?? 0;
                            return (
                                <li key={star} className="flex items-center gap-2 text-xs">
                                    <span className="w-3 text-right text-muted-foreground tabular-nums">{star}</span>
                                    <div className="h-2 flex-1 overflow-hidden rounded-full bg-muted">
                                        <div
                                            className={cn(
                                                'h-full rounded-full transition-[width] duration-700',
                                                star >= 4 ? 'bg-success' : star === 3 ? 'bg-warning' : 'bg-danger',
                                            )}
                                            style={{ width: `${(v / max) * 100}%` }}
                                        />
                                    </div>
                                    <span className="w-8 text-right text-muted-foreground tabular-nums">{v}</span>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}
        </Section>
    );
}

// ─── Esqueletos (enquanto o histórico carrega) ──────────────────────────────

export function HistorySkeleton() {
    const block = (h: string, cls = '') => (
        <div className={cn('rounded-2xl border border-border bg-card p-5 shadow-card', cls)}>
            <Skeleton className="h-4 w-40 rounded-md" />
            <Skeleton className="mt-2 h-3 w-64 max-w-full rounded-md" />
            <Skeleton className={cn('mt-5 w-full rounded-xl', h)} />
        </div>
    );
    return (
        <div className="grid gap-5 lg:grid-cols-12" aria-busy="true" aria-label="Carregando análises">
            {block('h-56', 'lg:col-span-8')}
            {block('h-56', 'lg:col-span-4')}
            {block('h-60', 'lg:col-span-8')}
            {block('h-60', 'lg:col-span-4')}
        </div>
    );
}
