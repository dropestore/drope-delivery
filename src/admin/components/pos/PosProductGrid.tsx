import { memo, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { Check, ImageOff, LayoutGrid, List, Plus, SearchX, SlidersHorizontal, UtensilsCrossed } from 'lucide-react';
import type { PosCategory, PosProduct } from '@/types/pos';
import { SearchInput, EmptyState } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { Kbd } from '@/components/ui/kbd';
import { money, plural } from '@/lib/format';
import { cn, normalizeForSearch } from '@/lib/utils';

export const POS_SEARCH_INPUT_ID = 'pos-search';

/** Quantas unidades em estoque contam como "acabando" (mostra aviso no cartão). */
const LOW_STOCK_THRESHOLD = 5;

type ViewMode = 'grid' | 'list';
const VIEW_MODE_KEY = 'pos_view_mode';
/** Escolha feita no PDV antigo da equipe: vale como padrão na primeira vez. */
const LEGACY_VIEW_MODE_KEY = 'pdv_view_mode';

function readViewMode(): ViewMode {
    try {
        const saved = localStorage.getItem(VIEW_MODE_KEY) ?? localStorage.getItem(LEGACY_VIEW_MODE_KEY);
        return saved === 'list' ? 'list' : 'grid';
    } catch {
        return 'grid';
    }
}

interface PosProductGridProps {
    categories: PosCategory[];
    onProductClick: (product: PosProduct) => void;
    cartQtyForProduct: (id: number) => number;
    /** Barra superior da página (menu, loja, status…) — fica acima da busca. */
    toolbar?: ReactNode;
    /** Espaço extra no fim da lista (barra fixa do pedido no celular/tablet). */
    bottomInset?: boolean;
}

export default function PosProductGrid({
    categories,
    onProductClick,
    cartQtyForProduct,
    toolbar,
    bottomInset = false,
}: PosProductGridProps) {
    const [activeCategoryId, setActiveCategoryId] = useState<number | null>(null);
    const [searchQuery, setSearchQuery] = useState('');
    const [debouncedQuery, setDebouncedQuery] = useState('');
    const [viewMode, setViewModeState] = useState<ViewMode>(readViewMode);
    const scrollRef = useRef<HTMLDivElement>(null);

    const setViewMode = (mode: ViewMode) => {
        setViewModeState(mode);
        try {
            localStorage.setItem(VIEW_MODE_KEY, mode);
        } catch {
            /* sem localStorage: vale até recarregar */
        }
    };

    // All products flattened across all categories
    const allProducts = useMemo(() => categories.flatMap((c) => c.products), [categories]);

    const searching = debouncedQuery.trim().length > 0;

    // Derived filtered products
    const filteredProducts = useMemo(() => {
        if (searching) {
            const q = normalizeForSearch(debouncedQuery.trim());
            return allProducts.filter((p) => normalizeForSearch(p.name).includes(q));
        }
        if (activeCategoryId !== null) {
            return categories.find((c) => c.id === activeCategoryId)?.products ?? [];
        }
        return allProducts;
    }, [searching, debouncedQuery, activeCategoryId, allProducts, categories]);

    // Volta ao topo ao trocar de categoria/busca
    useEffect(() => {
        scrollRef.current?.scrollTo({ top: 0 });
    }, [activeCategoryId, debouncedQuery]);

    const clearSearch = () => {
        setSearchQuery('');
        setDebouncedQuery('');
    };

    const selectCategory = (id: number | null) => {
        setActiveCategoryId(id);
        clearSearch();
    };


    return (
        <div className="flex min-w-0 flex-1 flex-col overflow-hidden">
            {toolbar}

            {/* Busca + categorias (fixas no topo) */}
            <div className="shrink-0 space-y-3 border-b bg-background px-4 pt-3 pb-3 lg:px-5">
                <div className="flex items-center gap-2">
                    <div className="relative min-w-0 flex-1">
                        <SearchInput
                            id={POS_SEARCH_INPUT_ID}
                            value={searchQuery}
                            onChange={(v) => {
                                setSearchQuery(v);
                                if (!v) setDebouncedQuery('');
                            }}
                            onSearch={setDebouncedQuery}
                            debounce={300}
                            placeholder="Buscar produto pelo nome…"
                            aria-label="Buscar produto"
                            autoComplete="off"
                            inputClassName="h-12 rounded-2xl text-base md:text-sm"
                            onKeyDown={(e) => {
                                if (e.key === 'Escape' && searchQuery) {
                                    e.preventDefault();
                                    clearSearch();
                                }
                            }}
                        />
                        {!searchQuery && (
                            <span className="pointer-events-none absolute top-1/2 right-3 hidden -translate-y-1/2 items-center gap-1 text-xs text-muted-foreground lg:flex">
                                <Kbd>/</Kbd>
                            </span>
                        )}
                    </div>
                    <ViewToggle value={viewMode} onChange={setViewMode} />
                </div>

                <nav aria-label="Categorias" className="fade-x -mx-4 flex gap-2 overflow-x-auto px-4 pb-0.5 scrollbar-hide lg:-mx-5 lg:px-5">
                    <CategoryPill active={activeCategoryId === null && !searching} onClick={() => selectCategory(null)} count={allProducts.length}>
                        Todos
                    </CategoryPill>
                    {categories.map((cat) => (
                        <CategoryPill
                            key={cat.id}
                            active={activeCategoryId === cat.id && !searching}
                            onClick={() => selectCategory(cat.id)}
                            count={cat.products.length}
                        >
                            {cat.name}
                        </CategoryPill>
                    ))}
                </nav>
            </div>

            {/* Grade de produtos */}
            <div ref={scrollRef} className={cn('min-h-0 flex-1 overflow-y-auto px-4 pt-4 lg:px-5', bottomInset ? 'pb-28 lg:pb-6' : 'pb-6')}>
                {/* Só na busca: a categoria e a contagem já aparecem no botão escolhido */}
                {searching && filteredProducts.length > 0 && (
                    <p className="mb-3 text-xs font-medium text-muted-foreground" aria-live="polite">
                        {`${plural(filteredProducts.length, 'resultado', 'resultados')} para “${debouncedQuery.trim()}”`}
                    </p>
                )}

                {filteredProducts.length > 0 ? (
                    viewMode === 'list' ? (
                        <ul className="divide-y divide-border overflow-hidden rounded-2xl border bg-card">
                            {filteredProducts.map((product) => (
                                <ProductRow key={product.id} product={product} qty={cartQtyForProduct(product.id)} onClick={onProductClick} />
                            ))}
                        </ul>
                    ) : (
                        <div className="grid grid-cols-[repeat(auto-fill,minmax(9.75rem,1fr))] gap-3 sm:grid-cols-[repeat(auto-fill,minmax(11rem,1fr))] xl:gap-4">
                            {filteredProducts.map((product) => (
                                <ProductCard key={product.id} product={product} qty={cartQtyForProduct(product.id)} onClick={onProductClick} />
                            ))}
                        </div>
                    )
                ) : searching ? (
                    <EmptyState
                        icon={SearchX}
                        title="Nenhum produto encontrado"
                        description={`Não achamos nada com “${debouncedQuery.trim()}”. Confira a escrita ou procure por outra palavra.`}
                        action={
                            <Button type="button" variant="outline" onClick={clearSearch}>
                                Limpar busca
                            </Button>
                        }
                    />
                ) : (
                    <EmptyState
                        icon={UtensilsCrossed}
                        title={categories.length === 0 ? 'Nenhum produto à venda' : 'Categoria sem produtos'}
                        description={
                            categories.length === 0
                                ? 'Cadastre produtos no cardápio e deixe-os disponíveis para vender no balcão.'
                                : 'Escolha outra categoria ou veja todos os produtos.'
                        }
                        action={
                            categories.length > 0 ? (
                                <Button type="button" variant="outline" onClick={() => selectCategory(null)}>
                                    Ver todos
                                </Button>
                            ) : undefined
                        }
                    />
                )}
            </div>
        </div>
    );
}

function CategoryPill({ active, onClick, count, children }: { active: boolean; onClick: () => void; count: number; children: ReactNode }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            className={cn(
                'inline-flex h-10 shrink-0 items-center gap-2 rounded-full border px-4 text-sm font-semibold whitespace-nowrap transition-[background-color,color,border-color,transform] duration-200 outline-none focus-visible:ring-3 focus-visible:ring-ring active:scale-[0.96]',
                active
                    ? 'border-primary bg-primary text-primary-foreground shadow-card'
                    : 'border-border bg-card text-muted-foreground hover:border-foreground/20 hover:text-foreground',
            )}
        >
            {children}
            <span
                className={cn(
                    'rounded-full px-1.5 text-[11px] font-bold tabular-nums',
                    active ? 'bg-primary-foreground/15 text-primary-foreground' : 'bg-muted text-muted-foreground',
                )}
            >
                {count}
            </span>
        </button>
    );
}

