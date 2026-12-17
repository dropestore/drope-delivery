import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { CalendarClock, Check, ChevronDown, DoorClosed, DoorOpen } from 'lucide-react';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

export interface StoreStatusData {
    is_open: boolean;
    force_status: 'open' | 'closed' | null;
    closes_at: string | null;
    opens_at: string | null;
    active_orders: number;
    url: string;
    /** Endereço completo da vitrine (domínio próprio quando está no ar). */
    public_url?: string | null;
    /** Contadores do menu além de active_orders (filtro drope_delivery_nav_badges): chave do "badge" do item → número. */
    badges?: Record<string, number>;
}

function describe(s: StoreStatusData): string {
    if (s.force_status === 'open') return 'Aberta manualmente, ignorando os horários.';
    if (s.force_status === 'closed') return 'Fechada manualmente. Ninguém consegue pedir.';
    // closes_at já desconta a margem antes de fechar: é a hora do último pedido.
    if (s.is_open) return s.closes_at ? `Seguindo os horários. Pedidos até ${s.closes_at}.` : 'Seguindo os horários cadastrados.';
    if (s.opens_at) {
        const d = new Date(s.opens_at);
        const sameDay = d.toDateString() === new Date().toDateString();
        const when = sameDay
            ? `hoje às ${d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}`
            : d.toLocaleDateString('pt-BR', { weekday: 'long' }) + ' às ' + d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
        return `Fora do horário. Abre ${when}.`;
    }
    return 'Fora do horário de funcionamento.';
}

/** Pílula "Aberta/Fechada" com opções para abrir/fechar a loja na hora. */
export function StoreStatusControl({ status, compact }: { status: StoreStatusData; compact?: boolean }) {
    const [open, setOpen] = useState(false);
    const [saving, setSaving] = useState<string | null>(null);
    // Abrir e fechar na hora é de quem atende pedidos; a tela de horários é só de quem gerencia a loja.
    const canEditHours = usePage<PageProps>().props.auth?.user?.can?.manage !== false;

    function apply(force: 'open' | 'closed' | null) {
        setSaving(force ?? 'auto');
        router.patch(
            '/dashboard/store/force-status',
            { force_status: force },
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => {
                    setSaving(null);
                    setOpen(false);
                },
            },
        );
    }

    const options: { key: 'auto' | 'open' | 'closed'; value: 'open' | 'closed' | null; title: string; text: string; icon: typeof DoorOpen }[] = [
        {
            key: 'auto',
            value: null,
            title: 'Seguir meus horários',
            text: 'Abre e fecha sozinha conforme os horários cadastrados.',
            icon: CalendarClock,
        },
        { key: 'open', value: 'open', title: 'Abrir agora', text: 'Fica aberta até você mudar de novo.', icon: DoorOpen },
        { key: 'closed', value: 'closed', title: 'Fechar agora', text: 'Pausa os pedidos online imediatamente.', icon: DoorClosed },
    ];
    const current = status.force_status ?? 'auto';

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger
                render={
                    <button
                        type="button"
                        className={cn(
                            'group inline-flex h-10 shrink-0 items-center gap-2 rounded-xl border px-3 text-sm font-semibold whitespace-nowrap transition-colors',
                            status.is_open
                                ? 'border-success/30 bg-success-soft text-success-text hover:border-success/50'
                                : 'border-danger/25 bg-danger-soft text-danger-text hover:border-danger/45',
                        )}
                    />
                }
            >
                <span className={cn('live-dot', status.is_open ? 'text-success' : 'text-danger')} />
                {!compact && <span>{status.is_open ? 'Loja aberta' : 'Loja fechada'}</span>}
                {compact && <span>{status.is_open ? 'Aberta' : 'Fechada'}</span>}
                <ChevronDown className="size-3.5 opacity-70 transition-transform group-aria-expanded:rotate-180" />
            </PopoverTrigger>
            <PopoverContent align="end" className="w-80 p-2">
                <div className="px-3 pt-2 pb-3">
                    <p className="text-sm font-semibold text-foreground">
                        {status.is_open ? 'Sua loja está recebendo pedidos' : 'Sua loja não está recebendo pedidos'}
                    </p>
                    <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">{describe(status)}</p>
                </div>
                <div className="flex flex-col gap-1">
                    {options.map((o) => {
                        const Icon = o.icon;
                        const selected = current === o.key;
                        return (
                            <button
                                key={o.key}
                                type="button"
                                disabled={saving !== null}
                                onClick={() => apply(o.value)}
                                className={cn(
                                    'flex items-start gap-3 rounded-xl px-3 py-2.5 text-left transition-colors disabled:opacity-60',
                                    selected ? 'bg-muted' : 'hover:bg-muted/60',
                                )}
                            >
                                <Icon className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                <span className="min-w-0 flex-1">
                                    <span className="block text-sm font-semibold text-foreground">{o.title}</span>
                                    <span className="block text-xs text-muted-foreground">{o.text}</span>
                                </span>
                                {selected && <Check className="mt-0.5 size-4 shrink-0 text-brand" />}
                                {saving === o.key && (
                                    <span className="mt-1 size-3.5 animate-spin rounded-full border-2 border-muted-foreground/30 border-t-foreground" />
                                )}
                            </button>
                        );
                    })}
                </div>
                {canEditHours && (
                    <Link
                        href="/dashboard/store/hours"
                        className="mt-1 block rounded-xl px-3 py-2 text-xs font-semibold text-brand-text hover:underline"
                        onClick={() => setOpen(false)}
                    >
                        Editar horários de funcionamento →
                    </Link>
                )}
            </PopoverContent>
        </Popover>
    );
}
