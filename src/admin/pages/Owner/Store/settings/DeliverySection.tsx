import { useState } from 'react';
import {
    Bike,
    CircleCheck,
    Clock,
    Gift,
    ListPlus,
    Loader2,
    Mailbox,
    MapPinned,
    Plus,
    Route,
    Trash2,
    TriangleAlert,
    Truck,
    Wallet,
} from 'lucide-react';
import { EmptyState, Field, LockedFeature, Section } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { toast } from '@/components/ui/toast-notification';
import { cn } from '@/lib/utils';
import { useSettings } from './context';
import { money, type DeliveryZone } from './types';
import { Callout, CentsInput, ChoiceCard, maskCep, NumberInput, SectionIntro } from './ui';
import { bairroKey, isZoneMode, type DeliveryZonesApi } from './useDeliveryZones';

const MODE_INFO: Record<string, { label: string; description: string; icon: typeof Truck }> = {
    fixed: { label: 'Taxa fixa', description: 'O mesmo valor para qualquer endereço.', icon: Wallet },
    bairro: { label: 'Por bairro', description: 'Você define uma taxa para cada bairro atendido.', icon: MapPinned },
    cep: { label: 'Por faixa de CEP', description: 'Uma taxa para cada faixa de CEP atendida.', icon: Mailbox },
    distance: { label: 'Por distância (km)', description: 'A taxa muda conforme a distância até o cliente.', icon: Route },
};

/** Rótulo visível só no celular (no computador há o cabeçalho das colunas). */
function CellLabel({ htmlFor, children }: { htmlFor: string; children: string }) {
    return (
        <Label htmlFor={htmlFor} className="mb-1.5 text-xs text-muted-foreground sm:sr-only">
            {children}
        </Label>
    );
}

function CellError({ message }: { message?: string }) {
    if (!message) return null;
    return <p className="mt-1 text-xs font-medium text-danger-text">{message}</p>;
}

