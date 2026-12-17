import { useEffect, useState, type ElementType, type ReactNode } from 'react';
import {
    Bike,
    Check,
    ChevronDown,
    Clock3,
    LayoutGrid,
    Loader2,
    MessageSquareText,
    Minus,
    PauseCircle,
    Pencil,
    Percent,
    Plus,
    ShoppingBag,
    ShoppingBasket,
    TicketPercent,
    Trash2,
    UserRound,
    UtensilsCrossed,
    X,
} from 'lucide-react';
import type { CartItem, PosOrderType, PosQuote, PosTable } from '@/types/pos';
import { computeBreakdown, totalRealUnits } from '@/lib/pricing';
import { EmptyState, Segmented } from '@/components/panel';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Kbd } from '@/components/ui/kbd';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { toast } from '@/components/ui/toast-notification';
import { money, plural } from '@/lib/format';
import { brPhoneDigits } from '@/lib/phone';
import { cn } from '@/lib/utils';

interface PosCartSidebarProps {
    cart: CartItem[];
    onRemove: (index: number) => void;
    onUpdateQty: (index: number, delta: number) => void;
    onUpdateNotes: (index: number, notes: string) => void;
    onClear: () => void;
    onHold: (label: string) => void;
    onFinalizar: () => void;
    heldCount: number;
    onOpenHeld: () => void;
    orderType: PosOrderType;
    onOrderTypeChange: (t: PosOrderType) => void;
    customerName: string;
    customerPhone: string;
    onCustomerChange: (name: string, phone: string) => void;
    discountType: 'fixed' | 'percent';
    discountValue: number;
    onDiscountTypeChange: (t: 'fixed' | 'percent') => void;
    onDiscountValueChange: (v: number) => void;
    couponCode: string;
    /** Aplica (ou remove, com "") o cupom: o servidor confere na prévia. */
    onCouponChange: (code: string) => void;
    orderNotes: string;
    onNotesChange: (n: string) => void;
    /** Prévia do servidor (subtotal, descontos e total). */
    quote: PosQuote | null;
    quoteLoading: boolean;
    /** Subtotal calculado na tela (vale enquanto a prévia não chega). */
    localSubtotal: number;
    /** Desconto manual: só gerente e dono. */
    canDiscount: boolean;
    /** Mesas da loja (vazio quando a loja não usa mesas). */
    tables: PosTable[];
    tableId: number | null;
    onTableChange: (id: number | null) => void;
    /** Quando presente (folha no celular), mostra o botão de fechar no topo. */
    onClose?: () => void;
    className?: string;
}

type ExtraPanel = 'desconto' | 'cupom' | 'nota';

export const ORDER_TYPE_OPTIONS: { value: PosOrderType; label: string; icon: ElementType }[] = [
    { value: 'dine_in', label: 'No local', icon: UtensilsCrossed },
    { value: 'pickup', label: 'Retirada', icon: ShoppingBag },
    { value: 'delivery', label: 'Entrega', icon: Bike },
];

/** (82) 99999-9999, a mesma máscara usada antes no PDV. */
function maskPhone(raw: string): string {
    const v = brPhoneDigits(raw);
    if (v.length > 6) return '(' + v.slice(0, 2) + ') ' + v.slice(2, 7) + '-' + v.slice(7);
    if (v.length > 2) return '(' + v.slice(0, 2) + ') ' + v.slice(2);
    if (v.length > 0) return '(' + v;
    return v;
}

/** "12,5" / "12.5" vira 12.5 */
function parseDecimal(text: string): number {
    const n = parseFloat(text.replace(/\s/g, '').replace(',', '.'));
    return Number.isFinite(n) && n > 0 ? n : 0;
}

function itemKey(item: CartItem, occurrence: number): string {
    const extras = item.extras
        .map((e) => `${e.option_id}x${e.quantity}`)
        .sort()
        .join('.');
    return `${item.product_id}|${extras}|${item.observations}|${occurrence}`;
}

