import type { CSSProperties } from 'react';
import { GalleryHorizontal, Heart, LayoutGrid, LayoutList, Palette, UtensilsCrossed } from 'lucide-react';
import { Field, LockedFeature, Section } from '@/components/panel';
import { cn } from '@/lib/utils';
import { useSettings } from './context';
import { ProfileCoverSection } from './ProfileCoverSection';
import { ChoiceCard, ColorField, isHexColor, SectionIntro, SettingSwitch } from './ui';

// O número é a densidade da grade (como no SaaS): o computador mostra mais produtos por linha que o celular.
// As colunas de cada um aqui têm de bater com .dd-grid--N em src/storefront/styles/store.css.
const COLUMN_OPTIONS = [
    { value: 1, label: 'Lista', description: '1 no celular, 2 no computador' },
    { value: 2, label: 'Grade', description: '2 no celular, 3 no computador' },
    { value: 3, label: 'Compacto', description: '3 no celular, 4 no computador' },
    { value: 4, label: 'Mini', description: '2 no celular, 4 no computador' },
];

// ─── Ilustrações ───────────────────────────────────────────────────────────

function GridIllustration() {
    return (
        <span aria-hidden className="flex h-16 items-center justify-center gap-2 rounded-xl bg-muted/70 px-3">
            {[0, 1].map((i) => (
                <span key={i} className="flex w-12 flex-col gap-1 rounded-lg bg-card p-1 shadow-card">
                    <span className="h-6 rounded-md bg-muted-foreground/15" />
                    <span className="h-1 w-8 rounded-full bg-muted-foreground/30" />
                    <span className="h-1 w-5 rounded-full bg-brand/50" />
                </span>
            ))}
        </span>
    );
}

function CardsIllustration() {
    return (
        <span aria-hidden className="flex h-16 flex-col justify-center gap-1.5 rounded-xl bg-muted/70 px-3">
            {[0, 1].map((i) => (
                <span key={i} className="flex items-center gap-2 rounded-lg bg-card p-1 shadow-card">
                    <span className="flex flex-1 flex-col gap-1 pl-1">
                        <span className="h-1 w-12 rounded-full bg-muted-foreground/30" />
                        <span className="h-1 w-7 rounded-full bg-brand/50" />
                    </span>
                    <span className="size-4 rounded bg-muted-foreground/15" />
                </span>
            ))}
        </span>
    );
}

