/** Linha (lista) e cartão (grade) de produto da página "Produtos". */
import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { useSortable } from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import { Clock, Copy, GripVertical, Leaf, MoreHorizontal, Pencil, Star, StarOff, Trash2 } from 'lucide-react';
import { describeWindows, dietaryLabel, discountPercent, type AvailabilityWindow } from '@/lib/catalog';
import { money } from '@/lib/format';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';
import { Slot } from '@/app/slots';
import { ProductThumb, imageUrl, priceLabel, type PricingMode } from './form-kit';

export interface ListProduct {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    price: number;
    image: string | null;
    category_id: number;
    sort_order: number;
    is_available: boolean;
    is_featured: boolean;
    pricing_display_mode: PricingMode;
    manage_stock: boolean;
    stock_quantity: number;
    category?: { id: number; name: string; availability_windows?: AvailabilityWindow[] | null };
    compare_at_price?: number | null;
    dietary_tags?: string[] | null;
    availability_windows?: AvailabilityWindow[] | null;
}

/** Promoção, horário e selos em etiquetas pequenas (a lista não pode ficar poluída). */
function DetailBadges({ product }: { product: ListProduct }) {
    const pct = product.pricing_display_mode === 'show' ? discountPercent(product.price, product.compare_at_price) : null;
    const own = describeWindows(product.availability_windows);
    const schedule = own ?? describeWindows(product.category?.availability_windows);
    const diets = (product.dietary_tags ?? []).map((t) => dietaryLabel(t)).filter((t): t is string => !!t);
    return (
        <>
            {pct !== null && (
                <Badge variant="success" className="h-5 px-2 text-[10px] tabular" title={`Em promoção: de ${money(product.compare_at_price)} por ${money(product.price)}`}>
                    -{pct}%
                </Badge>
            )}
            {schedule && (
                <Badge
                    variant="info"
                    className="h-5 max-w-[14rem] px-2 text-[10px]"
                    title={own ? `Disponível ${schedule}` : `Disponível ${schedule} (horário da categoria)`}
                >
                    <Clock />
                    <span className="truncate">{schedule}</span>
                </Badge>
            )}
            {diets.length > 0 && (
                <Badge variant="secondary" className="h-5 px-2 text-[10px]" title={diets.join(', ')}>
                    <Leaf />
                    {diets[0]}
                    {diets.length > 1 && ` +${diets.length - 1}`}
                </Badge>
            )}
        </>
    );
}

export function isOutOfStock(p: ListProduct): boolean {
    return p.manage_stock && (p.stock_quantity ?? 0) <= 0;
}

/**
 * Envolve uma linha ou um cartão e entrega a alça de arraste para o filho
 * posicionar onde fizer sentido: à esquerda da linha, sobre a foto do cartão.
 */
export function SortableItem({
    id,
    disabled,
    className,
    children,
}: {
    id: number;
    disabled: boolean;
    className?: string;
    children: (handle: ReactNode) => ReactNode;
}) {
    const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({ id, disabled });

    const style = {
        transform: CSS.Transform.toString(transform),
        transition,
        opacity: isDragging ? 0.5 : 1,
        zIndex: isDragging ? 20 : undefined,
        position: isDragging ? ('relative' as const) : undefined,
    };

    const handle = disabled ? null : (
        <button
            type="button"
            {...attributes}
            {...listeners}
            aria-label="Arrastar para mudar a ordem"
            className="flex size-8 shrink-0 cursor-grab touch-none items-center justify-center rounded-lg text-muted-foreground/60 transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none active:cursor-grabbing"
        >
            <GripVertical className="size-4" />
        </button>
    );

    return (
        <div ref={setNodeRef} style={style} className={cn(isDragging && 'shadow-float', className)}>
            {children(handle)}
        </div>
    );
}

