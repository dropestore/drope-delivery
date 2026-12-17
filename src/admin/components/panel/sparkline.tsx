import { useId, useMemo } from 'react';
import { cn } from '@/lib/utils';

/** Linha de tendência minimalista (SVG puro, sem dependências). */
export function Sparkline({
    data,
    color = 'var(--brand)',
    height = 40,
    className,
    fill = true,
    strokeWidth = 2,
}: {
    data: number[];
    color?: string;
    height?: number;
    className?: string;
    fill?: boolean;
    strokeWidth?: number;
}) {
    const id = useId().replace(/:/g, '');
    const { line, area } = useMemo(() => buildPath(data, 100, height, strokeWidth), [data, height, strokeWidth]);
    if (!data.length) return null;
    return (
        <svg viewBox={`0 0 100 ${height}`} preserveAspectRatio="none" className={cn('w-full overflow-visible', className)} style={{ height }} aria-hidden>
            <defs>
                <linearGradient id={`sg-${id}`} x1="0" x2="0" y1="0" y2="1">
                    <stop offset="0%" stopColor={color} stopOpacity={0.14} />
                    <stop offset="100%" stopColor={color} stopOpacity={0} />
                </linearGradient>
            </defs>
            {fill && <path d={area} fill={`url(#sg-${id})`} />}
            <path d={line} fill="none" stroke={color} strokeWidth={strokeWidth} strokeLinecap="round" strokeLinejoin="round" vectorEffect="non-scaling-stroke" className="[stroke-dasharray:400] [stroke-dashoffset:400] animate-[draw_1.2s_cubic-bezier(0.16,1,0.3,1)_forwards]" />
            <style>{`@keyframes draw{to{stroke-dashoffset:0}}`}</style>
        </svg>
    );
}

function buildPath(data: number[], w: number, h: number, pad: number) {
    if (data.length === 0) return { line: '', area: '', last: null as [number, number] | null };
    const values = data.length === 1 ? [data[0], data[0]] : data;
    const max = Math.max(...values);
    const min = Math.min(...values);
    const range = max - min || 1;
    const stepX = w / (values.length - 1);
    const pts = values.map((v, i) => [i * stepX, pad + (h - pad * 2) * (1 - (v - min) / range)] as [number, number]);
    // Curva suave (Catmull-Rom → Bézier)
    let d = `M ${pts[0][0]} ${pts[0][1]}`;
    for (let i = 0; i < pts.length - 1; i++) {
        const p0 = pts[i - 1] ?? pts[i];
        const p1 = pts[i];
        const p2 = pts[i + 1];
        const p3 = pts[i + 2] ?? p2;
        const c1x = p1[0] + (p2[0] - p0[0]) / 6;
        const c1y = p1[1] + (p2[1] - p0[1]) / 6;
        const c2x = p2[0] - (p3[0] - p1[0]) / 6;
        const c2y = p2[1] - (p3[1] - p1[1]) / 6;
        d += ` C ${c1x} ${c1y}, ${c2x} ${c2y}, ${p2[0]} ${p2[1]}`;
    }
    const area = `${d} L ${w} ${h} L 0 ${h} Z`;
    return { line: d, area, last: pts[pts.length - 1] };
}
