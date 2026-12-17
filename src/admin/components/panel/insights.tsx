import { Link } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    BadgePercent,
    CalendarClock,
    Clock,
    Flame,
    Gift,
    Image,
    Lightbulb,
    MessageCircle,
    Moon,
    Package,
    Repeat,
    Rocket,
    ShieldAlert,
    Sparkles,
    Star,
    Target,
    TrendingDown,
    TrendingUp,
    Truck,
    Users,
    Wallet,
    Zap,
    type LucideIcon,
} from 'lucide-react';
import { cn } from '@/lib/utils';
import { toneSolid, type Tone } from './tone';

export interface Insight {
    id: string;
    tone: Tone;
    icon?: string;
    title: string;
    message: string;
    action?: { label: string; href: string } | null;
    /** Número de destaque opcional (ex.: "+18%", "R$ 1,2 mil") */
    metric?: string | null;
}

const ICONS: Record<string, LucideIcon> = {
    'trending-up': TrendingUp,
    'trending-down': TrendingDown,
    clock: Clock,
    image: Image,
    users: Users,
    ticket: BadgePercent,
    star: Star,
    whatsapp: MessageCircle,
    alert: AlertTriangle,
    rocket: Rocket,
    flame: Flame,
    moon: Moon,
    package: Package,
    wallet: Wallet,
    truck: Truck,
    calendar: CalendarClock,
    target: Target,
    sparkles: Sparkles,
    repeat: Repeat,
    gift: Gift,
    zap: Zap,
    shield: ShieldAlert,
};

export function insightIcon(key?: string): LucideIcon {
    return (key && ICONS[key]) || Lightbulb;
}

/**
 * Lista de dicas/insights em linguagem simples, cada uma com uma ação.
 * Para duas colunas: className="grid gap-x-8 xl:grid-cols-2 xl:[&>li:nth-child(2)]:border-t-0 xl:[&>li:nth-child(2)]:pt-0".
 */
export function InsightList({ insights, className, limit }: { insights: Insight[]; className?: string; limit?: number }) {
    const list = limit ? insights.slice(0, limit) : insights;
    return (
        <ul className={cn('flex flex-col', className)}>
            {list.map((ins, i) => (
                <InsightItem key={ins.id} insight={ins} index={i} />
            ))}
        </ul>
    );
}

export function InsightItem({ insight, index = 0 }: { insight: Insight; index?: number }) {
    return (
        <li
            className="group/ins flex gap-4 border-t border-border py-4 first:border-t-0 first:pt-0 animate-fade-in stagger"
            style={{ ['--i' as string]: index }}
        >
            {/* Número em destaque (cor = tom da dica); sem número, um traço colorido marca o tom */}
            <div className="w-16 shrink-0 pt-0.5">
                {insight.metric ? (
                    <span
                        className={cn(
                            'block leading-tight font-semibold tracking-tight tabular-nums',
                            // Números curtos ("-22%") ficam grandes; textos maiores ("8 de 19") diminuem para caber sem cortar.
                            insight.metric.length <= 4 ? 'text-xl' : insight.metric.length <= 7 ? 'text-base' : 'text-sm break-words',
                            TONE_TEXT[insight.tone],
                        )}
                    >
                        {insight.metric}
                    </span>
                ) : (
                    <span className={cn('mt-1.5 block h-1 w-6 rounded-full', toneSolid[insight.tone])} aria-hidden />
                )}
            </div>
            <div className="min-w-0 flex-1">
                <p className="text-sm leading-snug font-semibold text-foreground">{insight.title}</p>
                <p className="mt-1 text-[0.8rem] leading-relaxed text-muted-foreground">{insight.message}</p>
                {insight.action && (
                    <Link
                        href={insight.action.href}
                        className="mt-2 inline-flex items-center gap-1 text-[0.8rem] font-semibold text-foreground underline-offset-4 hover:underline"
                    >
                        {insight.action.label}
                        <ArrowRight className="size-3.5 transition-transform group-hover/ins:translate-x-0.5" />
                    </Link>
                )}
            </div>
        </li>
    );
}

const TONE_TEXT: Record<Tone, string> = {
    brand: 'text-brand-text',
    success: 'text-success-text',
    warning: 'text-warning-text',
    danger: 'text-danger-text',
    info: 'text-info-text',
    violet: 'text-violet-text',
    neutral: 'text-foreground',
};
