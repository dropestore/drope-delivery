import { useState, type CSSProperties } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Layers, ListPlus, Plus, Puzzle, Tags } from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { PageHeader } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast-notification';
import { parseBrlToCents } from '@/pages/Owner/Product/form-kit';
import GlobalGroupCard, { type CategoryRef, type GlobalExtraGroup, type GlobalExtraOption, type ProductRef } from './GlobalGroupCard';
import GroupFormDialog, { type GlobalGroupForm } from './GroupFormDialog';

interface Props {
    groups: GlobalExtraGroup[];
    categories: CategoryRef[];
    products: ProductRef[];
}

const STEPS = [
    { icon: Puzzle, title: 'Crie o grupo', text: 'Ex.: “Molhos” ou “Bordas recheadas”.' },
    { icon: ListPlus, title: 'Adicione as opções', text: 'Cada opção com seu preço. Ex.: Cheddar + R$ 3,00.' },
    { icon: Tags, title: 'Escolha as categorias', text: 'O grupo aparece em todos os produtos delas.' },
];

export default function GlobalExtrasIndex({ groups, categories, products }: Props) {
    const [showForm, setShowForm] = useState(false);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [expandedGroupId, setExpandedGroupId] = useState<number | null>(groups[0]?.id ?? null);

    const form = useForm<GlobalGroupForm>({
        title: '',
        description: '',
        type: 'addon',
        pricing_mode: 'sum',
        min_selections: 0,
        max_selections: 1,
        is_required: false,
        category_ids: [],
        exclude_product_ids: [],
    });

    function openCreate() {
        setEditingId(null);
        form.reset();
        form.clearErrors();
        form.setData({
            title: '',
            description: '',
            type: 'addon',
            pricing_mode: 'sum',
            min_selections: 0,
            max_selections: 1,
            is_required: false,
            category_ids: [],
            exclude_product_ids: [],
        });
        setShowForm(true);
    }

    function openEdit(g: GlobalExtraGroup) {
        setEditingId(g.id);
        form.clearErrors();
        form.setData({
            title: g.title,
            description: g.description ?? '',
            type: g.type,
            pricing_mode: g.pricing_mode,
            min_selections: g.min_selections,
            max_selections: g.max_selections,
            is_required: g.is_required,
            category_ids: g.categories.map((c) => c.id),
            exclude_product_ids: g.excluded_products.map((p) => p.id),
        });
        setShowForm(true);
    }

    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();
        // O aviso de sucesso vem do servidor (flash) e já aparece como toast no painel.
        const opts = { preserveScroll: true, onSuccess: () => setShowForm(false) };
        if (editingId) {
            form.patch(`/dashboard/global-extras/${editingId}`, opts);
        } else {
            form.post('/dashboard/global-extras', opts);
        }
    }

    function handleDelete(g: GlobalExtraGroup) {
        toast.confirm(`Excluir o grupo "${g.title}"? Ele sai de todos os produtos na hora.`, () => {
            router.delete(`/dashboard/global-extras/${g.id}`, { preserveScroll: true });
        });
    }

    function handleAddOption(groupId: number, name: string, price: string) {
        router.post(
            `/dashboard/extra-groups/${groupId}/options`,
            {
                name,
                price: parseBrlToCents(price) || 0,
                availability: 'available',
            },
            { preserveScroll: true },
        );
    }

    function handleDeleteOption(option: GlobalExtraOption) {
        toast.confirm(`Excluir a opção "${option.name}"?`, () => {
            router.delete(`/dashboard/extra-options/${option.id}`, { preserveScroll: true });
        });
    }

    function handleToggleAvailability(optionId: number) {
        router.patch(`/dashboard/extra-options/${optionId}/toggle-availability`, {}, { preserveScroll: true });
    }

    function handleReorderGroups(fromIdx: number, direction: 'up' | 'down') {
        const toIdx = direction === 'up' ? fromIdx - 1 : fromIdx + 1;
        if (toIdx < 0 || toIdx >= groups.length) return;
        const reordered = [...groups];
        [reordered[fromIdx], reordered[toIdx]] = [reordered[toIdx], reordered[fromIdx]];
        router.patch(
            '/dashboard/global-extras/reorder',
            {
                order: reordered.map((g, i) => ({ id: g.id, sort_order: i })),
            },
            { preserveScroll: true },
        );
    }

    function handleReorderOptions(options: GlobalExtraOption[], fromIdx: number, direction: 'up' | 'down') {
        const toIdx = direction === 'up' ? fromIdx - 1 : fromIdx + 1;
        if (toIdx < 0 || toIdx >= options.length) return;
        const reordered = [...options];
        [reordered[fromIdx], reordered[toIdx]] = [reordered[toIdx], reordered[fromIdx]];
        router.patch(
            '/dashboard/extra-options/reorder',
            {
                order: reordered.map((o, i) => ({ id: o.id, sort_order: i })),
            },
            { preserveScroll: true },
        );
    }

    const optionCount = groups.reduce((sum, g) => sum + g.options.length, 0);

    return (
        <OwnerLayout title="Adicionais">
            <PageHeader
                icon={Layers}
                title="Adicionais"
                description="Grupos de adicionais que você pode reaproveitar em vários produtos, ex.: Molhos, Bordas, Bebidas do combo. Crie uma vez e escolha em quais categorias eles aparecem."
                actions={
                    <Button variant="brand" onClick={openCreate}>
                        <Plus />
                        Novo grupo
                    </Button>
                }
            >
                {groups.length > 0 && (
                    <div className="flex flex-wrap gap-2">
                        <Badge variant="outline" className="h-7 px-3 tabular">
                            {groups.length} {groups.length === 1 ? 'grupo' : 'grupos'}
                        </Badge>
                        <Badge variant="outline" className="h-7 px-3 tabular">
                            {optionCount} {optionCount === 1 ? 'opção' : 'opções'}
                        </Badge>
                    </div>
                )}
            </PageHeader>

            {groups.length === 0 ? (
                <div className="animate-fade-up overflow-hidden rounded-2xl border border-border bg-card shadow-card">
                    <div className="flex flex-col items-center px-6 pt-12 pb-8 text-center">
                        <div className="relative mb-4">
                            <div className="relative flex size-14 items-center justify-center rounded-2xl border border-border bg-card text-muted-foreground shadow-card">
                                <Layers className="size-6" strokeWidth={1.75} />
                            </div>
                        </div>
                        <p className="text-base font-semibold text-foreground">Nenhum grupo de adicionais ainda</p>
                        <p className="mt-2 max-w-md text-sm leading-relaxed text-muted-foreground">
                            Em vez de cadastrar os mesmos molhos em cada lanche, crie o grupo uma vez aqui e ele aparece em todos os produtos das categorias que você escolher.
                        </p>
                        <Button variant="brand" className="mt-5" onClick={openCreate}>
                            <Plus />
                            Criar primeiro grupo
                        </Button>
                    </div>
                    <ol className="grid gap-px border-t border-border bg-border sm:grid-cols-3">
                        {STEPS.map((s, i) => (
                            <li key={s.title} className="flex items-start gap-3 bg-subtle p-5">
                                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-bold text-primary-foreground">{i + 1}</span>
                                <div>
                                    <p className="text-sm font-semibold text-foreground">{s.title}</p>
                                    <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">{s.text}</p>
                                </div>
                            </li>
                        ))}
                    </ol>
                </div>
            ) : (
                <div className="space-y-3">
                    {groups.map((g, gIdx) => (
                        <div key={g.id} className="animate-fade-up stagger" style={{ '--i': Math.min(gIdx, 8) } as CSSProperties}>
                            <GlobalGroupCard
                                group={g}
                                index={gIdx}
                                total={groups.length}
                                open={expandedGroupId === g.id}
                                onToggleOpen={() => setExpandedGroupId(expandedGroupId === g.id ? null : g.id)}
                                onMove={(d) => handleReorderGroups(gIdx, d)}
                                onEdit={() => openEdit(g)}
                                onDelete={() => handleDelete(g)}
                                onAddOption={(name, price) => handleAddOption(g.id, name, price)}
                                onDeleteOption={handleDeleteOption}
                                onToggleAvailability={handleToggleAvailability}
                                onMoveOption={(fromIdx, d) => handleReorderOptions(g.options, fromIdx, d)}
                            />
                        </div>
                    ))}
                    <p className="px-1 pt-1 text-xs text-muted-foreground">
                        Use as setas para mudar a ordem em que os grupos e as opções aparecem para o cliente. Grupos feitos só para um produto ficam na tela do próprio produto.
                    </p>
                </div>
            )}

            <GroupFormDialog
                open={showForm}
                onOpenChange={setShowForm}
                editing={editingId !== null}
                form={form}
                categories={categories}
                products={products}
                onSubmit={handleSubmit}
            />
        </OwnerLayout>
    );
}
