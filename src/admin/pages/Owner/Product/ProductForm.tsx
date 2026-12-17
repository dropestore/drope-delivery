/**
 * Formulário de produto compartilhado entre "Novo produto" e "Editar produto".
 * As páginas continuam donas do useForm e do envio; aqui fica só a apresentação.
 *
 * Etiquetas, preço de atacado e venda em pack são do PRO: encaixes
 * product-form.labels, product-form.wholesale e product-form.packs (props
 * form e productId). O PRO põe os próprios campos no form (form.setData) e o
 * servidor confere pelo filtro drope_delivery_product_validate. A prévia ao
 * lado tem o encaixe product-form.preview.badges (props data).
 */
import { useEffect, useMemo, type CSSProperties, type FormEvent, type ReactNode } from 'react';
import { Link, type InertiaFormProps } from '@inertiajs/react';
import {
    Boxes,
    Camera,
    Check,
    CircleDollarSign,
    Clock,
    Eye,
    FileText,
    FolderPlus,
    ShoppingBag,
    Smartphone,
    Sparkles,
    Star,
    Tags,
    UtensilsCrossed,
} from 'lucide-react';
import { Field, LockedFeature, Section } from '@/components/panel';
import AvailabilityEditor from '@/components/owner/AvailabilityEditor';
import { Slot } from '@/app/slots';
import { describeWindows, detailsLine, dietaryLabel, availabilityText, type AvailabilityWindow } from '@/lib/catalog';
import { CompareAtPriceField, ProductDetailsFields, promoFromForm } from './details-kit';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Progress } from '@/components/ui/progress';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import ImageUploadZone from '@/components/owner/ImageUploadZone';
import { money } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    ChoiceCards,
    MoneyInput,
    ProductThumb,
    ToggleCard,
    maxUploadMb,
    parseBrlToCents,
    priceLabel,
    type ChoiceOption,
    type PricingMode,
} from './form-kit';

export type { PricingMode };

export interface ProductFormData {
    name: string;
    description: string;
    price: string;
    category_id: string;
    pricing_display_mode: PricingMode;
    is_available: boolean;
    is_featured: boolean;
    manage_stock: boolean;
    stock_quantity: string;
    image: File | null;
    /** Preço original riscado, em texto BRL ("52,90"); vazio = sem promoção. */
    compare_at_price: string;
    serves: string;
    portion_quantity: string;
    portion_unit: string;
    dietary_tags: string[];
    /** null = sempre (ou segue a categoria). */
    availability_windows: AvailabilityWindow[] | null;
    show_new_badge: boolean;
}

export interface CategoryOption {
    id: number;
    name: string;
    availability_windows?: AvailabilityWindow[] | null;
}

export const PRICING_MODES: ChoiceOption<PricingMode>[] = [
    { value: 'show', label: 'Mostrar o preço', description: 'O valor aparece normalmente. Ex.: R$ 24,90' },
    { value: 'from', label: '“A partir de”', description: 'Para itens com tamanhos ou opções. Ex.: A partir de R$ 24,90' },
    { value: 'consultation', label: 'Sob consulta', description: 'Esconde o valor e mostra “Sob consulta”.' },
    { value: 'hide', label: 'Não mostrar', description: 'O preço não aparece no cardápio.' },
];

/** URL de prévia da foto: arquivo novo escolhido ou a foto já salva. */
function useImagePreview(file: File | null, fallback: string | null): string | null {
    const objectUrl = useMemo(() => (file ? URL.createObjectURL(file) : null), [file]);
    useEffect(() => {
        return () => {
            if (objectUrl) URL.revokeObjectURL(objectUrl);
        };
    }, [objectUrl]);
    return objectUrl ?? fallback;
}

/* ── Prévia ao vivo ───────────────────────────────────────────────────── */