export default function PosCartSidebar({
    cart,
    onRemove,
    onUpdateQty,
    onUpdateNotes,
    onClear,
    onHold,
    onFinalizar,
    heldCount,
    onOpenHeld,
    orderType,
    onOrderTypeChange,
    customerName,
    customerPhone,
    onCustomerChange,
    discountType,
    discountValue,
    onDiscountTypeChange,
    onDiscountValueChange,
    couponCode,
    onCouponChange,
    orderNotes,
    onNotesChange,
    quote,
    quoteLoading,
    localSubtotal,
    canDiscount,
    tables,
    tableId,
    onTableChange,
    onClose,
    className,
}: PosCartSidebarProps) {
    const [openPanel, setOpenPanel] = useState<ExtraPanel | null>(null);
    const [customerOpen, setCustomerOpen] = useState(false);
    const [nameInput, setNameInput] = useState(customerName);
    const [phoneInput, setPhoneInput] = useState(customerPhone);

    // O campo do desconto guarda o texto para aceitar "12," enquanto digita
    const [discountText, setDiscountText] = useState(discountValue ? String(discountValue).replace('.', ',') : '');

    // Cupom: o código vai na prévia do servidor, que devolve o desconto ou o motivo da recusa.
    const [couponInput, setCouponInput] = useState(couponCode);

    const fresh = !!quote && !quoteLoading;
    const subtotal = fresh ? quote.subtotal : localSubtotal;
    const manualDiscount = quote?.manual_discount ?? 0;
    const couponDiscount = quote?.coupon_discount ?? 0;
    const total = fresh ? quote.total : Math.max(0, localSubtotal - manualDiscount - couponDiscount);
    const couponError = couponCode ? (quote?.errors.find((e) => e.field === 'coupon_code')?.message ?? '') : '';
    const couponApplied = !!couponCode && !!quote?.coupon && !couponError;
    const couponChecking = !!couponCode && quoteLoading;
    const itemCount = cart.reduce((s, i) => s + i.quantity, 0);
    const empty = cart.length === 0;
    const showTables = orderType === 'dine_in' && tables.length > 0;

    // Cliente
    const saveCustomer = () => {
        onCustomerChange(nameInput.trim(), phoneInput.trim());
        setCustomerOpen(false);
    };

    const cancelCustomer = () => {
        setNameInput(customerName);
        setPhoneInput(customerPhone);
        setCustomerOpen(false);
    };

    const applyCoupon = () => {
        const code = couponInput.trim().toUpperCase();
        if (code) onCouponChange(code);
    };

    const removeCoupon = () => {
        setCouponInput('');
        onCouponChange('');
    };

    const handleHold = () => {
        const table = showTables && tableId ? tables.find((t) => t.id === tableId) : null;
        onHold(customerName || (table ? `Mesa ${table.number}` : `Pedido ${heldCount + 1}`));
        setCouponInput('');
        setOpenPanel(null);
    };

    const handleClear = () => {
        toast.confirm('Limpar o pedido atual? Todos os itens serão removidos.', () => {
            onClear();
            setOpenPanel(null);
        });
    };

    // Atualiza os campos quando o cliente muda por fora (ex.: ao retomar um pedido guardado)
    useEffect(() => {
        setNameInput(customerName);
        setPhoneInput(customerPhone);
    }, [customerName, customerPhone]);

    useEffect(() => {
        setCouponInput(couponCode);
    }, [couponCode]);

    // Limpa ou restaura o texto do desconto quando o valor muda por fora
    useEffect(() => {
        setDiscountText((prev) => (parseDecimal(prev) === discountValue ? prev : discountValue ? String(discountValue).replace('.', ',') : ''));
    }, [discountValue]);

    const togglePanel = (p: ExtraPanel) => setOpenPanel((cur) => (cur === p ? null : p));

    // Chaves estáveis ao mudar a quantidade e únicas mesmo para linhas iguais
    const seen = new Map<string, number>();
    const keys = cart.map((item) => {
        const base = itemKey(item, 0);
        const n = seen.get(base) ?? 0;
        seen.set(base, n + 1);
        return itemKey(item, n);
    });

    return (
        <div className={cn('flex h-full min-h-0 flex-col bg-card', className)}>
            {/* Cabeçalho */}
            <div className="flex shrink-0 items-center gap-2 px-4 pt-4 pb-3">
                <div className="min-w-0 flex-1">
                    <h2 className="text-lg leading-tight font-semibold tracking-tight">Pedido atual</h2>
                    <p className="text-xs text-muted-foreground">{empty ? 'Nenhum item ainda' : plural(itemCount, 'item', 'itens')}</p>
                </div>
                <Button type="button" variant="outline" size="sm" onClick={onOpenHeld} className="relative" aria-label={`Pedidos em espera: ${heldCount}`}>
                    <Clock3 />
                    Em espera
                    {heldCount > 0 && (
                        <span
                            key={heldCount}
                            className="ml-0.5 flex h-5 min-w-5 animate-pop items-center justify-center rounded-full bg-brand px-1 text-[11px] font-bold text-brand-foreground tabular-nums"
                        >
                            {heldCount}
                        </span>
                    )}
                </Button>
                {!empty && (
                    <Button type="button" variant="ghost" size="icon-sm" onClick={handleClear} aria-label="Limpar pedido" title="Limpar pedido">
                        <Trash2 />
                    </Button>
                )}
                {onClose && (
                    <Button type="button" variant="ghost" size="icon-sm" onClick={onClose} aria-label="Fechar pedido">
                        <ChevronDown />
                    </Button>
                )}
            </div>

            {/* Tipo do pedido (e a mesa, só no consumo no local) */}
            <div className="shrink-0 space-y-2 px-4 pb-3">
                <OrderTypePicker value={orderType} onChange={onOrderTypeChange} />
                {showTables && <TablePicker tables={tables} value={tableId} onChange={onTableChange} />}
            </div>

            {/* Cliente */}
            <div className="shrink-0 px-4 pb-3">
                {customerOpen ? (
                    <div className="animate-fade-in space-y-2.5 rounded-2xl border bg-subtle p-3">
                        <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="pos-customer-name">Nome</Label>
                                <Input
                                    id="pos-customer-name"
                                    value={nameInput}
                                    onChange={(e) => setNameInput(e.target.value)}
                                    onKeyDown={(e) => e.key === 'Enter' && saveCustomer()}
                                    placeholder="Nome do cliente"
                                    autoComplete="off"
                                    maxLength={100}
                                    autoFocus
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="pos-customer-phone">Telefone</Label>
                                <Input
                                    id="pos-customer-phone"
                                    type="tel"
                                    inputMode="tel"
                                    value={phoneInput}
                                    onChange={(e) => setPhoneInput(maskPhone(e.target.value))}
                                    onKeyDown={(e) => e.key === 'Enter' && saveCustomer()}
                                    placeholder="(82) 99999-9999"
                                    autoComplete="off"
                                />
                            </div>
                        </div>
                        {orderType === 'delivery' && <p className="text-xs text-muted-foreground">Com o telefone, mostramos os endereços que o cliente já usou.</p>}
                        <div className="flex gap-2">
                            <Button type="button" variant="ghost" size="sm" onClick={cancelCustomer} className="flex-1">
                                Cancelar
                            </Button>
                            <Button type="button" size="sm" onClick={saveCustomer} className="flex-1">
                                <Check />
                                Salvar cliente
                            </Button>
                        </div>
                    </div>
                ) : (
                    <button
                        type="button"
                        onClick={() => setCustomerOpen(true)}
                        className="group flex w-full items-center gap-3 rounded-2xl border border-dashed px-3 py-2.5 text-left transition-colors outline-none hover:border-foreground/25 hover:bg-subtle focus-visible:ring-3 focus-visible:ring-ring data-[filled=true]:border-solid"
                        data-filled={!!customerName}
                    >
                        {customerName ? (
                            <Avatar name={customerName} size="sm" />
                        ) : (
                            <span className="flex size-8 shrink-0 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                                <UserRound className="size-4" />
                            </span>
                        )}
                        <span className="min-w-0 flex-1">
                            <span className="block truncate text-sm font-semibold text-foreground">{customerName || 'Adicionar cliente'}</span>
                            <span className="block truncate text-xs text-muted-foreground">
                                {customerName ? customerPhone || 'Sem telefone' : customerPhone || 'Opcional: nome e telefone'}
                            </span>
                        </span>
                        {customerName ? (
                            <Pencil className="size-4 text-muted-foreground transition-colors group-hover:text-foreground" />
                        ) : (
                            <Plus className="size-4 text-muted-foreground transition-colors group-hover:text-foreground" />
                        )}
                    </button>
                )}
            </div>

            {/* Itens */}
            <div className="min-h-0 flex-1 overflow-y-auto border-t">
                {empty ? (
                    <EmptyState compact icon={ShoppingBasket} title="Pedido vazio" description="Toque em um produto para adicionar ao pedido." className="h-full" />
                ) : (
                    <ul className="divide-y divide-border">
                        {cart.map((item, idx) => (
                            <CartLine
                                key={keys[idx]}
                                item={item}
                                onRemove={() => onRemove(idx)}
                                onDec={() => onUpdateQty(idx, -1)}
                                onInc={() => onUpdateQty(idx, 1)}
                                onNotes={(n) => onUpdateNotes(idx, n)}
                            />
                        ))}
                    </ul>
                )}
            </div>

            {/* Desconto, cupom e observação */}
            <div className="shrink-0 border-t px-4 pt-3">
                <div className={cn('grid gap-2', canDiscount ? 'grid-cols-3' : 'grid-cols-2')}>
                    {canDiscount && (
                        <ExtraToggle icon={Percent} label="Desconto" active={openPanel === 'desconto'} filled={discountValue > 0} onClick={() => togglePanel('desconto')} />
                    )}
                    <ExtraToggle icon={TicketPercent} label="Cupom" active={openPanel === 'cupom'} filled={couponApplied} onClick={() => togglePanel('cupom')} />
                    <ExtraToggle icon={MessageSquareText} label="Observação" active={openPanel === 'nota'} filled={!!orderNotes.trim()} onClick={() => togglePanel('nota')} />
                </div>

                {openPanel === 'desconto' && canDiscount && (
                    <div className="mt-3 animate-fade-in space-y-2">
                        <div className="flex gap-2">
                            <Segmented<'fixed' | 'percent'>
                                value={discountType}
                                onChange={onDiscountTypeChange}
                                size="sm"
                                options={[
                                    { value: 'fixed', label: 'R$' },
                                    { value: 'percent', label: '%' },
                                ]}
                            />
                            <Input
                                aria-label={discountType === 'fixed' ? 'Valor do desconto em reais' : 'Porcentagem de desconto'}
                                inputMode="decimal"
                                value={discountText}
                                onChange={(e) => {
                                    const text = e.target.value.replace(/[^\d.,]/g, '');
                                    setDiscountText(text);
                                    onDiscountValueChange(parseDecimal(text));
                                }}
                                placeholder={discountType === 'fixed' ? '0,00' : '0'}
                                className="h-9 flex-1 tabular-nums"
                                autoFocus
                            />
                            {discountValue > 0 && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-9"
                                    aria-label="Remover desconto"
                                    onClick={() => {
                                        setDiscountText('');
                                        onDiscountValueChange(0);
                                    }}
                                >
                                    <X />
                                </Button>
                            )}
                        </div>
                        {manualDiscount > 0 && <p className="text-xs font-semibold text-success-text">Desconto de {money(manualDiscount)}</p>}
                    </div>
                )}

                {openPanel === 'cupom' && (
                    <div className="mt-3 animate-fade-in space-y-2">
                        {!couponApplied ? (
                            <>
                                <div className="flex gap-2">
                                    <Input
                                        aria-label="Código do cupom"
                                        value={couponInput}
                                        onChange={(e) => setCouponInput(e.target.value.toUpperCase())}
                                        onKeyDown={(e) => e.key === 'Enter' && applyCoupon()}
                                        placeholder="CÓDIGO DO CUPOM"
                                        className="h-9 flex-1 uppercase"
                                        aria-invalid={!!couponError || undefined}
                                        maxLength={50}
                                        autoFocus
                                    />
                                    <Button type="button" size="sm" className="h-9" onClick={applyCoupon} disabled={couponChecking || !couponInput.trim() || empty}>
                                        {couponChecking ? <Loader2 className="animate-spin" /> : 'Aplicar'}
                                    </Button>
                                </div>
                                {couponError && !couponChecking && (
                                    <div className="flex items-start justify-between gap-2">
                                        <p className="text-xs font-medium text-danger-text" role="alert">
                                            {couponError}
                                        </p>
                                        <Button type="button" variant="ghost" size="xs" onClick={removeCoupon}>
                                            Remover
                                        </Button>
                                    </div>
                                )}
                            </>
                        ) : (
                            <div className="flex items-center gap-3 rounded-xl bg-success-soft px-3 py-2">
                                <Check className="size-4 shrink-0 text-success-text" />
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-semibold text-success-text">{couponCode}</p>
                                    <p className="text-xs text-success-text/80">{couponDiscount > 0 ? `- ${money(couponDiscount)}` : 'Cupom aplicado'}</p>
                                </div>
                                <Button type="button" variant="ghost" size="xs" onClick={removeCoupon}>
                                    Remover
                                </Button>
                            </div>
                        )}
                    </div>
                )}

                {openPanel === 'nota' && (
                    <div className="mt-3 animate-fade-in">
                        <Textarea
                            aria-label="Observação geral do pedido"
                            value={orderNotes}
                            onChange={(e) => onNotesChange(e.target.value)}
                            placeholder="Ex.: entregar no portão, troco separado"
                            rows={2}
                            maxLength={500}
                            className="min-h-16 resize-none"
                            autoFocus
                        />
                    </div>
                )}
            </div>

            {/* Totais e ações */}
            <div className="shrink-0 space-y-3 p-4">
                <dl className="space-y-1.5 text-sm">
                    <TotalRow label="Subtotal" value={money(subtotal)} />
                    {manualDiscount > 0 && <TotalRow label="Desconto" value={`- ${money(manualDiscount)}`} tone="success" />}
                    {couponDiscount > 0 && couponApplied && <TotalRow label={`Cupom ${couponCode}`} value={`- ${money(couponDiscount)}`} tone="success" />}
                    {orderType === 'delivery' && <TotalRow label="Taxa de entrega" value="calculada ao finalizar" muted />}
                    <div className="flex items-baseline justify-between border-t border-dashed pt-2.5">
                        <dt className="text-sm font-semibold">Total</dt>
                        <dd className="text-2xl font-bold tracking-tight tabular-nums">{money(total)}</dd>
                    </div>
                </dl>

                <Button type="button" variant="outline" size="lg" className="w-full rounded-full" onClick={handleHold} disabled={empty}>
                    <PauseCircle />
                    Guardar pedido
                    <Kbd className="ml-1 hidden lg:inline-flex">F8</Kbd>
                </Button>
                <Button type="button" size="xl" className="w-full rounded-full" onClick={onFinalizar} disabled={empty}>
                    Finalizar pedido
                    <span className="opacity-60">·</span>
                    <span className="tabular-nums">{money(total)}</span>
                    <Kbd className="ml-1 hidden border-primary-foreground/20 bg-primary-foreground/10 text-primary-foreground/80 lg:inline-flex">F9</Kbd>
                </Button>
            </div>
        </div>
    );
}

