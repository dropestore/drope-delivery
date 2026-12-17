import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Check, ChevronDown, ChevronUp, Globe, MoreHorizontal, Pencil, Pizza, Plus, Puzzle, Trash2 } from 'lucide-react';
import { toast } from '@/components/ui/toast-notification';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/panel';
import { ChoiceCards, MoneyInput, parseBrlToCents } from '@/pages/Owner/Product/form-kit';
import ExtraOptionEditor, { AVAILABILITY_LABEL, OptionThumb } from '@/components/owner/ExtraOptionEditor';
import { money } from '@/lib/format';
import { cn } from '@/lib/utils';

export interface ExtraOption {
    id: number;
    name: string;
    price: number;
    description: string | null;
    availability: 'available' | 'hidden' | 'unavailable';
    image: string | null;
    sort_order: number;
}

export type PricingMode = 'sum' | 'highest' | 'average';

export interface ExtraGroup {
    id: number;
    title: string;
    description: string | null;
    type: 'addon' | 'flavor';
    pricing_mode?: PricingMode;
    min_selections: number;
    max_selections: number;
    is_required: boolean;
    sort_order: number;
    product_id: number | null;
    category_id: number | null;
    options: ExtraOption[];
}

interface Props {
    group: ExtraGroup;
    isGlobal?: boolean;
}

export const GROUP_TYPES = [
    { value: 'addon' as const, label: 'Adicionais', description: 'Itens extras somados ao pedido. Ex.: bacon, molhos.', icon: Puzzle },
    { value: 'flavor' as const, label: 'Sabores', description: 'O cliente escolhe sabores. Ex.: pizza meio a meio.', icon: Pizza },
];

export const PRICING_MODE_LABEL: Record<PricingMode, { label: string; hint: string }> = {
    highest: { label: 'Vale o sabor mais caro', hint: 'O sabor mais caro define o preço do produto.' },
    average: { label: 'Média dos sabores', hint: 'A média dos sabores escolhidos define o preço.' },
    sum: { label: 'Somar ao preço do produto', hint: 'O valor de cada sabor é somado ao preço do produto.' },
};

/** Regra de escolha em linguagem simples. Ex.: "Escolha até 3". */
export function selectionRule(min: number, max: number): string {
    if (min > 0 && min === max) return `Escolha ${min}`;
    if (min > 0) return `Escolha de ${min} a ${max}`;
    return `Escolha até ${max}`;
}

function AvailabilityDot({ availability }: { availability: ExtraOption['availability'] }) {
    const color = { available: 'bg-success', hidden: 'bg-muted-foreground', unavailable: 'bg-danger' }[availability];
    return (
        <span className="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
            <span className={cn('size-1.5 rounded-full', color)} />
            {AVAILABILITY_LABEL[availability]}
        </span>
    );
}

