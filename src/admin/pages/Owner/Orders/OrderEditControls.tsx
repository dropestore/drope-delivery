import { useEffect, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { Check, CircleAlert, Loader2, MapPin, MessageSquareText, Minus, PackagePlus, Pencil, Plus, Receipt, Search, X } from 'lucide-react';
import { Slot } from '@/app/slots';
import { Field } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { csrfFetch } from '@/lib/csrf';
import { money } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { OrderItem, ProductOption } from '@/types/orders';
import { ORDER_TYPE_META, type OrderType } from './OrderShared';

// ─────────────────────────────────────────────
// Peças internas
// ─────────────────────────────────────────────

function InlineError({ children }: { children: ReactNode }) {
    return (
        <p role="alert" className="flex items-center gap-1.5 text-xs font-medium text-danger-text animate-fade-in">
            <CircleAlert className="size-3.5 shrink-0" />
            {children}
        </p>
    );
}

function ErrorCallout({ children }: { children: ReactNode }) {
    return (
        <div
            role="alert"
            className="flex items-start gap-2 rounded-xl bg-danger-soft px-3.5 py-2.5 text-sm font-medium text-danger-text animate-fade-in"
        >
            <CircleAlert className="mt-0.5 size-4 shrink-0" />
            <span>{children}</span>
        </div>
    );
}

/** Rodapé fixo dos diálogos com conteúdo rolável. */
function DialogActions({ children }: { children: ReactNode }) {
    return (
        <div className="flex shrink-0 flex-col-reverse gap-2 rounded-b-3xl border-t border-border bg-subtle px-6 py-4 sm:flex-row sm:justify-end">
            {children}
        </div>
    );
}

// ─────────────────────────────────────────────
// 1. PhoneEditControl
// ─────────────────────────────────────────────

interface PhoneEditControlProps {
    orderId: number;
    currentPhone: string | null;
    onSaved: (phone: string) => void;
}

export function PhoneEditControl({ orderId, currentPhone, onSaved }: PhoneEditControlProps) {
    const [editing, setEditing] = useState(false);
    const [value, setValue] = useState(currentPhone ?? '');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const inputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (editing && inputRef.current) {
            inputRef.current.focus();
        }
    }, [editing]);

    // Mantém o valor em dia se o pai atualizar o telefone (ex.: depois de salvar)
    useEffect(() => {
        if (!editing) setValue(currentPhone ?? '');
    }, [currentPhone, editing]);

    async function handleSave() {
        if (saving) return;
        setSaving(true);
        setError(null);
        try {
            const res = await csrfFetch(`/dashboard/orders/${orderId}/phone`, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ phone: value }),
            });
            const data = await res.json().catch(() => null);
            if (!res.ok || !data) {
                setError(data?.message ?? 'Não foi possível salvar. Tente de novo.');
                return;
            }
            onSaved(data.phone ?? value);
            setEditing(false);
        } catch {
            setError('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setSaving(false);
        }
    }

    function handleCancel() {
        setValue(currentPhone ?? '');
        setEditing(false);
        setError(null);
    }

    function handleKeyDown(e: KeyboardEvent<HTMLInputElement>) {
        if (e.key === 'Enter') handleSave();
        if (e.key === 'Escape') {
            e.stopPropagation();
            handleCancel();
        }
    }

    if (!editing) {
        return (
            <span className="inline-flex items-center gap-1">
                <span className={cn('text-sm tabular', currentPhone ? 'text-foreground' : 'text-muted-foreground')}>
                    {currentPhone ?? 'Sem telefone'}
                </span>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-xs"
                    onClick={() => setEditing(true)}
                    aria-label="Editar telefone"
                    title="Editar telefone"
                >
                    <Pencil />
                </Button>
            </span>
        );
    }

    return (
        <span className="flex flex-col gap-1.5">
            <span className="flex items-center gap-1">
                <Input
                    ref={inputRef}
                    type="tel"
                    value={value}
                    onChange={(e) => setValue(e.target.value)}
                    onKeyDown={handleKeyDown}
                    aria-label="Telefone do cliente"
                    className="h-8 w-44 rounded-lg px-2.5 text-sm md:text-sm"
                    placeholder="(00) 00000-0000"
                />
                <Button type="button" size="icon-sm" variant="success" onClick={handleSave} disabled={saving} aria-label="Salvar telefone">
                    {saving ? <Loader2 className="animate-spin" /> : <Check />}
                </Button>
                <Button type="button" size="icon-sm" variant="ghost" onClick={handleCancel} disabled={saving} aria-label="Cancelar edição">
                    <X />
                </Button>
            </span>
            {error && <InlineError>{error}</InlineError>}
        </span>
    );
}

// ─────────────────────────────────────────────
// 2. ItemNoteEditControl
// ─────────────────────────────────────────────

