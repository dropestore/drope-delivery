/**
 * Saldo do cliente na ficha (Wallet\Panel): o que dá para usar agora, por
 * origem, o que está em espera (programa desligado), a validade mais próxima e
 * o extrato, com "Carregar mais".
 *
 * No núcleo é só para leitura. A extensão Cashback usa o mesmo quadro no
 * encaixe customer.wallet e acrescenta as ações: `action` (ex.: "Dar crédito")
 * e `entryAction` (ex.: "Revogar" no crédito que ainda tem saldo).
 *
 *   <CustomerWallet wallet={customer.wallet} />
 */
import { useEffect, useState, type CSSProperties, type ElementType, type ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { Ban, Clock, Hourglass, Plus, ShoppingBag, Undo2 } from 'lucide-react';
import { HelpTip, Section, toneChip, type Tone } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { money } from '@/lib/format';
import { panelJson } from '@/lib/panel';
import { cn } from '@/lib/utils';

export type WalletEntryType = 'credit' | 'debit' | 'refund' | 'expire' | 'revoke';

/** Movimento do extrato (Ledger::movements). */
export interface WalletMovement {
    id: number;
    credit_id: number;
    type: WalletEntryType | string;
    /** Centavos com sinal: crédito e devolução entram (+); uso, vencimento e revogação saem (−). */
    amount: number;
    title: string;
    note: string | null;
    origin: string;
    origin_label: string;
    order_id: number | null;
    order_number: number | null;
    /** Só no crédito: até quando vale. */
    expires_at: string | null;
    user_id: number | null;
    user_name: string | null;
    created_at: string | null;
}

export interface WalletOriginAmount {
    origin: string;
    label: string;
    amount: number;
}

/** customer.wallet da ficha (Wallet\Panel::profile). */
export interface CustomerWalletData {
    balance: number;
    by_origin: WalletOriginAmount[];
    on_hold: WalletOriginAmount[];
    /** O próximo vencimento com saldo (soma o que vence no mesmo dia). */
    next_expiry: { amount: number; at: string } | null;
    movements: { data: WalletMovement[]; has_more: boolean };
    /** GET {more_url}?before=<id> → {data, has_more}. */
    more_url: string;
}

const KIND: Record<string, { icon: ElementType; tone: Tone; sign: '+' | '−' }> = {
    credit: { icon: Plus, tone: 'success', sign: '+' },
    refund: { icon: Undo2, tone: 'success', sign: '+' },
    debit: { icon: ShoppingBag, tone: 'neutral', sign: '−' },
    expire: { icon: Clock, tone: 'warning', sign: '−' },
    revoke: { icon: Ban, tone: 'danger', sign: '−' },
};

function dateBR(iso: string | null, withTime = false): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const day = d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric' });
    return withTime ? `${day}, ${d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}` : day;
}

interface Props {
    wallet: CustomerWalletData;
    title?: ReactNode;
    /** Ação no canto do quadro (a extensão põe "Dar crédito"). */
    action?: ReactNode;
    /** Ação em cada movimento (a extensão põe "Revogar" nos créditos com saldo). */
    entryAction?: (entry: WalletMovement) => ReactNode;
    /** Texto no fim do quadro. */
    footer?: ReactNode;
    className?: string;
    style?: CSSProperties;
}