function ZoneRow({ zone, api, duplicate }: { zone: DeliveryZone; api: DeliveryZonesApi; duplicate: boolean }) {
    const key = zone._key as string;
    const id = (field: string) => `zone-${key}-${field}`;
    const errors = zone._errors ?? {};
    const shown = new Set(['bairro', 'name', 'cep_min', 'cep_max', 'fee']);
    const otherErrors = Object.entries(errors).filter(([k]) => !shown.has(k));

    function confirmRemove() {
        if (!zone.id) {
            void api.remove(key);
            return;
        }
        const what = zone.mode === 'bairro' ? `o bairro “${zone.bairro || zone.name}”` : 'esta faixa de CEP';
        toast.confirm(`Excluir ${what}? A entrega deixa de valer para ele na hora.`, () => void api.remove(key));
    }

    const fee = (
        <div className="min-w-0">
            <CellLabel htmlFor={id('fee')}>Taxa de entrega</CellLabel>
            <CentsInput id={id('fee')} prefix="R$" value={zone.fee} onChange={(v) => api.update(key, { fee: v })} invalid={!!errors.fee} />
            <CellError message={errors.fee} />
        </div>
    );

    const actions = (
        <div className="flex shrink-0 items-center gap-1 self-end sm:self-start sm:pt-1">
            <label
                className="flex h-8 cursor-pointer items-center gap-2 rounded-lg px-1.5 text-xs font-semibold text-muted-foreground"
                title="Atender esta área"
            >
                <Switch
                    size="sm"
                    checked={zone.is_active}
                    onCheckedChange={(v) => api.update(key, { is_active: v })}
                    aria-label="Atender esta área"
                />
                <span className="sm:sr-only">{zone.is_active ? 'Atende' : 'Pausada'}</span>
            </label>
            <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                onClick={confirmRemove}
                disabled={zone._deleting}
                aria-label="Excluir"
                className="hover:bg-danger-soft hover:text-danger-text"
            >
                {zone._deleting ? <Loader2 className="animate-spin" /> : <Trash2 />}
            </Button>
        </div>
    );

    const hasError = Object.keys(errors).length > 0;

    return (
        <li
            className={cn(
                'rounded-2xl border p-3 transition-colors duration-200 animate-fade-in',
                hasError ? 'border-danger/60 bg-danger-soft/40' : zone._dirty ? 'border-brand/35 bg-brand-soft/30' : 'border-border bg-card',
                !zone.is_active && !hasError && 'opacity-70',
            )}
        >
            {zone.mode === 'bairro' ? (
                <div className="grid grid-cols-[minmax(0,1fr)_auto] gap-2 sm:grid-cols-[minmax(0,1fr)_10rem_auto] sm:items-start">
                    <div className="col-span-2 min-w-0 sm:col-span-1">
                        <CellLabel htmlFor={id('bairro')}>Bairro</CellLabel>
                        <Input
                            id={id('bairro')}
                            value={zone.bairro ?? ''}
                            onChange={(e) => api.update(key, { bairro: e.target.value })}
                            placeholder="Nome do bairro"
                            maxLength={100}
                            aria-invalid={!!(errors.bairro || errors.name) || undefined}
                        />
                        <CellError message={errors.bairro ?? errors.name ?? (duplicate ? 'Este bairro está repetido na lista.' : undefined)} />
                    </div>
                    {fee}
                    {actions}
                </div>
            ) : (
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_10rem_auto] sm:items-start">
                    <div className="min-w-0">
                        <CellLabel htmlFor={id('cep-min')}>CEP inicial</CellLabel>
                        <Input
                            id={id('cep-min')}
                            inputMode="numeric"
                            value={zone.cep_min ?? ''}
                            onChange={(e) => api.update(key, { cep_min: maskCep(e.target.value) })}
                            placeholder="00000-000"
                            maxLength={9}
                            className="tabular"
                            aria-invalid={!!errors.cep_min || undefined}
                        />
                        <CellError message={errors.cep_min} />
                    </div>
                    <div className="min-w-0">
                        <CellLabel htmlFor={id('cep-max')}>CEP final</CellLabel>
                        <Input
                            id={id('cep-max')}
                            inputMode="numeric"
                            value={zone.cep_max ?? ''}
                            onChange={(e) => api.update(key, { cep_max: maskCep(e.target.value) })}
                            placeholder="99999-999"
                            maxLength={9}
                            className="tabular"
                            aria-invalid={!!errors.cep_max || undefined}
                        />
                        <CellError message={errors.cep_max} />
                    </div>
                    <div className="col-span-2 flex items-end gap-2 sm:contents">
                        <div className="min-w-0 flex-1">{fee}</div>
                        {actions}
                    </div>
                </div>
            )}
            {otherErrors.length > 0 && <p className="mt-2 text-xs font-medium text-danger-text">{otherErrors.map(([, m]) => m).join(' ')}</p>}
        </li>
    );
}

function ColumnsHeader({ mode }: { mode: string }) {
    const cell = 'text-[11px] font-semibold tracking-wider text-muted-foreground uppercase';
    if (mode === 'bairro') {
        return (
            <div className="hidden grid-cols-[minmax(0,1fr)_10rem_5.25rem] gap-2 px-3 sm:grid" aria-hidden>
                <span className={cell}>Bairro</span>
                <span className={cell}>Taxa</span>
                <span className={cell}>Atende</span>
            </div>
        );
    }
    return (
        <div className="hidden grid-cols-[minmax(0,1fr)_minmax(0,1fr)_10rem_5.25rem] gap-2 px-3 sm:grid" aria-hidden>
            <span className={cell}>CEP inicial</span>
            <span className={cell}>CEP final</span>
            <span className={cell}>Taxa</span>
            <span className={cell}>Atende</span>
        </div>
    );
}