function PriceText({ product, className }: { product: ListProduct; className?: string }) {
    const label = priceLabel(product.pricing_display_mode, product.price);
    if (!label) {
        return <span className={cn('text-sm font-medium text-muted-foreground', className)}>Preço oculto</span>;
    }
    return <span className={cn('text-sm font-bold text-foreground tabular', className)}>{label}</span>;
}

function MetaBadges({ product }: { product: ListProduct }) {
    const out = isOutOfStock(product);
    return (
        <>
            {out && (
                <Badge variant="danger" className="h-5 px-2 text-[10px]">
                    Esgotado
                </Badge>
            )}
            {product.manage_stock && !out && (
                <Badge variant={product.stock_quantity <= 5 ? 'warning' : 'secondary'} className="h-5 px-2 text-[10px] tabular">
                    {product.stock_quantity} em estoque
                </Badge>
            )}
            <DetailBadges product={product} />
            {/* Selos de extensões (formas de venda e etiquetas do PRO). */}
            <Slot name="product-list.badges" product={product} />
        </>
    );
}

function RowActions({ product, onDelete, onDuplicate, onFeature }: { product: ListProduct; onDelete: () => void; onDuplicate: () => void; onFeature: () => void }) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger render={<Button type="button" variant="ghost" size="icon-sm" aria-label={`Ações de ${product.name}`} />}>
                <MoreHorizontal />
            </DropdownMenuTrigger>
            <DropdownMenuContent>
                <DropdownMenuItem render={<Link href={`/dashboard/products/${product.id}/edit`} />}>
                    <Pencil /> Editar produto
                </DropdownMenuItem>
                <DropdownMenuItem onClick={onDuplicate}>
                    <Copy /> Duplicar
                </DropdownMenuItem>
                <DropdownMenuItem onClick={onFeature}>
                    {product.is_featured ? <StarOff /> : <Star />}
                    {product.is_featured ? 'Tirar do destaque' : 'Colocar em destaque'}
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem variant="destructive" onClick={onDelete}>
                    <Trash2 /> Excluir
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

interface ItemProps {
    product: ListProduct;
    handle: ReactNode;
    deleting: boolean;
    onToggle: () => void;
    onDelete: () => void;
    onDuplicate: () => void;
    onFeature: () => void;
}

/** Linha da lista (funciona do celular ao desktop). */
export function ProductRow({ product, handle, deleting, onToggle, onDelete, onDuplicate, onFeature }: ItemProps) {
    const editUrl = `/dashboard/products/${product.id}/edit`;
    return (
        <div
            className={cn(
                'flex items-center gap-2.5 bg-card px-2.5 py-3 transition-[background-color,opacity] hover:bg-accent/50 sm:gap-3 sm:px-4',
                deleting && 'pointer-events-none opacity-40',
                !product.is_available && 'bg-subtle',
            )}
        >
            {handle}
            <Link href={editUrl} tabIndex={-1} aria-hidden className="shrink-0">
                <ProductThumb
                    src={imageUrl(product.image)}
                    alt=""
                    className={cn('size-12 rounded-xl ring-1 ring-border/60 transition-[filter] sm:size-14', !product.is_available && 'grayscale-[60%]')}
                />
            </Link>

            <div className="min-w-0 flex-1">
                <div className="flex min-w-0 items-center gap-1.5">
                    <Link
                        href={editUrl}
                        className={cn(
                            'truncate rounded text-sm font-semibold outline-none hover:underline focus-visible:ring-3 focus-visible:ring-ring',
                            product.is_available ? 'text-foreground' : 'text-muted-foreground',
                        )}
                    >
                        {product.name}
                    </Link>
                    {product.is_featured && <Star className="size-3.5 shrink-0 fill-brand text-brand" aria-label="Em destaque" />}
                </div>
                <p className="mt-0.5 hidden truncate text-xs text-muted-foreground sm:block">
                    {product.description || <span className="text-muted-foreground/60 italic">Sem descrição</span>}
                </p>
                <div className="mt-1 flex flex-wrap items-center gap-1.5">
                    <PriceText product={product} className="sm:hidden" />
                    <MetaBadges product={product} />
                </div>
            </div>

            <div className="hidden w-36 shrink-0 text-right sm:block">
                <PriceText product={product} />
            </div>

            <div className="flex shrink-0 items-center gap-1.5 sm:gap-2.5">
                <span className={cn('hidden w-14 text-right text-xs font-semibold md:inline', product.is_available ? 'text-success-text' : 'text-muted-foreground')}>
                    {product.is_available ? 'À venda' : 'Pausado'}
                </span>
                <Switch
                    checked={product.is_available}
                    onCheckedChange={onToggle}
                    aria-label={product.is_available ? `Pausar ${product.name}` : `Colocar ${product.name} à venda`}
                />
                <RowActions product={product} onDelete={onDelete} onDuplicate={onDuplicate} onFeature={onFeature} />
            </div>
        </div>
    );
}

