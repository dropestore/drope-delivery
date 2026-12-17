import type { ElementType, ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowDownRight, ArrowUpRight, ArrowRight, Minus } from 'lucide-react';
import { cn } from '@/lib/utils';
import { money, moneyCompact, number, percent, duration, signedPercent } from '@/lib/format';
import { AnimatedNumber } from './animated-number';
import { Sparkline } from './sparkline';
import { HelpTip } from './help-tip';
import { toneVar, type Tone } from './tone';

type Format = 'money' | 'moneyCompact' | 'number' | 'percent' | 'duration' | ((n: number) => string);

const formatters: Record<Exclude<Format, (n: number) => string>, (n: number) => string> = {
    money: (n) => money(Math.round(n)),
    moneyCompact: (n) => moneyCompact(Math.round(n)),
    number: (n) => number(Math.round(n)),
    percent: (n) => percent(n),
    duration: (n) => duration(n),
};

interface Props {
    label: ReactNode;
    value: number | null;
    format?: Format;
    icon?: ElementType;
    tone?: Tone;
    /** Variação em % vs. período anterior. */
    delta?: number | null;
    deltaLabel?: string;
    /** Quando "subir" é ruim (ex.: cancelamentos, tempo de preparo). */
    invertDelta?: boolean;
    trend?: number[];
    hint?: ReactNode;
    href?: string;
    footer?: ReactNode;
    className?: string;
    style?: React.CSSProperties;
    emptyText?: string;
}

/** Cartão de indicador (KPI) com número animado, variação e mini-gráfico. */
export function StatCard({
    label, value, format = 'number', icon: Icon, tone = 'brand', delta, deltaLabel, invertDelta,
    trend, hint, href, footer, className, style, emptyText = '-',
}: Props) {
    const fmt = typeof format === 'function' ? format : formatters[format];
    const content = (
        <>
            <div className="flex items-start justify-between gap-3">
                <div className="flex min-w-0 items-center gap-2">
                    {Icon && <Icon className="size-4 shrink-0 text-muted-foreground" strokeWidth={2} />}
                    <span className="text-[0.8rem] font-medium text-muted-foreground">{label}</span>
                    {hint && <HelpTip>{hint}</HelpTip>}
                </div>
                {href && <ArrowRight className="size-4 -translate-x-1 text-muted-foreground opacity-0 transition-all duration-300 group-hover/stat:translate-x-0 group-hover/stat:opacity-100" />}
            </div>
            <div className="mt-3 flex flex-wrap items-baseline gap-x-2.5 gap-y-1">
                <span className="text-[1.75rem] leading-none font-bold tracking-tight text-foreground">
                    {value === null ? <span className="text-muted-foreground">{emptyText}</span> : <AnimatedNumber value={value} format={fmt} />}
                </span>
                {delta !== undefined && <DeltaPill delta={delta} invert={invertDelta} />}
            </div>
            {deltaLabel && delta !== undefined && <p className="mt-1.5 text-xs text-muted-foreground">{deltaLabel}</p>}
            {trend && trend.length > 1 && (
                <div className="-mx-1 mt-auto pt-4">
                    <Sparkline data={trend} color={toneVar[tone]} height={36} />
                </div>
            )}
            {footer && <div className="mt-auto pt-3 text-xs text-muted-foreground">{footer}</div>}
        </>
    );

    const cls = cn(
        'group/stat relative flex flex-col overflow-hidden rounded-2xl border border-border bg-card p-5 animate-fade-up stagger',
        href && 'lift cursor-pointer',
        className,
    );

    return href ? (
        <Link href={href} className={cls} style={style}>
            {content}
        </Link>
    ) : (
        <div className={cls} style={style}>
            {content}
        </div>
    );
}

export function DeltaPill({ delta, invert, className }: { delta: number | null; invert?: boolean; className?: string }) {
    if (delta === null || !isFinite(delta)) {
        return <span className={cn('inline-flex items-center text-xs font-medium text-muted-foreground', className)}>novo</span>;
    }
    const flat = Math.abs(delta) < 0.5;
    const up = delta > 0;
    const good = flat ? null : invert ? !up : up;
    const Icon = flat ? Minus : up ? ArrowUpRight : ArrowDownRight;
    return (
        <span
            className={cn(
                'inline-flex items-center gap-0.5 text-xs font-semibold tabular-nums',
                good === null && 'text-muted-foreground',
                good === true && 'text-success-text',
                good === false && 'text-danger-text',
                className,
            )}
        >
            <Icon className="size-3.5" strokeWidth={2.4} />
            {signedPercent(delta)}
        </span>
    );
}
