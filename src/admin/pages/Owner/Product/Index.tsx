import { useEffect, useMemo, useState, type CSSProperties, type KeyboardEvent, type ReactNode } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    Camera, CircleCheck, CirclePause, FolderPlus, GripVertical, ImageOff, LayoutGrid, LayoutList, Lightbulb, Package,
    Plus, SearchX, Star, Tag, UtensilsCrossed,
} from 'lucide-react';
import {
    DndContext,
    KeyboardSensor,
    PointerSensor,
    closestCenter,
    useSensor,
    useSensors,
    type DragEndEvent,
} from '@dnd-kit/core';
import { SortableContext, arrayMove, rectSortingStrategy, sortableKeyboardCoordinates, verticalListSortingStrategy } from '@dnd-kit/sortable';
import OwnerLayout from '@/layouts/OwnerLayout';
import { EmptyState, PageHeader, SearchInput, Segmented, StatCard } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast-notification';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';
import { TipCard } from './form-kit';
import { ProductRow, ProductTile, SortableItem, type ListProduct } from './product-items';

interface Category {
    id: number;
    name: string;
}

interface Props extends PageProps {
    products: ListProduct[];
    categories: Category[];
    /** No plugin não há limite de plano: limit vem sempre null. */
    usage: { used: number; limit: number | null };
}

type StatusFilter = 'all' | 'available' | 'paused' | 'nophoto' | 'featured';

function csrfToken(): string {
    return (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content ?? '';
}

/** KPI clicável que aplica um filtro rápido. */
function FilterStat({ active, onSelect, children }: { active: boolean; onSelect: () => void; children: ReactNode }) {
    const onKeyDown = (e: KeyboardEvent<HTMLDivElement>) => {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            onSelect();
        }
    };
    return (
        <div
            role="button"
            tabIndex={0}
            aria-pressed={active}
            onClick={onSelect}
            onKeyDown={onKeyDown}
            className={cn(
                'cursor-pointer rounded-2xl outline-none focus-visible:ring-4 focus-visible:ring-brand/20 [&>*]:h-full',
                active && '[&>*]:border-brand/50 [&>*]:ring-1 [&>*]:ring-brand/30',
            )}
        >
            {children}
        </div>
    );
}