/** Cartão da grade, com foto em destaque. */
export function ProductTile({ product, handle, deleting, onToggle, onDelete, onDuplicate, onFeature }: ItemProps) {
    const editUrl = `/dashboard/products/${product.id}/edit`;
    const out = isOutOfStock(product);
    return (
        <div
            className={cn(
                'lift group/tile flex h-full flex-col overflow-hidden rounded-2xl border border-border bg-card shadow-card',
                deleting && 'pointer-events-none opacity-40',
            )}
        >
            <div className="relative aspect-[4/3]">
                <Link href={editUrl} tabIndex={-1} aria-hidden className="block size-full">
                    <ProductThumb
                        src={imageUrl(product.image)}
                        alt=""
                        className={cn('size-full transition-[filter,transform] duration-500 group-hover/tile:scale-[1.03]', !product.is_available && 'grayscale-[60%]')}
                        iconClassName="size-9"
                    />
                </Link>
                <div className="pointer-events-none absolute top-2.5 left-2.5 flex flex-col items-start gap-1.5">
                    <Badge variant={out ? 'danger' : product.is_available ? 'success' : 'secondary'} className="shadow-card">
                        {out ? 'Esgotado' : product.is_available ? 'À venda' : 'Pausado'}
                    </Badge>
                    {product.is_featured && (
                        <Badge variant="brand" className="shadow-card">
                            <Star /> Destaque
                        </Badge>
                    )}
                </div>
                {handle && <div className="absolute top-2 right-2 rounded-lg bg-card/90 shadow-card backdrop-blur">{handle}</div>}
            </div>

            <div className="flex flex-1 flex-col gap-2 p-4">
                <div className="min-w-0">
                    <Link
                        href={editUrl}
                        className="line-clamp-1 rounded text-sm font-semibold text-foreground outline-none hover:underline focus-visible:ring-3 focus-visible:ring-ring"
                    >
                        {product.name}
                    </Link>
                    <p className="mt-0.5 line-clamp-2 min-h-8 text-xs leading-relaxed text-muted-foreground">
                        {product.description || <span className="text-muted-foreground/60 italic">Sem descrição</span>}
                    </p>
                </div>
                <PriceText product={product} className="text-base" />
                <div className="flex flex-wrap items-center gap-1.5">
                    <MetaBadges product={product} />
                </div>
                <div className="mt-auto flex items-center justify-between gap-2 border-t border-border pt-3">
                    <div className="flex items-center gap-2 text-xs font-semibold">
                        <Switch
                            checked={product.is_available}
                            onCheckedChange={onToggle}
                            size="sm"
                            aria-label={product.is_available ? `Pausar ${product.name}` : `Colocar ${product.name} à venda`}
                        />
                        <span className={product.is_available ? 'text-success-text' : 'text-muted-foreground'}>{product.is_available ? 'À venda' : 'Pausado'}</span>
                    </div>
                    <RowActions product={product} onDelete={onDelete} onDuplicate={onDuplicate} onFeature={onFeature} />
                </div>
            </div>
        </div>
    );
}
