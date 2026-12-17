import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { ChevronUp, Keyboard, ShoppingBasket, Store } from 'lucide-react';
import type { CartItem, CartItemExtra, HeldCart, PosOrderType, PosPageProps, PosProduct, PosTable } from '@/types/pos';
import { ShellMenuButton, useShell } from '@/layouts/shell/context';
import { ThemeToggle } from '@/layouts/shell/ThemeToggle';
import { LiveIndicator } from '@/components/panel/live-indicator';
import { Button } from '@/components/ui/button';
import { Kbd } from '@/components/ui/kbd';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { toast } from '@/components/ui/toast-notification';
import { money, plural } from '@/lib/format';
import { addToCart, cartSubtotal, MAX_CART_LINES, MAX_ITEM_QTY, newAttemptKey, payloadItems } from './cart';
import PosCartSidebar from './PosCartSidebar';
import PosExtrasModal from './PosExtrasModal';
import PosHeldCarts from './PosHeldCarts';
import PosPaymentModal from './PosPaymentModal';
import PosProductGrid, { POS_SEARCH_INPUT_ID } from './PosProductGrid';
import { useServerQuote } from './useServerQuote';

const SHORTCUTS: { keys: string[]; label: string }[] = [
    { keys: ['/'], label: 'Buscar produto' },
    { keys: ['F8'], label: 'Guardar pedido' },
    { keys: ['F9'], label: 'Finalizar pedido' },
    { keys: ['1', '-', '6'], label: 'Escolher forma de pagamento' },
    { keys: ['Ctrl', '↵'], label: 'Confirmar pagamento' },
    { keys: ['Esc'], label: 'Fechar janela / limpar busca' },
];

const isTypingTarget = (el: EventTarget | null) => el instanceof HTMLElement && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));

export interface PosWorkspaceProps extends PosPageProps {
    /** Rotas da prévia e do envio (PDV do dono ou da equipe). */
    endpoints: { quote: string; store: string };
    /** Mesa escolhida antes de abrir (ex.: tocou na mesa em "Mesas"). */
    initialTableId?: number | null;
    title: string;
}

// ─── Rascunho (o pedido não se perde ao trocar de tela ou recarregar) ────────

interface Draft {
    v: 1;
    cart: CartItem[];
    held: HeldCart[];
    customerName: string;
    customerPhone: string;
    orderType: PosOrderType;
    tableId: number | null;
    discountType: 'fixed' | 'percent';
    discountValue: number;
    couponCode: string;
    orderNotes: string;
}

const EMPTY_DRAFT: Draft = {
    v: 1,
    cart: [],
    held: [],
    customerName: '',
    customerPhone: '',
    orderType: 'dine_in',
    tableId: null,
    discountType: 'fixed',
    discountValue: 0,
    couponCode: '',
    orderNotes: '',
};

const ORDER_TYPES: PosOrderType[] = ['dine_in', 'pickup', 'delivery'];

function isCartItem(i: unknown): i is CartItem {
    const it = i as CartItem;
    return !!it && typeof it.product_id === 'number' && typeof it.quantity === 'number' && typeof it.price === 'number' && Array.isArray(it.extras);
}

/** Só itens de produtos que ainda estão à venda (o servidor confere preço e opções de novo). */
function knownItems(items: unknown, known: Set<number>): CartItem[] {
    if (!Array.isArray(items)) return [];
    return items
        .filter(isCartItem)
        .filter((i) => known.has(i.product_id))
        .map((i) => ({ ...i, quantity: Math.min(MAX_ITEM_QTY, Math.max(1, Math.round(i.quantity))) }))
        .slice(0, MAX_CART_LINES);
}