// ─── Linha do pedido ─────────────────────────────────────────────────────────

function CartLine({ item, onRemove, onDec, onInc, onNotes }: { item: CartItem; onRemove: () => void; onDec: () => void; onInc: () => void; onNotes: (n: string) => void }) {
    const [editingNotes, setEditingNotes] = useState(false);
    const [draft, setDraft] = useState(item.observations);

    const lines = computeBreakdown(item, item.quantity, item.price);
    const linesTotal = lines.reduce((s, l) => s + l.subtotal, 0);
    const realUnits = totalRealUnits(lines);
    const itemTotal = linesTotal + item.extras_total * realUnits;
    const showBreakdown = lines.length > 1 || (lines[0] && lines[0].kind !== 'unit');

    const commitNotes = () => {
        onNotes(draft.trim());
        setEditingNotes(false);
    };

    return (
        <li className="animate-fade-in px-4 py-3">
            <div className="flex items-start gap-3">
                <div className="min-w-0 flex-1">
                    <p className="text-sm leading-snug font-semibold text-foreground">{item.name}</p>
                    {item.extras.length > 0 && (
                        <p className="mt-0.5 text-xs leading-snug text-muted-foreground">{item.extras.map((e) => (e.quantity > 1 ? `${e.quantity}x ${e.name}` : e.name)).join(' · ')}</p>
                    )}
                    {showBreakdown && (
                        <div className="mt-1 space-y-0.5">
                            {lines.map((line) => (
                                <p key={line.kind + ':' + line.unit_price} className="text-xs text-muted-foreground tabular-nums">
                                    {line.quantity}× {line.label}: {money(line.subtotal)}
                                </p>
                            ))}
                        </div>
                    )}
                </div>
                <p className="pt-0.5 text-sm font-semibold tabular-nums">{money(itemTotal)}</p>
            </div>

            {editingNotes ? (
                <div className="mt-2 flex animate-fade-in gap-2">
                    <Input
                        aria-label={`Observação de ${item.name}`}
                        value={draft}
                        onChange={(e) => setDraft(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') commitNotes();
                            if (e.key === 'Escape') {
                                setDraft(item.observations);
                                setEditingNotes(false);
                            }
                        }}
                        placeholder="Ex.: sem cebola"
                        maxLength={255}
                        className="h-9 flex-1"
                        autoFocus
                    />
                    <Button type="button" size="icon" className="size-9" onClick={commitNotes} aria-label="Salvar observação">
                        <Check />
                    </Button>
                </div>
            ) : item.observations ? (
                <button
                    type="button"
                    onClick={() => {
                        setDraft(item.observations);
                        setEditingNotes(true);
                    }}
                    className="mt-2 flex w-full items-start gap-1.5 rounded-lg bg-warning-soft px-2.5 py-1.5 text-left text-xs font-medium text-warning-text outline-none focus-visible:ring-3 focus-visible:ring-ring"
                    aria-label={`Editar observação: ${item.observations}`}
                >
                    <MessageSquareText className="mt-px size-3.5 shrink-0" />
                    <span className="min-w-0 flex-1 break-words">{item.observations}</span>
                </button>
            ) : null}

            <div className="mt-2.5 flex items-center gap-2">
                <div className="flex items-center rounded-full border bg-card p-0.5 shadow-card">
                    <button
                        type="button"
                        onClick={onDec}
                        aria-label={item.quantity === 1 ? `Remover ${item.name}` : `Diminuir ${item.name}`}
                        className={cn(
                            'flex size-9 items-center justify-center rounded-full transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring active:scale-90',
                            item.quantity === 1 ? 'text-danger-text hover:bg-danger-soft' : 'text-foreground hover:bg-muted',
                        )}
                    >
                        {item.quantity === 1 ? <Trash2 className="size-4" /> : <Minus className="size-4" />}
                    </button>
                    <span key={item.quantity} className="w-8 animate-pop text-center text-sm font-bold tabular-nums" aria-live="polite">
                        {item.quantity}
                    </span>
                    <button
                        type="button"
                        onClick={onInc}
                        disabled={item.quantity >= 99}
                        aria-label={`Aumentar ${item.name}`}
                        className="flex size-9 items-center justify-center rounded-full text-foreground transition-colors outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring active:scale-90 disabled:opacity-35"
                    >
                        <Plus className="size-4" />
                    </button>
                </div>
                {!editingNotes && !item.observations && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => {
                            setDraft('');
                            setEditingNotes(true);
                        }}
                    >
                        <MessageSquareText />
                        Observação
                    </Button>
                )}
                {item.quantity > 1 && (
                    <Button type="button" variant="ghost" size="icon-sm" className="ml-auto hover:text-danger-text" onClick={onRemove} aria-label={`Remover ${item.name}`}>
                        <Trash2 />
                    </Button>
                )}
            </div>
        </li>
    );
}

