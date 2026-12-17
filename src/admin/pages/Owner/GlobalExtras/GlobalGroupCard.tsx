/** Cartão (sanfona) de um grupo de adicionais compartilhado. */
import { useState } from 'react';
import { ChevronDown, ChevronUp, Globe, MoreHorizontal, Pencil, Pizza, Plus, Puzzle, Trash2, X } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { selectionRule } from '@/components/owner/ExtraGroupCard';
import ExtraOptionEditor, { OptionThumb } from '@/components/owner/ExtraOptionEditor';
import { MoneyInput } from '@/pages/Owner/Product/form-kit';
import { money } from '@/lib/format';
import { cn } from '@/lib/utils';

export interface GlobalExtraOption {
    id: number;
    name: string;
    price: number;
    description?: string | null;
    image?: string | null;
    availability: string;
    sort_order: number;
}
export interface CategoryRef {
    id: number;
    name: string;
}
export interface ProductRef {
    id: number;
    name: string;
    category_id: number;
}
export interface GlobalExtraGroup {
    id: number;
    title: string;
    description: string | null;
    type: 'addon' | 'flavor';
    pricing_mode: string;
    min_selections: number;
    max_selections: number;
    is_required: boolean;
    sort_order: number;
    options: GlobalExtraOption[];
    categories: CategoryRef[];
    excluded_products: ProductRef[];
}

interface Props {
    group: GlobalExtraGroup;
    index: number;
    total: number;
    open: boolean;
    onToggleOpen: () => void;
    onMove: (direction: 'up' | 'down') => void;
    onEdit: () => void;
    onDelete: () => void;
    onAddOption: (name: string, price: string) => void;
    onDeleteOption: (option: GlobalExtraOption) => void;
    onToggleAvailability: (optionId: number) => void;
    onMoveOption: (fromIdx: number, direction: 'up' | 'down') => void;
}

function MoveButtons({
    label,
    canUp,
    canDown,
    onMove,
}: {
    label: string;
    canUp: boolean;
    canDown: boolean;
    onMove: (direction: 'up' | 'down') => void;
}) {
    const cls =
        'rounded p-0.5 text-muted-foreground/70 transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none disabled:pointer-events-none disabled:opacity-25';
    return (
        <div className="flex shrink-0 flex-col">
            <button type="button" onClick={() => onMove('up')} disabled={!canUp} aria-label={`Subir ${label}`} className={cls}>
                <ChevronUp className="size-3.5" />
            </button>
            <button type="button" onClick={() => onMove('down')} disabled={!canDown} aria-label={`Descer ${label}`} className={cls}>
                <ChevronDown className="size-3.5" />
            </button>
        </div>
    );
}

