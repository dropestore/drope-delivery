import { useRealtimeStatus } from '@/lib/realtime';
import { cn } from '@/lib/utils';

const LABEL = { connected: 'Ao vivo', connecting: 'Conectando', offline: 'Sem conexão' } as const;

/**
 * Selo da conexão em tempo real. "Ao vivo": pedidos novos e mudanças chegam
 * na hora, sem botão de atualizar. Quando a conexão volta, as telas buscam de novo.
 */
export function LiveIndicator({ className }: { className?: string }) {
    const status = useRealtimeStatus();
    return (
        <span
            role="status"
            title={status === 'connected' ? 'Conectado: os pedidos chegam na hora' : 'Sem tempo real agora: a tela se atualiza quando a conexão voltar'}
            className={cn(
                'inline-flex h-8 shrink-0 items-center gap-2 rounded-full px-3 text-xs font-semibold whitespace-nowrap',
                status === 'connected' && 'bg-success-soft text-success-text',
                status === 'connecting' && 'bg-warning-soft text-warning-text',
                status === 'offline' && 'bg-muted text-muted-foreground',
                className,
            )}
        >
            <span className={status === 'connected' ? 'live-dot' : 'size-2 rounded-full bg-current'} aria-hidden />
            {LABEL[status]}
        </span>
    );
}