function readDraft(key: string, known: Set<number>, tables: PosTable[]): Draft {
    try {
        const raw = sessionStorage.getItem(key);
        if (!raw) return EMPTY_DRAFT;
        const d = JSON.parse(raw) as Partial<Draft>;
        if (d?.v !== 1) return EMPTY_DRAFT;
        const tableOk = (id: unknown) => (typeof id === 'number' && tables.some((t) => t.id === id) ? id : null);
        const held = (Array.isArray(d.held) ? d.held : [])
            .filter((h): h is HeldCart => !!h && typeof h.id === 'string' && typeof h.label === 'string')
            .map((h) => ({ ...h, items: knownItems(h.items, known), table_id: tableOk(h.table_id) }))
            .filter((h) => h.items.length > 0);
        return {
            v: 1,
            cart: knownItems(d.cart, known),
            held,
            customerName: typeof d.customerName === 'string' ? d.customerName : '',
            customerPhone: typeof d.customerPhone === 'string' ? d.customerPhone : '',
            orderType: ORDER_TYPES.includes(d.orderType as PosOrderType) ? (d.orderType as PosOrderType) : 'dine_in',
            tableId: tableOk(d.tableId),
            discountType: d.discountType === 'percent' ? 'percent' : 'fixed',
            discountValue: typeof d.discountValue === 'number' && d.discountValue > 0 ? d.discountValue : 0,
            couponCode: typeof d.couponCode === 'string' ? d.couponCode : '',
            orderNotes: typeof d.orderNotes === 'string' ? d.orderNotes : '',
        };
    } catch {
        return EMPTY_DRAFT;
    }
}

/**
 * Tela de venda do PDV: produtos (grade ou lista), pedido atual, pedidos em
 * espera e pagamento. Usada pelo dono (/dashboard/pos) e pela equipe (/pdv);
 * o preço, a taxa de entrega, o cupom e o desconto são sempre do servidor.
 */