export default function GlobalGroupCard({
    group: g,
    index,
    total,
    open,
    onToggleOpen,
    onMove,
    onEdit,
    onDelete,
    onAddOption,
    onDeleteOption,
    onToggleAvailability,
    onMoveOption,
}: Props) {
    const [editingOptionId, setEditingOptionId] = useState<number | null>(null);
    const isFlavor = g.type === 'flavor';
    const Icon = isFlavor ? Pizza : Puzzle;
    const scope =
        g.categories.length === 0
            ? 'Vale para todas as categorias'
            : `Vale para: ${g.categories.map((c) => c.name).join(', ')}`;

    return (
        <div className={cn('overflow-hidden rounded-2xl border bg-card shadow-card transition-[border-color,box-shadow]', open ? 'border-foreground/15 shadow-elevated' : 'border-border')}>
            {/* Cabeçalho */}
            <div className="flex items-start gap-2 p-3 sm:gap-3 sm:p-4">
                <MoveButtons label={g.title} canUp={index > 0} canDown={index < total - 1} onMove={onMove} />

                <span
                    className={cn(
                        'mt-0.5 hidden size-10 shrink-0 items-center justify-center rounded-xl sm:flex',
                        isFlavor ? 'bg-violet-soft text-violet-text' : 'bg-brand-soft text-brand-text',
                    )}
                >
                    <Icon className="size-4.5" />
                </span>

                <button
                    type="button"
                    onClick={onToggleOpen}
                    aria-expanded={open}
                    className="min-w-0 flex-1 rounded-lg text-left outline-none focus-visible:ring-3 focus-visible:ring-ring"
                >
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span className="text-sm font-semibold text-foreground">{g.title}</span>
                        <Badge variant={isFlavor ? 'violet' : 'brand'} className="h-5 px-2 text-[10px]">
                            {isFlavor ? 'Sabores' : 'Adicionais'}
                        </Badge>
                        <Badge variant={g.is_required ? 'warning' : 'outline'} className="h-5 px-2 text-[10px]">
                            {g.is_required ? 'Obrigatório' : 'Opcional'}
                        </Badge>
                    </div>
                    <p className="mt-1 text-xs text-muted-foreground">
                        {selectionRule(g.min_selections, g.max_selections)} · {g.options.length} {g.options.length === 1 ? 'opção' : 'opções'}
                    </p>
                    <p className="mt-1.5 flex items-start gap-1.5 text-xs text-muted-foreground">
                        <Globe className="mt-0.5 size-3 shrink-0" />
                        <span className="line-clamp-2">
                            {scope}
                            {g.excluded_products.length > 0 && (
                                <span className="font-medium text-danger-text">
                                    {' '}
                                    · {g.excluded_products.length} {g.excluded_products.length === 1 ? 'produto fora' : 'produtos fora'}
                                </span>
                            )}
                        </span>
                    </p>
                </button>

                <div className="flex shrink-0 items-center gap-0.5">
                    <Button type="button" variant="outline" size="sm" onClick={onEdit} className="hidden sm:inline-flex">
                        <Pencil />
                        Editar
                    </Button>
                    <DropdownMenu>
                        <DropdownMenuTrigger render={<Button type="button" variant="ghost" size="icon-sm" aria-label={`Ações do grupo ${g.title}`} />}>
                            <MoreHorizontal />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent>
                            <DropdownMenuItem onClick={onEdit}>
                                <Pencil /> Editar grupo
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem variant="destructive" onClick={onDelete}>
                                <Trash2 /> Excluir grupo
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <Button type="button" variant="ghost" size="icon-sm" onClick={onToggleOpen} aria-label={open ? 'Recolher opções' : 'Mostrar opções'}>
                        <ChevronDown className={cn('transition-transform duration-300', open && 'rotate-180')} />
                    </Button>
                </div>
            </div>

            {/* Opções */}
            {open && (
                <div className="animate-fade-in border-t border-border">
                    {g.description && <p className="border-b border-border bg-subtle px-4 py-2.5 text-xs text-muted-foreground">“{g.description}”</p>}

                    {g.options.length === 0 ? (
                        <p className="px-4 py-4 text-sm text-muted-foreground">Nenhuma opção ainda. Adicione a primeira logo abaixo, por exemplo, “Cheddar” por R$ 3,00.</p>
                    ) : (
                        <ul className="divide-y divide-border">
                            {g.options.map((o, idx) => {
                                const available = o.availability === 'available';
                                if (editingOptionId === o.id) {
                                    return (
                                        <li key={o.id} className="px-3 py-2.5 sm:px-4">
                                            <ExtraOptionEditor option={o} isFlavor={isFlavor} onDone={() => setEditingOptionId(null)} />
                                        </li>
                                    );
                                }
                                return (
                                    <li key={o.id} className={cn('flex items-center gap-2 px-3 py-2.5 sm:gap-3 sm:px-4', !available && 'bg-subtle')}>
                                        <MoveButtons label={o.name} canUp={idx > 0} canDown={idx < g.options.length - 1} onMove={(d) => onMoveOption(idx, d)} />
                                        <OptionThumb src={o.image} className={cn(!available && 'opacity-60 grayscale')} />
                                        <div className="min-w-0 flex-1">
                                            <span
                                                className={cn(
                                                    'block truncate text-sm font-medium',
                                                    available ? 'text-foreground' : 'text-muted-foreground line-through decoration-muted-foreground/50',
                                                )}
                                            >
                                                {o.name}
                                            </span>
                                            {o.description && <span className="block truncate text-xs text-muted-foreground">{o.description}</span>}
                                            {o.availability === 'unavailable' && <span className="text-[11px] font-semibold text-danger-text">Indisponível</span>}
                                            {o.availability === 'hidden' && <span className="text-[11px] font-semibold text-muted-foreground">Oculto no cardápio</span>}
                                        </div>
                                        <span className={cn('shrink-0 text-sm font-semibold tabular', o.price > 0 ? 'text-foreground' : 'text-muted-foreground')}>
                                            {o.price > 0 ? money(o.price) : 'Sem custo'}
                                        </span>
                                        <Switch
                                            size="sm"
                                            checked={available}
                                            onCheckedChange={() => onToggleAvailability(o.id)}
                                            aria-label={available ? `Desativar ${o.name}` : `Ativar ${o.name}`}
                                        />
                                        <Button type="button" variant="ghost" size="icon-xs" onClick={() => setEditingOptionId(o.id)} aria-label={`Editar ${o.name}`}>
                                            <Pencil />
                                        </Button>
                                        <Button type="button" variant="ghost" size="icon-xs" onClick={() => onDeleteOption(o)} aria-label={`Excluir ${o.name}`}>
                                            <X />
                                        </Button>
                                    </li>
                                );
                            })}
                        </ul>
                    )}

                    <InlineAddOption onAdd={onAddOption} isFlavor={isFlavor} />
                </div>
            )}
        </div>
    );
}

function InlineAddOption({ onAdd, isFlavor }: { onAdd: (name: string, price: string) => void; isFlavor: boolean }) {
    const [name, setName] = useState('');
    const [price, setPrice] = useState('');

    const submit = () => {
        if (!name.trim()) return;
        onAdd(name, price);
        setName('');
        setPrice('');
    };

    const onKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            submit();
        }
    };

    return (
        <div className="flex flex-col gap-2 border-t border-border bg-subtle px-3 py-3 sm:flex-row sm:items-center sm:px-4">
            <Input
                value={name}
                onChange={(e) => setName(e.target.value)}
                onKeyDown={onKeyDown}
                placeholder={isFlavor ? 'Novo sabor. Ex.: Calabresa' : 'Nova opção. Ex.: Cheddar'}
                aria-label="Nome da nova opção"
                maxLength={80}
                className="h-9 flex-1"
            />
            <div className="flex gap-2">
                <MoneyInput value={price} onChange={setPrice} onKeyDown={onKeyDown} aria-label="Preço da nova opção" className="flex-1 sm:w-32 sm:flex-none [&_input]:h-9" />
                <Button type="button" size="sm" className="h-9" disabled={!name.trim()} onClick={submit}>
                    <Plus />
                    Adicionar
                </Button>
            </div>
        </div>
    );
}