export function CustomerWallet({ wallet, title, action, entryAction, footer, className, style }: Props) {
    const [entries, setEntries] = useState<WalletMovement[]>(wallet.movements.data);
    const [hasMore, setHasMore] = useState(wallet.movements.has_more);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    // A ficha recarregou (crédito novo, revogado): o extrato volta para a primeira página.
    useEffect(() => {
        setEntries(wallet.movements.data);
        setHasMore(wallet.movements.has_more);
        setError('');
    }, [wallet.movements]);

    async function loadMore() {
        const last = entries[entries.length - 1];
        if (!last || loading) return;
        setLoading(true);
        setError('');
        try {
            const page = await panelJson<{ data: WalletMovement[]; has_more: boolean }>('GET', `${wallet.more_url}?before=${last.id}`);
            setEntries((list) => [...list, ...page.data.filter((e) => !list.some((x) => x.id === e.id))]);
            setHasMore(page.has_more);
        } catch {
            setError('Não foi possível carregar mais movimentos. Tente de novo.');
        } finally {
            setLoading(false);
        }
    }

    const several = wallet.by_origin.length > 1;

    return (
        <Section
            title={
                title ?? (
                    <span className="flex items-center gap-1.5">
                        Saldo
                        <HelpTip>
                            Créditos que o cliente pode usar nos próximos pedidos: cashback, prêmios e crédito dado pela loja. Ele usa no checkout da
                            loja online, em &quot;Usar meu saldo&quot;.
                        </HelpTip>
                    </span>
                )
            }
            action={action}
            className={cn('animate-fade-up stagger', className)}
            style={style}
        >
            <div className="flex flex-wrap items-end justify-between gap-x-4 gap-y-1">
                <div>
                    <p className="text-2xl font-bold tracking-tight text-foreground tabular">{money(wallet.balance)}</p>
                    <p className="text-xs text-muted-foreground">
                        {wallet.balance > 0 ? 'disponível para usar' : 'sem saldo para usar agora'}
                        {wallet.balance > 0 && wallet.next_expiry?.at && dateBR(wallet.next_expiry.at)
                            ? wallet.next_expiry.amount > 0 && wallet.next_expiry.amount < wallet.balance
                                ? ` · ${money(wallet.next_expiry.amount)} vence em ${dateBR(wallet.next_expiry.at)}`
                                : ` · vence em ${dateBR(wallet.next_expiry.at)}`
                            : ''}
                    </p>
                </div>
            </div>

            {several && (
                <ul className="mt-3 flex flex-wrap gap-1.5" aria-label="Saldo por origem">
                    {wallet.by_origin.map((o) => (
                        <li key={o.origin} className="rounded-full bg-muted px-2.5 py-1 text-xs text-muted-foreground">
                            {o.label} <strong className="font-semibold text-foreground tabular">{money(o.amount)}</strong>
                        </li>
                    ))}
                </ul>
            )}

            {wallet.on_hold.length > 0 && (
                <p className={cn('mt-3 flex items-start gap-2 rounded-lg px-3 py-2 text-xs leading-relaxed', toneChip.warning)}>
                    <Hourglass className="mt-0.5 size-3.5 shrink-0" />
                    <span>
                        Em espera:{' '}
                        {wallet.on_hold.map((o, i) => (
                            <span key={o.origin}>
                                {i > 0 ? ', ' : ''}
                                <strong className="tabular">{money(o.amount)}</strong> de {o.label}
                            </span>
                        ))}
                        . O programa está desligado: o saldo fica guardado e volta a valer quando ele for ligado de novo.
                    </span>
                </p>
            )}

            {entries.length > 0 ? (
                <ul className="mt-4 divide-y divide-border border-t border-border" aria-label="Movimentos do saldo">
                    {entries.map((e) => {
                        const kind = KIND[e.type] ?? KIND.debit;
                        const Icon = kind.icon;
                        const details = [
                            e.type === 'credit' ? e.origin_label : null,
                            dateBR(e.created_at, true),
                            e.user_name ? `por ${e.user_name}` : null,
                            e.type === 'credit' && e.expires_at ? `vale até ${dateBR(e.expires_at)}` : null,
                        ].filter(Boolean);
                        const extra = entryAction?.(e);
                        return (
                            <li key={e.id} className="flex items-start gap-3 py-3">
                                <span className={cn('mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-lg', toneChip[kind.tone])}>
                                    <Icon className="size-4" />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <p className="text-sm font-medium break-words text-foreground">
                                        {e.order_id ? (
                                            <Link href={`/dashboard/orders/${e.order_id}`} className="hover:underline">
                                                {e.title}
                                            </Link>
                                        ) : (
                                            e.title
                                        )}
                                    </p>
                                    <p className="mt-0.5 text-xs text-muted-foreground">{details.join(' · ')}</p>
                                    {e.note && <p className="mt-1 text-xs break-words text-muted-foreground italic">{e.note}</p>}
                                    {extra && <div className="mt-1.5">{extra}</div>}
                                </div>
                                <span
                                    className={cn(
                                        'shrink-0 text-sm font-semibold tabular',
                                        kind.sign === '+' ? 'text-success-text' : e.type === 'debit' ? 'text-foreground' : 'text-muted-foreground',
                                    )}
                                >
                                    {kind.sign} {money(Math.abs(e.amount))}
                                </span>
                            </li>
                        );
                    })}
                </ul>
            ) : (
                <p className="mt-4 text-sm text-muted-foreground">Nenhum movimento ainda.</p>
            )}

            {error && <p className="mt-2 text-xs text-danger-text">{error}</p>}
            {hasMore && (
                <Button variant="ghost" size="sm" className="mt-2 w-full" onClick={loadMore} disabled={loading}>
                    {loading ? 'Carregando...' : 'Carregar mais'}
                </Button>
            )}
            {footer && <div className="mt-3 text-xs leading-relaxed text-muted-foreground">{footer}</div>}
        </Section>
    );
}