/** Colar vários bairros de uma vez (um por linha), todos com a mesma taxa. */
function BulkBairros({ api, onDone }: { api: DeliveryZonesApi; onDone: () => void }) {
    const [text, setText] = useState('');
    const [fee, setFee] = useState(0);
    const names = text
        .split(/\r?\n|;/)
        .map((s) => s.trim())
        .filter(Boolean);

    function apply() {
        const { added, skipped } = api.addMany(names, fee);
        if (added === 0) {
            toast.error(skipped > 0 ? 'Esses bairros já estão na lista.' : 'Digite pelo menos um bairro.');
            return;
        }
        toast.success(
            `${added} ${added === 1 ? 'bairro adicionado' : 'bairros adicionados'}${skipped > 0 ? ` (${skipped} já estava${skipped === 1 ? '' : 'm'} na lista)` : ''}. Salve para valer na loja.`,
        );
        setText('');
        onDone();
    }

    return (
        <div className="space-y-3 rounded-2xl border border-dashed border-input bg-subtle p-4 animate-fade-in">
            <Field label="Bairros" htmlFor="bulk-bairros" hint="Um bairro por linha. Bairros repetidos ficam de fora.">
                <Textarea
                    id="bulk-bairros"
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    placeholder={'Centro\nVila Nova\nJardim América'}
                    rows={5}
                    className="min-h-28"
                />
            </Field>
            <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                <Field label="Taxa de todos" htmlFor="bulk-fee" hint="Dá para mudar a de cada um depois." className="sm:max-w-48">
                    <CentsInput id="bulk-fee" prefix="R$" value={fee} onChange={setFee} />
                </Field>
                <div className="flex gap-2 sm:ml-auto sm:pb-6">
                    <Button type="button" variant="ghost" onClick={onDone}>
                        Cancelar
                    </Button>
                    <Button type="button" onClick={apply} disabled={names.length === 0}>
                        <Plus />
                        {names.length > 1 ? `Adicionar ${names.length} bairros` : 'Adicionar'}
                    </Button>
                </div>
            </div>
        </div>
    );
}

function ZonesEditor({ mode, api }: { mode: 'bairro' | 'cep'; api: DeliveryZonesApi }) {
    const [bulk, setBulk] = useState(false);
    const zones = api.zones.filter((z) => z.mode === mode);
    const active = zones.filter((z) => z.is_active && z.id).length;

    // Bairros repetidos na lista (o servidor recusa o segundo).
    const counts = new Map<string, number>();
    if (mode === 'bairro') for (const z of zones) counts.set(bairroKey(z.bairro), (counts.get(bairroKey(z.bairro)) ?? 0) + 1);
    const isDuplicate = (z: DeliveryZone) => mode === 'bairro' && !!bairroKey(z.bairro) && (counts.get(bairroKey(z.bairro)) ?? 0) > 1;

    const copy =
        mode === 'bairro'
            ? {
                  title: 'Bairros atendidos',
                  description: 'O cliente escolhe o bairro na finalização e vê a taxa na hora.',
                  add: 'Adicionar bairro',
                  empty: 'Nenhum bairro cadastrado',
              }
            : {
                  title: 'Faixas de CEP atendidas',
                  description: 'O cliente digita o CEP e a taxa da faixa em que ele está entra no pedido.',
                  add: 'Adicionar faixa de CEP',
                  empty: 'Nenhuma faixa de CEP cadastrada',
              };

    return (
        <Section
            title={copy.title}
            description={copy.description}
            icon={MapPinned}
            action={zones.length > 0 ? <Badge variant="secondary">{zones.length}</Badge> : undefined}
            className="animate-fade-in"
        >
            <div className="space-y-3">
                {zones.length === 0 ? (
                    <EmptyState
                        compact
                        icon={MapPinned}
                        title={copy.empty}
                        description="Sem áreas cadastradas, o cliente não consegue pedir com entrega."
                        className="rounded-2xl border border-dashed border-border"
                    />
                ) : (
                    <>
                        <ColumnsHeader mode={mode} />
                        <ul className="space-y-2">
                            {zones.map((zone) => (
                                <ZoneRow key={zone._key} zone={zone} api={api} duplicate={isDuplicate(zone)} />
                            ))}
                        </ul>
                    </>
                )}

                {bulk && mode === 'bairro' ? (
                    <BulkBairros api={api} onDone={() => setBulk(false)} />
                ) : (
                    <div className="flex flex-col gap-2 sm:flex-row">
                        <button
                            type="button"
                            onClick={() => api.add(mode)}
                            className="flex h-11 flex-1 items-center justify-center gap-2 rounded-2xl border border-dashed border-input text-sm font-semibold text-muted-foreground transition-colors outline-none hover:border-brand/50 hover:bg-brand-soft/40 hover:text-brand-text focus-visible:ring-4 focus-visible:ring-brand/20"
                        >
                            <Plus className="size-4" />
                            {copy.add}
                        </button>
                        {mode === 'bairro' && (
                            <Button type="button" variant="outline" className="h-11 rounded-2xl" onClick={() => setBulk(true)}>
                                <ListPlus />
                                Vários de uma vez
                            </Button>
                        )}
                    </div>
                )}

                {zones.length > 0 && active === 0 && !zones.some((z) => z._dirty) && (
                    <Callout tone="warning" icon={TriangleAlert}>
                        Nenhuma área está atendendo agora. Ligue pelo menos uma para o cliente conseguir pedir com entrega.
                    </Callout>
                )}

                <p className="text-xs leading-relaxed text-muted-foreground">
                    Novos e alterados são gravados com o botão <strong className="font-semibold text-foreground">Salvar alterações</strong>. Excluir
                    vale na hora.
                </p>
            </div>
        </Section>
    );
}

