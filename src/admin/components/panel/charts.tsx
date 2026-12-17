/**
 * Gráficos do painel. Regras (ver skill de dataviz):
 *  - cores por papel, via tokens CSS (funcionam no claro e no escuro);
 *  - marcas finas: linhas 2px, barras ≤ 24px com ponta arredondada de 4–6px;
 *  - grade discreta (hairline), sem eixo duplo;
 *  - textos sempre em tokens de texto, nunca na cor da série;
 *  - tooltip em todo gráfico.
 */
import { useEffect, useId, useMemo, useState, type ReactNode } from 'react';
import {
    Area,
    AreaChart,
    Bar,
    BarChart,
    CartesianGrid,
    Cell,
    Pie,
    PieChart,
    ReferenceLine,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { cn } from '@/lib/utils';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Row = Record<string, any>;

export const SERIES = ['var(--chart-1)', 'var(--chart-2)', 'var(--chart-3)', 'var(--chart-4)', 'var(--chart-5)', 'var(--chart-6)'];

const axisTick = { fill: 'var(--chart-axis)', fontSize: 11, fontWeight: 500 };

// ─── Tooltip ────────────────────────────────────────────────────────────────

interface TooltipRow {
    color?: string;
    label: ReactNode;
    value: ReactNode;
    dashed?: boolean;
}

export function ChartTooltipCard({ title, rows, footer }: { title?: ReactNode; rows: TooltipRow[]; footer?: ReactNode }) {
    return (
        <div className="min-w-40 rounded-xl border border-border bg-popover/95 px-3 py-2.5 text-xs shadow-float backdrop-blur-md">
            {title && <p className="mb-1.5 font-semibold text-foreground">{title}</p>}
            <div className="flex flex-col gap-1">
                {rows.map((r, i) => (
                    <div key={i} className="flex items-center justify-between gap-4">
                        <span className="flex items-center gap-1.5 text-muted-foreground">
                            {r.color && (
                                <span
                                    className={cn('inline-block h-2 w-2 rounded-full', r.dashed && 'h-0.5 w-3 rounded-none')}
                                    style={{ background: r.color }}
                                />
                            )}
                            {r.label}
                        </span>
                        <span className="font-semibold text-foreground tabular-nums">{r.value}</span>
                    </div>
                ))}
            </div>
            {footer && <div className="mt-1.5 border-t border-border pt-1.5 text-muted-foreground">{footer}</div>}
        </div>
    );
}

// ─── Legenda ────────────────────────────────────────────────────────────────

export function ChartLegend({ items, className }: { items: { label: ReactNode; color: string; dashed?: boolean }[]; className?: string }) {
    return (
        <div className={cn('flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-muted-foreground', className)}>
            {items.map((it, i) => (
                <span key={i} className="inline-flex items-center gap-1.5">
                    {it.dashed ? (
                        <span className="inline-block h-0 w-3.5 border-t-2 border-dashed" style={{ borderColor: it.color }} />
                    ) : (
                        <span className="inline-block size-2.5 rounded-full" style={{ background: it.color }} />
                    )}
                    {it.label}
                </span>
            ))}
        </div>
    );
}

// ─── Área (tendência no tempo) ──────────────────────────────────────────────

export interface AreaSeries {
    key: string;
    label: string;
    color?: string;
    /** Série de comparação (ex.: período anterior) — tracejada e sem preenchimento. */
    dashed?: boolean;
}

export function AreaTrend<T extends Row = Row>({
    data,
    xKey,
    series,
    height = 260,
    valueFormat = (n) => String(n),
    axisFormat,
    xTickFormat,
    tooltipTitle,
    className,
    referenceX,
    referenceLabel,
}: {
    data: T[];
    xKey: string;
    series: AreaSeries[];
    /** Número em px, ou '100%' para ocupar o contêiner (que precisa ter altura definida). */
    height?: number | string;
    valueFormat?: (n: number) => string;
    axisFormat?: (n: number) => string;
    xTickFormat?: (v: string) => string;
    tooltipTitle?: (row: T) => ReactNode;
    className?: string;
    /** Linha vertical de referência (ex.: "agora"). */
    referenceX?: string;
    referenceLabel?: string;
}) {
    const id = useId().replace(/:/g, '');
    // Perto do começo (logo depois da meia-noite) o texto vai para a direita da linha: à esquerda, cairia em cima do eixo.
    const referenceAtStart = referenceX !== undefined && data.findIndex((row) => row[xKey] === referenceX) < data.length * 0.2;
    return (
        <div className={cn('w-full', className)} style={{ height }}>
            {/* Tamanho inicial: sem ele o recharts avisa "width(-1) and height(-1)" antes de medir o cartão. */}
            <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 320, height: typeof height === 'number' ? height : 260 }}>
                <AreaChart data={data} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                    <defs>
                        {series.map((s, i) => (
                            <linearGradient key={s.key} id={`ag-${id}-${i}`} x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stopColor={s.color ?? SERIES[i]} stopOpacity={0.12} />
                                <stop offset="95%" stopColor={s.color ?? SERIES[i]} stopOpacity={0} />
                            </linearGradient>
                        ))}
                    </defs>
                    <CartesianGrid vertical={false} stroke="var(--chart-grid)" />
                    <XAxis
                        dataKey={xKey}
                        tickLine={false}
                        axisLine={false}
                        tick={axisTick}
                        tickMargin={10}
                        minTickGap={24}
                        tickFormatter={xTickFormat}
                    />
                    <YAxis
                        tickLine={false}
                        axisLine={false}
                        tick={axisTick}
                        width={axisFormat ? 72 : 40}
                        tickFormatter={(v: number) => (axisFormat ?? valueFormat)(v)}
                        allowDecimals={false}
                    />
                    <Tooltip
                        cursor={{
                            stroke: 'var(--muted-foreground)',
                            strokeOpacity: 0.35,
                            strokeWidth: 1,
                        }}
                        content={({ active, payload }) => {
                            if (!active || !payload?.length) return null;
                            const row = payload[0].payload as T;
                            return (
                                <ChartTooltipCard
                                    title={tooltipTitle ? tooltipTitle(row) : String(row[xKey])}
                                    rows={series.map((s, i) => ({
                                        color: s.color ?? SERIES[i],
                                        dashed: s.dashed,
                                        label: s.label,
                                        value: row[s.key] === null || row[s.key] === undefined ? '-' : valueFormat(Number(row[s.key])),
                                    }))}
                                />
                            );
                        }}
                    />
                    {referenceX !== undefined && (
                        <ReferenceLine
                            x={referenceX}
                            stroke="var(--foreground)"
                            strokeOpacity={0.35}
                            strokeDasharray="3 3"
                            label={
                                referenceLabel
                                    ? {
                                          value: referenceLabel,
                                          position: referenceAtStart ? 'insideTopLeft' : 'insideTopRight',
                                          fill: 'var(--muted-foreground)',
                                          fontSize: 11,
                                          fontWeight: 600,
                                      }
                                    : undefined
                            }
                        />
                    )}
                    {series.map((s, i) => (
                        <Area
                            key={s.key}
                            type="monotone"
                            dataKey={s.key}
                            name={s.label}
                            stroke={s.color ?? SERIES[i]}
                            strokeWidth={s.dashed ? 1.5 : 2.25}
                            strokeDasharray={s.dashed ? '5 4' : undefined}
                            strokeOpacity={s.dashed ? 0.7 : 1}
                            fill={s.dashed ? 'transparent' : `url(#ag-${id}-${i})`}
                            dot={false}
                            activeDot={
                                s.dashed
                                    ? false
                                    : {
                                          r: 4.5,
                                          strokeWidth: 2,
                                          stroke: 'var(--card)',
                                          fill: s.color ?? SERIES[i],
                                      }
                            }
                            animationDuration={900}
                            animationEasing="ease-out"
                        />
                    ))}
                </AreaChart>
            </ResponsiveContainer>
        </div>
    );
}

