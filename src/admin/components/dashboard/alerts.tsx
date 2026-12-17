import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Copy, ShieldAlert, TriangleAlert } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast-notification';
import { copyText } from '@/lib/clipboard';
import { cn } from '@/lib/utils';
import type { DashboardAlert } from './types';

const TONES: Record<DashboardAlert['tone'], string> = {
    danger: 'bg-danger-soft text-danger-text',
    warning: 'bg-warning-soft text-warning-text',
    info: 'bg-muted text-foreground',
};

/**
 * Avisos do topo do Início (cartão online pausado por segurança, tarefas em segundo plano
 * paradas, os das extensões). Some sozinho quando o servidor deixa de mandar.
 */
export function DashboardAlerts({ alerts }: { alerts?: DashboardAlert[] }) {
    if (!alerts?.length) return null;
    return (
        <div className="flex flex-col gap-3">
            {alerts.map((alert) => (
                <AlertCard key={alert.key} alert={alert} />
            ))}
        </div>
    );
}

function AlertCard({ alert }: { alert: DashboardAlert }) {
    const [busy, setBusy] = useState(false);
    const Icon = alert.tone === 'danger' ? ShieldAlert : TriangleAlert;

    const run = () => {
        if (!alert.action || busy) return;
        setBusy(true);
        router.post(alert.action.href, {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    const copy = async () => {
        if (!alert.command) return;
        try {
            await copyText(alert.command);
            toast.success('Comando copiado.');
        } catch {
            toast.info(alert.command);
        }
    };

    return (
        <section role="alert" className={cn('flex gap-3 rounded-2xl px-4 py-3.5 sm:px-5', TONES[alert.tone])}>
            <Icon className="mt-0.5 size-5 shrink-0" aria-hidden />
            <div className="min-w-0 flex-1">
                <h2 className="text-sm leading-snug font-bold">{alert.title}</h2>
                <p className="mt-1 text-sm leading-relaxed">{alert.text}</p>
                {alert.command && (
                    <div className="mt-2.5 flex min-w-0 items-start gap-2 rounded-lg bg-background/70 p-2 text-foreground">
                        <code className="min-w-0 flex-1 font-mono text-xs leading-relaxed break-words">{alert.command}</code>
                        <Button type="button" variant="ghost" size="icon" className="size-7 shrink-0" onClick={copy} aria-label="Copiar o comando">
                            <Copy className="size-3.5" />
                        </Button>
                    </div>
                )}
                {alert.note && <p className="mt-2 text-xs leading-relaxed break-words opacity-90">{alert.note}</p>}
                {alert.action && (
                    <Button type="button" size="sm" variant="outline" className="mt-3 bg-background" disabled={busy} onClick={run}>
                        {busy ? 'Aguarde...' : alert.action.label}
                    </Button>
                )}
            </div>
        </section>
    );
}
