import type { Insight } from '@/components/panel';

/** Espelha App\Services\Analytics\OwnerDashboardService (valores em centavos). */

export interface Totals {
    revenue: number;
    orders: number;
    avg_ticket: number;
    customers: number;
    delivery_fees: number;
    discounts: number;
}

export interface TodayData {
    date: string;
    now: string;
    weekday: string;
    totals: Totals;
    compare: Totals;
    deltas: { revenue: number | null; orders: number | null; avg_ticket: number | null; customers: number | null };
    hourly: { hour: number; label: string; today: number | null; typical: number | null; orders: number }[];
    typical_total: number | null;
    typical_samples: number;
    projection: number | null;
    projection_basis: 'pace' | 'typical' | 'closed' | null;
}

export interface LiveData {
    board: {
        total: number;
        by_status: { name: string; color: string; count: number }[];
        oldest: { id: number; order_number: number | string; customer: string | null; minutes: number } | null;
    };
    recent: {
        id: number;
        order_number: number | string;
        customer_name: string | null;
        total: number;
        order_type: string | null;
        payment_method: string | null;
        created_at: string;
        status: { name: string; color: string };
    }[];
}

export interface ChecklistData {
    steps: { key: string; title: string; description: string; href: string; done: boolean; external?: boolean }[];
    done: number;
    total: number;
    percent: number;
}

export interface TopProduct {
    product_id: number | null;
    name: string;
    qty: number;
    revenue: number;
    share: number;
    image: string | null;
    prev_qty: number;
    qty_growth: number | null;
}

export interface HistoryData {
    generated_at: string;
    daily: { date: string; revenue: number; orders: number }[];
    prev_daily: number[];
    last30: Totals;
    prev30: Totals;
    month: {
        start: string;
        revenue: number;
        orders: number;
        revenue_before: number;
        best_previous_day: number;
        prev_total: number;
        prev_same: number;
        prev_name: string;
        avg_daily_28: number;
        days_in_month: number;
        day: number;
        days_left: number;
        projection: number;
        growth_same_period: number | null;
    };
    heatmap: number[][];
    heatmap_weeks: number;
    top: TopProduct[];
    stagnant: { count: number; items: { id: number; name: string; image: string | null }[] };
    categories: { category: string; qty: number; revenue: number }[];
    customers: {
        total: number;
        new: number;
        returning: number;
        repeat_rate: number;
        top: { name: string; phone: string; orders: number; spent: number }[];
    };
    inactive: { count: number; avg_ticket: number };
    by_type: { key: string; orders: number; revenue: number }[];
    /** label: nome da forma (servidor, com o das formas de extensões). */
    by_payment: { key: string; label?: string; orders: number; revenue: number }[];
    reviews: { total: number; avg: number | null; distribution: Record<string, number> };
    cancel30: { count: number; lost: number; rate: number };
    prep30: number | null;
    items_per_order: number | null;
}

export type Features = Record<string, boolean>;

/**
 * Aviso do topo do Início (servidor: Analytics\Dashboard::alerts, filtro drope_delivery_dashboard_alerts).
 * action = botão que faz POST no caminho do painel e volta para o Início.
 */
export interface DashboardAlert {
    key: string;
    tone: 'danger' | 'warning' | 'info';
    title: string;
    text: string;
    command: string | null;
    note: string | null;
    action: { label: string; href: string } | null;
}

export interface DashboardProps {
    today: TodayData;
    live: LiveData;
    checklist: ChecklistData;
    /** Ausente em telas antigas em cache (sem o servidor novo). */
    alerts?: DashboardAlert[];
    features: Features;
    history?: HistoryData;
    insights?: Insight[];
}
