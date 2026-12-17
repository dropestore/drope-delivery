/** Janela de criar/editar grupo de adicionais compartilhado. */
import { useMemo, useState, type FormEvent } from 'react';
import type { InertiaFormProps } from '@inertiajs/react';
import { Check, Loader2, Search } from 'lucide-react';
import { Field } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { GROUP_TYPES, PRICING_MODE_LABEL, type PricingMode } from '@/components/owner/ExtraGroupCard';
import { Checkbox, ChoiceCards, ToggleCard, TogglePill } from '@/pages/Owner/Product/form-kit';
import { cn } from '@/lib/utils';
import type { CategoryRef, ProductRef } from './GlobalGroupCard';

export interface GlobalGroupForm {
    title: string;
    description: string;
    type: 'addon' | 'flavor';
    pricing_mode: string;
    min_selections: number;
    max_selections: number;
    is_required: boolean;
    category_ids: number[];
    exclude_product_ids: number[];
}

const PRICING_MODES = ['highest', 'average', 'sum'] as const;

export default function GroupFormDialog({
    open,
    onOpenChange,
    editing,
    form,
    categories,
    products,
    onSubmit,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    editing: boolean;
    form: InertiaFormProps<GlobalGroupForm>;
    categories: CategoryRef[];
    products: ProductRef[];
    onSubmit: (e: FormEvent) => void;
}) {
    const { data, errors } = form;
    const [productQuery, setProductQuery] = useState('');

    // Produtos das categorias escolhidas (todas, se nenhuma marcada)
    const filteredProducts = useMemo(
        () => (data.category_ids.length > 0 ? products.filter((p) => data.category_ids.includes(p.category_id)) : products),
        [products, data.category_ids],
    );
    const visibleProducts = productQuery
        ? filteredProducts.filter((p) => p.name.toLowerCase().includes(productQuery.toLowerCase()))
        : filteredProducts;

    function toggleCategory(id: number) {
        const current = data.category_ids;
        form.setData('category_ids', current.includes(id) ? current.filter((x) => x !== id) : [...current, id]);
    }

    function toggleExclude(id: number) {
        const current = data.exclude_product_ids;
        form.setData('exclude_product_ids', current.includes(id) ? current.filter((x) => x !== id) : [...current, id]);
    }

    const pricingMode = (PRICING_MODES as readonly string[]).includes(data.pricing_mode) ? (data.pricing_mode as PricingMode) : 'sum';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-2xl">
                {/* grid-cols-1 = minmax(0,1fr): sem isso um nome de produto longo (que não quebra linha) alarga o diálogo no celular. */}
                <form onSubmit={onSubmit} className="grid grid-cols-1 gap-5">
                    <DialogHeader>
                        <DialogTitle>{editing ? 'Editar grupo de adicionais' : 'Novo grupo de adicionais'}</DialogTitle>
                        <DialogDescription>Crie uma vez e ele aparece em todos os produtos das categorias que você escolher.</DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Nome do grupo" htmlFor="global-title" required error={errors.title}>
                            <Input
                                id="global-title"
                                value={data.title}
                                onChange={(e) => form.setData('title', e.target.value)}
                                placeholder="Ex.: Molhos, Bordas, Bebidas"
                                maxLength={80}
                                required
                                aria-invalid={!!errors.title || undefined}
                            />
                        </Field>
                        <Field label="Descrição" htmlFor="global-desc" optional error={errors.description} hint="Aparece para o cliente ao escolher o produto.">
                            <Input
                                id="global-desc"
                                value={data.description}
                                onChange={(e) => form.setData('description', e.target.value)}
                                placeholder="Ex.: Escolha seu molho"
                                maxLength={300}
                            />
                        </Field>
                    </div>

                    <Field label="Tipo do grupo" error={errors.type}>
                        <ChoiceCards
                            label="Tipo do grupo"
                            size="sm"
                            value={data.type}
                            onChange={(v) =>
                                // Sabores começam cobrando pelo sabor mais caro (pizza meio a meio), como no servidor.
                                form.setData((d) => ({ ...d, type: v, pricing_mode: v === 'flavor' && d.pricing_mode === 'sum' ? 'highest' : d.pricing_mode }))
                            }
                            options={GROUP_TYPES}
                        />
                    </Field>

                    {data.type === 'flavor' && (
                        <Field label="Como cobrar os sabores" hint={PRICING_MODE_LABEL[pricingMode].hint} error={errors.pricing_mode}>
                            <Select
                                items={PRICING_MODES.map((m) => ({ value: m, label: PRICING_MODE_LABEL[m].label }))}
                                value={data.pricing_mode}
                                onValueChange={(v) => v && form.setData('pricing_mode', v as string)}
                            >
                                <SelectTrigger className="w-full sm:w-80" aria-label="Como cobrar os sabores">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {PRICING_MODES.map((m) => (
                                        <SelectItem key={m} value={m}>
                                            {PRICING_MODE_LABEL[m].label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    )}

                    <div className="grid grid-cols-2 gap-4">
                        <Field label="Mínimo de escolhas" htmlFor="global-min" hint="0 = o cliente pode pular" error={errors.min_selections}>
                            <Input
                                id="global-min"
                                type="number"
                                min={0}
                                value={data.min_selections}
                                onChange={(e) => form.setData('min_selections', parseInt(e.target.value) || 0)}
                                className="tabular"
                            />
                        </Field>
                        <Field label="Máximo de escolhas" htmlFor="global-max" error={errors.max_selections}>
                            <Input
                                id="global-max"
                                type="number"
                                min={1}
                                value={data.max_selections}
                                onChange={(e) => form.setData('max_selections', parseInt(e.target.value) || 1)}
                                className="tabular"
                            />
                        </Field>
                    </div>

                    <ToggleCard
                        checked={data.is_required}
                        onCheckedChange={(v) => form.setData('is_required', v)}
                        title="Escolha obrigatória"
                        description="O cliente só consegue adicionar o produto ao carrinho depois de escolher neste grupo."
                    />

                    <Field
                        label="Em quais categorias aparece"
                        error={errors.category_ids}
                        hint={data.category_ids.length === 0 ? 'Nenhuma marcada: vale para todas as categorias.' : `Vale para ${data.category_ids.length} ${data.category_ids.length === 1 ? 'categoria' : 'categorias'}.`}
                    >
                        {categories.length > 0 ? (
                            <div className="flex flex-wrap gap-2">
                                {categories.map((c) => (
                                    <TogglePill key={c.id} active={data.category_ids.includes(c.id)} onClick={() => toggleCategory(c.id)} icon={data.category_ids.includes(c.id) ? Check : undefined}>
                                        {c.name}
                                    </TogglePill>
                                ))}
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">Você ainda não tem categorias.</p>
                        )}
                    </Field>

                    {filteredProducts.length > 0 && (
                        <Field
                            label="Deixar algum produto de fora?"
                            optional
                            error={errors.exclude_product_ids}
                            hint="Marque os produtos que NÃO devem mostrar este grupo."
                        >
                            <div className="overflow-hidden rounded-xl border border-border">
                                {filteredProducts.length > 8 && (
                                    <div className="relative border-b border-border bg-subtle">
                                        <Search className="pointer-events-none absolute top-1/2 left-3 size-3.5 -translate-y-1/2 text-muted-foreground" />
                                        <input
                                            type="search"
                                            value={productQuery}
                                            onChange={(e) => setProductQuery(e.target.value)}
                                            placeholder="Buscar produto…"
                                            aria-label="Buscar produto para deixar de fora"
                                            className="h-9 w-full bg-transparent pr-3 pl-9 text-sm text-foreground outline-none placeholder:text-muted-foreground"
                                        />
                                    </div>
                                )}
                                <div className="max-h-52 divide-y divide-border overflow-y-auto">
                                    {visibleProducts.map((p) => {
                                        const excluded = data.exclude_product_ids.includes(p.id);
                                        return (
                                            <label key={p.id} className={cn('flex cursor-pointer items-center gap-3 px-3.5 py-2.5 text-sm transition-colors hover:bg-accent/60', excluded && 'bg-danger-soft/50')}>
                                                <Checkbox checked={excluded} onChange={() => toggleExclude(p.id)} />
                                                <span className={cn('truncate', excluded ? 'text-muted-foreground line-through' : 'text-foreground')}>{p.name}</span>
                                                {excluded && <span className="ml-auto shrink-0 text-[11px] font-semibold text-danger-text">Fora</span>}
                                            </label>
                                        );
                                    })}
                                    {visibleProducts.length === 0 && <p className="px-3.5 py-3 text-sm text-muted-foreground">Nenhum produto com esse nome.</p>}
                                </div>
                            </div>
                        </Field>
                    )}

                    <DialogFooter>
                        <DialogClose render={<Button type="button" variant="outline" />}>Cancelar</DialogClose>
                        <Button type="submit" variant="brand" disabled={form.processing}>
                            {form.processing ? <Loader2 className="animate-spin" /> : <Check />}
                            {form.processing ? 'Salvando…' : editing ? 'Salvar alterações' : 'Criar grupo'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