function ProductPreview({
    data,
    imageSrc,
    categoryName,
    scheduleText,
}: {
    data: ProductFormData;
    imageSrc: string | null;
    categoryName: string | null;
    /** "Disponível de seg a sex, 7h às 10h30" (do produto ou da categoria). */
    scheduleText?: string | null;
}) {
    const cents = parseBrlToCents(data.price);
    const price = priceLabel(data.pricing_display_mode, cents);
    const outOfStock = data.manage_stock && (parseInt(data.stock_quantity, 10) || 0) <= 0;
    const unavailable = !data.is_available || outOfStock;
    const promo = promoFromForm(data);
    const details = detailsLine(parseInt(data.serves, 10) || null, data.portion_quantity, data.portion_unit);
    const diets = data.dietary_tags.map((t) => dietaryLabel(t)).filter((t): t is string => !!t);

    return (
        <section className="overflow-hidden rounded-2xl border border-border bg-card shadow-card">
            <header className="flex items-center gap-2.5 px-5 pt-5 pb-3">
                <span className="flex size-8 items-center justify-center rounded-xl bg-muted text-foreground">
                    <Smartphone className="size-4" />
                </span>
                <div>
                    <h2 className="text-[0.95rem] font-semibold tracking-tight text-foreground">Como o cliente vê</h2>
                    <p className="text-[0.8rem] text-muted-foreground">Prévia do seu cardápio, atualizada ao digitar.</p>
                </div>
            </header>

            <div className="mx-3 mb-3 rounded-xl bg-background p-3.5">
                <p className="mb-2 truncate px-0.5 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">
                    {categoryName ?? 'Categoria'}
                </p>
                <div
                    className={cn(
                        'flex overflow-hidden rounded-xl border border-border bg-card shadow-card transition-opacity',
                        unavailable && 'opacity-60',
                    )}
                >
                    <div className="flex min-w-0 flex-1 flex-col justify-between gap-2 p-3">
                        <div className="min-w-0">
                            {data.is_featured && (
                                <Badge variant="brand" className="mb-1.5 h-5 px-2 text-[10px]">
                                    <Star /> Destaque
                                </Badge>
                            )}
                            <p
                                className={cn(
                                    'line-clamp-2 text-sm leading-snug font-bold',
                                    data.name.trim() ? 'text-foreground' : 'text-muted-foreground/70',
                                )}
                            >
                                {data.name.trim() || 'Nome do produto'}
                            </p>
                            <p className="mt-1 line-clamp-2 text-xs leading-relaxed text-muted-foreground">
                                {data.description.trim() || 'A descrição aparece aqui. Conte o que vem no prato.'}
                            </p>
                            {/* Etiquetas (PRO). */}
                            <Slot name="product-form.preview.badges" data={data} />
                            {details && <p className="mt-1.5 text-[11px] text-muted-foreground">{details}</p>}
                            {diets.length > 0 && (
                                <div className="mt-1.5 flex flex-wrap items-center gap-1">
                                    {diets.slice(0, 2).map((d) => (
                                        <span key={d} className="rounded-full bg-muted px-1.5 py-px text-[10px] font-semibold text-muted-foreground">
                                            {d}
                                        </span>
                                    ))}
                                    {diets.length > 2 && <span className="text-[10px] font-semibold text-muted-foreground">+{diets.length - 2}</span>}
                                </div>
                            )}
                            {scheduleText && (
                                <p className="mt-1.5 flex items-start gap-1 text-[11px] leading-snug text-muted-foreground">
                                    <Clock className="mt-px size-3 shrink-0" />
                                    {scheduleText}
                                </p>
                            )}
                        </div>
                        {price && (
                            <div className="flex flex-wrap items-baseline gap-x-1.5 gap-y-1">
                                {promo && <s className="text-[11px] text-muted-foreground tabular">{money(promo.compareAt)}</s>}
                                <p className="text-sm leading-none font-extrabold text-brand-text tabular">{price}</p>
                                {promo && (
                                    <span className="rounded-full bg-brand px-1.5 py-px text-[10px] font-bold text-brand-foreground tabular">
                                        -{promo.percent}%
                                    </span>
                                )}
                            </div>
                        )}
                    </div>
                    <div className="relative size-28 shrink-0">
                        <ProductThumb src={imageSrc} alt={data.name} className="size-full" iconClassName="size-7" />
                        {unavailable && (
                            <div className="absolute inset-0 flex items-center justify-center bg-black/30">
                                <span className="rounded-full bg-card px-2 py-0.5 text-[10px] font-bold text-foreground">
                                    {outOfStock && data.is_available ? 'Esgotado' : 'Indisponível'}
                                </span>
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </section>
    );
}

function ProductChecklist({ data, hasImage }: { data: ProductFormData; hasImage: boolean }) {
    const cents = parseBrlToCents(data.price);
    const items = [
        { label: 'Nome do produto', done: data.name.trim().length >= 2 },
        { label: 'Categoria escolhida', done: !!data.category_id },
        { label: 'Preço definido', done: cents > 0 || data.pricing_display_mode === 'consultation' || data.pricing_display_mode === 'hide' },
        { label: 'Foto do produto', done: hasImage },
        { label: 'Descrição com detalhes', done: data.description.trim().length >= 20 },
    ];
    const done = items.filter((i) => i.done).length;
    const pct = Math.round((done / items.length) * 100);
    const complete = done === items.length;

    return (
        <section className="rounded-2xl border border-border bg-card p-5 shadow-card">
            <div className="flex items-center justify-between gap-3">
                <h2 className="text-[0.95rem] font-semibold tracking-tight text-foreground">Produto completo</h2>
                <span className={cn('text-sm font-bold tabular', complete ? 'text-success-text' : 'text-foreground')}>{pct}%</span>
            </div>
            <Progress value={pct} className="mt-3" indicatorClassName={complete ? 'bg-success' : undefined} />
            <ul className="mt-4 space-y-2.5">
                {items.map((i) => (
                    <li key={i.label} className="flex items-center gap-2.5 text-sm">
                        <span
                            className={cn(
                                'flex size-5 shrink-0 items-center justify-center rounded-full transition-colors',
                                i.done ? 'bg-success text-success-foreground' : 'border-2 border-input bg-card',
                            )}
                        >
                            {i.done && <Check className="size-3" strokeWidth={3} />}
                        </span>
                        <span className={i.done ? 'text-foreground' : 'text-muted-foreground'}>{i.label}</span>
                    </li>
                ))}
            </ul>
            <p className="mt-4 text-xs leading-relaxed text-muted-foreground">
                {complete
                    ? 'Tudo pronto! Produtos completos passam mais confiança e vendem mais.'
                    : 'Foto e descrição caprichadas ajudam o cliente a decidir mais rápido.'}
            </p>
        </section>
    );
}

/* ── Formulário ───────────────────────────────────────────────────────── */

export default function ProductForm({
    form,
    categories,
    existingImage,
    formId,
    onSubmit,
    after,
    productId,
}: {
    form: InertiaFormProps<ProductFormData>;
    categories: CategoryOption[];
    /** URL da foto já salva (editar) ou null (novo). */
    existingImage: string | null;
    formId: string;
    onSubmit: (e: FormEvent) => void;
    /** Conteúdo exibido depois do formulário, fora do <form> (ex.: adicionais). */
    after?: ReactNode;
    /** Id do produto na edição (vai para os recursos pagos que preenchem os slots). */
    productId?: number;
}) {
    const { data, errors } = form;
    const imageSrc = useImagePreview(data.image, existingImage);
    const categoryName = categories.find((c) => String(c.id) === data.category_id)?.name ?? null;
    // Sem horário próprio, o produto segue o horário da categoria.
    const category = categories.find((c) => String(c.id) === data.category_id);
    const categorySchedule = describeWindows(category?.availability_windows);
    const scheduleText = availabilityText(data.availability_windows) ?? availabilityText(category?.availability_windows);

    return (
        <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_320px] lg:items-start xl:grid-cols-[minmax(0,1fr)_360px]">
            <div className="min-w-0 space-y-5">
                <form id={formId} onSubmit={onSubmit} className="space-y-5">
                    {/* Informações básicas */}
                    <Section
                        icon={FileText}
                        title="Informações básicas"
                        description="Nome, categoria e descrição: é o que o cliente lê no cardápio."
                        className="animate-fade-up stagger"
                        style={{ '--i': 1 } as CSSProperties}
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label="Nome do produto" htmlFor="product-name" required error={errors.name}>
                                <Input
                                    id="product-name"
                                    value={data.name}
                                    maxLength={120}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    placeholder="Ex.: X-Burguer especial"
                                    aria-invalid={!!errors.name || undefined}
                                />
                            </Field>

                            <Field
                                label="Categoria"
                                required
                                error={errors.category_id}
                                hint={categories.length > 0 ? 'Seção do cardápio onde o produto aparece.' : undefined}
                            >
                                {categories.length > 0 ? (
                                    <Select
                                        items={categories.map((cat) => ({ value: String(cat.id), label: cat.name }))}
                                        value={data.category_id}
                                        onValueChange={(val) => form.setData('category_id', (val as string | null) ?? '')}
                                    >
                                        <SelectTrigger className="w-full" aria-label="Categoria" aria-invalid={!!errors.category_id || undefined}>
                                            <SelectValue placeholder="Escolha a categoria" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {categories.map((cat) => (
                                                <SelectItem key={cat.id} value={String(cat.id)}>
                                                    {cat.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                ) : (
                                    <div className="flex items-center justify-between gap-3 rounded-xl border border-dashed border-warning/50 bg-warning-soft px-3.5 py-2.5 text-xs text-warning-text">
                                        <span>Você ainda não tem categorias.</span>
                                        <Link
                                            href="/dashboard/categories"
                                            className="inline-flex shrink-0 items-center gap-1 font-semibold underline-offset-4 hover:underline"
                                        >
                                            <FolderPlus className="size-3.5" /> Criar categoria
                                        </Link>
                                    </div>
                                )}
                            </Field>
                        </div>

                        <Field
                            label="Descrição"
                            htmlFor="product-description"
                            optional
                            error={errors.description}
                            hint="Conte o que vem no prato: ingredientes, tamanho, para quantas pessoas."
                            className="mt-4"
                        >
                            <div className="relative">
                                <Textarea
                                    id="product-description"
                                    value={data.description}
                                    onChange={(e) => form.setData('description', e.target.value)}
                                    placeholder="Ex.: Pão brioche, hambúrguer de 180 g, queijo cheddar, bacon crocante e molho da casa."
                                    rows={3}
                                    maxLength={1000}
                                    className="min-h-28 resize-none pb-7"
                                    aria-invalid={!!errors.description || undefined}
                                />
                                <span className="pointer-events-none absolute right-3 bottom-2 text-[11px] text-muted-foreground tabular">
                                    {data.description.length}/1000
                                </span>
                            </div>
                        </Field>
                    </Section>

                    {/* Foto */}
                    <Section
                        icon={Camera}
                        title="Foto"
                        description="Produtos com foto vendem mais. Prefira uma foto clara, bem iluminada e com o prato centralizado."
                        className="animate-fade-up stagger"
                        style={{ '--i': 2 } as CSSProperties}
                    >
                        <ImageUploadZone
                            value={data.image}
                            preview={existingImage}
                            maxMb={maxUploadMb()}
                            onChange={(file) => form.setData('image', file)}
                        />
                        {errors.image && <p className="mt-2 text-xs font-medium text-danger-text">{errors.image}</p>}
                    </Section>

                    {/* Preço */}
                    <Section
                        icon={CircleDollarSign}
                        title="Preço"
                        description="Quanto custa e como o valor aparece no cardápio."
                        className="animate-fade-up stagger"
                        style={{ '--i': 3 } as CSSProperties}
                    >
                        <div className="grid gap-4 sm:grid-cols-2 sm:items-start">
                            <Field label="Preço de venda" htmlFor="product-price" required error={errors.price} hint="Valor cobrado por unidade.">
                                <MoneyInput
                                    id="product-price"
                                    value={data.price}
                                    onChange={(v) => form.setData('price', v)}
                                    invalid={!!errors.price}
                                />
                            </Field>
                            <CompareAtPriceField form={form} />
                        </div>

                        <Field label="Como mostrar o preço" error={errors.pricing_display_mode} className="mt-5">
                            <ChoiceCards
                                label="Como mostrar o preço"
                                value={data.pricing_display_mode}
                                onChange={(v) => form.setData('pricing_display_mode', v)}
                                options={PRICING_MODES}
                            />
                        </Field>
                    </Section>

                    {/* Detalhes: serve, porção e selos */}
                    <Section
                        icon={UtensilsCrossed}
                        title="Detalhes"
                        description="Opcional. Ajuda o cliente a entender o tamanho e a escolher mais rápido."
                        className="animate-fade-up stagger"
                        style={{ '--i': 4 } as CSSProperties}
                    >
                        <ProductDetailsFields form={form} />
                    </Section>

                    {/* Visibilidade */}
                    <Section
                        icon={Eye}
                        title="Visibilidade"
                        description="Decida se o produto pode ser pedido agora e se ganha destaque."
                        className="animate-fade-up stagger"
                        style={{ '--i': 4 } as CSSProperties}
                        contentClassName="space-y-3"
                    >
                        <ToggleCard
                            icon={ShoppingBag}
                            checked={data.is_available}
                            onCheckedChange={(v) => form.setData('is_available', v)}
                            title="À venda no cardápio"
                            description="Ligado: os clientes podem ver e pedir. Desligue para pausar sem apagar o produto."
                        />
                        <ToggleCard
                            icon={Star}
                            checked={data.is_featured}
                            onCheckedChange={(v) => form.setData('is_featured', v)}
                            title="Produto em destaque"
                            description="Aparece primeiro no cardápio, com o selo “Destaque”."
                        />
                        <ToggleCard
                            icon={Sparkles}
                            checked={data.show_new_badge}
                            onCheckedChange={(v) => form.setData('show_new_badge', v)}
                            title="Selo “Novo” nos primeiros 14 dias"
                            description="Aparece sozinho em produto recém-cadastrado. Desligue para não mostrar."
                        />
                    </Section>

                    {/* Disponibilidade por dias e horários */}
                    <Section
                        icon={Clock}
                        title="Disponibilidade"
                        description="Quando o produto pode ser pedido. Ex.: café da manhã só de manhã, almoço executivo de segunda a sexta."
                        className="animate-fade-up stagger"
                        style={{ '--i': 5 } as CSSProperties}
                    >
                        <AvailabilityEditor
                            value={data.availability_windows}
                            onChange={(w) => form.setData('availability_windows', w)}
                            error={errors.availability_windows}
                            inherited={categoryName && categorySchedule ? { name: categoryName, text: categorySchedule } : null}
                        />
                    </Section>

                    {/* Etiquetas */}
                    <Section
                        icon={Tags}
                        title="Etiquetas"
                        description="Selos curtos que chamam atenção no cardápio, como “Novo” ou “Mais pedido”. Opcional."
                        className="animate-fade-up stagger"
                        style={{ '--i': 5 } as CSSProperties}
                    >
                        <LockedFeature
                            module="labels"
                            product="pro"
                            slot="product-form.labels"
                            slotProps={{ form, productId }}
                            title="Etiquetas nos produtos"
                            description="Prontas, com o texto e a cor que quiser, ou automáticas, como “Promoção” enquanto houver preço promocional."
                        />
                    </Section>

                    {/* Estoque e formas de venda */}
                    <Section
                        icon={Boxes}
                        title="Estoque e formas de venda"
                        description="Opcional. Use se você controla quantidades ou vende no atacado ou em caixa."
                        className="animate-fade-up stagger"
                        style={{ '--i': 6 } as CSSProperties}
                        contentClassName="space-y-3"
                    >
                        {/* Estoque é do PRO (o campo vem no slot dele): sem ele, aparece o cartão para liberar. */}
                        <LockedFeature
                            module="stock"
                            product="pro"
                            slot="product-form.stock"
                            slotProps={{ form, productId }}
                            title="Controlar estoque"
                            description="O produto sai do cardápio sozinho quando o estoque zerar, e a quantidade diminui a cada venda."
                        />

                        {/* Formas de venda são do PRO (atacado e pack): sem ele, aparece o cartão para liberar. */}
                        <LockedFeature
                            module="wholesale"
                            product="pro"
                            slot="product-form.wholesale"
                            slotProps={{ form, productId }}
                            title="Preço de atacado"
                            description="Preço menor por unidade a partir de uma quantidade mínima. O cliente vê a economia e o carrinho aplica sozinho."
                        />
                        <LockedFeature
                            module="packs"
                            product="pro"
                            slot="product-form.packs"
                            slotProps={{ form, productId }}
                            title="Venda em pack"
                            description="Caixa, fardo ou kit com várias unidades por um preço especial."
                        />
                    </Section>
                </form>

                {/* Ofertas no carrinho (PRO): fora do <form>, porque o PRO pode trazer o próprio formulário. */}
                <LockedFeature
                    module="order_bumps"
                    slot="product-form.order-bumps"
                    slotProps={{ productId }}
                    title="Ofertas no carrinho"
                    description="Sugira este produto no carrinho para o cliente levar mais um item antes de fechar o pedido. Aumenta o valor de cada venda."
                    className="animate-fade-up"
                />

                {after}
            </div>

            <aside className="space-y-4 lg:sticky lg:top-24 animate-fade-up stagger" style={{ '--i': 2 } as CSSProperties}>
                <ProductPreview data={data} imageSrc={imageSrc} categoryName={categoryName} scheduleText={scheduleText} />
                <ProductChecklist data={data} hasImage={!!imageSrc} />
                <div className="hidden items-start gap-2.5 rounded-2xl bg-brand-soft p-4 text-xs leading-relaxed text-brand-text lg:flex">
                    <Sparkles className="mt-0.5 size-4 shrink-0" />
                    <p>
                        Dica: nomes curtos e descrições com ingredientes deixam o cardápio mais fácil de ler no celular, onde a maioria dos pedidos
                        acontece.
                    </p>
                </div>
            </aside>
        </div>
    );
}
