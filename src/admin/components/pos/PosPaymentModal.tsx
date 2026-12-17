import { useEffect, useMemo, useState, type ElementType } from 'react';
import { router } from '@inertiajs/react';
import { Banknote, Bike, Check, CircleAlert, CreditCard, Loader2, MapPin, QrCode, Wallet } from 'lucide-react';
import type { CartItem, PosDeliveryZone, PosOrderType, PosTable } from '@/types/pos';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Kbd } from '@/components/ui/kbd';
import { Label } from '@/components/ui/label';
import { toast } from '@/components/ui/toast-notification';
import { money, plural } from '@/lib/format';
import { cn, normalizeForSearch } from '@/lib/utils';
import { cartSubtotal, newAttemptKey } from './cart';
import { ORDER_TYPE_OPTIONS, OrderTypePicker, TablePicker } from './PosCartSidebar';
import { useServerQuote } from './useServerQuote';

interface PosPaymentModalProps {
    cart: CartItem[];
    customerName: string;
    customerPhone: string;
    orderType: PosOrderType;
    onOrderTypeChange: (t: PosOrderType) => void;
    tables: PosTable[];
    tableId: number | null;
    onTableChange: (id: number | null) => void;
    /** Formas aceitas no balcão (já filtradas pelo servidor). */
    paymentMethods: string[];
    deliveryZones: PosDeliveryZone[];
    /** Itens, cliente, cupom, desconto e observação (o mesmo corpo da prévia do painel). */
    baseBody: Record<string, unknown>;
    quoteUrl: string;
    submitUrl: string;
    onClose: () => void;
    onSuccess: () => void;
}

type PaymentMethod = 'cash' | 'pix' | 'credit_card' | 'debit_card' | 'card_on_delivery' | 'pix_on_delivery';

const PAYMENT_METHODS: { key: PaymentMethod; label: string; hint: string; Icon: ElementType }[] = [
    { key: 'cash', label: 'Dinheiro', hint: 'Calcula o troco', Icon: Banknote },
    { key: 'pix', label: 'PIX', hint: 'Pago agora', Icon: QrCode },
    { key: 'credit_card', label: 'Crédito', hint: 'Cartão', Icon: CreditCard },
    { key: 'debit_card', label: 'Débito', hint: 'Cartão', Icon: Wallet },
    { key: 'card_on_delivery', label: 'Cartão', hint: 'Na entrega', Icon: Bike },
    { key: 'pix_on_delivery', label: 'PIX', hint: 'Na entrega', Icon: Bike },
];

type SavedAddress = { id: number; street: string; number: string; bairro: string; complement: string };

/** "50,00" / "50.5" vira centavos */
function parseCash(text: string): number {
    const n = parseFloat(text.replace(/\s/g, '').replace(/\.(?=\d{3}(\D|$))/g, '').replace(',', '.'));
    return Number.isFinite(n) && n > 0 ? Math.round(n * 100) : 0;
}

function centsToInput(cents: number): string {
    return (cents / 100).toFixed(2).replace('.', ',');
}

/** Sugestões de valor recebido: exato e as próximas notas redondas. */
function cashSuggestions(total: number): number[] {
    if (total <= 0) return [];
    const set = new Set<number>([total]);
    for (const step of [500, 1000, 2000, 5000, 10000]) set.add(Math.ceil(total / step) * step);
    return [...set].sort((a, b) => a - b).slice(0, 5);
}

const isTypingTarget = (el: EventTarget | null) => el instanceof HTMLElement && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));

/** Nome mostrado na lista: o bairro (áreas por bairro) ou o nome da área. */
const zoneLabel = (z: PosDeliveryZone) => ((z.mode === 'bairro' && z.bairro ? z.bairro : z.name) || '').trim();