interface ItemNoteEditControlProps {
    orderId: number;
    itemId: number;
    currentNote: string | null;
    onSaved: (note: string | null, itemsSnapshot?: unknown[]) => void;
}

export function ItemNoteEditControl({ orderId, itemId, currentNote, onSaved }: ItemNoteEditControlProps) {
    const [editing, setEditing] = useState(false);
    const [value, setValue] = useState(currentNote ?? '');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const textareaRef = useRef<HTMLTextAreaElement>(null);

    useEffect(() => {
        if (editing && textareaRef.current) {
            textareaRef.current.focus();
        }
    }, [editing]);

    useEffect(() => {
        if (!editing) setValue(currentNote ?? '');
    }, [currentNote, editing]);

    async function handleSave() {
        if (saving) return;
        setSaving(true);
        setError(null);
        try {
            const res = await csrfFetch(`/dashboard/orders/${orderId}/items/${itemId}/notes`, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ notes: value.trim() || null }),
            });
            const data = await res.json().catch(() => null);
            if (!res.ok || !data) {
                setError(data?.message ?? 'Não foi possível salvar. Tente de novo.');
                return;
            }
            onSaved(data.notes ?? (value.trim() || null), Array.isArray(data.items_snapshot) ? data.items_snapshot : undefined);
            setEditing(false);
        } catch {
            setError('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setSaving(false);
        }
    }

    function handleCancel() {
        setValue(currentNote ?? '');
        setEditing(false);
        setError(null);
    }

    function handleKeyDown(e: KeyboardEvent<HTMLTextAreaElement>) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            handleCancel();
        }
        if (e.key === 'Enter' && e.ctrlKey) handleSave();
    }

    if (!editing) {
        if (currentNote) {
            return (
                <span className="mt-1.5 flex items-start gap-1">
                    <span className="inline-flex min-w-0 items-start gap-1.5 rounded-lg bg-warning-soft px-2 py-1 text-xs font-medium text-warning-text">
                        <MessageSquareText className="mt-px size-3.5 shrink-0" />
                        <span className="break-words">{currentNote}</span>
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-xs"
                        onClick={() => setEditing(true)}
                        aria-label="Editar observação do item"
                        title="Editar observação"
                    >
                        <Pencil />
                    </Button>
                </span>
            );
        }
        return (
            <button
                type="button"
                onClick={() => setEditing(true)}
                // No computador aparece ao passar o mouse na linha do item (menos poluição);
                // no celular/tablet (sem mouse) fica sempre visível.
                className="mt-1 inline-flex items-center gap-1 rounded-md text-xs font-medium text-muted-foreground transition-[color,opacity] outline-none group-hover/item:opacity-100 hover:text-foreground focus-visible:opacity-100 focus-visible:ring-3 focus-visible:ring-ring [@media(hover:hover)]:opacity-0"
            >
                <Plus className="size-3" />
                Observação
            </button>
        );
    }

    return (
        <span className="mt-2 flex flex-col gap-2">
            <Textarea
                ref={textareaRef}
                rows={2}
                value={value}
                onChange={(e) => setValue(e.target.value)}
                onKeyDown={handleKeyDown}
                aria-label="Observação do item"
                placeholder="Ex.: sem cebola, bem passado…"
                className="min-h-16 rounded-lg px-3 py-2 text-sm md:text-sm"
            />
            <span className="flex flex-wrap items-center gap-1.5">
                <Button type="button" size="xs" onClick={handleSave} disabled={saving}>
                    {saving ? <Loader2 className="animate-spin" /> : <Check />}
                    Salvar
                </Button>
                <Button type="button" size="xs" variant="ghost" onClick={handleCancel} disabled={saving}>
                    Cancelar
                </Button>
                <span className="ml-auto hidden text-[11px] text-muted-foreground sm:inline">Ctrl+Enter salva</span>
            </span>
            {error && <InlineError>{error}</InlineError>}
        </span>
    );
}

// ─────────────────────────────────────────────
// 3. AddProductModal
// ─────────────────────────────────────────────

interface ExtraOption {
    id: number;
    name: string;
    price: number;
    availability?: string;
}

interface ExtraGroup {
    id: number;
    title: string;
    type?: string;
    pricing_mode?: string;
    min_selections: number;
    max_selections: number;
    is_required: boolean;
    options: ExtraOption[];
}

type ProductWithExtras = ProductOption & { extra_groups?: ExtraGroup[] };

interface AddProductModalProps {
    orderId: number;
    products: ProductOption[];
    /** items: todas as linhas novas (o mesmo produto pode virar mais de uma linha: caixa + avulsas). */
    onAdded: (
        item: OrderItem,
        totals: { subtotal: number; total: number; card_surcharge?: number },
        itemsSnapshot: unknown[],
        items?: OrderItem[],
    ) => void;
    onClose: () => void;
}

