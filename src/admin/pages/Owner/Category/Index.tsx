import { useEffect, useState, type CSSProperties } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Clock, FolderOpen, GripVertical, Lightbulb, MoreHorizontal, Package, Pencil, Plus, Tag, Trash2 } from 'lucide-react';
import AvailabilityEditor from '@/components/owner/AvailabilityEditor';
import { availabilityText, type AvailabilityWindow } from '@/lib/catalog';
import {
    DndContext,
    closestCenter,
    KeyboardSensor,
    PointerSensor,
    useSensor,
    useSensors,
    type DragEndEvent,
} from '@dnd-kit/core';
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import OwnerLayout from '@/layouts/OwnerLayout';
import { EmptyState, Field, PageHeader, Section } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { toast } from '@/components/ui/toast-notification';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

interface Category {
    id: number;
    name: string;
    slug: string;
    sort_order: number;
    products_count: number;
    /** Dias e horários de venda (null = sempre). */
    availability_windows?: AvailabilityWindow[] | null;
}

interface Props extends PageProps {
    categories: Category[];
}

function SortableCategory({
    category,
    position,
    onEdit,
    onDelete,
}: {
    category: Category;
    position: number;
    onEdit: (cat: Category) => void;
    onDelete: (cat: Category) => void;
}) {
    const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({
        id: category.id,
    });

    const style = {
        transform: CSS.Transform.toString(transform),
        transition,
        opacity: isDragging ? 0.6 : 1,
        zIndex: isDragging ? 20 : undefined,
        position: isDragging ? ('relative' as const) : undefined,
    };

    const empty = category.products_count === 0;
    const schedule = availabilityText(category.availability_windows);

    return (
        <div
            ref={setNodeRef}
            style={style}
            className={cn('group flex items-center gap-2 bg-card px-2.5 py-3 transition-colors hover:bg-accent/50 sm:gap-3 sm:px-4', isDragging && 'shadow-float')}
        >
            <button
                type="button"
                {...attributes}
                {...listeners}
                aria-label={`Arrastar ${category.name} para mudar a ordem`}
                className="flex size-9 shrink-0 cursor-grab touch-none items-center justify-center rounded-lg text-muted-foreground/60 transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none active:cursor-grabbing"
            >
                <GripVertical className="size-4.5" />
            </button>

            <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted text-xs font-bold text-muted-foreground tabular">{position}</span>

            <button
                type="button"
                onClick={() => onEdit(category)}
                className="min-w-0 flex-1 rounded-lg text-left outline-none focus-visible:ring-3 focus-visible:ring-ring"
            >
                <span className="block truncate text-sm font-semibold text-foreground">{category.name}</span>
                <span className="mt-0.5 block text-xs text-muted-foreground">
                    {empty ? 'Nenhum produto ainda' : `${category.products_count} ${category.products_count === 1 ? 'produto' : 'produtos'}`}
                </span>
                {schedule && (
                    <span className="mt-0.5 flex min-w-0 items-center gap-1 text-xs text-info-text">
                        <Clock className="size-3 shrink-0" />
                        <span className="truncate">{schedule}</span>
                    </span>
                )}
            </button>

            {empty ? (
                <Badge variant="warning" className="hidden sm:inline-flex">
                    Vazia
                </Badge>
            ) : (
                <Badge variant="secondary" className="hidden tabular sm:inline-flex">
                    <Package /> {category.products_count}
                </Badge>
            )}

            <Button type="button" variant="ghost" size="sm" onClick={() => onEdit(category)} className="hidden sm:inline-flex">
                <Pencil />
                Editar
            </Button>

            <DropdownMenu>
                <DropdownMenuTrigger render={<Button type="button" variant="ghost" size="icon-sm" aria-label={`Ações de ${category.name}`} />}>
                    <MoreHorizontal />
                </DropdownMenuTrigger>
                <DropdownMenuContent>
                    <DropdownMenuItem onClick={() => onEdit(category)}>
                        <Pencil /> Editar nome e horário
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem variant="destructive" onClick={() => onDelete(category)}>
                        <Trash2 /> Excluir categoria
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}

export default function CategoryIndex() {
    const { categories: initialCategories } = usePage<Props>().props;
    const [categories, setCategories] = useState(initialCategories);

    useEffect(() => {
        setCategories(initialCategories);
    }, [initialCategories]);

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editingCategory, setEditingCategory] = useState<Category | null>(null);
    const [name, setName] = useState('');
    const [nameError, setNameError] = useState<string | null>(null);
    const [windows, setWindows] = useState<AvailabilityWindow[] | null>(null);
    const [windowsError, setWindowsError] = useState<string | null>(null);
    const [dialogKey, setDialogKey] = useState(0);
    const [processing, setProcessing] = useState(false);

    const sensors = useSensors(
        useSensor(PointerSensor, { activationConstraint: { distance: 8 } }),
        useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
    );

    function handleDragEnd(event: DragEndEvent) {
        const { active, over } = event;
        if (!over || active.id === over.id) return;

        const oldIndex = categories.findIndex((c) => c.id === active.id);
        const newIndex = categories.findIndex((c) => c.id === over.id);
        const reordered = arrayMove(categories, oldIndex, newIndex);
        const previous = categories;
        setCategories(reordered);

        // O endpoint espera order[] com id e sort_order, e responde JSON puro.
        // Enviar por router.patch faria o Inertia tratar a resposta como página
        // e abrir o modal de erro, então vai por fetch, como o toggle de produto.
        fetch('/dashboard/categories/reorder', {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content ?? '',
            },
            body: JSON.stringify({
                order: reordered.map((c, i) => ({ id: c.id, sort_order: i + 1 })),
            }),
        })
            .then((res) => {
                if (!res.ok) throw new Error(String(res.status));
                toast.success('Ordem atualizada.');
            })
            .catch(() => {
                setCategories(previous);
                toast.error('Não foi possível salvar a nova ordem.');
            });
    }

    function openCreate() {
        setEditingCategory(null);
        setName('');
        setNameError(null);
        setWindows(null);
        setWindowsError(null);
        setDialogKey((k) => k + 1);
        setDialogOpen(true);
    }

    function openEdit(category: Category) {
        setEditingCategory(category);
        setName(category.name);
        setNameError(null);
        setWindows(category.availability_windows && category.availability_windows.length > 0 ? category.availability_windows : null);
        setWindowsError(null);
        setDialogKey((k) => k + 1);
        setDialogOpen(true);
    }

    function handleSubmit() {
        setProcessing(true);
        setNameError(null);
        setWindowsError(null);
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setDialogOpen(false);
                setProcessing(false);
            },
            onError: (errors: Record<string, string>) => {
                setProcessing(false);
                const windowsMessage = Object.entries(errors).find(([k]) => k.startsWith('availability_windows'))?.[1] ?? null;
                setWindowsError(windowsMessage);
                if (errors.name || !windowsMessage) {
                    setNameError(errors.name ?? Object.values(errors)[0] ?? 'Não foi possível salvar. Tente de novo.');
                }
            },
        };
        // Horários vão como lista (null = sempre); o servidor limpa e valida.
        const payload = {
            name,
            availability_windows: windows && windows.length > 0 ? windows.map((w) => ({ days: w.days, start: w.start, end: w.end })) : null,
        };
        if (editingCategory) {
            router.patch(`/dashboard/categories/${editingCategory.id}`, payload, options);
        } else {
            router.post('/dashboard/categories', payload, options);
        }
    }

    function handleDelete(category: Category) {
        // O servidor não exclui categoria com produtos; avisa antes em vez de falhar calado.
        if (category.products_count > 0) {
            toast.warning(
                `"${category.name}" tem ${category.products_count} ${category.products_count === 1 ? 'produto' : 'produtos'}. Mova ou exclua os produtos antes de excluir a categoria.`,
            );
            return;
        }
        toast.confirm(`Excluir a categoria "${category.name}"?`, () => {
            router.delete(`/dashboard/categories/${category.id}`, {
                preserveScroll: true,
                onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Não foi possível excluir a categoria.'),
            });
        });
    }

    const totalProducts = categories.reduce((sum, c) => sum + c.products_count, 0);
    const emptyCount = categories.filter((c) => c.products_count === 0).length;

    return (
        <OwnerLayout title="Categorias">
            <PageHeader
                icon={Tag}
                title="Categorias"
                description="As seções do seu cardápio, como Lanches, Pizzas e Bebidas. A ordem aqui é a mesma ordem que o cliente vê."
                actions={
                    <Button variant="brand" onClick={openCreate}>
                        <Plus />
                        Nova categoria
                    </Button>
                }
            >
                {categories.length > 0 && (
                    <div className="flex flex-wrap gap-2">
                        <Badge variant="outline" className="h-7 px-3 tabular">
                            {categories.length} {categories.length === 1 ? 'categoria' : 'categorias'}
                        </Badge>
                        <Badge variant="outline" className="h-7 px-3 tabular">
                            <Package /> {totalProducts} {totalProducts === 1 ? 'produto' : 'produtos'}
                        </Badge>
                        {emptyCount > 0 && (
                            <Badge variant="warning" className="h-7 px-3 tabular">
                                {emptyCount} {emptyCount === 1 ? 'categoria vazia' : 'categorias vazias'}
                            </Badge>
                        )}
                    </div>
                )}
            </PageHeader>

            {categories.length === 0 ? (
                <div className="animate-fade-up rounded-2xl border border-border bg-card shadow-card">
                    <EmptyState
                        icon={FolderOpen}
                        title="Nenhuma categoria ainda"
                        description="Categorias organizam o cardápio em seções. Crie, por exemplo: Lanches, Pizzas, Bebidas e Sobremesas. Depois é só cadastrar os produtos em cada uma."
                        action={
                            <Button variant="brand" onClick={openCreate}>
                                <Plus />
                                Criar primeira categoria
                            </Button>
                        }
                    />
                </div>
            ) : (
                <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_300px] lg:items-start">
                    <Section
                        title="Ordem do cardápio"
                        description="Arraste pelo ícone para mudar a posição. Toque no nome para editar o nome e o horário."
                        flush
                        className="animate-fade-up stagger overflow-hidden"
                        style={{ '--i': 1 } as CSSProperties}
                    >
                        <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={handleDragEnd}>
                            <SortableContext items={categories.map((c) => c.id)} strategy={verticalListSortingStrategy}>
                                <div className="mt-1 divide-y divide-border border-t border-border">
                                    {categories.map((category, i) => (
                                        <SortableCategory key={category.id} category={category} position={i + 1} onEdit={openEdit} onDelete={handleDelete} />
                                    ))}
                                </div>
                            </SortableContext>
                        </DndContext>
                    </Section>

                    <aside className="animate-fade-up stagger space-y-4 lg:sticky lg:top-24" style={{ '--i': 2 } as CSSProperties}>
                        <div className="rounded-2xl bg-info-soft p-4 text-sm leading-relaxed text-info-text">
                            <div className="flex items-center gap-2 font-semibold">
                                <Lightbulb className="size-4" />
                                Dicas
                            </div>
                            <ul className="mt-2 list-disc space-y-1.5 pl-5 opacity-90">
                                <li>Coloque no topo as categorias que mais vendem.</li>
                                <li>Use nomes curtos: “Lanches”, “Porções”, “Bebidas”.</li>
                                <li>Para excluir uma categoria, ela precisa estar vazia.</li>
                            </ul>
                        </div>
                        {emptyCount > 0 && (
                            <div className="rounded-2xl border border-border bg-card p-4 shadow-card">
                                <p className="text-sm font-semibold text-foreground">
                                    {emptyCount === 1 ? 'Uma categoria está sem produtos' : `${emptyCount} categorias estão sem produtos`}
                                </p>
                                <p className="mt-1 text-xs leading-relaxed text-muted-foreground">Cadastre itens nela para que o cliente tenha o que pedir nessa seção.</p>
                                <Button variant="outline" size="sm" className="mt-3" render={<Link href="/dashboard/products/create" />} nativeButton={false}>
                                    <Plus />
                                    Novo produto
                                </Button>
                            </div>
                        )}
                    </aside>
                </div>
            )}

            {/* Criar / renomear */}
            <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-lg">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (name.trim() && !processing) handleSubmit();
                        }}
                        className="grid gap-5"
                    >
                        <DialogHeader>
                            <DialogTitle>{editingCategory ? 'Editar categoria' : 'Nova categoria'}</DialogTitle>
                            <DialogDescription>
                                {editingCategory
                                    ? 'As mudanças aparecem no cardápio assim que você salvar.'
                                    : 'Use um nome curto e claro. Ela entra no fim da lista e depois é só arrastar para a posição certa.'}
                            </DialogDescription>
                        </DialogHeader>
                        <Field label="Nome da categoria" htmlFor="category-name" error={nameError}>
                            <Input
                                id="category-name"
                                value={name}
                                onChange={(e) => setName(e.target.value)}
                                placeholder="Ex.: Lanches, Pizzas, Bebidas…"
                                maxLength={80}
                                autoFocus
                                aria-invalid={!!nameError || undefined}
                            />
                        </Field>
                        <Field label="Disponibilidade" hint={windows ? undefined : 'Ex.: “Café da manhã” só de manhã, “Almoço executivo” de segunda a sexta.'}>
                            <AvailabilityEditor key={dialogKey} value={windows} onChange={setWindows} error={windowsError} subject="categoria" />
                        </Field>
                        <DialogFooter>
                            <DialogClose render={<Button type="button" variant="outline" />}>Cancelar</DialogClose>
                            <Button type="submit" variant="brand" disabled={!name.trim() || processing}>
                                {processing ? 'Salvando…' : editingCategory ? 'Salvar' : 'Criar categoria'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </OwnerLayout>
    );
}