export default function PosPaymentModal({
    cart,
    customerName,
    customerPhone,
    orderType,
    onOrderTypeChange,
    tables,
    tableId,
    onTableChange,
    paymentMethods,
    deliveryZones,
    baseBody,
    quoteUrl,
    submitUrl,
    onClose,
    onSuccess,
}: PosPaymentModalProps) {
    const availableMethods = useMemo(() => {
        const allowed = paymentMethods.length > 0 ? paymentMethods : ['cash'];
        return PAYMENT_METHODS.filter(({ key }) => allowed.includes(key));
    }, [paymentMethods]);

    const [paymentMethod, setPaymentMethod] = useState<PaymentMethod>(availableMethods[0]?.key ?? 'cash');
    const [cashPaid, setCashPaid] = useState('');
    const [submitting, setSubmitting] = useState(false);
    // Uma chave por tentativa: tocar duas vezes (ou reenviar depois de uma falha de rede) não duplica o pedido.
    const [attemptKey] = useState(newAttemptKey);

    // Entrega: bairro pela lista de áreas da loja (a taxa vem do servidor). Bairro repetido fica com a taxa menor.
    const zoneOptions = useMemo(() => {
        const byLabel = new Map<string, PosDeliveryZone>();
        for (const z of deliveryZones) {
            const label = zoneLabel(z);
            if (!label) continue;
            const key = normalizeForSearch(label);
            const current = byLabel.get(key);
            if (!current || z.fee < current.fee) byLabel.set(key, z);
        }
        return [...byLabel.values()].sort((a, b) => zoneLabel(a).localeCompare(zoneLabel(b), 'pt-BR'));
    }, [deliveryZones]);
    const [zoneId, setZoneId] = useState<number | null>(null);
    const [addrStreet, setAddrStreet] = useState('');
    const [addrNumber, setAddrNumber] = useState('');
    const [addrBairro, setAddrBairro] = useState('');
    const [addrReference, setAddrReference] = useState('');
    const [savedAddrs, setSavedAddrs] = useState<SavedAddress[]>([]);
    const [loadingAddrs, setLoadingAddrs] = useState(false);

    // Endereços que o cliente já usou (pelo telefone), ao abrir já como entrega ou ao trocar para entrega
    useEffect(() => {
        if (orderType !== 'delivery' || savedAddrs.length > 0) return;
        const phone = customerPhone.replace(/\D/g, '');
        if (phone.length < 10) return;
        let alive = true;
        setLoadingAddrs(true);
        fetch(`/pdv/addresses-by-phone?phone=${encodeURIComponent(phone)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((r) => (r.ok ? r.json() : []))
            .then((data) => alive && setSavedAddrs(Array.isArray(data) ? data : []))
            .catch(() => {})
            .finally(() => alive && setLoadingAddrs(false));
        return () => {
            alive = false;
        };
    }, [orderType]); // eslint-disable-line react-hooks/exhaustive-deps

    function selectAddr(a: SavedAddress) {
        setAddrStreet(a.street || '');
        setAddrNumber(a.number || '');
        setAddrReference(a.complement || '');
        const match = a.bairro ? zoneOptions.find((z) => normalizeForSearch(zoneLabel(z)) === normalizeForSearch(a.bairro)) : undefined;
        if (match) setZoneId(match.id);
        else setAddrBairro(a.bairro || '');
    }

    const delivery = orderType === 'delivery';
    const selectedZone = zoneOptions.find((z) => z.id === zoneId) ?? null;

    const body = useMemo(
        () => ({
            ...baseBody,
            order_type: orderType,
            table_id: orderType === 'dine_in' ? tableId : null,
            payment_method: paymentMethod,
            delivery_zone_id: delivery ? zoneId : null,
            address: delivery
                ? {
                      street: addrStreet.trim(),
                      number: addrNumber.trim(),
                      complement: addrReference.trim(),
                      bairro: selectedZone ? zoneLabel(selectedZone) : addrBairro.trim(),
                  }
                : null,
        }),
        [baseBody, orderType, tableId, paymentMethod, delivery, zoneId, addrStreet, addrNumber, addrReference, addrBairro, selectedZone],
    );
    const { quote, loading: quoteLoading, failed: quoteFailed, validation } = useServerQuote(quoteUrl, cart.length > 0 ? body : null, 300);

    const fresh = !!quote && !quoteLoading;
    const total = fresh ? quote.total : Math.max(0, cartSubtotal(cart) - (quote?.discount ?? 0));
    const blocking = fresh ? quote.errors : [];
    const validationMessage = Object.values(validation)[0] ?? '';

    const cashPaidCents = parseCash(cashPaid);
    const change = cashPaidCents - total;
    const suggestions = useMemo(() => cashSuggestions(total), [total]);
    const itemCount = cart.reduce((s, i) => s + i.quantity, 0);
    const canSubmit = !submitting && cart.length > 0 && !quoteLoading && (quoteFailed || (fresh && quote.valid && !validationMessage));

    const handleSubmit = () => {
        if (!canSubmit) {
            if (blocking[0]) toast.error(blocking[0].message);
            return;
        }
        setSubmitting(true);
        router.post(
            submitUrl,
            {
                ...body,
                // "Troco para": só quando o cliente entrega mais do que o total.
                troco_amount: paymentMethod === 'cash' && cashPaidCents > total ? cashPaidCents : null,
                idempotency_key: attemptKey,
            },
            {
                // Mantém o PDV (e os pedidos em espera) depois do redirect.
                preserveState: true,
                preserveScroll: true,
                onSuccess: (page) => {
                    const errors = (page.props as { errors?: Record<string, string> }).errors ?? {};
                    if (Object.keys(errors).length > 0) return;
                    onSuccess();
                },
                onError: (errors) => {
                    const first = Object.values(errors)[0];
                    toast.error(first ? String(first) : 'Não foi possível criar o pedido. Confira os dados e tente de novo.');
                },
                onFinish: () => setSubmitting(false),
            },
        );
    };

    // Atalhos: 1 a 6 escolhe a forma de pagamento; Ctrl+Enter confirma
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                e.preventDefault();
                handleSubmit();
                return;
            }
            if (e.ctrlKey || e.metaKey || e.altKey || isTypingTarget(e.target)) return;
            const n = Number(e.key);
            if (Number.isInteger(n) && n >= 1 && n <= availableMethods.length) {
                e.preventDefault();
                setPaymentMethod(availableMethods[n - 1].key);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    const orderTypeLabel = ORDER_TYPE_OPTIONS.find((o) => o.value === orderType)?.label ?? '';
    const tableLabel = orderType === 'dine_in' && tableId ? tables.find((t) => t.id === tableId) : null;

    return (
        <Dialog open onOpenChange={(open) => !open && !submitting && onClose()}>
            <DialogContent
                showCloseButton={!submitting}
                className="flex max-h-[min(94dvh,calc(100dvh-2*var(--app-top)-1rem))] flex-col gap-0 overflow-hidden p-0 sm:max-w-xl"
            >
                {/* Cabeçalho */}
                <div className="shrink-0 border-b px-5 pt-5 pb-4 pr-14">
                    <DialogTitle className="text-xl">Receber pagamento</DialogTitle>
                    <DialogDescription className="mt-1">
                        {plural(itemCount, 'item', 'itens')} | {orderTypeLabel}
                        {tableLabel ? ` | Mesa ${tableLabel.number}` : ''}
                        {customerName ? ` | ${customerName}` : ''}
                    </DialogDescription>
                </div>

                <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-5 py-5">
                    {/* Total */}
                    <div className="rounded-2xl bg-subtle p-4 ring-1 ring-border">
                        <p className="flex items-center gap-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Total a receber
                            {quoteLoading && <Loader2 className="size-3.5 animate-spin" aria-label="Calculando" />}
                        </p>
                        <p key={total} className={cn('mt-1 animate-fade-in text-4xl font-bold tracking-tight tabular-nums', !fresh && 'text-muted-foreground')}>
                            {money(total)}
                        </p>
                        {quote && (
                            <dl className="mt-3 space-y-1 border-t border-dashed pt-3 text-sm">
                                <SummaryRow label="Itens" value={money(quote.subtotal)} />
                                {quote.delivery_fee > 0 && <SummaryRow label="Taxa de entrega" value={`+ ${money(quote.delivery_fee)}`} />}
                                {quote.manual_discount > 0 && <SummaryRow label="Desconto" value={`- ${money(quote.manual_discount)}`} success />}
                                {quote.coupon_discount > 0 && quote.coupon && <SummaryRow label={`Cupom ${quote.coupon.code}`} value={`- ${money(quote.coupon_discount)}`} success />}
                                {quote.card_surcharge > 0 && <SummaryRow label="Taxa do cartão" value={`+ ${money(quote.card_surcharge)}`} />}
                            </dl>
                        )}
                        {quoteFailed && <p className="mt-2 text-xs text-muted-foreground">Sem conexão para conferir o total agora. O valor final é conferido ao confirmar.</p>}
                    </div>

                    {/* Tipo do pedido */}
                    <section className="space-y-2.5">
                        <h3 className="text-sm font-semibold">Tipo do pedido</h3>
                        <OrderTypePicker value={orderType} onChange={onOrderTypeChange} />
                        {orderType === 'dine_in' && tables.length > 0 && <TablePicker tables={tables} value={tableId} onChange={onTableChange} />}
                    </section>

                    {/* Endereço de entrega */}
                    {delivery && (
                        <section className="animate-fade-in space-y-3 rounded-2xl border p-4">
                            <h3 className="flex items-center gap-2 text-sm font-semibold">
                                <MapPin className="size-4 text-brand" />
                                Endereço de entrega
                            </h3>

                            {loadingAddrs && <p className="text-xs text-muted-foreground">Buscando endereços do cliente...</p>}
                            {savedAddrs.length > 0 && (
                                <div className="space-y-1.5">
                                    <p className="text-xs text-muted-foreground">Endereços já usados por este cliente:</p>
                                    {savedAddrs.map((a) => {
                                        const selected = addrStreet === (a.street || '') && addrNumber === (a.number || '');
                                        return (
                                            <button
                                                key={a.id}
                                                type="button"
                                                onClick={() => selectAddr(a)}
                                                className={cn(
                                                    'flex w-full items-center gap-2 rounded-xl border px-3 py-2.5 text-left text-sm transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring',
                                                    selected ? 'border-brand bg-brand-soft' : 'hover:bg-subtle',
                                                )}
                                            >
                                                <span className="min-w-0 flex-1 truncate">
                                                    <span className="font-medium">
                                                        {a.street}, {a.number}
                                                    </span>
                                                    <span className="text-muted-foreground"> | {a.bairro}</span>
                                                </span>
                                                {selected && <Check className="size-4 shrink-0 text-brand-text" />}
                                            </button>
                                        );
                                    })}
                                </div>
                            )}
                            {!customerPhone && <p className="text-xs text-muted-foreground">Dica: informe o telefone do cliente para ver os endereços que ele já usou.</p>}

                            <div className="grid grid-cols-[1fr_6rem] gap-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="pos-addr-street">Rua</Label>
                                    <Input id="pos-addr-street" value={addrStreet} onChange={(e) => setAddrStreet(e.target.value)} placeholder="Rua / Avenida" maxLength={150} />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="pos-addr-number">Número</Label>
                                    <Input id="pos-addr-number" value={addrNumber} onChange={(e) => setAddrNumber(e.target.value)} placeholder="Nº" maxLength={20} />
                                </div>
                            </div>
                            <div className="grid gap-2 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="pos-addr-bairro">Bairro</Label>
                                    {zoneOptions.length > 0 ? (
                                        <select
                                            id="pos-addr-bairro"
                                            value={zoneId ?? ''}
                                            onChange={(e) => setZoneId(e.target.value ? Number(e.target.value) : null)}
                                            className="h-10 w-full rounded-xl border border-input bg-card px-3 text-sm text-foreground shadow-card outline-none focus-visible:border-brand focus-visible:ring-4 focus-visible:ring-brand/15"
                                        >
                                            <option value="">Escolha o bairro...</option>
                                            {zoneOptions.map((z) => (
                                                <option key={z.id} value={z.id}>
                                                    {zoneLabel(z)} ({z.fee > 0 ? money(z.fee) : 'grátis'})
                                                </option>
                                            ))}
                                        </select>
                                    ) : (
                                        <Input id="pos-addr-bairro" value={addrBairro} onChange={(e) => setAddrBairro(e.target.value)} placeholder="Bairro" maxLength={100} />
                                    )}
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="pos-addr-ref">Referência</Label>
                                    <Input id="pos-addr-ref" value={addrReference} onChange={(e) => setAddrReference(e.target.value)} placeholder="Ponto de referência" maxLength={150} />
                                </div>
                            </div>
                        </section>
                    )}

                    {/* Forma de pagamento */}
                    <section className="space-y-2.5">
                        <h3 className="text-sm font-semibold">Forma de pagamento</h3>
                        <div role="radiogroup" aria-label="Forma de pagamento" className="grid grid-cols-2 gap-2.5 sm:grid-cols-3">
                            {availableMethods.map(({ key, label, hint, Icon }, i) => {
                                const active = paymentMethod === key;
                                return (
                                    <button
                                        key={key}
                                        type="button"
                                        role="radio"
                                        aria-checked={active}
                                        onClick={() => setPaymentMethod(key)}
                                        className={cn(
                                            'relative flex min-h-24 flex-col items-start justify-between gap-3 rounded-2xl border-2 p-3.5 text-left transition-[background-color,border-color,transform] duration-150 outline-none focus-visible:ring-3 focus-visible:ring-ring active:scale-[0.97]',
                                            active ? 'border-brand bg-brand-soft' : 'border-border bg-card hover:border-foreground/20',
                                        )}
                                    >
                                        <span className={cn('flex size-9 items-center justify-center rounded-xl transition-colors', active ? 'bg-brand text-brand-foreground' : 'bg-muted text-foreground')}>
                                            <Icon className="size-[1.15rem]" />
                                        </span>
                                        <span>
                                            <span className="block text-sm leading-tight font-semibold">{label}</span>
                                            <span className={cn('block text-xs', active ? 'text-brand-text' : 'text-muted-foreground')}>{hint}</span>
                                        </span>
                                        {active ? (
                                            <span className="absolute top-3 right-3 flex size-5 animate-pop items-center justify-center rounded-full bg-brand text-brand-foreground">
                                                <Check className="size-3" strokeWidth={3.5} />
                                            </span>
                                        ) : (
                                            <Kbd className="absolute top-3 right-3 hidden lg:inline-flex">{i + 1}</Kbd>
                                        )}
                                    </button>
                                );
                            })}
                        </div>
                    </section>

                    {/* Troco */}
                    {paymentMethod === 'cash' && (
                        <section className="animate-fade-in space-y-3">
                            <Label htmlFor="pos-cash-paid" className="text-sm">
                                Valor recebido do cliente
                            </Label>
                            <div className="relative">
                                <span className="pointer-events-none absolute top-1/2 left-4 -translate-y-1/2 text-lg font-semibold text-muted-foreground">R$</span>
                                <Input
                                    id="pos-cash-paid"
                                    inputMode="decimal"
                                    autoComplete="off"
                                    value={cashPaid}
                                    onChange={(e) => setCashPaid(e.target.value.replace(/[^\d.,]/g, ''))}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            handleSubmit();
                                        }
                                    }}
                                    placeholder="0,00"
                                    className="h-14 rounded-2xl pl-12 text-2xl font-semibold tabular-nums md:text-2xl"
                                />
                            </div>
                            {suggestions.length > 0 && (
                                <div className="flex flex-wrap gap-2">
                                    {suggestions.map((v) => {
                                        const active = cashPaidCents === v;
                                        return (
                                            <button
                                                key={v}
                                                type="button"
                                                onClick={() => setCashPaid(centsToInput(v))}
                                                aria-pressed={active}
                                                className={cn(
                                                    'h-10 rounded-full border px-4 text-sm font-semibold tabular-nums transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring active:scale-[0.96]',
                                                    active ? 'border-primary bg-primary text-primary-foreground' : 'bg-card hover:bg-muted',
                                                )}
                                            >
                                                {v === total ? 'Valor exato' : money(v)}
                                            </button>
                                        );
                                    })}
                                </div>
                            )}
                            {cashPaidCents > 0 && (
                                <div
                                    role="status"
                                    className={cn('flex animate-fade-in items-center justify-between rounded-2xl px-4 py-3', change >= 0 ? 'bg-success-soft text-success-text' : 'bg-danger-soft text-danger-text')}
                                >
                                    <span className="text-sm font-semibold">{change > 0 ? 'Troco' : change === 0 ? 'Sem troco' : 'Faltam'}</span>
                                    {change !== 0 && <span className="text-2xl font-bold tracking-tight tabular-nums">{money(Math.abs(change))}</span>}
                                </div>
                            )}
                        </section>
                    )}
                </div>

                {/* O que falta para confirmar (regras do servidor) */}
                {(blocking.length > 0 || validationMessage) && (
                    <div role="alert" className="flex shrink-0 items-start gap-2 border-t bg-warning-soft px-5 py-3 text-sm font-medium text-warning-text">
                        <CircleAlert className="mt-0.5 size-4 shrink-0" />
                        <span className="min-w-0">{validationMessage || blocking[0].message}</span>
                    </div>
                )}

                {/* Rodapé */}
                <div className="flex shrink-0 flex-col-reverse gap-2 border-t bg-subtle p-4 sm:flex-row">
                    <Button type="button" variant="outline" size="lg" className="rounded-full sm:w-36" onClick={onClose} disabled={submitting}>
                        Voltar
                    </Button>
                    <Button type="button" size="xl" className="flex-1 rounded-full" onClick={handleSubmit} disabled={!canSubmit}>
                        {submitting ? (
                            <>
                                <Loader2 className="animate-spin" />
                                Confirmando...
                            </>
                        ) : (
                            <>
                                <Check />
                                Confirmar pedido
                                <span className="opacity-60">·</span>
                                <span className="tabular-nums">{money(total)}</span>
                                <Kbd className="ml-1 hidden border-primary-foreground/20 bg-primary-foreground/10 text-primary-foreground/80 lg:inline-flex">Ctrl ↵</Kbd>
                            </>
                        )}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}

function SummaryRow({ label, value, success }: { label: string; value: string; success?: boolean }) {
    return (
        <div className={cn('flex justify-between gap-3', success ? 'font-medium text-success-text' : 'text-muted-foreground')}>
            <dt className="truncate">{label}</dt>
            <dd className="shrink-0 tabular-nums">{value}</dd>
        </div>
    );
}