export default function PosWorkspace({ categories, store, delivery_zones, tables, permissions, endpoints, initialTableId = null, title }: PosWorkspaceProps) {
    const userId = usePage<{ auth: { user: { id: number } } }>().props.auth.user.id;
    const draftKey = `pos_draft:${store.id}:${userId}`;
    const knownProducts = useMemo(() => new Set(categories.flatMap((c) => c.products.map((p) => p.id))), [categories]);
    const [initial] = useState(() => readDraft(draftKey, knownProducts, tables));
    const canDiscount = permissions.discount;
    const usesTables = store.uses_tables && tables.length > 0;

    // ─── Pedido atual ─────────────────────────────────────────────────────────
    const [cart, setCart] = useState<CartItem[]>(initial.cart);
    const [heldCarts, setHeldCarts] = useState<HeldCart[]>(initial.held);
    const [customerName, setCustomerName] = useState(initial.customerName);
    const [customerPhone, setCustomerPhone] = useState(initial.customerPhone);
    const [orderType, setOrderType] = useState<PosOrderType>(initial.orderType);
    const [tableId, setTableId] = useState<number | null>(initial.tableId);
    const [discountType, setDiscountType] = useState<'fixed' | 'percent'>(initial.discountType);
    const [discountValue, setDiscountValue] = useState(canDiscount ? initial.discountValue : 0);
    const [couponCode, setCouponCode] = useState(initial.couponCode);
    const [orderNotes, setOrderNotes] = useState(initial.orderNotes);

    // ─── Tela ─────────────────────────────────────────────────────────────────
    const [paymentModalOpen, setPaymentModalOpen] = useState(false);
    const [heldPanelOpen, setHeldPanelOpen] = useState(false);
    const [cartSheetOpen, setCartSheetOpen] = useState(false);
    const [extrasProduct, setExtrasProduct] = useState<PosProduct | null>(null);

    const cartRef = useRef(cart);
    cartRef.current = cart;

    // Guarda o rascunho nesta aba (por loja e por pessoa)
    useEffect(() => {
        const draft: Draft = { v: 1, cart, held: heldCarts, customerName, customerPhone, orderType, tableId, discountType, discountValue, couponCode, orderNotes };
        try {
            const empty = cart.length === 0 && heldCarts.length === 0 && !customerName && !customerPhone && !couponCode && !orderNotes;
            if (empty) sessionStorage.removeItem(draftKey);
            else sessionStorage.setItem(draftKey, JSON.stringify(draft));
        } catch {
            /* sem sessionStorage: o pedido vale até sair da tela */
        }
    }, [draftKey, cart, heldCarts, customerName, customerPhone, orderType, tableId, discountType, discountValue, couponCode, orderNotes]);

    // ─── Prévia do servidor (subtotal, cupom, desconto e total) ──────────────
    const pricing = useMemo(() => {
        if (cart.length === 0) return null;
        const discounted = canDiscount && discountValue > 0;
        return {
            items: payloadItems(cart),
            customer_phone: customerPhone.trim() || null,
            coupon_code: couponCode || null,
            discount_type: discounted ? discountType : null,
            discount_value: discounted ? discountValue : null,
        };
    }, [cart, customerPhone, couponCode, canDiscount, discountType, discountValue]);
    const sidebarBody = useMemo(() => (pricing ? { ...pricing, order_type: orderType } : null), [pricing, orderType]);
    // O painel do pedido não precisa de prévia enquanto o pagamento está aberto (ele tem a dele).
    const { quote, loading: quoteLoading } = useServerQuote(endpoints.quote, paymentModalOpen ? null : sidebarBody);
    const paymentBody = useMemo(
        () => ({ ...(pricing ?? {}), customer_name: customerName.trim() || null, observations: orderNotes.trim() || null }),
        [pricing, customerName, orderNotes],
    );

    const localSubtotal = useMemo(() => cartSubtotal(cart), [cart]);
    const cartTotal = quote && !quoteLoading ? quote.total : Math.max(0, localSubtotal - (quote?.discount ?? 0));
    const cartCount = cart.reduce((s, i) => s + i.quantity, 0);

    // ─── Itens ────────────────────────────────────────────────────────────────
    const addItem = useCallback((product: PosProduct, extras: CartItemExtra[], observations: string, quantity = 1) => {
        if (addToCart(cartRef.current, product, extras, observations, quantity) === cartRef.current) {
            toast.error(`O pedido aceita até ${MAX_CART_LINES} itens diferentes. Finalize este e comece outro.`);
            return;
        }
        setCart((prev) => addToCart(prev, product, extras, observations, quantity));
        // Vibração curta no celular, como no PDV antigo da equipe
        try {
            navigator.vibrate?.(12);
        } catch {
            /* sem vibração */
        }
    }, []);

    const removeFromCart = useCallback((index: number) => {
        setCart((prev) => prev.filter((_, i) => i !== index));
    }, []);

    const updateQty = useCallback((index: number, delta: number) => {
        setCart((prev) => {
            const item = prev[index];
            if (!item) return prev;
            const next = Math.min(MAX_ITEM_QTY, item.quantity + delta);
            if (next <= 0) return prev.filter((_, i) => i !== index);
            return prev.map((it, i) => (i === index ? { ...it, quantity: next } : it));
        });
    }, []);

    const updateNotes = useCallback((index: number, notes: string) => {
        setCart((prev) => prev.map((item, i) => (i === index ? { ...item, observations: notes } : item)));
    }, []);

    /** Zera o pedido atual (depois de finalizar, guardar ou limpar). */
    const resetOrder = () => {
        setCart([]);
        setCustomerName('');
        setCustomerPhone('');
        setCouponCode('');
        setDiscountValue(0);
        setOrderNotes('');
        setOrderType('dine_in');
        setTableId(null);
    };

    const changeOrderType = (t: PosOrderType) => {
        setOrderType(t);
        // Mesa só no consumo no local
        if (t !== 'dine_in') setTableId(null);
    };

    // ─── Pedidos em espera ────────────────────────────────────────────────────
    const tableLabel = (id: number | null) => {
        const t = id ? tables.find((x) => x.id === id) : null;
        return t ? `Mesa ${t.number}` : null;
    };
    const defaultLabel = () => customerName || (orderType === 'dine_in' ? tableLabel(tableId) : null) || `Pedido ${heldCarts.length + 1}`;

    const currentAsHeld = (label: string): HeldCart => ({
        id: newAttemptKey(),
        label,
        items: cart,
        customer_name: customerName,
        customer_phone: customerPhone,
        created_at: Date.now(),
        order_type: orderType,
        table_id: orderType === 'dine_in' ? tableId : null,
        order_notes: orderNotes,
        discount_type: discountType,
        discount_value: discountValue,
        coupon_code: couponCode,
    });

    const holdCart = (label: string) => {
        if (cart.length === 0) return;
        setHeldCarts((prev) => [...prev, currentAsHeld(label)]);
        resetOrder();
        setCartSheetOpen(false);
        toast.success(`“${label}” guardado em espera.`);
    };

    const restoreHeldCart = (id: string) => {
        const held = heldCarts.find((h) => h.id === id);
        if (!held) return;
        // O pedido aberto nunca se perde: vai para a espera no lugar do retomado.
        const swapped = cart.length > 0 ? currentAsHeld(defaultLabel()) : null;
        setCart(held.items);
        setCustomerName(held.customer_name);
        setCustomerPhone(held.customer_phone);
        setOrderType(held.order_type ?? 'dine_in');
        setTableId(held.order_type === 'dine_in' || !held.order_type ? (held.table_id ?? null) : null);
        setOrderNotes(held.order_notes ?? '');
        setDiscountType(held.discount_type ?? 'fixed');
        setDiscountValue(canDiscount ? (held.discount_value ?? 0) : 0);
        setCouponCode(held.coupon_code ?? '');
        setHeldCarts((prev) => [...prev.filter((h) => h.id !== id), ...(swapped ? [swapped] : [])]);
        setHeldPanelOpen(false);
        if (swapped) toast.info(`O pedido que estava aberto foi guardado como “${swapped.label}”.`);
    };

    const discardHeldCart = (id: string) => setHeldCarts((prev) => prev.filter((h) => h.id !== id));

    // Mesa escolhida em "Mesas": começa o pedido dela (o que estava aberto vai para a espera)
    useEffect(() => {
        if (!initialTableId || !tables.some((t) => t.id === initialTableId)) return;
        if (orderType === 'dine_in' && tableId === initialTableId) return;
        if (cart.length > 0) {
            const label = defaultLabel();
            setHeldCarts((prev) => [...prev, currentAsHeld(label)]);
            resetOrder();
            toast.info(`O pedido que estava aberto foi guardado como “${label}”.`);
        }
        setOrderType('dine_in');
        setTableId(initialTableId);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [initialTableId]);

    // ─── Produto tocado ───────────────────────────────────────────────────────
    const onProductClick = useCallback(
        (product: PosProduct) => {
            if (!product.is_available) return;
            if (product.extra_groups.length > 0) setExtrasProduct(product);
            else addItem(product, [], '');
        },
        [addItem],
    );

    const qtyByProduct = useMemo(() => {
        const map = new Map<number, number>();
        for (const item of cart) map.set(item.product_id, (map.get(item.product_id) ?? 0) + item.quantity);
        return map;
    }, [cart]);
    const cartQtyForProduct = useCallback((id: number): number => qtyByProduct.get(id) ?? 0, [qtyByProduct]);

    const openPayment = () => {
        if (cart.length === 0) return;
        setCartSheetOpen(false);
        setPaymentModalOpen(true);
    };

    // ─── Atalhos de teclado ───────────────────────────────────────────────────
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (paymentModalOpen || extrasProduct || heldPanelOpen) return;
            if (e.key === 'F9') {
                e.preventDefault();
                openPayment();
            } else if (e.key === 'F8') {
                e.preventDefault();
                holdCart(defaultLabel());
            } else if (e.key === 'F2' || (e.key === '/' && !e.ctrlKey && !e.metaKey && !isTypingTarget(e.target))) {
                e.preventDefault();
                setCartSheetOpen(false);
                const input = document.getElementById(POS_SEARCH_INPUT_ID) as HTMLInputElement | null;
                input?.focus();
                input?.select();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    // A folha do pedido só existe abaixo de lg: fecha ao virar desktop (girar o tablet, redimensionar)
    useEffect(() => {
        const mq = window.matchMedia('(min-width: 1024px)');
        const onChange = () => mq.matches && setCartSheetOpen(false);
        mq.addEventListener('change', onChange);
        return () => mq.removeEventListener('change', onChange);
    }, []);

    // ─── Painel do pedido (desktop e folha no celular) ────────────────────────
    const panelProps = {
        cart,
        onRemove: removeFromCart,
        onUpdateQty: updateQty,
        onUpdateNotes: updateNotes,
        onClear: resetOrder,
        onHold: holdCart,
        onFinalizar: openPayment,
        heldCount: heldCarts.length,
        onOpenHeld: () => {
            setCartSheetOpen(false);
            setHeldPanelOpen(true);
        },
        orderType,
        onOrderTypeChange: changeOrderType,
        customerName,
        customerPhone,
        onCustomerChange: (name: string, phone: string) => {
            setCustomerName(name);
            setCustomerPhone(phone);
        },
        discountType,
        discountValue,
        onDiscountTypeChange: setDiscountType,
        onDiscountValueChange: setDiscountValue,
        couponCode,
        onCouponChange: setCouponCode,
        orderNotes,
        onNotesChange: setOrderNotes,
        quote,
        quoteLoading,
        localSubtotal,
        canDiscount,
        tables: usesTables ? tables : [],
        tableId,
        onTableChange: setTableId,
    };

    // ─── Render ───────────────────────────────────────────────────────────────
    // Equipe no celular: a barra de baixo navega e a Conta guarda a aparência
    const { tabBar } = useShell();

    const toolbar = (
        <header className="flex h-16 shrink-0 items-center gap-2 border-b bg-card px-3 sm:gap-3 lg:px-5">
            <ShellMenuButton />
            {store.logo_url ? (
                <img src={store.logo_url} alt="" className="size-10 shrink-0 rounded-xl object-cover ring-1 ring-border" />
            ) : (
                <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand text-brand-foreground">
                    <Store className="size-5" />
                </span>
            )}
            <div className="min-w-0">
                <h1 className="truncate text-base leading-tight font-semibold tracking-tight">{title}</h1>
                <p className="truncate text-xs text-muted-foreground">{store.name}</p>
            </div>

            <div className="ml-auto flex items-center gap-1">
                <LiveIndicator className="mr-1" />
                <Popover>
                    <PopoverTrigger render={<Button type="button" variant="ghost" size="icon" className="hidden lg:inline-flex" aria-label="Atalhos de teclado" />}>
                        <Keyboard className="size-[1.15rem]" />
                    </PopoverTrigger>
                    <PopoverContent align="end" className="w-80">
                        <p className="mb-3 text-sm font-semibold">Atalhos de teclado</p>
                        <ul className="space-y-2">
                            {SHORTCUTS.map((s) => (
                                <li key={s.label} className="flex items-center justify-between gap-3 text-sm">
                                    <span className="text-muted-foreground">{s.label}</span>
                                    <span className="flex items-center gap-1">
                                        {s.keys.map((k, i) => (k === '-' ? <span key={i} className="text-xs text-muted-foreground">a</span> : <Kbd key={i}>{k}</Kbd>))}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </PopoverContent>
                </Popover>
                <ThemeToggle className={tabBar ? 'hidden lg:flex' : undefined} />
            </div>
        </header>
    );

    return (
        <>
            <div className="flex h-full overflow-hidden bg-background">
                {/* Produtos */}
                <div className="relative flex min-w-0 flex-1 flex-col">
                    <PosProductGrid categories={categories} onProductClick={onProductClick} cartQtyForProduct={cartQtyForProduct} toolbar={toolbar} bottomInset />

                    {/* Resumo fixo (celular/tablet): abre o pedido em uma folha */}
                    <div className="pointer-events-none absolute inset-x-0 bottom-0 z-10 bg-linear-to-t from-background via-background/80 to-transparent p-3 pt-6 lg:hidden">
                        <button
                            type="button"
                            onClick={() => setCartSheetOpen(true)}
                            aria-label={`Ver pedido: ${plural(cartCount, 'item', 'itens')}, total ${money(cartTotal)}`}
                            className="pointer-events-auto mx-auto flex w-full max-w-xl items-center gap-3 rounded-full bg-primary p-1.5 pl-2 text-primary-foreground shadow-float transition-transform outline-none focus-visible:ring-3 focus-visible:ring-ring active:scale-[0.98]"
                        >
                            <span className="relative flex size-11 shrink-0 items-center justify-center rounded-full bg-primary-foreground/10">
                                <ShoppingBasket className="size-5" />
                                {cartCount > 0 && (
                                    <span
                                        key={cartCount}
                                        className="absolute -top-1 -right-1 flex h-5 min-w-5 animate-pop items-center justify-center rounded-full bg-brand px-1 text-[11px] font-bold text-brand-foreground tabular-nums"
                                    >
                                        {cartCount}
                                    </span>
                                )}
                            </span>
                            <span className="min-w-0 flex-1 text-left">
                                <span className="block truncate text-xs opacity-70">
                                    {cartCount > 0 ? plural(cartCount, 'item', 'itens') : 'Pedido vazio'}
                                    {orderType === 'dine_in' && tableLabel(tableId) ? ` · ${tableLabel(tableId)}` : ''}
                                    {heldCarts.length > 0 ? ` · ${heldCarts.length} em espera` : ''}
                                </span>
                                <span className="block text-lg leading-tight font-bold tracking-tight tabular-nums">{money(cartTotal)}</span>
                            </span>
                            <span className="flex h-11 shrink-0 items-center gap-1.5 rounded-full bg-primary-foreground px-5 text-sm font-semibold text-primary">
                                Ver pedido
                                <ChevronUp className="size-4" />
                            </span>
                        </button>
                    </div>
                </div>

                {/* Pedido (desktop) */}
                <aside aria-label="Pedido atual" className="hidden w-[380px] shrink-0 border-l lg:flex xl:w-[420px]">
                    <PosCartSidebar {...panelProps} className="w-full" />
                </aside>
            </div>

            {/* Pedido (celular/tablet): altura do conteúdo, no máximo a tela (a lista rola dentro). Um h-[...] aqui
                não vale: o data-[side=bottom]:h-auto da folha ganha dele. */}
            <Sheet open={cartSheetOpen} onOpenChange={setCartSheetOpen}>
                <SheetContent
                    side="bottom"
                    showCloseButton={false}
                    className="max-h-[min(92dvh,calc(100dvh-var(--app-top)-1rem))] gap-0 overflow-hidden rounded-t-3xl p-0 pb-[env(safe-area-inset-bottom)] lg:hidden"
                >
                    <SheetTitle className="sr-only">Pedido atual</SheetTitle>
                    <div className="flex shrink-0 justify-center bg-card pt-2.5" aria-hidden>
                        <span className="h-1.5 w-10 rounded-full bg-muted-foreground/30" />
                    </div>
                    <PosCartSidebar {...panelProps} onClose={() => setCartSheetOpen(false)} className="min-h-0 flex-1" />
                </SheetContent>
            </Sheet>

            {/* Pedidos em espera */}
            <PosHeldCarts
                open={heldPanelOpen}
                heldCarts={heldCarts}
                tables={tables}
                onClose={() => setHeldPanelOpen(false)}
                onRestore={restoreHeldCart}
                onDiscard={discardHeldCart}
            />

            {/* Opções do produto */}
            {extrasProduct && (
                <PosExtrasModal
                    product={extrasProduct}
                    withQuantity
                    onClose={() => setExtrasProduct(null)}
                    onConfirm={(extras, observations, quantity) => {
                        addItem(extrasProduct, extras, observations, quantity);
                        setExtrasProduct(null);
                    }}
                />
            )}

            {/* Pagamento */}
            {paymentModalOpen && (
                <PosPaymentModal
                    cart={cart}
                    customerName={customerName}
                    customerPhone={customerPhone}
                    orderType={orderType}
                    onOrderTypeChange={changeOrderType}
                    tables={usesTables ? tables : []}
                    tableId={tableId}
                    onTableChange={setTableId}
                    paymentMethods={store.payment_methods}
                    deliveryZones={delivery_zones}
                    baseBody={paymentBody}
                    quoteUrl={endpoints.quote}
                    submitUrl={endpoints.store}
                    onClose={() => setPaymentModalOpen(false)}
                    onSuccess={() => {
                        // A mensagem "Pedido #N criado." chega pelo flash do servidor (aviso do painel).
                        setPaymentModalOpen(false);
                        resetOrder();
                    }}
                />
            )}
        </>
    );
}