function ColumnsIllustration({ columns }: { columns: number }) {
    const style: CSSProperties = { gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))` };
    return (
        <span aria-hidden className="grid h-12 gap-1 rounded-xl bg-muted/70 p-2" style={style}>
            {Array.from({ length: columns * 2 }).map((_, i) => (
                <span key={i} className={cn('rounded-[5px] bg-muted-foreground/20', columns === 1 && 'h-3')} />
            ))}
        </span>
    );
}

// ─── Seção ─────────────────────────────────────────────────────────────────

export function AppearanceSection({
    logoPreview,
    coverPreview,
    coverPending,
    onCover,
}: {
    logoPreview: string | null;
    /** Foto da capa: a salva ou a escolhida agora. */
    coverPreview: string | null;
    coverPending: boolean;
    onCover: (file: File) => void;
}) {
    const settings = useSettings();
    const { data, setField, errors } = settings;
    const poweredRequired = !!settings.store.powered_by_required;

    const primary = isHexColor(data.primary_color) ? data.primary_color : undefined;
    const secondary = isHexColor(data.secondary_color) ? data.secondary_color : undefined;

    return (
        <div className="space-y-5">
            <SectionIntro icon={Palette} title="Aparência" description="Deixe a loja online com a cara da sua marca." />

            <Section title="Cores da marca" description="Usadas nos botões e destaques da sua loja online." icon={Palette}>
                <div className="grid gap-5 sm:grid-cols-2">
                    <Field label="Cor principal" htmlFor="color-primary" hint="Botões e destaques." error={errors.primary_color}>
                        <ColorField
                            id="color-primary"
                            label="a cor principal"
                            value={data.primary_color}
                            onChange={(v) => setField('primary_color', v)}
                            placeholder="#ff7e01"
                            invalid={!!errors.primary_color}
                        />
                    </Field>
                    <Field label="Cor secundária" htmlFor="color-secondary" hint="Textos e fundos de apoio." error={errors.secondary_color}>
                        <ColorField
                            id="color-secondary"
                            label="a cor secundária"
                            value={data.secondary_color}
                            onChange={(v) => setField('secondary_color', v)}
                            placeholder="#1a1a1a"
                            invalid={!!errors.secondary_color}
                        />
                    </Field>
                </div>
                {/* Prévia com as cores escolhidas pela loja (dados → style). */}
                <div className="mt-5 flex flex-wrap items-center gap-3 rounded-2xl border border-border bg-subtle p-4">
                    <span className="text-xs font-semibold text-muted-foreground">Prévia:</span>
                    <span
                        className={cn(
                            'inline-flex h-9 items-center rounded-xl px-4 text-sm font-semibold text-white shadow-card',
                            !primary && 'bg-brand',
                        )}
                        style={primary ? { backgroundColor: primary } : undefined}
                    >
                        Adicionar ao carrinho
                    </span>
                    <span
                        className={cn('inline-flex h-7 items-center rounded-full px-3 text-xs font-semibold text-white', !secondary && 'bg-primary')}
                        style={secondary ? { backgroundColor: secondary } : undefined}
                    >
                        Mais pedidos
                    </span>
                </div>
            </Section>

            <ProfileCoverSection logoPreview={logoPreview} photoPreview={coverPreview} photoPending={coverPending} onPhoto={onCover} />

            <Section title="Cardápio" description="Como os produtos aparecem para o cliente." icon={UtensilsCrossed}>
                <div className="space-y-6">
                    <fieldset className="space-y-3">
                        <legend className="mb-3 text-[0.8125rem] font-semibold text-foreground">Estilo dos produtos</legend>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <ChoiceCard
                                name="menu_display_mode"
                                value="grid"
                                checked={data.menu_display_mode === 'grid'}
                                onChange={() => setField('menu_display_mode', 'grid')}
                                icon={LayoutGrid}
                                title="Grade"
                                description="Foto em cima, nome e preço embaixo."
                                preview={<GridIllustration />}
                            />
                            <ChoiceCard
                                name="menu_display_mode"
                                value="cards"
                                checked={data.menu_display_mode === 'cards'}
                                onChange={() => setField('menu_display_mode', 'cards')}
                                icon={LayoutList}
                                title="Lista com foto ao lado"
                                description="Nome, descrição e preço à esquerda; foto à direita."
                                preview={<CardsIllustration />}
                            />
                        </div>
                        {errors.menu_display_mode && <p className="text-xs font-medium text-danger-text">{errors.menu_display_mode}</p>}
                    </fieldset>

                    {data.menu_display_mode === 'grid' ? (
                        <fieldset className="space-y-3 animate-fade-in">
                            <legend className="mb-1 text-[0.8125rem] font-semibold text-foreground">Produtos lado a lado</legend>
                            <p className="mb-3 text-xs text-muted-foreground">
                                Quantos produtos aparecem em cada linha do cardápio, no celular e no computador.
                            </p>
                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                {COLUMN_OPTIONS.map((opt) => (
                                    <ChoiceCard
                                        key={opt.value}
                                        name="product_columns"
                                        value={String(opt.value)}
                                        checked={data.product_columns === opt.value}
                                        onChange={() => setField('product_columns', opt.value)}
                                        title={opt.label}
                                        description={opt.description}
                                        preview={<ColumnsIllustration columns={opt.value} />}
                                        className="p-3"
                                    />
                                ))}
                            </div>
                            {errors.product_columns && <p className="text-xs font-medium text-danger-text">{errors.product_columns}</p>}
                        </fieldset>
                    ) : (
                        <p className="rounded-xl bg-muted px-4 py-3 text-xs leading-relaxed text-muted-foreground">
                            No estilo <strong className="font-semibold text-foreground">Lista com foto ao lado</strong>, a loja organiza as colunas
                            sozinha.
                        </p>
                    )}
                </div>
            </Section>

            <Section
                title="Banners"
                description="Imagens em destaque no topo da loja para divulgar promoções, combos e novidades."
                icon={GalleryHorizontal}
            >
                <LockedFeature
                    module="banners"
                    slot="store.settings.banners"
                    slotProps={{ ...settings }}
                    title="Banners e vitrine"
                    description="Carrossel no topo da loja, com link para um produto ou uma categoria e data para entrar e sair do ar."
                />
            </Section>

            <SettingSwitch
                id="show-powered-by"
                icon={Heart}
                title="Mostrar “Feito com DROPE Delivery” na loja"
                description={
                    poweredRequired
                        ? 'Um selo discreto no fim do cardápio, do perfil e do acompanhamento do pedido. Na versão grátis ele fica sempre; com o PRO você escolhe.'
                        : 'Um selo discreto no fim do cardápio, do perfil e do acompanhamento do pedido. Ajuda outros lojistas a conhecer o plugin.'
                }
                checked={poweredRequired || data.show_powered_by}
                onCheckedChange={(v) => setField('show_powered_by', v)}
                disabled={poweredRequired}
                className="p-5"
            />
        </div>
    );
}