export function AddProductModal({ orderId, products, onAdded, onClose }: AddProductModalProps) {
    const [search, setSearch] = useState('');
    const [selectedProduct, setSelectedProduct] = useState<ProductWithExtras | null>(null);
    const [quantity, setQuantity] = useState(1);
    const [observation, setObservation] = useState('');
    const [adding, setAdding] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // Adicionais escolhidos: { [grupo]: { [opção]: quantidade } }
    const [selectedExtras, setSelectedExtras] = useState<Record<number, Record<number, number>>>({});
    const searchRef = useRef<HTMLInputElement>(null);

    // Troca de produto: zera os adicionais
    useEffect(() => {
        if (selectedProduct) setSelectedExtras({});
    }, [selectedProduct?.id]);

    const filteredProducts = useMemo(() => {
        const term = search.toLowerCase().trim();
        if (!term) return products;
        return products.filter((p) => p.name.toLowerCase().includes(term));
    }, [products, search]);

    function getOptionQty(groupId: number, optionId: number): number {
        return selectedExtras[groupId]?.[optionId] ?? 0;
    }

    function toggleExtra(groupId: number, optionId: number, maxSelections: number) {
        setSelectedExtras((prev) => {
            const g = { ...(prev[groupId] ?? {}) };
            if (g[optionId]) {
                delete g[optionId];
            } else {
                if (maxSelections === 1) {
                    Object.keys(g).forEach((k) => delete g[parseInt(k)]);
                }
                const total = Object.values(g).reduce((s, v) => s + v, 0);
                if (maxSelections > 0 && total >= maxSelections) return prev;
                g[optionId] = 1;
            }
            return { ...prev, [groupId]: g };
        });
    }

    function incrementExtra(groupId: number, optionId: number, maxSelections: number) {
        setSelectedExtras((prev) => {
            const g = { ...(prev[groupId] ?? {}) };
            const total = Object.values(g).reduce((s, v) => s + v, 0);
            if (maxSelections > 0 && total >= maxSelections) return prev;
            g[optionId] = (g[optionId] ?? 0) + 1;
            return { ...prev, [groupId]: g };
        });
    }

    function decrementExtra(groupId: number, optionId: number) {
        setSelectedExtras((prev) => {
            const g = { ...(prev[groupId] ?? {}) };
            g[optionId] = Math.max(0, (g[optionId] ?? 0) - 1);
            if (g[optionId] === 0) delete g[optionId];
            return { ...prev, [groupId]: g };
        });
    }

    const productExtras = useMemo<ExtraGroup[]>(() => selectedProduct?.extra_groups ?? [], [selectedProduct]);
    const hasExtras = productExtras.length > 0;

    // Preço efetivo considerando sabores (maior / média) e adicionais
    const effectivePrice = useMemo(() => {
        if (!selectedProduct) return 0;
        let base = selectedProduct.price;
        let addons = 0;
        for (const g of productExtras) {
            const selected: number[] = [];
            for (const o of g.options) {
                const qty = selectedExtras[g.id]?.[o.id] ?? 0;
                if (g.type === 'flavor' && g.pricing_mode !== 'sum') {
                    for (let i = 0; i < qty; i++) selected.push(o.price);
                } else {
                    addons += o.price * qty;
                }
            }
            if (g.type === 'flavor' && g.pricing_mode !== 'sum' && selected.length > 0) {
                base = g.pricing_mode === 'highest' ? Math.max(...selected) : Math.round(selected.reduce((a, b) => a + b, 0) / selected.length);
            }
        }
        return base + addons;
    }, [selectedProduct, selectedExtras, productExtras]);

    function validateExtras(): boolean {
        for (const g of productExtras) {
            if (g.is_required) {
                const total = Object.values(selectedExtras[g.id] ?? {}).reduce((s, v) => s + v, 0);
                if (total < g.min_selections) return false;
            }
        }
        return true;
    }

    async function handleConfirm() {
        if (!selectedProduct || adding) return;
        if (hasExtras && !validateExtras()) {
            setError('Escolha os adicionais obrigatórios.');
            return;
        }

        // Só os ids das opções escolhidas: o preço (produto, adicionais e sabores) vem do cardápio, no servidor.
        const options: Array<{ option_id: number; quantity: number }> = [];
        for (const g of productExtras) {
            for (const o of g.options) {
                const qty = getOptionQty(g.id, o.id);
                if (qty > 0) options.push({ option_id: o.id, quantity: qty });
            }
        }

        setAdding(true);
        setError(null);
        try {
            const res = await csrfFetch(`/dashboard/orders/${orderId}/items`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    product_id: selectedProduct.id,
                    quantity,
                    options,
                    observations: observation || null,
                }),
            });
            const data = await res.json().catch(() => null);
            if (!res.ok || !data?.item) {
                // Recusa do cardápio (opção esgotada, produto fora de venda...): mostra o motivo.
                setError(data?.message ?? 'Não foi possível adicionar o produto. Tente de novo.');
                return;
            }
            onAdded(
                data.item as OrderItem,
                data.order_totals as { subtotal: number; total: number; card_surcharge?: number },
                (data.items_snapshot ?? []) as unknown[],
                Array.isArray(data.items) ? (data.items as OrderItem[]) : undefined,
            );
            onClose();
        } catch {
            setError('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setAdding(false);
        }
    }

    const lineTotal = effectivePrice * quantity;

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !adding) onClose();
            }}
        >
            <DialogContent initialFocus={searchRef} className="flex max-h-[min(88dvh,46rem)] flex-col gap-0 p-0 sm:max-w-lg">
                <DialogHeader className="shrink-0 px-6 pt-6 pb-4">
                    <DialogTitle>Adicionar produto</DialogTitle>
                    <DialogDescription>
                        Escolha o produto, a quantidade e os adicionais. O preço é o do cardápio e o total do pedido é atualizado na hora.
                    </DialogDescription>
                </DialogHeader>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 pb-5">
                    {/* Busca */}
                    <div className="relative">
                        <Search className="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            ref={searchRef}
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Buscar produto pelo nome…"
                            aria-label="Buscar produto"
                            className="pl-10"
                        />
                    </div>

                    {/* Lista de produtos */}
                    <div
                        role="listbox"
                        aria-label="Produtos"
                        className="max-h-56 divide-y divide-border overflow-y-auto rounded-xl border border-border"
                    >
                        {filteredProducts.length === 0 ? (
                            <p className="px-4 py-6 text-center text-sm text-muted-foreground">Nenhum produto encontrado.</p>
                        ) : (
                            filteredProducts.map((product) => {
                                const isSelected = selectedProduct?.id === product.id;
                                return (
                                    <button
                                        key={product.id}
                                        type="button"
                                        role="option"
                                        aria-selected={isSelected}
                                        onClick={() => {
                                            setSelectedProduct(product as ProductWithExtras);
                                            setError(null);
                                        }}
                                        className={cn(
                                            'flex w-full items-center gap-2 px-3.5 py-2.5 text-left text-sm transition-colors outline-none focus-visible:bg-accent',
                                            isSelected ? 'bg-brand-soft font-semibold text-brand-text' : 'text-foreground hover:bg-accent/60',
                                        )}
                                    >
                                        <span className="min-w-0 flex-1 truncate">{product.name}</span>
                                        <span className={cn('shrink-0 tabular', isSelected ? 'text-brand-text' : 'text-muted-foreground')}>
                                            {money(product.price)}
                                        </span>
                                        {isSelected && <Check className="size-4 shrink-0" />}
                                    </button>
                                );
                            })
                        )}
                    </div>

                    {selectedProduct && (
                        <div className="space-y-4 animate-fade-in">
                            {/* Quantidade + preço */}
                            <div className="grid grid-cols-[auto_1fr] gap-3">
                                <Field label="Quantidade">
                                    <div className="flex h-10 items-center rounded-xl border border-input bg-card shadow-card">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="rounded-r-none"
                                            onClick={() => setQuantity((q) => Math.max(1, q - 1))}
                                            disabled={quantity <= 1}
                                            aria-label="Diminuir quantidade"
                                        >
                                            <Minus />
                                        </Button>
                                        <input
                                            type="number"
                                            min={1}
                                            value={quantity}
                                            onChange={(e) => setQuantity(Math.max(1, parseInt(e.target.value) || 1))}
                                            aria-label="Quantidade"
                                            className="h-full w-12 bg-transparent text-center text-sm font-semibold text-foreground outline-none tabular [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                                        />
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="rounded-l-none"
                                            onClick={() => setQuantity((q) => q + 1)}
                                            aria-label="Aumentar quantidade"
                                        >
                                            <Plus />
                                        </Button>
                                    </div>
                                </Field>
                                <Field label="Preço de cada um" hint="Preço do cardápio, com os adicionais.">
                                    <div
                                        aria-live="polite"
                                        className="flex h-10 items-center rounded-xl border border-input bg-muted/50 px-3.5 text-sm font-semibold text-foreground tabular"
                                    >
                                        {money(effectivePrice)}
                                    </div>
                                </Field>
                            </div>

                            {/* Adicionais */}
                            {hasExtras && (
                                <div className="space-y-3">
                                    {productExtras.map((group) => {
                                        const groupTotal = Object.values(selectedExtras[group.id] ?? {}).reduce((s, v) => s + v, 0);
                                        return (
                                            <div key={group.id} className="overflow-hidden rounded-xl border border-border">
                                                <div className="flex items-center justify-between gap-2 bg-muted/60 px-3.5 py-2.5">
                                                    <div className="flex min-w-0 items-center gap-2">
                                                        <span className="truncate text-sm font-semibold text-foreground">{group.title}</span>
                                                        {group.is_required && (
                                                            <Badge variant="danger" className="h-5 px-2 text-[10px]">
                                                                Obrigatório
                                                            </Badge>
                                                        )}
                                                    </div>
                                                    <span className="shrink-0 text-xs text-muted-foreground">
                                                        {group.min_selections === group.max_selections
                                                            ? `Escolha ${group.min_selections}`
                                                            : `Até ${group.max_selections}`}
                                                    </span>
                                                </div>
                                                <div className="divide-y divide-border">
                                                    {group.options
                                                        .filter((o) => o.availability !== 'unavailable')
                                                        .map((option) => {
                                                            const qty = getOptionQty(group.id, option.id);
                                                            const atMax = group.max_selections > 0 && groupTotal >= group.max_selections && qty === 0;
                                                            const single = group.max_selections === 1;
                                                            return (
                                                                <div
                                                                    key={option.id}
                                                                    className={cn(
                                                                        'flex items-center justify-between gap-3 px-3.5 py-2.5 transition-opacity',
                                                                        atMax && 'opacity-40',
                                                                    )}
                                                                >
                                                                    <div className="min-w-0">
                                                                        <p className="truncate text-sm font-medium text-foreground">{option.name}</p>
                                                                        {option.price > 0 && (
                                                                            <p className="text-xs font-medium text-brand-text tabular">
                                                                                + {money(option.price)}
                                                                            </p>
                                                                        )}
                                                                    </div>
                                                                    {single ? (
                                                                        <button
                                                                            type="button"
                                                                            role="radio"
                                                                            aria-checked={qty > 0}
                                                                            aria-label={option.name}
                                                                            onClick={() => toggleExtra(group.id, option.id, 1)}
                                                                            className={cn(
                                                                                'flex size-6 shrink-0 items-center justify-center rounded-full border-2 transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring',
                                                                                qty > 0
                                                                                    ? 'border-brand bg-brand text-brand-foreground'
                                                                                    : 'border-border hover:border-foreground/30',
                                                                            )}
                                                                        >
                                                                            {qty > 0 && <Check className="size-3.5" strokeWidth={3} />}
                                                                        </button>
                                                                    ) : (
                                                                        <div className="flex shrink-0 items-center gap-1.5">
                                                                            <Button
                                                                                type="button"
                                                                                variant="outline"
                                                                                size="icon-xs"
                                                                                className="rounded-full"
                                                                                onClick={() => decrementExtra(group.id, option.id)}
                                                                                disabled={qty === 0}
                                                                                aria-label={`Tirar ${option.name}`}
                                                                            >
                                                                                <Minus />
                                                                            </Button>
                                                                            <span className="w-5 text-center text-sm font-semibold tabular">
                                                                                {qty}
                                                                            </span>
                                                                            <Button
                                                                                type="button"
                                                                                variant="outline"
                                                                                size="icon-xs"
                                                                                className="rounded-full"
                                                                                onClick={() =>
                                                                                    !atMax &&
                                                                                    incrementExtra(group.id, option.id, group.max_selections)
                                                                                }
                                                                                disabled={atMax}
                                                                                aria-label={`Adicionar ${option.name}`}
                                                                            >
                                                                                <Plus />
                                                                            </Button>
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            );
                                                        })}
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}

                            {/* Observação */}
                            <Field label="Observação" optional htmlFor="add-product-obs">
                                <Textarea
                                    id="add-product-obs"
                                    value={observation}
                                    onChange={(e) => setObservation(e.target.value)}
                                    placeholder="Ex.: sem cebola, bem passado…"
                                    rows={2}
                                    maxLength={500}
                                    className="min-h-16"
                                />
                            </Field>
                        </div>
                    )}

                    {error && <ErrorCallout>{error}</ErrorCallout>}
                </div>

                <DialogActions>
                    <Button type="button" variant="outline" onClick={onClose} disabled={adding}>
                        Cancelar
                    </Button>
                    <Button type="button" variant="brand" onClick={handleConfirm} disabled={!selectedProduct || adding}>
                        {adding ? <Loader2 className="animate-spin" /> : <PackagePlus />}
                        {adding ? 'Adicionando…' : selectedProduct ? `Adicionar · ${money(lineTotal)}` : 'Adicionar'}
                    </Button>
                </DialogActions>
            </DialogContent>
        </Dialog>
    );
}

// ─────────────────────────────────────────────
// 4. ExtraFeeControl
// ─────────────────────────────────────────────

interface ExtraFeeControlProps {
    orderId: number;
    onAdded: (totals: { subtotal: number; total: number; card_surcharge?: number }, itemsSnapshot: unknown[]) => void;
    triggerClassName?: string;
    triggerLabel?: string;
}

export function ExtraFeeControl({ orderId, onAdded, triggerClassName, triggerLabel = 'Taxa extra' }: ExtraFeeControlProps) {
    const [open, setOpen] = useState(false);
    const [name, setName] = useState('');
    const [amount, setAmount] = useState('');
    const [adding, setAdding] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const nameRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (open && nameRef.current) {
            nameRef.current.focus();
        }
    }, [open]);

    function handleCancel() {
        setOpen(false);
        setName('');
        setAmount('');
        setError(null);
    }

    async function handleConfirm() {
        if (adding) return;
        const trimmedName = name.trim();
        const amountFloat = parseFloat(amount.replace(',', '.'));

        if (!trimmedName) {
            setError('Dê um nome para a taxa.');
            return;
        }
        if (isNaN(amountFloat) || amountFloat <= 0) {
            setError('Valor inválido. Digite um valor maior que zero.');
            return;
        }

        const amountCents = Math.round(amountFloat * 100);
        setAdding(true);
        setError(null);

        try {
            const res = await csrfFetch(`/dashboard/orders/${orderId}/extra-fee`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ name: trimmedName, amount: amountCents }),
            });
            const data = await res.json().catch(() => null);
            if (!res.ok || !data?.order_totals) {
                setError(data?.message ?? 'Não foi possível adicionar a taxa. Tente de novo.');
                return;
            }
            onAdded(data.order_totals as { subtotal: number; total: number; card_surcharge?: number }, (data.items_snapshot ?? []) as unknown[]);
            handleCancel();
        } catch {
            setError('Sem conexão. Verifique a internet e tente de novo.');
        } finally {
            setAdding(false);
        }
    }

    function handleKeyDown(e: KeyboardEvent) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            handleCancel();
        }
        if (e.key === 'Enter') handleConfirm();
    }

    if (!open) {
        return (
            <Button type="button" variant="outline" size="sm" className={cn('h-9', triggerClassName)} onClick={() => setOpen(true)}>
                <Receipt />
                {triggerLabel}
            </Button>
        );
    }

    return (
        <div
            className="w-full basis-full space-y-2.5 rounded-xl border border-dashed border-border bg-subtle p-3 animate-fade-in"
            onKeyDown={handleKeyDown}
        >
            <p className="text-xs font-semibold text-foreground">Nova taxa extra</p>
            <div className="flex flex-wrap items-center gap-2">
                <Input
                    ref={nameRef}
                    type="text"
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    placeholder="Nome (ex.: embalagem)"
                    aria-label="Nome da taxa"
                    className="h-9 min-w-0 flex-1 basis-40 rounded-lg text-sm md:text-sm"
                />
                <div className="relative w-28 shrink-0">
                    <span className="pointer-events-none absolute top-1/2 left-2.5 -translate-y-1/2 text-xs text-muted-foreground">R$</span>
                    <Input
                        type="number"
                        min="0"
                        step="0.01"
                        inputMode="decimal"
                        value={amount}
                        onChange={(e) => setAmount(e.target.value)}
                        placeholder="0,00"
                        aria-label="Valor da taxa"
                        className="h-9 rounded-lg pl-8 text-sm tabular md:text-sm"
                    />
                </div>
                <Button type="button" size="sm" onClick={handleConfirm} disabled={adding}>
                    {adding ? <Loader2 className="animate-spin" /> : <Check />}
                    Adicionar
                </Button>
                <Button type="button" size="icon-sm" variant="ghost" onClick={handleCancel} disabled={adding} aria-label="Cancelar taxa">
                    <X />
                </Button>
            </div>
            {error && <InlineError>{error}</InlineError>}
        </div>
    );
}