const ProductCard = memo(function ProductCard({
    product,
    qty,
    onClick,
}: {
    product: PosProduct;
    qty: number;
    onClick: (product: PosProduct) => void;
}) {
    const unavailable = !product.is_available;
    const hasExtras = product.extra_groups.length > 0;
    const [imgFailed, setImgFailed] = useState(false);
    const [justAdded, setJustAdded] = useState(false);
    const addedTimer = useRef<ReturnType<typeof setTimeout>>(undefined);

    useEffect(() => () => clearTimeout(addedTimer.current), []);

    const lowStock = product.manage_stock && product.stock_quantity > 0 && product.stock_quantity <= LOW_STOCK_THRESHOLD;
    const showImage = !!product.image_url && !imgFailed;

    const handleClick = () => {
        if (unavailable) return;
        onClick(product);
        if (!hasExtras) {
            setJustAdded(true);
            clearTimeout(addedTimer.current);
            addedTimer.current = setTimeout(() => setJustAdded(false), 650);
        }
    };

    return (
        <button
            type="button"
            onClick={handleClick}
            disabled={unavailable}
            aria-label={`${product.name}, ${money(product.price)}${hasExtras ? ', escolher opções' : ''}${qty > 0 ? `, ${qty} no pedido` : ''}${unavailable ? ', indisponível' : ''}`}
            className={cn(
                'group relative flex flex-col overflow-hidden rounded-2xl border bg-card text-left shadow-card outline-none',
                'transition-[transform,box-shadow,border-color] duration-200 ease-[cubic-bezier(0.16,1,0.3,1)] focus-visible:ring-3 focus-visible:ring-ring',
                unavailable
                    ? 'cursor-not-allowed opacity-60'
                    : 'hover:border-foreground/25 active:scale-[0.98]',
                qty > 0 && !unavailable && 'border-brand/50 ring-1 ring-brand/30',
            )}
        >
            {/* Foto */}
            <div className="relative aspect-[4/3] w-full overflow-hidden bg-muted">
                {showImage ? (
                    <img
                        src={product.image_url!}
                        alt=""
                        loading="lazy"
                        decoding="async"
                        draggable={false}
                        onError={() => setImgFailed(true)}
                        className={cn(
                            'size-full object-cover transition-transform duration-500 ease-[cubic-bezier(0.16,1,0.3,1)]',
                            unavailable ? 'grayscale' : 'group-hover:scale-[1.04]',
                        )}
                    />
                ) : (
                    <div className="flex size-full items-center justify-center bg-subtle text-muted-foreground/50">
                        {product.image_url ? <ImageOff className="size-7" strokeWidth={1.5} /> : <UtensilsCrossed className="size-8" strokeWidth={1.5} />}
                    </div>
                )}

                {hasExtras && !unavailable && (
                    <span className="absolute top-2 left-2 inline-flex h-6 items-center gap-1 rounded-full bg-card/90 px-2 text-[11px] font-semibold text-foreground shadow-card backdrop-blur-sm">
                        <SlidersHorizontal className="size-3" />
                        Opções
                    </span>
                )}

                {qty > 0 && (
                    <span
                        key={qty}
                        className="absolute top-2 right-2 flex h-7 min-w-7 animate-pop items-center justify-center rounded-full bg-brand px-2 text-xs font-bold text-brand-foreground tabular-nums"
                        aria-hidden
                    >
                        {qty}
                    </span>
                )}

                {unavailable && (
                    <div className="absolute inset-0 flex items-center justify-center bg-black/30">
                        <span className="rounded-full bg-card px-3 py-1 text-xs font-semibold text-foreground shadow-card">Indisponível</span>
                    </div>
                )}
            </div>

            {/* Nome + preço */}
            <div className="flex flex-1 flex-col gap-2 p-3">
                <p className="line-clamp-2 min-h-[2.5rem] text-sm leading-tight font-semibold text-foreground">{product.name}</p>
                <div className="mt-auto flex items-end justify-between gap-2">
                    <div className="min-w-0">
                        <p className="text-base font-bold tracking-tight text-success-text tabular-nums">{money(product.price)}</p>
                        {lowStock && <p className="text-[11px] font-medium text-warning-text">Restam {product.stock_quantity}</p>}
                        {product.off_hours && (
                            <p className="line-clamp-2 text-[11px] leading-snug font-medium text-warning-text" title={product.schedule_note ?? undefined}>
                                Fora do horário{product.schedule_note ? `. ${product.schedule_note}` : ''}
                            </p>
                        )}
                    </div>
                    {!unavailable && (
                        <span
                            aria-hidden
                            className={cn(
                                'flex size-9 shrink-0 items-center justify-center rounded-full shadow-card transition-[background-color,color,transform] duration-200',
                                justAdded
                                    ? 'scale-110 bg-success text-success-foreground'
                                    : 'bg-primary text-primary-foreground group-hover:scale-105 group-active:scale-90',
                            )}
                        >
                            {justAdded ? (
                                <Check className="size-4 animate-pop" strokeWidth={3} />
                            ) : hasExtras ? (
                                <SlidersHorizontal className="size-4" />
                            ) : (
                                <Plus className="size-4" strokeWidth={2.5} />
                            )}
                        </span>
                    )}
                </div>
            </div>
        </button>
    );
});