// ─── Colunas (ex.: pedidos por hora) ────────────────────────────────────────

export function ColumnChart<T extends Row = Row>({
    data,
    xKey,
    yKey,
    height = 220,
    valueFormat = (n) => String(n),
    xTickFormat,
    tooltipTitle,
    highlight = 'max',
    color = 'var(--chart-1)',
    className,
    valueLabel = 'Valor',
    axisFormat,
}: {
    data: T[];
    xKey: string;
    yKey: string;
    height?: number;
    valueFormat?: (n: number) => string;
    xTickFormat?: (v: string) => string;
    tooltipTitle?: (row: T) => ReactNode;
    /** 'max' destaca o(s) maior(es) valor(es); 'all' pinta tudo igual; array = índices destacados. */
    highlight?: 'max' | 'all' | number[];
    color?: string;
    className?: string;
    valueLabel?: string;
    /** Formato curto para o eixo Y (ex.: moneyCompact). Padrão: valueFormat. */
    axisFormat?: (n: number) => string;
}) {
    const max = useMemo(() => Math.max(0, ...data.map((d) => Number(d[yKey] ?? 0))), [data, yKey]);
    const isHi = (row: T, i: number) => {
        if (highlight === 'all') return true;
        if (Array.isArray(highlight)) return highlight.includes(i);
        const v = Number(row[yKey] ?? 0);
        return max > 0 && v >= max * 0.8;
    };
    return (
        <div className={cn('w-full', className)} style={{ height }}>
            <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 320, height }}>
                <BarChart data={data} margin={{ top: 8, right: 4, left: 0, bottom: 0 }} barCategoryGap="22%">
                    <CartesianGrid vertical={false} stroke="var(--chart-grid)" />
                    <XAxis
                        dataKey={xKey}
                        tickLine={false}
                        axisLine={false}
                        tick={axisTick}
                        tickMargin={8}
                        tickFormatter={xTickFormat}
                        interval="preserveStartEnd"
                        minTickGap={8}
                    />
                    <YAxis
                        tickLine={false}
                        axisLine={false}
                        tick={axisTick}
                        width={axisFormat ? 72 : 36}
                        allowDecimals={false}
                        tickFormatter={(v: number) => (axisFormat ?? valueFormat)(v)}
                    />
                    <Tooltip
                        cursor={
                            {
                                fill: 'var(--muted)',
                                opacity: 0.6,
                                radius: 8,
                            } as never
                        }
                        content={({ active, payload }) => {
                            if (!active || !payload?.length) return null;
                            const row = payload[0].payload as T;
                            return (
                                <ChartTooltipCard
                                    title={tooltipTitle ? tooltipTitle(row) : String(row[xKey])}
                                    rows={[
                                        {
                                            color,
                                            label: valueLabel,
                                            value: valueFormat(Number(row[yKey] ?? 0)),
                                        },
                                    ]}
                                />
                            );
                        }}
                    />
                    <Bar dataKey={yKey} radius={[6, 6, 2, 2]} maxBarSize={26} animationDuration={800}>
                        {data.map((row, i) => (
                            <Cell key={i} fill={color} fillOpacity={isHi(row, i) ? 1 : 0.32} />
                        ))}
                    </Bar>
                </BarChart>
            </ResponsiveContainer>
        </div>
    );
}