// ─── Pequenos blocos ─────────────────────────────────────────────────────────

/** Seletor "No local | Retirada | Entrega" (usado no painel e no pagamento). */
export function OrderTypePicker({ value, onChange }: { value: PosOrderType; onChange: (t: PosOrderType) => void }) {
    return (
        <div role="radiogroup" aria-label="Tipo do pedido" className="grid grid-cols-3 gap-1 rounded-2xl bg-muted p-1">
            {ORDER_TYPE_OPTIONS.map(({ value: v, label, icon: Icon }) => {
                const active = value === v;
                return (
                    <button
                        key={v}
                        type="button"
                        role="radio"
                        aria-checked={active}
                        onClick={() => onChange(v)}
                        className={cn(
                            'flex h-10 items-center justify-center gap-1.5 rounded-xl text-sm font-semibold transition-[background-color,color,box-shadow] duration-200 outline-none focus-visible:ring-3 focus-visible:ring-ring',
                            active ? 'bg-card text-foreground shadow-card ring-1 ring-border/60' : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        <Icon className={cn('size-4', active && 'text-brand')} />
                        {label}
                    </button>
                );
            })}
        </div>
    );
}

/** Mesa do consumo no local ("Sem mesa" continua sendo consumo no local). */
export function TablePicker({ tables, value, onChange }: { tables: PosTable[]; value: number | null; onChange: (id: number | null) => void }) {
    return (
        <label className="flex items-center gap-2 rounded-2xl border bg-card px-3 py-1.5">
            <span className="flex size-7 shrink-0 items-center justify-center rounded-lg bg-violet-soft text-violet-text">
                <LayoutGrid className="size-3.5" />
            </span>
            <span className="text-sm font-semibold text-foreground">Mesa</span>
            <select
                aria-label="Mesa do pedido"
                value={value ?? ''}
                onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)}
                className="h-9 min-w-0 flex-1 cursor-pointer appearance-none rounded-lg bg-transparent px-2 text-right text-sm font-semibold text-foreground outline-none focus-visible:ring-3 focus-visible:ring-ring"
            >
                <option value="">Sem mesa</option>
                {tables.map((t) => (
                    <option key={t.id} value={t.id}>
                        Mesa {t.number}
                        {t.name && t.name !== `Mesa ${t.number}` ? ` (${t.name})` : ''}
                        {t.open_orders_count > 0 ? `: ${plural(t.open_orders_count, 'pedido aberto', 'pedidos abertos')}` : ''}
                    </option>
                ))}
            </select>
            <ChevronDown className="pointer-events-none size-4 shrink-0 text-muted-foreground" aria-hidden />
        </label>
    );
}

function ExtraToggle({ icon: Icon, label, active, filled, onClick }: { icon: ElementType; label: string; active: boolean; filled: boolean; onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-expanded={active}
            className={cn(
                'relative flex h-10 items-center justify-center gap-1.5 rounded-xl border text-xs font-semibold transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring',
                active ? 'border-foreground/20 bg-muted text-foreground' : 'border-border text-muted-foreground hover:bg-muted hover:text-foreground',
                filled && !active && 'border-success/40 bg-success-soft text-success-text hover:bg-success-soft',
            )}
        >
            <Icon className="size-3.5" />
            <span className="truncate">{label}</span>
            {filled && <span className="absolute top-1.5 right-1.5 size-1.5 rounded-full bg-success" aria-hidden />}
        </button>
    );
}

function TotalRow({ label, value, tone, muted }: { label: ReactNode; value: ReactNode; tone?: 'success'; muted?: boolean }) {
    return (
        <div className={cn('flex justify-between gap-3', tone === 'success' ? 'font-medium text-success-text' : 'text-muted-foreground')}>
            <dt className="truncate">{label}</dt>
            <dd className={cn('shrink-0 tabular-nums', muted && 'text-xs italic')}>{value}</dd>
        </div>
    );
}