export default function ProductIndex({ products, categories }: Props) {
    const [items, setItems] = useState<ListProduct[]>(products);

    useEffect(() => {
        setItems(products);
    }, [products]);

    const [activeCategoryId, setActiveCategoryId] = useState<number | null>(null);
    const [deletingId, setDeletingId] = useState<number | null>(null);
    const [viewMode, setViewMode] = useState<'list' | 'grid'>('list');
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState<StatusFilter>('all');

    const [optimisticAvailability, setOptimisticAvailability] = useState<Record<number, boolean>>({});

    const handleToggle = (product: ListProduct) => {
        const newVal = !(optimisticAvailability[product.id] ?? product.is_available);
        setOptimisticAvailability((prev) => ({ ...prev, [product.id]: newVal }));
        fetch(`/dashboard/products/${product.id}/toggle`, {
            method: 'PATCH',
            headers: {
                'X-CSRF-TOKEN': csrfToken(),
                Accept: 'application/json',
            },
        })
            .then((res) => {
                if (!res.ok) throw new Error(String(res.status));
            })
            .catch(() => {
                setOptimisticAvailability((prev) => ({ ...prev, [product.id]: !newVal }));
                toast.error(`Não foi possível ${newVal ? 'colocar à venda' : 'pausar'} "${product.name}". Tente de novo.`);
            });
    };

    /** Cópia pausada logo abaixo do original; abre a edição da cópia. */
    const handleDuplicate = (product: ListProduct) => {
        router.post(`/dashboard/products/${product.id}/duplicate`, {}, {
            onError: () => toast.error(`Não foi possível duplicar "${product.name}". Tente de novo.`),
        });
    };

    const handleFeature = (product: ListProduct) => {
        const next = !product.is_featured;
        const apply = (value: boolean) => setItems((list) => list.map((p) => (p.id === product.id ? { ...p, is_featured: value } : p)));
        apply(next);
        fetch(`/dashboard/products/${product.id}/feature`, {
            method: 'PATCH',
            headers: {
                'X-CSRF-TOKEN': csrfToken(),
                Accept: 'application/json',
            },
        })
            .then((res) => {
                if (!res.ok) throw new Error(String(res.status));
                toast.success(next ? `"${product.name}" agora está em destaque.` : `"${product.name}" saiu dos destaques.`);
            })
            .catch(() => {
                apply(!next);
                toast.error(`Não foi possível mudar o destaque de "${product.name}". Tente de novo.`);
            });
    };

    const handleDelete = (product: ListProduct) => {
        toast.confirm(`Excluir "${product.name}"? Ele sai do cardápio na hora e isso não pode ser desfeito.`, () => {
            setDeletingId(product.id);
            router.delete(`/dashboard/products/${product.id}`, {
                preserveScroll: true,
                onFinish: () => setDeletingId(null),
            });
        });
    };

    const sensors = useSensors(
        useSensor(PointerSensor, { activationConstraint: { distance: 8 } }),
        useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
    );

    /**
     * Reordena dentro de um único grupo. O payload leva a lista inteira daquela
     * categoria com sort_order de 1 a N, então o backend não precisa adivinhar
     * posição relativa. Se o salvamento falhar, volta ao estado anterior.
     */
    const handleDragEnd = (groupProducts: ListProduct[], event: DragEndEvent) => {
        const { active, over } = event;
        if (!over || active.id === over.id) return;

        const oldIndex = groupProducts.findIndex((p) => p.id === active.id);
        const newIndex = groupProducts.findIndex((p) => p.id === over.id);
        if (oldIndex === -1 || newIndex === -1) return;

        const reordered = arrayMove(groupProducts, oldIndex, newIndex);
        const order = reordered.map((p, i) => ({ id: p.id, sort_order: i + 1 }));
        const sortMap = new Map(order.map((o) => [o.id, o.sort_order]));

        const previous = items;
        setItems(
            items.map((p) => (sortMap.has(p.id) ? { ...p, sort_order: sortMap.get(p.id)! } : p)).sort((a, b) => a.sort_order - b.sort_order),
        );

        fetch('/dashboard/products/reorder', {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({ order }),
        })
            .then((res) => {
                if (!res.ok) throw new Error(String(res.status));
                toast.success('Ordem atualizada.');
            })
            .catch(() => {
                setItems(previous);
                toast.error('Não foi possível salvar a nova ordem.');
            });
    };

    // Disponibilidade otimista aplicada à lista
    const enriched = useMemo(
        () => items.map((p) => ({ ...p, is_available: optimisticAvailability[p.id] ?? p.is_available })),
        [items, optimisticAvailability],
    );

    // Números do topo (cardápio inteiro)
    const stats = useMemo(() => {
        const available = enriched.filter((p) => p.is_available).length;
        return {
            total: enriched.length,
            available,
            paused: enriched.length - available,
            noPhoto: enriched.filter((p) => !p.image).length,
            noDescription: enriched.filter((p) => !p.description?.trim()).length,
            featured: enriched.filter((p) => p.is_featured).length,
        };
    }, [enriched]);

    const categoryCounts = useMemo(() => {
        const map = new Map<number, number>();
        enriched.forEach((p) => map.set(p.category_id, (map.get(p.category_id) ?? 0) + 1));
        return map;
    }, [enriched]);

    // Base: categoria + busca (as contagens dos filtros rápidos saem daqui)
    const base = useMemo(() => {
        let list = enriched;
        if (activeCategoryId) list = list.filter((p) => p.category_id === activeCategoryId);
        if (search) {
            const q = search.toLowerCase();
            list = list.filter((p) => p.name.toLowerCase().includes(q) || p.description?.toLowerCase().includes(q));
        }
        return list;
    }, [enriched, activeCategoryId, search]);

    const filtered = useMemo(() => {
        switch (status) {
            case 'available':
                return base.filter((p) => p.is_available);
            case 'paused':
                return base.filter((p) => !p.is_available);
            case 'nophoto':
                return base.filter((p) => !p.image);
            case 'featured':
                return base.filter((p) => p.is_featured);
            default:
                return base;
        }
    }, [base, status]);

    // Agrupa por categoria, na ordem das categorias
    const groups = useMemo(() => {
        const list: { key: string; name: string; products: ListProduct[] }[] = [];
        categories.forEach((cat) => {
            const catProducts = filtered.filter((p) => p.category_id === cat.id);
            if (catProducts.length > 0) list.push({ key: String(cat.id), name: cat.name, products: catProducts });
        });
        const uncategorised = filtered.filter((p) => !categories.some((c) => c.id === p.category_id));
        if (uncategorised.length > 0) list.push({ key: 'none', name: 'Sem categoria', products: uncategorised });
        return list;
    }, [categories, filtered]);

    const hasActiveFilters = !!search || status !== 'all';

    // Arrastar só faz sentido quando o que está na tela é a categoria inteira.
    // Com busca ou filtro ativo a lista visível é um recorte, e as posições
    // calculadas sairiam erradas, então a alça some.
    const canReorder = !hasActiveFilters;

    const clearFilters = () => {
        setSearch('');
        setStatus('all');
        setActiveCategoryId(null);
    };

    const newProductButton = (
        <Button variant="brand" render={<Link href="/dashboard/products/create" />} nativeButton={false}>
            <Plus />
            Novo produto
        </Button>
    );

    return (
        <OwnerLayout title="Produtos">
            <PageHeader
                icon={UtensilsCrossed}
                title="Produtos"
                description="Tudo o que seus clientes podem pedir. Pause um item em falta com um toque e mantenha fotos e preços sempre em dia."
                actions={
                    <>
                        <Button variant="outline" render={<Link href="/dashboard/categories" />} nativeButton={false}>
                            <Tag />
                            Categorias
                        </Button>
                        {newProductButton}
                    </>
                }
            />

            {items.length === 0 ? (
                <div className="animate-fade-up rounded-2xl border border-border bg-card shadow-card">
                    {categories.length === 0 ? (
                        <EmptyState
                            icon={FolderPlus}
                            title="Comece criando uma categoria"
                            description="Categorias são as seções do cardápio, como Lanches, Pizzas e Bebidas. Crie a primeira e depois cadastre seus produtos nela."
                            action={
                                <Button variant="brand" render={<Link href="/dashboard/categories" />} nativeButton={false}>
                                    <FolderPlus />
                                    Criar categoria
                                </Button>
                            }
                        />
                    ) : (
                        <EmptyState
                            icon={UtensilsCrossed}
                            title="Seu cardápio ainda está vazio"
                            description="Cadastre o primeiro produto com foto, preço e descrição. Ele aparece para os clientes assim que você salvar."
                            action={
                                <Button variant="brand" render={<Link href="/dashboard/products/create" />} nativeButton={false}>
                                    <Plus />
                                    Adicionar primeiro produto
                                </Button>
                            }
                        />
                    )}
                </div>
            ) : (
                <div className="space-y-5">
                    {/* Resumo */}
                    <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                        <FilterStat active={status === 'all'} onSelect={() => setStatus('all')}>
                            <StatCard
                                label="No cardápio"
                                value={stats.total}
                                icon={Package}
                                tone="neutral"
                                style={{ '--i': 0 } as CSSProperties}
                                footer={`Em ${categories.length} ${categories.length === 1 ? 'categoria' : 'categorias'}`}
                            />
                        </FilterStat>
                        <FilterStat active={status === 'available'} onSelect={() => setStatus('available')}>
                            <StatCard label="À venda agora" value={stats.available} icon={CircleCheck} tone="success" style={{ '--i': 1 } as CSSProperties} footer="Clientes podem pedir" />
                        </FilterStat>
                        <FilterStat active={status === 'paused'} onSelect={() => setStatus('paused')}>
                            <StatCard label="Pausados" value={stats.paused} icon={CirclePause} tone="warning" style={{ '--i': 2 } as CSSProperties} footer="Fora do cardápio por enquanto" />
                        </FilterStat>
                        <FilterStat active={status === 'nophoto'} onSelect={() => setStatus('nophoto')}>
                            <StatCard
                                label="Sem foto"
                                value={stats.noPhoto}
                                icon={ImageOff}
                                tone={stats.noPhoto > 0 ? 'danger' : 'neutral'}
                                style={{ '--i': 3 } as CSSProperties}
                                footer={stats.noPhoto > 0 ? 'Toque para ver quais são' : 'Todos têm foto'}
                            />
                        </FilterStat>
                    </div>

                    {/* Dica contextual */}
                    {stats.noPhoto > 0 || stats.noDescription > 0 ? (
                        <TipCard
                            icon={Lightbulb}
                            title={stats.noPhoto > 0 ? 'Produtos com foto vendem mais' : 'Boas descrições ajudam o cliente a decidir'}
                            className="animate-fade-up"
                            action={
                                stats.noPhoto > 0 && status !== 'nophoto' ? (
                                    <Button variant="outline" size="sm" onClick={() => setStatus('nophoto')}>
                                        <Camera />
                                        Ver produtos sem foto
                                    </Button>
                                ) : undefined
                            }
                        >
                            {qualityMessage(stats.noPhoto, stats.noDescription)} Complete para deixar o cardápio mais apetitoso e passar confiança.
                        </TipCard>
                    ) : null}

                    {/* Busca e filtros */}
                    <div className="animate-fade-up stagger space-y-3" style={{ '--i': 4 } as CSSProperties}>
                        <div className="flex flex-col gap-3 lg:flex-row lg:items-center">
                            <SearchInput value={search} onChange={setSearch} placeholder="Buscar pelo nome ou descrição…" className="lg:max-w-xs" aria-label="Buscar produto" />
                            <div className="min-w-0 flex-1">
                                <Segmented
                                    value={status}
                                    onChange={setStatus}
                                    className="max-w-full"
                                    options={[
                                        { value: 'all', label: 'Todos', count: base.length },
                                        { value: 'available', label: 'À venda', count: base.filter((p) => p.is_available).length },
                                        { value: 'paused', label: 'Pausados', count: base.filter((p) => !p.is_available).length },
                                        { value: 'nophoto', label: 'Sem foto', count: base.filter((p) => !p.image).length },
                                        ...(stats.featured > 0 ? [{ value: 'featured' as const, label: 'Destaques', icon: Star, count: base.filter((p) => p.is_featured).length }] : []),
                                    ]}
                                />
                            </div>
                            <div className="hidden sm:block">
                                <Segmented
                                    value={viewMode}
                                    onChange={setViewMode}
                                    options={[
                                        { value: 'list', label: <span className="sr-only">Ver em lista</span>, icon: LayoutList },
                                        { value: 'grid', label: <span className="sr-only">Ver em grade</span>, icon: LayoutGrid },
                                    ]}
                                />
                            </div>
                        </div>

                        {categories.length > 0 && (
                            <div className="fade-x -mx-4 overflow-x-auto px-4 scrollbar-hide sm:mx-0 sm:px-0 sm:[mask-image:none]!">
                                <div className="flex w-max gap-2 pb-0.5" role="group" aria-label="Filtrar por categoria">
                                    <CategoryChip active={activeCategoryId === null} onClick={() => setActiveCategoryId(null)} label="Todas" count={enriched.length} />
                                    {categories.map((cat) => (
                                        <CategoryChip
                                            key={cat.id}
                                            active={activeCategoryId === cat.id}
                                            onClick={() => setActiveCategoryId(activeCategoryId === cat.id ? null : cat.id)}
                                            label={cat.name}
                                            count={categoryCounts.get(cat.id) ?? 0}
                                        />
                                    ))}
                                </div>
                            </div>
                        )}

                        <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                            <GripVertical className="size-3.5 shrink-0" />
                            {canReorder
                                ? 'Arraste pelo ícone para mudar a ordem dentro de cada categoria. É a mesma ordem que o cliente vê.'
                                : 'Limpe a busca e os filtros para mudar a ordem arrastando.'}
                        </p>
                    </div>

                    {/* Lista por categoria */}
                    {groups.map((group, gi) => (
                        <section key={group.key} className="animate-fade-up stagger space-y-2.5" style={{ '--i': Math.min(gi + 5, 10) } as CSSProperties}>
                            <div className="flex items-center gap-2 px-1">
                                <h2 className="text-sm font-semibold text-foreground">{group.name}</h2>
                                <span className="rounded-full bg-muted px-2 py-0.5 text-[11px] font-bold text-muted-foreground tabular">{group.products.length}</span>
                            </div>

                            <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={(event) => handleDragEnd(group.products, event)}>
                                <SortableContext
                                    items={group.products.map((p) => p.id)}
                                    strategy={viewMode === 'list' ? verticalListSortingStrategy : rectSortingStrategy}
                                >
                                    {viewMode === 'list' ? (
                                        <div className="divide-y divide-border overflow-hidden rounded-2xl border border-border bg-card shadow-card">
                                            {group.products.map((product) => (
                                                <SortableItem key={product.id} id={product.id} disabled={!canReorder}>
                                                    {(handle) => (
                                                        <ProductRow
                                                            product={product}
                                                            handle={handle}
                                                            deleting={deletingId === product.id}
                                                            onToggle={() => handleToggle(product)}
                                                            onDelete={() => handleDelete(product)}
                                                            onDuplicate={() => handleDuplicate(product)}
                                                            onFeature={() => handleFeature(product)}
                                                        />
                                                    )}
                                                </SortableItem>
                                            ))}
                                        </div>
                                    ) : (
                                        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                                            {group.products.map((product) => (
                                                <SortableItem key={product.id} id={product.id} disabled={!canReorder} className="h-full">
                                                    {(handle) => (
                                                        <ProductTile
                                                            product={product}
                                                            handle={handle}
                                                            deleting={deletingId === product.id}
                                                            onToggle={() => handleToggle(product)}
                                                            onDelete={() => handleDelete(product)}
                                                            onDuplicate={() => handleDuplicate(product)}
                                                            onFeature={() => handleFeature(product)}
                                                        />
                                                    )}
                                                </SortableItem>
                                            ))}
                                        </div>
                                    )}
                                </SortableContext>
                            </DndContext>
                        </section>
                    ))}

                    {filtered.length === 0 && (
                        <div className="rounded-2xl border border-dashed border-border bg-card/60">
                            <EmptyState
                                compact
                                icon={SearchX}
                                title="Nenhum produto encontrado"
                                description="Tente outra palavra na busca ou mude os filtros."
                                action={
                                    hasActiveFilters || activeCategoryId !== null ? (
                                        <Button variant="outline" size="sm" onClick={clearFilters}>
                                            Limpar filtros
                                        </Button>
                                    ) : undefined
                                }
                            />
                        </div>
                    )}
                </div>
            )}
        </OwnerLayout>
    );
}

