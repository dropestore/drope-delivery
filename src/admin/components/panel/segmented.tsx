import type { ElementType, ReactNode } from 'react';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';

export interface SegmentOption<T extends string> {
    value: T;
    label: ReactNode;
    icon?: ElementType;
    count?: number;
}

/** Controle segmentado (filtros rápidos) com indicador deslizante. */
export function Segmented<T extends string>({
    value,
    onChange,
    options,
    className,
    size = 'default',
}: {
    value: T;
    onChange: (v: T) => void;
    options: SegmentOption<T>[];
    className?: string;
    size?: 'sm' | 'default';
}) {
    return (
        <Tabs value={value} onValueChange={(v) => onChange(v as T)} className="gap-0">
            <TabsList className={className}>
                {options.map((o) => {
                    const Icon = o.icon;
                    return (
                        <TabsTrigger key={o.value} value={o.value} className={cn(size === 'sm' && 'h-7 px-2.5 text-xs')}>
                            {Icon && <Icon />}
                            {o.label}
                            {o.count !== undefined && (
                                <span className="ml-0.5 rounded-full bg-foreground/8 px-1.5 text-[10px] font-bold tabular-nums">{o.count}</span>
                            )}
                        </TabsTrigger>
                    );
                })}
            </TabsList>
        </Tabs>
    );
}
