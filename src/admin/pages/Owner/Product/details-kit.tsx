/**
 * Partes do formulário de produto para promoção, porção e selos
 * (ver resources/js/lib/catalog.ts e App\Services\Catalog\ProductDetails).
 */
import type { ReactNode } from 'react';
import type { InertiaFormProps } from '@inertiajs/react';
import { BadgePercent, Leaf, TriangleAlert } from 'lucide-react';
import { Field } from '@/components/panel';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { money } from '@/lib/format';
import { DIETARY_OPTIONS, MAX_SERVES, PORTION_UNITS, detailsLine, discountPercent, type AvailabilityWindow } from '@/lib/catalog';
import { MoneyInput, TogglePill, formatBrlInput, parseBrlToCents, type PricingMode } from './form-kit';
import type { ProductFormData } from './ProductForm';

type Errors = Partial<Record<string, string>>;

type DetailsFormData = Pick<
    ProductFormData,
    'compare_at_price' | 'serves' | 'portion_quantity' | 'portion_unit' | 'dietary_tags' | 'availability_windows' | 'show_new_badge'
>;

/** Campos novos do produto como vêm do servidor (todos opcionais em produtos antigos). */
export interface ProductDetailsValues {
    compare_at_price?: number | null;
    serves?: number | null;
    portion_quantity?: number | string | null;
    portion_unit?: string | null;
    dietary_tags?: string[] | null;
    availability_windows?: AvailabilityWindow[] | null;
    show_new_badge?: boolean | null;
}

/** Valores iniciais do formulário (novo produto ou edição). */
export function detailsFormData(p?: ProductDetailsValues | null): DetailsFormData {
    const qty = p?.portion_quantity != null ? Number(p.portion_quantity) : 0;
    return {
        compare_at_price: p?.compare_at_price ? formatBrlInput(String(p.compare_at_price)) : '',
        serves: p?.serves ? String(p.serves) : '',
        portion_quantity: qty > 0 ? String(qty).replace('.', ',') : '',
        portion_unit: qty > 0 ? (p?.portion_unit ?? '') : '',
        dietary_tags: Array.isArray(p?.dietary_tags) ? p.dietary_tags : [],
        availability_windows: Array.isArray(p?.availability_windows) && p.availability_windows.length > 0 ? p.availability_windows : null,
        show_new_badge: p?.show_new_badge ?? true,
    };
}

/**
 * Campos no formato que o servidor espera. Listas vão em JSON (o FormData
 * perde lista vazia, e vazia aqui quer dizer "tirar os selos" ou "sempre").
 */
export function detailsPayload(data: DetailsFormData) {
    const qty = data.portion_quantity.trim();
    return {
        compare_at_price: data.compare_at_price ? parseBrlToCents(data.compare_at_price) || null : null,
        serves: data.serves ? parseInt(data.serves, 10) || null : null,
        portion_quantity: qty || null,
        portion_unit: qty ? data.portion_unit || null : null,
        dietary_tags: undefined,
        dietary_tags_json: JSON.stringify(data.dietary_tags),
        availability_windows: undefined,
        availability_windows_json: JSON.stringify(data.availability_windows ?? []),
        show_new_badge: data.show_new_badge,
    };
}

/** Promoção que o cliente vê, calculada a partir dos campos de preço. */
export function promoFromForm(data: Pick<ProductFormData, 'price' | 'compare_at_price' | 'pricing_display_mode'>): { compareAt: number; percent: number } | null {
    if (data.pricing_display_mode !== 'show') return null;
    const compareAt = parseBrlToCents(data.compare_at_price);
    const percent = discountPercent(parseBrlToCents(data.price), compareAt);
    return percent !== null ? { compareAt, percent } : null;
}

