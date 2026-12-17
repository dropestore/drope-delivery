import { useMemo, useState } from 'react';
import { Check, CircleAlert, Loader2, Minus, Plus, UtensilsCrossed } from 'lucide-react';
import type { PosProduct, PosExtraGroup, PosExtraOption, CartItemExtra } from '@/types/pos';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { money } from '@/lib/format';
import { cn } from '@/lib/utils';
import { MAX_ITEM_QTY, replacesBase, unitPricing } from './cart';

/** grupo → (opção → quantidade) */
type Selection = Record<number, Record<number, number>>;

interface PosExtrasModalProps {
    product: PosProduct;
    onClose: () => void;
    onConfirm: (extras: CartItemExtra[], observations: string, quantity: number) => void;
    /** Mostra o seletor de quantidade (ex.: acrescentar a um pedido já aberto). */
    withQuantity?: boolean;
    submitting?: boolean;
}

/** Mínimo de um grupo obrigatório (a regra do servidor: pelo menos 1). */
function minFor(group: PosExtraGroup): number {
    return group.is_required ? Math.max(1, group.min_selections) : 0;
}

/** Texto da regra de escolha do grupo ("Escolha 1", "Escolha até 3"...). 0 no máximo = sem limite. */
function ruleText(group: PosExtraGroup): string {
    const min = minFor(group);
    const max = group.max_selections;
    if (max === 1) return min > 0 ? 'Escolha 1' : 'Escolha até 1';
    if (max > 1) return min > 1 ? `Escolha de ${min} a ${max}` : `Escolha até ${max}`;
    return min > 0 ? `Escolha pelo menos ${min}` : 'Escolha quantos quiser';
}