// ─────────────────────────────────────────────
// 5. ChangeOrderTypeModal
// ─────────────────────────────────────────────

type OrderTypeValue = 'delivery' | 'pickup' | 'dine_in';

interface DeliveryZoneOption {
    id: number;
    name: string;
    fee: number;
}

interface SavedAddress {
    id: number;
    street: string | null;
    number: string | null;
    bairro: string | null;
    complement: string | null;
    reference?: string | null;
}

interface ChangeOrderTypeModalProps {
    orderId: number;
    currentType: OrderTypeValue;
    currentPhone: string | null;
    deliveryZones: DeliveryZoneOption[];
    context: 'owner' | 'pdv';
    onSaved: (updated: {
        order_type: OrderTypeValue;
        delivery_fee: number;
        address_snapshot: any;
        table_id: number | null;
        table: any;
        card_surcharge: number;
        subtotal?: number;
        total: number;
    }) => void;
    onClose: () => void;
}

const TYPE_OPTIONS: OrderTypeValue[] = ['pickup', 'delivery', 'dine_in'];

export function ChangeOrderTypeModal({ orderId, currentType, currentPhone, deliveryZones, context, onSaved, onClose }: ChangeOrderTypeModalProps) {
    const [newType, setNewType] = useState<OrderTypeValue>(currentType);
    const [zoneId, setZoneId] = useState<number | ''>('');
    // Loja sem bairros com taxa (taxa fixa): o bairro é digitado e a loja calcula a taxa.
    const [bairro, setBairro] = useState('');
    const typedBairro = deliveryZones.length === 0;
    const [street, setStreet] = useState('');
    const [number, setNumber] = useState('');
    const [reference, setReference] = useState('');
    const [tableId, setTableId] = useState<number | ''>('');
    const [savedAddresses, setSavedAddresses] = useState<SavedAddress[]>([]);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const updateUrl = context === 'owner' ? `/dashboard/orders/${orderId}/type` : `/pdv/orders/${orderId}/type`;
    const addressesUrl = context === 'owner' ? '/dashboard/orders/addresses-by-phone' : '/pdv/addresses-by-phone';

    useEffect(() => {
        if (newType !== 'delivery' || !currentPhone) return;
        const digits = currentPhone.replace(/\D/g, '');
        if (digits.length < 10) return;
        fetch(`${addressesUrl}?phone=${encodeURIComponent(currentPhone)}`, {
            headers: { Accept: 'application/json' },
        })
            .then((r) => r.json())
            .then((data) => setSavedAddresses(Array.isArray(data) ? data : []))
            .catch(() => setSavedAddresses([]));
    }, [newType, currentPhone, addressesUrl]);

    function selectSavedAddress(addr: SavedAddress) {
        setStreet(addr.street ?? '');
        setNumber(addr.number ?? '');
        setReference(addr.reference ?? addr.complement ?? '');
        setBairro(addr.bairro ?? '');
        const match = deliveryZones.find((z) => (z.name ?? '').toLowerCase() === (addr.bairro ?? '').toLowerCase());
        if (match) setZoneId(match.id);
    }

    async function handleSubmit() {
        setError(null);
        if (newType === 'delivery') {
            if (!typedBairro && !zoneId) {
                setError('Escolha o bairro.');
                return;
            }
            if (!street.trim()) {
                setError('Informe a rua.');
                return;
            }
            if (!number.trim()) {
                setError('Informe o número.');
                return;
            }
        }

        setSaving(true);
        try {
            const res = await csrfFetch(updateUrl, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    order_type: newType,
                    delivery_zone_id: newType === 'delivery' && zoneId !== '' ? zoneId : null,
                    bairro: newType === 'delivery' && typedBairro ? bairro.trim() || null : null,
                    street: newType === 'delivery' ? street.trim() : null,
                    number: newType === 'delivery' ? number.trim() : null,
                    reference: newType === 'delivery' ? reference.trim() || null : null,
                    table_id: newType === 'dine_in' ? tableId || null : null,
                }),
            });
            if (!res.ok) {
                const body = await res.json().catch(() => ({}));
                throw new Error(body.message ?? 'Não foi possível mudar o tipo do pedido.');
            }
            const data = await res.json();
            onSaved(data);
            onClose();
        } catch (e: any) {
            setError(e.message ?? 'Não foi possível mudar o tipo do pedido.');
        } finally {
            setSaving(false);
        }
    }

    const zoneLabel = (id: number | null | undefined) => {
        const z = deliveryZones.find((zone) => zone.id === id);
        return z ? `${z.name} · ${money(z.fee)}` : 'Escolha o bairro';
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !saving) onClose();
            }}
        >
            <DialogContent className="flex max-h-[min(90dvh,48rem)] flex-col gap-0 p-0 sm:max-w-md">
                <DialogHeader className="shrink-0 px-6 pt-6 pb-4">
                    <DialogTitle>Mudar tipo do pedido</DialogTitle>
                    <DialogDescription>O valor do pedido é recalculado sozinho.</DialogDescription>
                </DialogHeader>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 pb-5">
                    {/* Tipo */}
                    <div role="radiogroup" aria-label="Tipo do pedido" className="grid grid-cols-3 gap-2">
                        {TYPE_OPTIONS.map((value) => {
                            const meta = ORDER_TYPE_META[value as OrderType];
                            const Icon = meta.icon;
                            const active = newType === value;
                            return (
                                <button
                                    key={value}
                                    type="button"
                                    role="radio"
                                    aria-checked={active}
                                    onClick={() => setNewType(value)}
                                    className={cn(
                                        'flex flex-col items-center gap-1.5 rounded-2xl border px-2 py-3 text-center transition-[background-color,border-color,box-shadow] outline-none focus-visible:ring-3 focus-visible:ring-ring',
                                        active ? 'border-brand bg-brand-soft shadow-card' : 'border-border bg-card hover:bg-muted',
                                    )}
                                >
                                    <span
                                        className={cn(
                                            'flex size-9 items-center justify-center rounded-xl',
                                            active ? 'bg-brand text-brand-foreground' : 'bg-muted text-muted-foreground',
                                        )}
                                    >
                                        <Icon className="size-4" />
                                    </span>
                                    <span className={cn('text-sm font-semibold', active ? 'text-brand-text' : 'text-foreground')}>{meta.label}</span>
                                    <span className="text-[11px] leading-tight text-muted-foreground">{meta.hint}</span>
                                </button>
                            );
                        })}
                    </div>

                    {newType === 'delivery' && (
                        <div className="space-y-4 animate-fade-in">
                            {savedAddresses.length > 0 && (
                                <div className="space-y-2">
                                    <p className="text-sm font-medium text-foreground">Endereços já usados por este telefone</p>
                                    <div className="space-y-1.5">
                                        {savedAddresses.map((addr) => (
                                            <button
                                                key={addr.id}
                                                type="button"
                                                onClick={() => selectSavedAddress(addr)}
                                                className="flex w-full items-start gap-2.5 rounded-xl border border-border bg-card px-3 py-2.5 text-left transition-colors outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring"
                                            >
                                                <MapPin className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                                <span className="min-w-0">
                                                    <span className="block truncate text-sm font-medium text-foreground">
                                                        {addr.street}, {addr.number}
                                                    </span>
                                                    <span className="block truncate text-xs text-muted-foreground">
                                                        {addr.bairro}
                                                        {addr.complement ? ` · ${addr.complement}` : ''}
                                                    </span>
                                                </span>
                                            </button>
                                        ))}
                                    </div>
                                    <p className="text-xs text-muted-foreground">Toque para preencher, ou digite um endereço novo abaixo.</p>
                                </div>
                            )}

                            <Field
                                label="Bairro"
                                required={!typedBairro}
                                htmlFor={typedBairro ? 'change-type-bairro' : undefined}
                                hint={typedBairro ? 'A taxa de entrega é a da loja e entra no total sozinha.' : undefined}
                            >
                                {typedBairro ? (
                                    <Input
                                        id="change-type-bairro"
                                        type="text"
                                        value={bairro}
                                        onChange={(e) => setBairro(e.target.value)}
                                        placeholder="Centro"
                                        maxLength={100}
                                    />
                                ) : (
                                    <Select value={zoneId === '' ? null : zoneId} onValueChange={(v) => setZoneId(v == null ? '' : Number(v))}>
                                        <SelectTrigger className="w-full" aria-label="Bairro">
                                            <SelectValue>{(v: number | null) => zoneLabel(v)}</SelectValue>
                                        </SelectTrigger>
                                        <SelectContent>
                                            {deliveryZones.map((z) => (
                                                <SelectItem key={z.id} value={z.id}>
                                                    <span className="flex-1">{z.name}</span>
                                                    <span className="text-muted-foreground tabular">{money(z.fee)}</span>
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                            </Field>
                            <div className="grid grid-cols-[1fr_6.5rem] gap-3">
                                <Field label="Rua" required htmlFor="change-type-street">
                                    <Input
                                        id="change-type-street"
                                        type="text"
                                        value={street}
                                        onChange={(e) => setStreet(e.target.value)}
                                        placeholder="Rua das Flores"
                                    />
                                </Field>
                                <Field label="Número" required htmlFor="change-type-number">
                                    <Input
                                        id="change-type-number"
                                        type="text"
                                        value={number}
                                        onChange={(e) => setNumber(e.target.value)}
                                        placeholder="123"
                                    />
                                </Field>
                            </div>
                            <Field label="Referência" optional htmlFor="change-type-ref">
                                <Input
                                    id="change-type-ref"
                                    type="text"
                                    value={reference}
                                    onChange={(e) => setReference(e.target.value)}
                                    placeholder="Ex.: casa azul, perto da padaria"
                                />
                            </Field>
                        </div>
                    )}

                    {/* Mesa do pedido: a extensão Mesas põe aqui a escolha (encaixe "order.change-type.table"). */}
                    {newType === 'dine_in' && (
                        <Slot
                            name="order.change-type.table"
                            value={tableId === '' ? null : tableId}
                            onChange={(id: number | null) => setTableId(id ?? '')}
                        />
                    )}

                    {newType === 'pickup' && (
                        <p className="rounded-xl bg-info-soft px-3.5 py-3 text-sm text-info-text">
                            O cliente vai buscar o pedido na loja. A taxa de entrega é removida.
                        </p>
                    )}

                    {error && <ErrorCallout>{error}</ErrorCallout>}
                </div>

                <DialogActions>
                    <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
                        Cancelar
                    </Button>
                    <Button type="button" onClick={handleSubmit} disabled={saving}>
                        {saving ? <Loader2 className="animate-spin" /> : <Check />}
                        {saving ? 'Salvando…' : 'Salvar mudança'}
                    </Button>
                </DialogActions>
            </DialogContent>
        </Dialog>
    );
}