/** "Preço original (riscado)" com a prévia "De R$ X por R$ Y". */
export function CompareAtPriceField({ form, className }: { form: InertiaFormProps<ProductFormData>; className?: string }) {
    const { data } = form;
    const errors = form.errors as Errors;
    const price = parseBrlToCents(data.price);
    const compareAt = parseBrlToCents(data.compare_at_price);
    const promo = promoFromForm(data);
    const hidden: PricingMode[] = ['from', 'consultation', 'hide'];

    let hint: ReactNode = 'Opcional. Preencha para mostrar a promoção.';
    if (compareAt > 0 && hidden.includes(data.pricing_display_mode)) {
        hint = 'O preço riscado só aparece quando o preço é mostrado normalmente.';
    } else if (compareAt > 0 && !promo) {
        hint = (
            <span className="inline-flex items-start gap-1.5 text-warning-text">
                <TriangleAlert className="mt-px size-3.5 shrink-0" />
                Precisa ser maior que o preço de venda.
            </span>
        );
    }

    return (
        <div className={className}>
            <Field label="Preço original (riscado)" htmlFor="product-compare-at" optional error={errors.compare_at_price} hint={hint}>
                <MoneyInput
                    id="product-compare-at"
                    value={data.compare_at_price}
                    onChange={(v) => form.setData('compare_at_price', v)}
                    invalid={!!errors.compare_at_price}
                />
            </Field>
            {promo && price > 0 && (
                <p className="mt-2 flex flex-wrap items-center gap-1.5 rounded-xl bg-success-soft px-3 py-2 text-xs text-success-text animate-fade-in">
                    <BadgePercent className="size-3.5 shrink-0" />
                    <span>
                        No cardápio: De <s className="opacity-80">{money(promo.compareAt)}</s> por <strong className="font-semibold">{money(price)}</strong>
                    </span>
                    <span className="rounded-full bg-success px-1.5 py-px text-[10px] font-bold text-success-foreground tabular">-{promo.percent}%</span>
                </p>
            )}
        </div>
    );
}

/** Serve quantas pessoas, porção e selos (vegano, sem lactose...). */
export function ProductDetailsFields({ form }: { form: InertiaFormProps<ProductFormData> }) {
    const { data } = form;
    const errors = form.errors as Errors;
    const line = detailsLine(parseInt(data.serves, 10) || null, data.portion_quantity, data.portion_unit);
    const dietError = errors.dietary_tags ?? Object.entries(errors).find(([k]) => k.startsWith('dietary_tags.'))?.[1];

    function toggleDiet(value: string) {
        const has = data.dietary_tags.includes(value);
        form.setData('dietary_tags', has ? data.dietary_tags.filter((t) => t !== value) : [...data.dietary_tags, value]);
    }

    return (
        <div className="space-y-4">
            <div className="grid gap-4 sm:grid-cols-[11rem_minmax(0,1fr)]">
                <Field label="Serve quantas pessoas" htmlFor="product-serves" optional error={errors.serves}>
                    <Input
                        id="product-serves"
                        type="number"
                        inputMode="numeric"
                        min={1}
                        max={MAX_SERVES}
                        value={data.serves}
                        onChange={(e) => form.setData('serves', e.target.value)}
                        placeholder="Ex.: 2"
                        className="tabular"
                        aria-invalid={!!errors.serves || undefined}
                    />
                </Field>

                <Field label="Porção" htmlFor="product-portion" optional error={errors.portion_quantity ?? errors.portion_unit}>
                    <div className="flex gap-2">
                        <Input
                            id="product-portion"
                            type="text"
                            inputMode="decimal"
                            value={data.portion_quantity}
                            onChange={(e) => form.setData('portion_quantity', e.target.value.replace(/[^\d.,]/g, '').slice(0, 9))}
                            placeholder="Ex.: 500"
                            className="w-28 shrink-0 tabular"
                            aria-invalid={!!errors.portion_quantity || undefined}
                        />
                        <Select
                            items={PORTION_UNITS.map((u) => ({ value: u.value, label: u.label }))}
                            value={data.portion_unit}
                            onValueChange={(val) => form.setData('portion_unit', (val as string | null) ?? '')}
                        >
                            <SelectTrigger className="min-w-0 flex-1" aria-label="Unidade da porção" aria-invalid={!!errors.portion_unit || undefined}>
                                <SelectValue placeholder="Unidade" />
                            </SelectTrigger>
                            <SelectContent>
                                {PORTION_UNITS.map((u) => (
                                    <SelectItem key={u.value} value={u.value}>
                                        {u.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </Field>
            </div>

            <Field label="Selos" optional error={dietError} hint="Aparecem pequenos no cardápio e ajudam quem tem restrição alimentar.">
                <div role="group" aria-label="Selos do produto" className="flex flex-wrap gap-2">
                    {DIETARY_OPTIONS.map((o) => (
                        <TogglePill key={o.value} active={data.dietary_tags.includes(o.value)} onClick={() => toggleDiet(o.value)} icon={Leaf}>
                            {o.label}
                        </TogglePill>
                    ))}
                </div>
            </Field>

            {line && (
                <p className="text-xs text-muted-foreground">
                    No cardápio: <span className="font-semibold text-foreground">{line}</span>
                </p>
            )}
        </div>
    );
}
