import { useId, useState, type CSSProperties } from 'react';
import { router } from '@inertiajs/react';
import { BellOff } from 'lucide-react';
import { HelpTip, Section } from '@/components/panel';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';

/** customer.marketing (Crm\OptOut::describe). */
export interface MarketingState {
    opted_out: boolean;
    opted_out_at: string | null;
    opted_in_at: string | null;
    source: string | null;
    source_label: string | null;
    by: string | null;
    valid_phone: boolean;
}

function when(iso: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const date = d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric' });
    return `${date} às ${d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}`;
}

/** Ficha do cliente: "Não quer receber promoções" (SAIR / VOLTAR no WhatsApp ou aqui). */
export function MarketingOptOut({ customerId, state, style }: { customerId: number; state: MarketingState; style?: CSSProperties }) {
    const id = useId();
    const [saving, setSaving] = useState(false);

    function change(optedOut: boolean) {
        setSaving(true);
        router.patch(
            `/dashboard/customers/${customerId}/marketing`,
            { opted_out: optedOut },
            { preserveScroll: true, onFinish: () => setSaving(false) },
        );
    }

    const by = state.by ? ` (${state.by})` : '';
    const record = state.opted_out
        ? `Desde ${when(state.opted_out_at)}, ${state.source_label ?? ''}${by}.`
        : state.opted_in_at
          ? `Voltou a receber em ${when(state.opted_in_at)}, ${state.source_label ?? ''}${by}.`
          : 'Recebe promoções. Se responder SAIR no WhatsApp, sai sozinho daqui.';

    return (
        <Section
            title={
                <span className="flex items-center gap-1.5">
                    Promoções no WhatsApp
                    <HelpTip>
                        Quem responde SAIR no WhatsApp da loja para de receber campanhas e promoções (e VOLTAR para voltar). Os avisos dos pedidos
                        continuam chegando.
                    </HelpTip>
                </span>
            }
            icon={BellOff}
            className="animate-fade-up stagger"
            style={style}
        >
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <label htmlFor={id} className="cursor-pointer text-sm font-medium text-foreground">
                        Não quer receber promoções
                    </label>
                    <p className={cn('mt-0.5 text-xs leading-relaxed', state.opted_out ? 'text-warning-text' : 'text-muted-foreground')}>{record}</p>
                </div>
                <Switch
                    id={id}
                    checked={state.opted_out}
                    disabled={saving || !state.valid_phone}
                    onCheckedChange={(v) => change(Boolean(v))}
                    aria-label="Não quer receber promoções"
                />
            </div>
        </Section>
    );
}
