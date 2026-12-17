import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ChevronDown, Globe, Lightbulb, Plus, Puzzle, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { EmptyState, Field, Section } from '@/components/panel';
import ExtraGroupCard, { GROUP_TYPES, PRICING_MODE_LABEL, type ExtraGroup, type PricingMode } from '@/components/owner/ExtraGroupCard';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { toast } from '@/components/ui/toast-notification';
import { ChoiceCards } from '@/pages/Owner/Product/form-kit';
import { cn } from '@/lib/utils';

interface ExtrasBuilderProps {
    productId: number;
    /** Mantido por compatibilidade; os grupos compartilhados já chegam em `globalGroups`. */
    categoryId?: number;
    groups: ExtraGroup[];
    globalGroups: ExtraGroup[];
}

/** Bloco "Adicionais e complementos" da edição de produto. */
export default function ExtrasBuilder({ productId, groups, globalGroups }: ExtrasBuilderProps) {
    const [sectionOpen, setSectionOpen] = useState(true);
    const [addFormOpen, setAddFormOpen] = useState(false);

    // Formulário de novo grupo
    const [newTitle, setNewTitle] = useState('');
    const [newDescription, setNewDescription] = useState('');
    const [newType, setNewType] = useState<'addon' | 'flavor'>('addon');
    const [newPricingMode, setNewPricingMode] = useState<PricingMode>('highest');
    const [newMin, setNewMin] = useState('0');
    const [newMax, setNewMax] = useState('1');
    const [newRequired, setNewRequired] = useState(false);
    const [submitting, setSubmitting] = useState(false);

    const handleAddGroup = () => {
        if (!newTitle.trim()) return;
        setSubmitting(true);
        router.post(
            `/dashboard/products/${productId}/extra-groups`,
            {
                title: newTitle.trim(),
                description: newDescription.trim() || null,
                type: newType,
                pricing_mode: newType === 'flavor' ? newPricingMode : 'sum',
                min_selections: parseInt(newMin, 10) || 0,
                max_selections: parseInt(newMax, 10) || 1,
                is_required: newRequired,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSubmitting(false);
                    setAddFormOpen(false);
                    setNewTitle('');
                    setNewDescription('');
                    setNewType('addon');
                    setNewPricingMode('highest');
                    setNewMin('0');
                    setNewMax('1');
                    setNewRequired(false);
                },
                onError: (errors) => {
                    setSubmitting(false);
                    const first = Object.values(errors)[0];
                    if (first) toast.error(first);
                },
            },
        );
    };

    const hasNoGroups = groups.length === 0 && globalGroups.length === 0;

    const summary =
        `${groups.length} ${groups.length === 1 ? 'grupo deste produto' : 'grupos deste produto'}` +
        (globalGroups.length > 0 ? ` · ${globalGroups.length} compartilhado${globalGroups.length !== 1 ? 's' : ''}` : '');

    return (
        <Section
            icon={Puzzle}
            title="Adicionais e complementos"
            description={`Escolhas que o cliente faz ao pedir este produto, como molhos, bordas ou sabores. ${summary}.`}
            action={
                <div className="flex items-center gap-1">
                    <Button
                        type="button"
                        size="sm"
                        variant={addFormOpen ? 'secondary' : 'default'}
                        onClick={() => {
                            setAddFormOpen(!addFormOpen);
                            setSectionOpen(true);
                        }}
                    >
                        {addFormOpen ? <X /> : <Plus />}
                        <span className="hidden sm:inline">{addFormOpen ? 'Fechar' : 'Novo grupo'}</span>
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        onClick={() => setSectionOpen(!sectionOpen)}
                        aria-label={sectionOpen ? 'Recolher adicionais' : 'Mostrar adicionais'}
                        aria-expanded={sectionOpen}
                    >
                        <ChevronDown className={cn('transition-transform duration-300', sectionOpen && 'rotate-180')} />
                    </Button>
                </div>
            }
        >
            {sectionOpen && (
                <div className="space-y-4">
                    {/* Novo grupo */}
                    {addFormOpen && (
                        <div className="animate-fade-up space-y-4 rounded-2xl border border-brand/30 bg-brand-soft/30 p-4">
                            <div>
                                <h4 className="text-sm font-semibold text-foreground">Novo grupo</h4>
                                <p className="mt-0.5 text-xs text-muted-foreground">Dê um nome claro, como “Escolha o molho” ou “Turbine seu lanche”.</p>
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label="Nome do grupo" htmlFor="new-group-title" required>
                                    <Input
                                        id="new-group-title"
                                        value={newTitle}
                                        onChange={(e) => setNewTitle(e.target.value)}
                                        placeholder="Ex.: Molhos, Sabores, Bordas…"
                                        maxLength={80}
                                        autoFocus
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter') {
                                                e.preventDefault();
                                                handleAddGroup();
                                            }
                                        }}
                                    />
                                </Field>
                                <Field label="Descrição" htmlFor="new-group-desc" optional hint="Aparece para o cliente ao escolher o produto.">
                                    <Input
                                        id="new-group-desc"
                                        value={newDescription}
                                        onChange={(e) => setNewDescription(e.target.value)}
                                        placeholder="Ex.: Escolha sua bebida"
                                        maxLength={300}
                                    />
                                </Field>
                            </div>

                            <Field label="Tipo do grupo">
                                <ChoiceCards label="Tipo do grupo" size="sm" value={newType} onChange={setNewType} options={GROUP_TYPES} />
                            </Field>

                            {newType === 'flavor' && (
                                <Field label="Como cobrar os sabores" hint={PRICING_MODE_LABEL[newPricingMode].hint}>
                                    <Select
                                        items={(['highest', 'average', 'sum'] as const).map((m) => ({ value: m, label: PRICING_MODE_LABEL[m].label }))}
                                        value={newPricingMode}
                                        onValueChange={(v) => v && setNewPricingMode(v as PricingMode)}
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
                                <Field label="Mínimo de escolhas" htmlFor="new-group-min" hint="0 = pode pular">
                                    <Input id="new-group-min" type="number" min={0} value={newMin} onChange={(e) => setNewMin(e.target.value)} className="tabular" />
                                </Field>
                                <Field label="Máximo de escolhas" htmlFor="new-group-max">
                                    <Input id="new-group-max" type="number" min={1} value={newMax} onChange={(e) => setNewMax(e.target.value)} className="tabular" />
                                </Field>
                                <div className="col-span-2 flex items-center gap-3 rounded-xl border border-border bg-card px-3.5 py-2.5 sm:col-span-1 sm:mt-[1.375rem] sm:self-start">
                                    <Switch id="new-group-required" checked={newRequired} onCheckedChange={(v) => setNewRequired(v)} size="sm" />
                                    <Label htmlFor="new-group-required" className="cursor-pointer font-medium">
                                        Obrigatório
                                    </Label>
                                </div>
                            </div>

                            <div className="flex flex-wrap gap-2">
                                <Button type="button" disabled={submitting || !newTitle.trim()} onClick={handleAddGroup}>
                                    <Plus />
                                    {submitting ? 'Criando…' : 'Criar grupo'}
                                </Button>
                                <Button type="button" variant="ghost" onClick={() => setAddFormOpen(false)}>
                                    Cancelar
                                </Button>
                            </div>
                        </div>
                    )}

                    {/* Vazio */}
                    {hasNoGroups && !addFormOpen && (
                        <EmptyState
                            compact
                            icon={Puzzle}
                            title="Nenhum adicional neste produto"
                            description="Crie grupos como “Escolha o molho” ou “Adicione bacon” para o cliente montar o pedido do jeito dele."
                            action={
                                <Button type="button" size="sm" onClick={() => setAddFormOpen(true)}>
                                    <Plus />
                                    Criar primeiro grupo
                                </Button>
                            }
                        />
                    )}

                    {/* Grupos deste produto */}
                    {groups.length > 0 && (
                        <div className="space-y-2.5">
                            <p className="px-1 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">Só deste produto</p>
                            {groups.map((group) => (
                                <ExtraGroupCard key={group.id} group={group} isGlobal={false} />
                            ))}
                        </div>
                    )}

                    {/* Grupos compartilhados */}
                    {globalGroups.length > 0 && (
                        <div className="space-y-2.5">
                            <div className="flex flex-wrap items-center gap-2 px-1">
                                <Globe className="size-3.5 text-info-text" />
                                <p className="text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">Compartilhados pela categoria</p>
                            </div>
                            <p className="px-1 text-xs text-muted-foreground">
                                Estes grupos são editados na página{' '}
                                <Link href="/dashboard/global-extras" className="font-semibold text-brand-text underline-offset-4 hover:underline">
                                    Adicionais
                                </Link>
                                .
                            </p>
                            {globalGroups.map((group) => (
                                <ExtraGroupCard key={group.id} group={group} isGlobal={true} />
                            ))}
                        </div>
                    )}

                    <div className="flex items-start gap-2.5 rounded-xl bg-info-soft p-3.5 text-xs leading-relaxed text-info-text">
                        <Lightbulb className="mt-0.5 size-4 shrink-0" />
                        <p>
                            Os grupos criados aqui valem só para este produto. Para reaproveitar o mesmo grupo em vários produtos (ex.: Molhos), use a página{' '}
                            <Link href="/dashboard/global-extras" className="font-semibold underline underline-offset-4">
                                Adicionais
                            </Link>
                            .
                        </p>
                    </div>
                </div>
            )}
        </Section>
    );
}
