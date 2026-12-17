import type { CSSProperties } from 'react';
import { Deferred, usePage, usePoll } from '@inertiajs/react';
import OwnerLayout from '@/layouts/OwnerLayout';
import type { StoreStatusData } from '@/layouts/shell/StoreStatus';
import type { PageProps } from '@/types';
import { Slot } from '@/app/slots';
import { DashboardHero } from '@/components/dashboard/hero';
import { DayPaceChart, LiveBoard } from '@/components/dashboard/live';
import { SetupChecklist } from '@/components/dashboard/checklist';
import { DashboardAlerts } from '@/components/dashboard/alerts';
import {
    ChannelsCard,
    CustomersCard,
    HistorySkeleton,
    InsightsPanel,
    MonthCard,
    PaymentsCard,
    PeakHeatmap,
    ReviewsCard,
    TopProducts,
    Trend30,
} from '@/components/dashboard/history';
import type { DashboardProps } from '@/components/dashboard/types';

// Entrada escalonada. O className recebido é mesclado (o spread não pode sobrescrever o layout do grid).
const enter = (i: number, className = '') => ({
    className: `animate-fade-up stagger min-w-0 ${className}`.trim(),
    style: { ['--i' as string]: i } as CSSProperties,
});

export default function Dashboard({ today, live, checklist, alerts, features, history, insights }: DashboardProps) {
    const { auth, store_status } = usePage<PageProps & { store_status?: StoreStatusData | null }>().props;

    // Atualiza "hoje", "agora na loja" e os avisos do topo a cada minuto (só esses dados são recalculados).
    usePoll(60_000, { only: ['today', 'live', 'alerts'] });

    return (
        <OwnerLayout title="Início">
            <div className="flex flex-col gap-5">
                <DashboardHero userName={auth.user?.name} today={today} status={store_status ?? null} />

                <DashboardAlerts alerts={alerts} />

                <SetupChecklist checklist={checklist} />

                <div className="grid gap-5 lg:grid-cols-12">
                    <div {...enter(2, 'lg:col-span-8')}>
                        <DayPaceChart today={today} />
                    </div>
                    <div {...enter(3, 'lg:col-span-4')}>
                        <LiveBoard live={live} />
                    </div>
                </div>

                <Deferred data={['history', 'insights']} fallback={<HistorySkeleton />}>
                    {history && insights ? (
                        <>
                            <div className="grid gap-5 lg:grid-cols-12">
                                <div {...enter(0, 'lg:col-span-8')}>
                                    <InsightsPanel insights={insights} />
                                </div>
                                <div {...enter(1, 'lg:col-span-4')}>
                                    <MonthCard h={history} />
                                </div>
                            </div>

                            <div className="grid gap-5 lg:grid-cols-12">
                                <div {...enter(2, 'lg:col-span-8')}>
                                    <Trend30 h={history} />
                                </div>
                                <div {...enter(3, 'lg:col-span-4')}>
                                    <ChannelsCard h={history} />
                                </div>
                            </div>

                            <div className="grid gap-5 lg:grid-cols-12">
                                <div {...enter(4, 'lg:col-span-5')}>
                                    <TopProducts h={history} />
                                </div>
                                <div {...enter(5, 'lg:col-span-7')}>
                                    <PeakHeatmap h={history} />
                                </div>
                            </div>

                            <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
                                <div {...enter(6)}>
                                    <CustomersCard h={history} features={features} />
                                </div>
                                <div {...enter(7)}>
                                    <PaymentsCard h={history} />
                                </div>
                                <div {...enter(8, 'md:col-span-2 xl:col-span-1')}>
                                    <ReviewsCard h={history} />
                                </div>
                            </div>

                            <Slot name="dashboard.after" />
                        </>
                    ) : (
                        <HistorySkeleton />
                    )}
                </Deferred>
            </div>
        </OwnerLayout>
    );
}