export default function PosExtrasModal({ product, onClose, onConfirm, withQuantity = false, submitting = false }: PosExtrasModalProps) {
    const [selected, setSelected] = useState<Selection>({});
    const [observations, setObservations] = useState('');
    const [quantity, setQuantity] = useState(1);
    const [imgFailed, setImgFailed] = useState(false);

    const groupTotal = (groupId: number, sel: Selection = selected) => Object.values(sel[groupId] ?? {}).reduce((s, v) => s + v, 0);

    const toggleSingle = (group: PosExtraGroup, option: PosExtraOption) => {
        setSelected((prev) => {
            const on = (prev[group.id]?.[option.id] ?? 0) > 0;
            return { ...prev, [group.id]: on ? {} : { [option.id]: 1 } };
        });
    };

    const changeOption = (group: PosExtraGroup, option: PosExtraOption, delta: number) => {
        setSelected((prev) => {
            const g = { ...(prev[group.id] ?? {}) };
            const next = Math.max(0, (g[option.id] ?? 0) + delta);
            const others = Object.entries(g).reduce((s, [id, q]) => (Number(id) === option.id ? s : s + q), 0);
            if (group.max_selections > 0 && others + next > group.max_selections) return prev;
            if (next === 0) delete g[option.id];
            else g[option.id] = next;
            return { ...prev, [group.id]: g };
        });
    };

    const extras = useMemo<CartItemExtra[]>(() => {
        const out: CartItemExtra[] = [];
        for (const group of product.extra_groups) {
            for (const option of group.options) {
                const qty = selected[group.id]?.[option.id] ?? 0;
                if (qty > 0) {
                    out.push({ option_id: option.id, group_id: group.id, name: option.name, price: option.price, quantity: qty, replaces_price: replacesBase(group) });
                }
            }
        }
        return out;
    }, [product.extra_groups, selected]);

    const missingGroups = useMemo(() => product.extra_groups.filter((g) => groupTotal(g.id) < minFor(g)), [product.extra_groups, selected]); // eslint-disable-line react-hooks/exhaustive-deps
    const isValid = missingGroups.length === 0;

    const { base, addons } = useMemo(() => unitPricing(product, extras), [product, extras]);
    const totalPrice = (base + addons) * quantity;

    const handleConfirm = () => {
        if (!isValid || submitting) return;
        onConfirm(extras, observations.trim(), quantity);
    };

    const scrollToGroup = (id: number) => {
        document.getElementById(`pos-extra-group-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const showImage = !!product.image_url && !imgFailed;

    return (
        <Dialog open onOpenChange={(open) => !open && !submitting && onClose()}>
            <DialogContent className="flex max-h-[min(92dvh,calc(100dvh-2*var(--app-top)-1rem))] flex-col gap-0 overflow-hidden p-0 sm:max-w-lg">
                {/* Cabeçalho */}
                <div className="flex shrink-0 items-center gap-4 border-b p-5 pr-14">
                    <div className="size-16 shrink-0 overflow-hidden rounded-2xl bg-muted">
                        {showImage ? (
                            <img src={product.image_url!} alt="" onError={() => setImgFailed(true)} className="size-full object-cover" />
                        ) : (
                            <div className="flex size-full items-center justify-center text-muted-foreground/60">
                                <UtensilsCrossed className="size-6" strokeWidth={1.5} />
                            </div>
                        )}
                    </div>
                    <div className="min-w-0">
                        <DialogTitle className="text-xl">{product.name}</DialogTitle>
                        <DialogDescription className="mt-1">
                            {product.extra_groups.length > 0 ? (
                                <>
                                    A partir de <span className="font-semibold text-success-text tabular-nums">{money(product.price)}</span>. Escolha as opções.
                                </>
                            ) : (
                                <span className="font-semibold text-success-text tabular-nums">{money(product.price)}</span>
                            )}
                        </DialogDescription>
                    </div>
                </div>

                {/* Grupos (rolagem) */}
                <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-5 py-5">
                    {product.extra_groups.map((group) => (
                        <ExtraGroupBlock
                            key={group.id}
                            group={group}
                            selection={selected[group.id] ?? {}}
                            total={groupTotal(group.id)}
                            missing={missingGroups.includes(group)}
                            onToggleSingle={(option) => toggleSingle(group, option)}
                            onChange={(option, delta) => changeOption(group, option, delta)}
                        />
                    ))}

                    <div className="space-y-2">
                        <Label htmlFor="pos-item-notes">Observação do item</Label>
                        <Textarea
                            id="pos-item-notes"
                            placeholder="Ex.: sem cebola, bem passado"
                            rows={2}
                            value={observations}
                            onChange={(e) => setObservations(e.target.value)}
                            maxLength={255}
                            className="min-h-20 resize-none"
                        />
                    </div>
                </div>

                {/* Rodapé */}
                <div className="shrink-0 space-y-2 border-t bg-subtle p-4">
                    {!isValid && (
                        <button
                            type="button"
                            onClick={() => scrollToGroup(missingGroups[0].id)}
                            className="flex w-full items-center justify-center gap-1.5 text-xs font-medium text-warning-text hover:underline"
                        >
                            <CircleAlert className="size-3.5" />
                            Falta escolher: {missingGroups.map((g) => g.title).join(', ')}
                        </button>
                    )}
                    <div className="flex items-center gap-3">
                        {withQuantity && <Stepper value={quantity} min={1} max={MAX_ITEM_QTY} onChange={setQuantity} label="quantidade" size="lg" />}
                        <Button type="button" size="xl" className="min-w-0 flex-1 rounded-full" onClick={handleConfirm} disabled={!isValid || submitting}>
                            {submitting ? <Loader2 className="animate-spin" /> : null}
                            {withQuantity ? 'Adicionar' : 'Adicionar ao pedido'}
                            <span className="opacity-60">·</span>
                            <span className="tabular-nums">{money(totalPrice)}</span>
                        </Button>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}

function ExtraGroupBlock({
    group,
    selection,
    total,
    missing,
    onToggleSingle,
    onChange,
}: {
    group: PosExtraGroup;
    selection: Record<number, number>;
    total: number;
    missing: boolean;
    onToggleSingle: (option: PosExtraOption) => void;
    onChange: (option: PosExtraOption, delta: number) => void;
}) {
    const single = group.max_selections === 1;
    const maxReached = group.max_selections > 0 && total >= group.max_selections;
    const satisfied = group.is_required && !missing && total > 0;
    // Sabores com preço "maior"/"média" substituem o preço base: não somam.
    const replacesPrice = replacesBase(group);

    return (
        <section id={`pos-extra-group-${group.id}`} className="scroll-mt-4" aria-labelledby={`pos-extra-group-title-${group.id}`}>
            <div className="mb-3 flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <h3 id={`pos-extra-group-title-${group.id}`} className="text-[0.95rem] font-semibold text-foreground">
                        {group.title}
                    </h3>
                    {group.description && <p className="mt-0.5 text-xs text-muted-foreground">{group.description}</p>}
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        {ruleText(group)}
                        {group.max_selections > 1 && (
                            <span className="tabular-nums">
                                {' '}
                                | {total}/{group.max_selections}
                            </span>
                        )}
                    </p>
                </div>
                {group.is_required ? (
                    satisfied ? (
                        <Badge variant="success">
                            <Check />
                            Pronto
                        </Badge>
                    ) : (
                        <Badge variant="warning">Obrigatório</Badge>
                    )
                ) : (
                    <Badge variant="secondary">Opcional</Badge>
                )}
            </div>

            <div role={single ? 'radiogroup' : 'group'} aria-labelledby={`pos-extra-group-title-${group.id}`} className="grid gap-2">
                {group.options.map((option) => {
                    const qty = selection[option.id] ?? 0;
                    const unavailable = !!option.availability && option.availability !== 'available';
                    const priceLabel = option.price > 0 ? (replacesPrice ? money(option.price) : `+ ${money(option.price)}`) : null;

                    if (single || unavailable) {
                        const on = qty > 0;
                        return (
                            <button
                                key={option.id}
                                type="button"
                                role={single ? 'radio' : 'checkbox'}
                                aria-checked={on}
                                disabled={unavailable}
                                onClick={() => onToggleSingle(option)}
                                className={cn(
                                    'flex min-h-12 items-center gap-3 rounded-xl border px-3.5 py-2.5 text-left transition-[background-color,border-color] duration-150 outline-none focus-visible:ring-3 focus-visible:ring-ring',
                                    on ? 'border-brand bg-brand-soft ring-1 ring-brand/40' : 'border-border bg-card hover:border-foreground/20 hover:bg-subtle',
                                    unavailable && 'cursor-not-allowed opacity-55 hover:border-border hover:bg-card',
                                )}
                            >
                                <span
                                    aria-hidden
                                    className={cn(
                                        'flex size-5 shrink-0 items-center justify-center rounded-full border-2 transition-colors',
                                        on ? 'border-brand bg-brand text-brand-foreground' : 'border-input bg-card',
                                    )}
                                >
                                    {on && <Check className="size-3 animate-pop" strokeWidth={3.5} />}
                                </span>
                                <span className={cn('min-w-0 flex-1 text-sm font-medium', unavailable ? 'text-muted-foreground line-through' : 'text-foreground')}>
                                    {option.name}
                                </span>
                                {unavailable ? (
                                    <Badge variant="danger" className="h-5 px-2 text-[10px]">
                                        Esgotado
                                    </Badge>
                                ) : (
                                    priceLabel && (
                                        <span className={cn('shrink-0 text-sm font-semibold tabular-nums', on ? 'text-brand-text' : 'text-muted-foreground')}>{priceLabel}</span>
                                    )
                                )}
                            </button>
                        );
                    }

                    // Vários: cada opção pode entrar mais de uma vez (ex.: 2x bacon), até o limite do grupo.
                    const fadedByLimit = maxReached && qty === 0;
                    return (
                        <div
                            key={option.id}
                            className={cn(
                                'flex min-h-12 items-center gap-3 rounded-xl border py-1.5 pr-1.5 pl-3.5 transition-[background-color,border-color,opacity] duration-150',
                                qty > 0 ? 'border-brand bg-brand-soft ring-1 ring-brand/40' : 'border-border bg-card',
                                fadedByLimit && 'opacity-55',
                            )}
                        >
                            <button
                                type="button"
                                onClick={() => qty === 0 && onChange(option, 1)}
                                disabled={qty > 0 || maxReached}
                                className="min-w-0 flex-1 py-1 text-left outline-none disabled:cursor-default"
                            >
                                <span className={cn('block text-sm text-foreground', qty > 0 ? 'font-semibold' : 'font-medium')}>{option.name}</span>
                                {priceLabel && <span className={cn('block text-xs tabular-nums', qty > 0 ? 'text-brand-text' : 'text-muted-foreground')}>{priceLabel}</span>}
                            </button>
                            {qty === 0 ? (
                                <button
                                    type="button"
                                    onClick={() => onChange(option, 1)}
                                    disabled={maxReached}
                                    aria-label={`Adicionar ${option.name}`}
                                    className="flex size-9 shrink-0 items-center justify-center rounded-full bg-muted text-foreground transition-transform outline-none focus-visible:ring-3 focus-visible:ring-ring active:scale-90 disabled:opacity-40"
                                >
                                    <Plus className="size-4" />
                                </button>
                            ) : (
                                <Stepper value={qty} min={0} max={maxReached ? qty : 99} onChange={(n) => onChange(option, n - qty)} label={option.name} />
                            )}
                        </div>
                    );
                })}
            </div>
        </section>
    );
}

/** "- 2 +" com área de toque confortável. */
function Stepper({
    value,
    min,
    max,
    onChange,
    label,
    size = 'sm',
}: {
    value: number;
    min: number;
    max: number;
    onChange: (next: number) => void;
    label: string;
    size?: 'sm' | 'lg';
}) {
    const btn = size === 'lg' ? 'size-11' : 'size-9';
    return (
        <div className="inline-flex shrink-0 items-center gap-1 rounded-full border bg-card p-0.5" role="group" aria-label={`Alterar ${label}`}>
            <button
                type="button"
                onClick={() => onChange(value - 1)}
                disabled={value <= min}
                aria-label={`Diminuir ${label}`}
                className={cn(btn, 'flex items-center justify-center rounded-full text-foreground transition-colors outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring active:scale-90 disabled:opacity-35')}
            >
                <Minus className="size-4" />
            </button>
            <span className={cn('min-w-7 text-center font-bold tabular-nums', size === 'lg' ? 'text-lg' : 'text-sm')} aria-live="polite">
                {value}
            </span>
            <button
                type="button"
                onClick={() => onChange(value + 1)}
                disabled={value >= max}
                aria-label={`Aumentar ${label}`}
                className={cn(btn, 'flex items-center justify-center rounded-full bg-primary text-primary-foreground transition-transform outline-none focus-visible:ring-3 focus-visible:ring-ring active:scale-90 disabled:opacity-35')}
            >
                <Plus className="size-4" />
            </button>
        </div>
    );
}