/** Grade (fotos grandes) ou lista (mais produtos por tela, bom no celular). */
function ViewToggle({ value, onChange }: { value: ViewMode; onChange: (mode: ViewMode) => void }) {
    const options: { mode: ViewMode; label: string; icon: typeof LayoutGrid }[] = [
        { mode: 'grid', label: 'Ver em grade', icon: LayoutGrid },
        { mode: 'list', label: 'Ver em lista', icon: List },
    ];
    return (
        <div role="radiogroup" aria-label="Como mostrar os produtos" className="flex h-12 shrink-0 items-center gap-1 rounded-2xl bg-muted p-1">
            {options.map(({ mode, label, icon: Icon }) => {
                const active = value === mode;
                return (
                    <button
                        key={mode}
                        type="button"
                        role="radio"
                        aria-checked={active}
                        aria-label={label}
                        title={label}
                        onClick={() => onChange(mode)}
                        className={cn(
                            'flex size-10 items-center justify-center rounded-xl transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring',
                            active ? 'bg-card text-foreground ring-1 ring-border' : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        <Icon className="size-[1.1rem]" />
                    </button>
                );
            })}
        </div>
    );
}

const ProductRow = memo(function ProductRow({
    product,
    qty,
    onClick,
}: {
    product: PosProduct;
    qty: number;
    onClick: (product: PosProduct) => void;
}) {
    const unavailable = !product.is_available;
    const hasExtras = product.extra_groups.length > 0;
    const [imgFailed, setImgFailed] = useState(false);
    const [justAdded, setJustAdded] = useState(false);
    const addedTimer = useRef<ReturnType<typeof setTimeout>>(undefined);

    useEffect(() => () => clearTimeout(addedTimer.current), []);

    const lowStock = product.manage_stock && product.stock_quantity > 0 && product.stock_quantity <= LOW_STOCK_THRESHOLD;
    const showImage = !!product.image_url && !imgFailed;

    const handleClick = () => {
        if (unavailable) return;
        onClick(product);
        if (!hasExtras) {
            setJustAdded(true);
            clearTimeout(addedTimer.current);
            addedTimer.current = setTimeout(() => setJustAdded(false), 650);
        }
    };

    return (
        <li>
            <button
                type="button"
                onClick={handleClick}
                disabled={unavailable}
                aria-label={`${product.name}, ${money(product.price)}${hasExtras ? ', escolher opções' : ''}${qty > 0 ? `, ${qty} no pedido` : ''}${unavailable ? ', indisponível' : ''}`}
                className={cn(
                    'group flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors outline-none focus-visible:bg-subtle',
                    unavailable ? 'cursor-not-allowed opacity-60' : 'hover:bg-subtle active:bg-muted',
                    qty > 0 && !unavailable && 'bg-brand-soft/40',
                )}
            >
                <span className="relative size-14 shrink-0 overflow-hidden rounded-xl bg-muted">
                    {showImage ? (
                        <img
                            src={product.image_url!}
                            alt=""
                            loading="lazy"
                            decoding="async"
                            draggable={false}
                            onError={() => setImgFailed(true)}
                            className={cn('size-full object-cover', unavailable && 'grayscale')}
                        />
                    ) : (
                        <span className="flex size-full items-center justify-center bg-subtle text-muted-foreground/50">
                            {product.image_url ? <ImageOff className="size-5" strokeWidth={1.5} /> : <UtensilsCrossed className="size-5" strokeWidth={1.5} />}
                        </span>
                    )}
                    {qty > 0 && (
                        <span
                            key={qty}
                            aria-hidden
                            className="absolute top-1 right-1 flex h-5 min-w-5 animate-pop items-center justify-center rounded-full bg-brand px-1 text-[11px] font-bold text-brand-foreground tabular-nums"
                        >
                            {qty}
                        </span>
                    )}
                </span>
                <span className="min-w-0 flex-1">
                    <span className="line-clamp-2 text-sm leading-tight font-semibold text-foreground">{product.name}</span>
                    <span className="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs">
                        <span className="font-bold text-success-text tabular-nums">{money(product.price)}</span>
                        {hasExtras && !unavailable && <span className="text-muted-foreground">Com opções</span>}
                        {unavailable && <span className="font-semibold text-muted-foreground">Indisponível</span>}
                        {lowStock && <span className="font-medium text-warning-text">Restam {product.stock_quantity}</span>}
                        {product.off_hours && <span className="font-medium text-warning-text">Fora do horário</span>}
                    </span>
                </span>
                {!unavailable && (
                    <span
                        aria-hidden
                        className={cn(
                            'flex size-9 shrink-0 items-center justify-center rounded-full transition-[background-color,color,transform] duration-200',
                            justAdded ? 'scale-110 bg-success text-success-foreground' : 'bg-primary text-primary-foreground group-active:scale-90',
                        )}
                    >
                        {justAdded ? <Check className="size-4 animate-pop" strokeWidth={3} /> : hasExtras ? <SlidersHorizontal className="size-4" /> : <Plus className="size-4" strokeWidth={2.5} />}
                    </span>
                )}
            </button>
        </li>
    );
});