/** Cartão de um grupo de adicionais/sabores com suas opções (editar, reordenar, ligar/desligar). */
export default function ExtraGroupCard({ group, isGlobal = false }: Props) {
    const [expanded, setExpanded] = useState(true);
    const [editing, setEditing] = useState(false);
    const [editTitle, setEditTitle] = useState(group.title);
    const [editDescription, setEditDescription] = useState(group.description ?? '');
    const [editType, setEditType] = useState<'addon' | 'flavor'>(group.type);
    const [editPricingMode, setEditPricingMode] = useState<PricingMode>(group.pricing_mode ?? 'sum');
    const [editMin, setEditMin] = useState(String(group.min_selections));
    const [editMax, setEditMax] = useState(String(group.max_selections));
    const [editRequired, setEditRequired] = useState(group.is_required);
    const [savingGroup, setSavingGroup] = useState(false);

    // Formulário de nova opção
    const [newOptionName, setNewOptionName] = useState('');
    const [newOptionPrice, setNewOptionPrice] = useState('');
    const [addingOption, setAddingOption] = useState(false);

    // Edição de opção
    const [editingOptionId, setEditingOptionId] = useState<number | null>(null);

    const isFlavor = group.type === 'flavor';
    const Icon = isFlavor ? Pizza : Puzzle;

    const handleUpdateGroup = () => {
        setSavingGroup(true);
        router.patch(
            `/dashboard/extra-groups/${group.id}`,
            {
                title: editTitle,
                description: editDescription.trim() || null,
                type: editType,
                pricing_mode: editType === 'flavor' ? editPricingMode : 'sum',
                min_selections: parseInt(editMin, 10) || 0,
                max_selections: parseInt(editMax, 10) || 1,
                is_required: editRequired,
            },
            {
                preserveScroll: true,
                onSuccess: () => setEditing(false),
                onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Não foi possível salvar o grupo.'),
                onFinish: () => setSavingGroup(false),
            },
        );
    };

    const handleDeleteGroup = () => {
        toast.confirm(`Excluir o grupo "${group.title}"? Todas as opções dele também serão removidas.`, () => {
            router.delete(`/dashboard/extra-groups/${group.id}`, { preserveScroll: true });
        });
    };

    const handleAddOption = () => {
        if (!newOptionName.trim()) return;
        const priceCents = parseBrlToCents(newOptionPrice);
        setAddingOption(true);
        router.post(
            `/dashboard/extra-groups/${group.id}/options`,
            {
                name: newOptionName.trim(),
                price: priceCents,
                availability: 'available',
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setNewOptionName('');
                    setNewOptionPrice('');
                },
                onError: (errors) => {
                    const first = Object.values(errors)[0];
                    if (first) toast.error(first);
                },
                onFinish: () => setAddingOption(false),
            },
        );
    };

    const handleDeleteOption = (optId: number, optName: string) => {
        toast.confirm(`Excluir a opção "${optName}"?`, () => {
            router.delete(`/dashboard/extra-options/${optId}`, { preserveScroll: true });
        });
    };

    const handleReorderOption = (fromIdx: number, direction: 'up' | 'down') => {
        const toIdx = direction === 'up' ? fromIdx - 1 : fromIdx + 1;
        if (toIdx < 0 || toIdx >= group.options.length) return;
        const reordered = [...group.options];
        [reordered[fromIdx], reordered[toIdx]] = [reordered[toIdx], reordered[fromIdx]];
        router.patch(
            '/dashboard/extra-options/reorder',
            {
                order: reordered.map((o, i) => ({ id: o.id, sort_order: i })),
            },
            { preserveScroll: true },
        );
    };

    const startEditing = () => {
        setEditTitle(group.title);
        setEditDescription(group.description ?? '');
        setEditType(group.type);
        setEditPricingMode(group.pricing_mode ?? 'sum');
        setEditMin(String(group.min_selections));
        setEditMax(String(group.max_selections));
        setEditRequired(group.is_required);
        setEditing(true);
        setExpanded(true);
    };

    const optionCount = group.options.length;

    return (
        <div className={cn('overflow-hidden rounded-2xl border bg-card transition-shadow', isGlobal ? 'border-dashed border-border bg-subtle' : 'border-border shadow-card')}>
            {/* Cabeçalho do grupo */}
            <div className="flex items-start gap-3 p-4">
                <span
                    className={cn(
                        'flex size-9 shrink-0 items-center justify-center rounded-xl',
                        isFlavor ? 'bg-violet-soft text-violet-text' : 'bg-brand-soft text-brand-text',
                    )}
                >
                    <Icon className="size-4" />
                </span>

                <button
                    type="button"
                    onClick={() => setExpanded(!expanded)}
                    aria-expanded={expanded}
                    className="min-w-0 flex-1 rounded-lg text-left outline-none focus-visible:ring-3 focus-visible:ring-ring"
                >
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <h4 className="text-sm font-semibold text-foreground">{group.title}</h4>
                        <Badge variant={isFlavor ? 'violet' : 'secondary'} className="h-5 px-2 text-[10px]">
                            {isFlavor ? 'Sabores' : 'Adicionais'}
                        </Badge>
                        <Badge variant={group.is_required ? 'warning' : 'outline'} className="h-5 px-2 text-[10px]">
                            {group.is_required ? 'Obrigatório' : 'Opcional'}
                        </Badge>
                        {isGlobal && (
                            <Badge variant="info" className="h-5 px-2 text-[10px]">
                                <Globe /> Compartilhado
                            </Badge>
                        )}
                    </div>
                    <p className="mt-1 text-xs text-muted-foreground">
                        {selectionRule(group.min_selections, group.max_selections)} · {optionCount} {optionCount === 1 ? 'opção' : 'opções'}
                        {group.description ? ` · ${group.description}` : ''}
                    </p>
                </button>

                <div className="flex shrink-0 items-center gap-0.5">
                    {!isGlobal && (
                        <DropdownMenu>
                            <DropdownMenuTrigger render={<Button type="button" variant="ghost" size="icon-sm" aria-label={`Ações do grupo ${group.title}`} />}>
                                <MoreHorizontal />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent>
                                <DropdownMenuItem onClick={startEditing}>
                                    <Pencil /> Editar grupo
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem variant="destructive" onClick={handleDeleteGroup}>
                                    <Trash2 /> Excluir grupo
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        onClick={() => setExpanded(!expanded)}
                        aria-label={expanded ? 'Recolher opções' : 'Mostrar opções'}
                    >
                        <ChevronDown className={cn('transition-transform duration-300', expanded && 'rotate-180')} />
                    </Button>
                </div>
            </div>

            {/* Edição do grupo */}
            {editing && !isGlobal && (
                <div className="animate-fade-in space-y-4 border-t border-border bg-subtle p-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Nome do grupo" htmlFor={`group-title-${group.id}`}>
                            <Input id={`group-title-${group.id}`} value={editTitle} onChange={(e) => setEditTitle(e.target.value)} maxLength={80} />
                        </Field>
                        <Field label="Descrição" htmlFor={`group-desc-${group.id}`} optional hint="Aparece para o cliente ao escolher o produto.">
                            <Input
                                id={`group-desc-${group.id}`}
                                value={editDescription}
                                onChange={(e) => setEditDescription(e.target.value)}
                                placeholder="Ex.: Escolha sua bebida"
                                maxLength={300}
                            />
                        </Field>
                    </div>

                    <Field label="Tipo do grupo">
                        <ChoiceCards
                            label="Tipo do grupo"
                            size="sm"
                            value={editType}
                            onChange={(t) => {
                                setEditType(t);
                                // Virou sabores: o padrão é cobrar pelo sabor mais caro (pizza meio a meio).
                                if (t === 'flavor' && group.type !== 'flavor') setEditPricingMode('highest');
                            }}
                            options={GROUP_TYPES}
                        />
                    </Field>

                    {editType === 'flavor' && (
                        <Field label="Como cobrar os sabores" hint={PRICING_MODE_LABEL[editPricingMode].hint}>
                            <Select
                                items={(['highest', 'average', 'sum'] as const).map((m) => ({ value: m, label: PRICING_MODE_LABEL[m].label }))}
                                value={editPricingMode}
                                onValueChange={(v) => v && setEditPricingMode(v as PricingMode)}
                            >
                                <SelectTrigger className="w-full sm:w-80" aria-label="Como cobrar os sabores">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {(['highest', 'average', 'sum'] as const).map((m) => (
                                        <SelectItem key={m} value={m}>
                                            {PRICING_MODE_LABEL[m].label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    )}

                    <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
                        <Field label="Mínimo de escolhas" htmlFor={`group-min-${group.id}`} hint="0 = pode pular">
                            <Input id={`group-min-${group.id}`} type="number" min={0} value={editMin} onChange={(e) => setEditMin(e.target.value)} className="tabular" />
                        </Field>
                        <Field label="Máximo de escolhas" htmlFor={`group-max-${group.id}`}>
                            <Input id={`group-max-${group.id}`} type="number" min={1} value={editMax} onChange={(e) => setEditMax(e.target.value)} className="tabular" />
                        </Field>
                        <div className="col-span-2 flex items-center gap-3 rounded-xl border border-border bg-card px-3.5 py-2.5 sm:col-span-1 sm:self-start sm:mt-[1.375rem]">
                            <Switch id={`group-req-${group.id}`} checked={editRequired} onCheckedChange={(v) => setEditRequired(v)} size="sm" />
                            <Label htmlFor={`group-req-${group.id}`} className="cursor-pointer font-medium">
                                Obrigatório
                            </Label>
                        </div>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <Button type="button" size="sm" onClick={handleUpdateGroup} disabled={savingGroup || !editTitle.trim()}>
                            <Check /> {savingGroup ? 'Salvando…' : 'Salvar grupo'}
                        </Button>
                        <Button type="button" variant="ghost" size="sm" onClick={() => setEditing(false)}>
                            Cancelar
                        </Button>
                    </div>
                </div>
            )}

            {/* Opções */}
            {expanded && (
                <div className="border-t border-border">
                    {optionCount === 0 && (
                        <p className="px-4 py-4 text-sm text-muted-foreground">
                            {isGlobal ? 'Este grupo ainda não tem opções.' : 'Nenhuma opção ainda. Adicione a primeira logo abaixo.'}
                        </p>
                    )}

                    {optionCount > 0 && (
                        <ul className="divide-y divide-border">
                            {group.options.map((opt, optIdx) => {
                                const available = opt.availability === 'available';
                                return (
                                    <li key={opt.id} className="px-4 py-2.5">
                                        {editingOptionId === opt.id ? (
                                            /* Edição da opção */
                                            <ExtraOptionEditor option={opt} isFlavor={isFlavor} onDone={() => setEditingOptionId(null)} />
                                        ) : (
                                            /* Linha da opção */
                                            <div className="flex items-center gap-2 sm:gap-3">
                                                {!isGlobal && (
                                                    <div className="flex shrink-0 flex-col">
                                                        <button
                                                            type="button"
                                                            onClick={() => handleReorderOption(optIdx, 'up')}
                                                            disabled={optIdx === 0}
                                                            aria-label={`Subir ${opt.name}`}
                                                            className="rounded p-0.5 text-muted-foreground/70 transition-colors hover:bg-muted hover:text-foreground disabled:pointer-events-none disabled:opacity-25"
                                                        >
                                                            <ChevronUp className="size-3.5" />
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => handleReorderOption(optIdx, 'down')}
                                                            disabled={optIdx === optionCount - 1}
                                                            aria-label={`Descer ${opt.name}`}
                                                            className="rounded p-0.5 text-muted-foreground/70 transition-colors hover:bg-muted hover:text-foreground disabled:pointer-events-none disabled:opacity-25"
                                                        >
                                                            <ChevronDown className="size-3.5" />
                                                        </button>
                                                    </div>
                                                )}

                                                <OptionThumb src={opt.image} className={cn(!available && 'opacity-60 grayscale')} />
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex items-center gap-2">
                                                        <span
                                                            className={cn(
                                                                'truncate text-sm font-medium',
                                                                available ? 'text-foreground' : 'text-muted-foreground line-through decoration-muted-foreground/50',
                                                            )}
                                                        >
                                                            {opt.name}
                                                        </span>
                                                        {opt.availability === 'hidden' && (
                                                            <Badge variant="secondary" className="h-5 px-2 text-[10px]">
                                                                Oculto
                                                            </Badge>
                                                        )}
                                                    </div>
                                                    {opt.description && <p className="mt-0.5 truncate text-xs text-muted-foreground">{opt.description}</p>}
                                                </div>

                                                <span className={cn('shrink-0 text-sm font-semibold tabular', opt.price > 0 ? 'text-foreground' : 'text-muted-foreground')}>
                                                    {opt.price > 0 ? money(opt.price) : 'Sem custo'}
                                                </span>

                                                {isGlobal ? (
                                                    <AvailabilityDot availability={opt.availability} />
                                                ) : (
                                                    <>
                                                        <Switch
                                                            size="sm"
                                                            checked={available}
                                                            onCheckedChange={() => {
                                                                router.patch(`/dashboard/extra-options/${opt.id}/toggle-availability`, {}, { preserveScroll: true });
                                                            }}
                                                            aria-label={available ? `Desativar ${opt.name}` : `Ativar ${opt.name}`}
                                                        />
                                                        <DropdownMenu>
                                                            <DropdownMenuTrigger
                                                                render={<Button type="button" variant="ghost" size="icon-xs" aria-label={`Ações da opção ${opt.name}`} />}
                                                            >
                                                                <MoreHorizontal />
                                                            </DropdownMenuTrigger>
                                                            <DropdownMenuContent>
                                                                <DropdownMenuItem onClick={() => setEditingOptionId(opt.id)}>
                                                                    <Pencil /> Editar opção
                                                                </DropdownMenuItem>
                                                                <DropdownMenuItem variant="destructive" onClick={() => handleDeleteOption(opt.id, opt.name)}>
                                                                    <Trash2 /> Excluir opção
                                                                </DropdownMenuItem>
                                                            </DropdownMenuContent>
                                                        </DropdownMenu>
                                                    </>
                                                )}
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}

                    {/* Nova opção (só nos grupos deste produto) */}
                    {!isGlobal && (
                        <div className="flex flex-col gap-2 border-t border-border bg-subtle px-4 py-3 sm:flex-row sm:items-center">
                            <Input
                                value={newOptionName}
                                onChange={(e) => setNewOptionName(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        handleAddOption();
                                    }
                                }}
                                placeholder={isFlavor ? 'Nome do sabor. Ex.: Calabresa' : 'Nome da opção. Ex.: Bacon extra'}
                                aria-label={isFlavor ? 'Nome do novo sabor' : 'Nome da nova opção'}
                                maxLength={80}
                                className="h-9 flex-1"
                            />
                            <div className="flex gap-2">
                                <MoneyInput
                                    value={newOptionPrice}
                                    onChange={setNewOptionPrice}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            handleAddOption();
                                        }
                                    }}
                                    aria-label="Preço"
                                    className="flex-1 sm:w-32 sm:flex-none [&_input]:h-9"
                                />
                                <Button type="button" size="sm" className="h-9" disabled={addingOption || !newOptionName.trim()} onClick={handleAddOption}>
                                    <Plus />
                                    Adicionar
                                </Button>
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