/** "3 produtos estão sem foto e 2 sem descrição." */
function qualityMessage(noPhoto: number, noDescription: number): string {
    const verb = (n: number) => (n === 1 ? 'produto está' : 'produtos estão');
    if (noPhoto > 0 && noDescription > 0) return `${noPhoto} ${verb(noPhoto)} sem foto e ${noDescription} sem descrição.`;
    if (noPhoto > 0) return `${noPhoto} ${verb(noPhoto)} sem foto.`;
    return `${noDescription} ${verb(noDescription)} sem descrição.`;
}

function CategoryChip({ active, onClick, label, count }: { active: boolean; onClick: () => void; label: string; count: number }) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'inline-flex h-9 shrink-0 items-center gap-2 rounded-full border pr-2 pl-3.5 text-sm font-medium whitespace-nowrap transition-[background-color,border-color,color,transform] duration-200 outline-none focus-visible:ring-4 focus-visible:ring-brand/15 active:scale-[0.97]',
                active ? 'border-primary bg-primary text-primary-foreground shadow-card' : 'border-border bg-card text-foreground hover:border-foreground/20 hover:bg-muted',
            )}
        >
            {label}
            <span
                className={cn(
                    'min-w-5 rounded-full px-1.5 py-px text-center text-[11px] font-bold tabular',
                    active ? 'bg-primary-foreground/15 text-primary-foreground' : 'bg-muted text-muted-foreground',
                )}
            >
                {count}
            </span>
        </button>
    );
}
