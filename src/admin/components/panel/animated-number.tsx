import { useEffect, useRef, useState } from 'react';

/** Anima um número de `from` até `value` (count-up). Respeita "reduzir movimento". */
export function useCountUp(value: number, duration = 900): number {
    const [display, setDisplay] = useState(value);
    const fromRef = useRef(0);
    const firstRef = useRef(true);

    useEffect(() => {
        const reduce = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        const from = firstRef.current ? 0 : fromRef.current;
        firstRef.current = false;
        if (reduce || from === value) {
            setDisplay(value);
            fromRef.current = value;
            return;
        }
        let raf = 0;
        const start = performance.now();
        const tick = (now: number) => {
            const t = Math.min(1, (now - start) / duration);
            const eased = 1 - Math.pow(2, -10 * t); // ease-out-expo
            const current = from + (value - from) * (t === 1 ? 1 : eased);
            setDisplay(current);
            if (t < 1) raf = requestAnimationFrame(tick);
            else fromRef.current = value;
        };
        raf = requestAnimationFrame(tick);
        return () => {
            cancelAnimationFrame(raf);
            fromRef.current = value;
        };
    }, [value, duration]);

    return display;
}

export function AnimatedNumber({
    value,
    format = (n) => Math.round(n).toLocaleString('pt-BR'),
    duration,
    className,
}: {
    value: number;
    format?: (n: number) => string;
    duration?: number;
    className?: string;
}) {
    const n = useCountUp(value, duration);
    return <span className={className ? `tabular ${className}` : 'tabular'}>{format(n)}</span>;
}