export function DeliverySection({
    zonesApi,
    reviewPending,
    onConfirmReview,
}: {
    zonesApi: DeliveryZonesApi;
    /** O passo "Configure a entrega" dos Primeiros passos ainda não foi conferido. */
    reviewPending: boolean;
    onConfirmReview: () => void;
}) {
    const settings = useSettings();
    const { data, baseline, setField, errors, options, goTo, busy } = settings;
    const mode = data.delivery_pricing_mode;
    const modes = options.delivery_modes.length > 0 ? options.delivery_modes : ['fixed', 'bairro', 'cep'];
    const distanceAvailable = modes.includes('distance');
    const deliveryOn = data.operation_modes.includes('delivery');
    // Modo salvo que nenhum recurso ativo calcula (ex.: "Por distância" com o PRO desligado): nenhum pedido de entrega fecha.
    const savedMode = baseline.delivery_pricing_mode;
    const savedModeMissing = deliveryOn && !modes.includes(savedMode);
    const sectionClean = mode === baseline.delivery_pricing_mode && data.delivery_fee_fixed === baseline.delivery_fee_fixed && !zonesApi.dirty;

    return (
        <div className="space-y-5">
            <SectionIntro icon={Truck} title="Entrega" description="Quanto cobrar de entrega, onde você entrega e o tempo médio até o cliente." />

            {!deliveryOn && (
                <Callout
                    tone="info"
                    icon={Bike}
                    title="A entrega está desligada"
                    action={
                        <Button type="button" size="sm" variant="outline" onClick={() => goTo('pedidos')}>
                            Ligar em Pedidos
                        </Button>
                    }
                >
                    Os clientes só podem pedir para retirar ou comer na loja. As taxas abaixo valem quando a entrega estiver ligada.
                </Callout>
            )}

            {savedModeMissing && (
                <Callout tone="danger" icon={TriangleAlert} title="Os clientes não conseguem pedir entrega">
                    A taxa de entrega está configurada como “{MODE_INFO[savedMode]?.label ?? savedMode}”, um recurso
                    {savedMode === 'distance' ? ' do PRO' : ''} que não está ativo neste site. Sem ele, a loja não calcula a taxa e nenhum pedido de
                    entrega fecha. {savedMode === 'distance' ? 'Renove a licença do PRO' : 'Ative o recurso'} ou escolha outra forma de cobrar abaixo
                    e salve.
                </Callout>
            )}

            {reviewPending && sectionClean && deliveryOn && mode === 'fixed' && (
                <Callout
                    tone="info"
                    icon={CircleCheck}
                    title="Confira a taxa de entrega"
                    action={
                        <Button type="button" size="sm" onClick={onConfirmReview} disabled={busy}>
                            {busy ? <Loader2 className="animate-spin" /> : <CircleCheck />}
                            Está tudo certo
                        </Button>
                    }
                >
                    A loja está cobrando {data.delivery_fee_fixed > 0 ? money(data.delivery_fee_fixed) : 'entrega grátis'} para qualquer endereço. Se
                    for isso mesmo, confirme para concluir este passo dos Primeiros passos.
                </Callout>
            )}

            <Section title="Como cobrar a entrega" description="Escolha a forma de calcular a taxa de entrega do cliente." icon={Truck}>
                <div className="grid gap-3 sm:grid-cols-3">
                    {modes
                        .filter((m) => m !== 'distance' || distanceAvailable)
                        .map((m) => {
                            const info = MODE_INFO[m] ?? { label: m, description: '', icon: Route };
                            return (
                                <ChoiceCard
                                    key={m}
                                    name="delivery_pricing_mode"
                                    value={m}
                                    checked={mode === m}
                                    onChange={() => setField('delivery_pricing_mode', m)}
                                    icon={info.icon}
                                    title={info.label}
                                    description={info.description}
                                />
                            );
                        })}
                </div>
                {errors.delivery_pricing_mode && <p className="mt-3 text-xs font-medium text-danger-text">{errors.delivery_pricing_mode}</p>}
                {!distanceAvailable && (
                    <LockedFeature
                        module="delivery_zones"
                        compact
                        className="mt-3"
                        title="Taxa por distância (km) e áreas no mapa"
                        description="A taxa muda conforme a distância até o cliente, com áreas desenhadas no mapa."
                    />
                )}
            </Section>

            {mode === 'fixed' && (
                <Section title="Taxa de entrega" description="Cobrada em todo pedido com entrega." icon={Wallet} className="animate-fade-in">
                    <Field label="Valor" htmlFor="delivery-fee-fixed" error={errors.delivery_fee_fixed} hint="Deixe 0,00 para entregar de graça.">
                        <CentsInput
                            id="delivery-fee-fixed"
                            prefix="R$"
                            value={data.delivery_fee_fixed}
                            onChange={(v) => setField('delivery_fee_fixed', v)}
                            invalid={!!errors.delivery_fee_fixed}
                            className="max-w-48"
                        />
                    </Field>
                </Section>
            )}

            {isZoneMode(mode) && <ZonesEditor mode={mode} api={zonesApi} />}

            {mode !== 'fixed' && !isZoneMode(mode) && (
                <LockedFeature
                    module="delivery_zones"
                    slot="store.settings.delivery_zones"
                    slotProps={{ ...settings, mode }}
                    title="Taxa por distância (km) e áreas no mapa"
                    description="A taxa muda conforme a distância até o cliente, com áreas desenhadas no mapa."
                />
            )}

            <Section title="Entrega grátis" description="Um incentivo para pedidos maiores." icon={Gift}>
                <Field
                    label="Entrega grátis a partir de"
                    htmlFor="free-delivery-above"
                    error={errors.free_delivery_above}
                    hint="Pedidos com este valor ou mais não pagam a entrega. Deixe 0,00 para não ter."
                >
                    <CentsInput
                        id="free-delivery-above"
                        prefix="R$"
                        value={data.free_delivery_above}
                        onChange={(v) => setField('free_delivery_above', v)}
                        invalid={!!errors.free_delivery_above}
                        className="max-w-48"
                    />
                </Field>
            </Section>

            <Section title="Tempo médio" description="O cliente vê a previsão do pedido." icon={Clock}>
                <div className="grid gap-5 sm:grid-cols-2">
                    <Field
                        label="Entrega"
                        htmlFor="estimated-delivery"
                        error={errors.estimated_delivery_minutes}
                        hint="Em minutos, do pedido até chegar no cliente."
                    >
                        <NumberInput
                            id="estimated-delivery"
                            suffix="min"
                            min={1}
                            max={300}
                            fallback={45}
                            value={data.estimated_delivery_minutes}
                            onChange={(v) => setField('estimated_delivery_minutes', v)}
                            invalid={!!errors.estimated_delivery_minutes}
                            className="max-w-40"
                        />
                    </Field>
                    <Field
                        label="Retirada"
                        htmlFor="estimated-pickup"
                        error={errors.estimated_pickup_minutes}
                        hint="Em minutos, até o pedido ficar pronto para buscar."
                    >
                        <NumberInput
                            id="estimated-pickup"
                            suffix="min"
                            min={1}
                            max={300}
                            fallback={20}
                            value={data.estimated_pickup_minutes}
                            onChange={(v) => setField('estimated_pickup_minutes', v)}
                            invalid={!!errors.estimated_pickup_minutes}
                            className="max-w-40"
                        />
                    </Field>
                </div>
            </Section>
        </div>
    );
}