// ─── Rosca (participação) ───────────────────────────────────────────────────

export interface DonutItem {
    label: string;
    value: number;
    color?: string;
    sublabel?: string;
}

export function Donut({
    items,
    height = 200,
    valueFormat = (n) => String(n),
    centerLabel,
    centerValue,
    className,
    legend = true,
}: {
    items: DonutItem[];
    height?: number;
    valueFormat?: (n: number) => string;
    centerLabel?: ReactNode;
    centerValue?: ReactNode;
    className?: string;
    legend?: boolean;
}) {
    // Máx. 6 fatias — o restante vira "Outros" (regra de paleta validada).
    const normalized = useMemo(() => {
        const sorted = [...items].filter((i) => i.value > 0).sort((a, b) => b.value - a.value);
        if (sorted.length <= 6) return sorted;
        const head = sorted.slice(0, 5);
        const rest = sorted.slice(5).reduce((s, i) => s + i.value, 0);
        return [...head, { label: 'Outros', value: rest, color: 'var(--muted-foreground)' }];
    }, [items]);
    const total = normalized.reduce((s, i) => s + i.value, 0);
    const [active, setActive] = useState<number | null>(null);

    return (
        // Container query: lado a lado só quando o CARD tem espaço (não a tela) — evita legenda espremida em colunas estreitas.
        <div className={cn('@container w-full', className)}>
            <div className="flex flex-col items-center gap-5 @sm:flex-row @sm:items-center">
                <div className="relative shrink-0" style={{ width: height, height }}>
                    <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: height, height }}>
                        <PieChart>
                            <Pie
                                data={normalized}
                                dataKey="value"
                                nameKey="label"
                                innerRadius="78%"
                                outerRadius="100%"
                                paddingAngle={normalized.length > 1 ? 2.5 : 0}
                                cornerRadius={4}
                                stroke="none"
                                animationDuration={900}
                                onMouseEnter={(_, i) => setActive(i)}
                                onMouseLeave={() => setActive(null)}
                            >
                                {normalized.map((it, i) => (
                                    <Cell
                                        key={i}
                                        fill={it.color ?? SERIES[i % SERIES.length]}
                                        opacity={active === null || active === i ? 1 : 0.35}
                                        style={{ transition: 'opacity .2s' }}
                                    />
                                ))}
                            </Pie>
                        </PieChart>
                    </ResponsiveContainer>
                    <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                        {active !== null && normalized[active] ? (
                            <>
                                <span className="max-w-[70%] truncate text-[11px] font-medium text-muted-foreground">{normalized[active].label}</span>
                                <span className="text-lg font-semibold tabular-nums text-foreground">
                                    {total ? Math.round((normalized[active].value / total) * 100) : 0}%
                                </span>
                            </>
                        ) : (
                            <>
                                {centerLabel && <span className="text-[11px] font-medium text-muted-foreground">{centerLabel}</span>}
                                <span className="max-w-[74%] truncate text-base font-semibold tabular-nums text-foreground">
                                    {centerValue ?? valueFormat(total)}
                                </span>
                            </>
                        )}
                    </div>
                </div>
                {legend && (
                    <ul className="flex w-full min-w-0 flex-col gap-2">
                        {normalized.map((it, i) => (
                            <li
                                key={it.label}
                                onMouseEnter={() => setActive(i)}
                                onMouseLeave={() => setActive(null)}
                                className={cn('flex items-center gap-2.5 rounded-lg px-2 py-1 text-sm transition-colors', active === i && 'bg-muted')}
                            >
                                <span
                                    className="size-2.5 shrink-0 rounded-full"
                                    style={{
                                        background: it.color ?? SERIES[i % SERIES.length],
                                    }}
                                />
                                <span className="min-w-0 flex-1 truncate text-foreground">{it.label}</span>
                                <span className="text-xs text-muted-foreground tabular-nums">
                                    {total ? Math.round((it.value / total) * 100) : 0}%
                                </span>
                                <span className="min-w-16 text-right text-xs font-semibold whitespace-nowrap text-foreground tabular-nums">
                                    {valueFormat(it.value)}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </div>
    );
}

// ─── Barras horizontais em lista (ranking) ──────────────────────────────────

export interface BarListItem {
    label: ReactNode;
    value: number;
    /** Texto à direita (se diferente do valor formatado). */
    display?: ReactNode;
    sublabel?: ReactNode;
    href?: string;
    leading?: ReactNode;
}

export function BarList({
    items,
    valueFormat = (n) => String(n),
    color = 'var(--chart-1)',
    className,
    max: maxProp,
    showRank,
}: {
    items: BarListItem[];
    valueFormat?: (n: number) => string;
    color?: string;
    className?: string;
    max?: number;
    showRank?: boolean;
}) {
    const max = maxProp ?? Math.max(1, ...items.map((i) => i.value));
    return (
        <ul className={cn('flex flex-col gap-3.5', className)}>
            {items.map((it, i) => {
                const pct = Math.max(1.5, (it.value / max) * 100);
                return (
                    <li key={i} className="group/bar animate-fade-in stagger" style={{ ['--i' as string]: i }}>
                        <div className="flex items-center gap-3">
                            {showRank && <span className="w-4 shrink-0 text-xs font-semibold text-muted-foreground tabular-nums">{i + 1}</span>}
                            {it.leading && <span className="relative shrink-0">{it.leading}</span>}
                            <div className="relative min-w-0 flex-1">
                                <p className="truncate text-sm font-medium text-foreground">{it.label}</p>
                                {it.sublabel && <p className="truncate text-xs text-muted-foreground">{it.sublabel}</p>}
                            </div>
                            <span className="relative shrink-0 text-sm font-semibold text-foreground tabular-nums">
                                {it.display ?? valueFormat(it.value)}
                            </span>
                        </div>
                        <div className={cn('mt-1.5 h-1.5 overflow-hidden rounded-full bg-muted', showRank && 'ml-7')}>
                            <div
                                className="h-full rounded-full transition-[width] duration-700 ease-[cubic-bezier(0.16,1,0.3,1)]"
                                style={{ width: `${pct}%`, background: color }}
                            />
                        </div>
                    </li>
                );
            })}
        </ul>
    );
}

// ─── Mapa de calor (dia da semana × hora) ───────────────────────────────────

export function Heatmap({
    matrix,
    rowLabels,
    colLabels,
    valueFormat = (n) => String(n),
    cellTitle,
    className,
    color = 'var(--chart-1)',
}: {
    /** matrix[row][col] */
    matrix: number[][];
    rowLabels: string[];
    colLabels: string[];
    valueFormat?: (n: number) => string;
    cellTitle?: (row: number, col: number, value: number) => string;
    className?: string;
    color?: string;
}) {
    const max = Math.max(1, ...matrix.flat());
    const [hover, setHover] = useState<{ r: number; c: number } | null>(null);
    // Com poucas colunas (loja que só abre à noite) cabem todos os rótulos
    const labelEvery = colLabels.length > 12 ? 2 : 1;
    return (
        <div className={cn('w-full', className)}>
            <div className="overflow-x-auto pb-1">
                <div
                    className="inline-grid min-w-full gap-[3px]"
                    style={{
                        gridTemplateColumns: `2.5rem repeat(${colLabels.length}, minmax(14px, 1fr))`,
                    }}
                >
                    <span />
                    {colLabels.map((c, i) => (
                        <span key={i} className="pb-1 text-center text-[10px] font-medium text-muted-foreground tabular-nums">
                            {i % labelEvery === 0 ? c : ''}
                        </span>
                    ))}
                    {matrix.map((row, r) => (
                        <div key={r} className="contents">
                            <span className="flex items-center pr-2 text-[11px] font-medium text-muted-foreground">{rowLabels[r]}</span>
                            {row.map((v, c) => {
                                const t = v / max;
                                const isHover = hover?.r === r && hover?.c === c;
                                return (
                                    <span
                                        key={c}
                                        onMouseEnter={() => setHover({ r, c })}
                                        onMouseLeave={() => setHover(null)}
                                        title={cellTitle ? cellTitle(r, c, v) : `${rowLabels[r]} ${colLabels[c]}: ${valueFormat(v)}`}
                                        className={cn(
                                            // Altura fixa: célula quadrada com poucas horas no eixo ficava enorme
                                            'h-6 rounded-[4px] sm:h-7',
                                            isHover && 'inset-ring-2 inset-ring-foreground/45',
                                        )}
                                        style={{
                                            background:
                                                v === 0 ? 'var(--muted)' : `color-mix(in oklab, ${color} ${Math.round(18 + t * 82)}%, var(--card))`,
                                        }}
                                    />
                                );
                            })}
                        </div>
                    ))}
                </div>
            </div>
            <div className="mt-3 flex items-center justify-between gap-3 text-[11px] text-muted-foreground">
                <span className="min-h-4 font-medium text-foreground">
                    {hover
                        ? cellTitle
                            ? cellTitle(hover.r, hover.c, matrix[hover.r][hover.c])
                            : `${rowLabels[hover.r]} ${colLabels[hover.c]} · ${valueFormat(matrix[hover.r][hover.c])}`
                        : ''}
                </span>
                <span className="flex items-center gap-1.5">
                    menos
                    {[0, 0.25, 0.5, 0.75, 1].map((t) => (
                        <span
                            key={t}
                            className="size-3 rounded-[4px]"
                            style={{
                                background: t === 0 ? 'var(--muted)' : `color-mix(in oklab, ${color} ${Math.round(18 + t * 82)}%, var(--card))`,
                            }}
                        />
                    ))}
                    mais
                </span>
            </div>
        </div>
    );
}

// ─── Anel de progresso ──────────────────────────────────────────────────────

export function RadialProgress({
    value,
    size = 120,
    stroke = 10,
    color = 'var(--brand)',
    children,
    className,
    trackColor = 'var(--muted)',
}: {
    value: number; // 0–100
    size?: number;
    stroke?: number;
    color?: string;
    children?: ReactNode;
    className?: string;
    trackColor?: string;
}) {
    const r = (size - stroke) / 2;
    const c = 2 * Math.PI * r;
    const target = Math.max(0, Math.min(100, value));
    const [v, setV] = useState(0);
    useEffect(() => {
        const id = requestAnimationFrame(() => setV(target));
        return () => cancelAnimationFrame(id);
    }, [target]);
    return (
        <div className={cn('relative inline-flex items-center justify-center', className)} style={{ width: size, height: size }}>
            <svg width={size} height={size} className="-rotate-90">
                <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke={trackColor} strokeWidth={stroke} />
                <circle
                    cx={size / 2}
                    cy={size / 2}
                    r={r}
                    fill="none"
                    stroke={color}
                    strokeWidth={stroke}
                    strokeLinecap="round"
                    strokeDasharray={c}
                    strokeDashoffset={c * (1 - v / 100)}
                    style={{
                        transition: 'stroke-dashoffset 1.2s cubic-bezier(0.16,1,0.3,1)',
                    }}
                />
            </svg>
            <div className="absolute inset-0 flex flex-col items-center justify-center text-center">{children}</div>
        </div>
    );
}
