import { Download, Palette, Smartphone, Type } from 'lucide-react';
import { Field, LockedFeature, Section } from '@/components/panel';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { number } from '@/lib/format';
import { useSettings } from './context';
import { Callout, ColorField, HintWithCount, ImagePicker, SectionIntro, SettingSwitch, SimpleSelect } from './ui';

const DISPLAY_OPTIONS = [
    { value: 'standalone', label: 'Como um app (recomendado)' },
    { value: 'fullscreen', label: 'Tela cheia' },
    { value: 'minimal-ui', label: 'Com poucos botões do navegador' },
    { value: 'browser', label: 'Dentro do navegador' },
];

const ORIENTATION_OPTIONS = [
    { value: 'any', label: 'Qualquer posição' },
    { value: 'portrait', label: 'Em pé (retrato)' },
    { value: 'landscape', label: 'Deitado (paisagem)' },
];

export function AppSection({
    icon192Preview,
    icon512Preview,
    icon192Pending,
    icon512Pending,
    onIcon192,
    onIcon512,
    onRemoveIcon192,
    onRemoveIcon512,
}: {
    icon192Preview: string | null;
    icon512Preview: string | null;
    icon192Pending: boolean;
    icon512Pending: boolean;
    onIcon192: (file: File) => void;
    onIcon512: (file: File) => void;
    onRemoveIcon192: () => void;
    onRemoveIcon512: () => void;
}) {
    const { data, setField, errors, store } = useSettings();
    const name = data.name.trim() || store.name || 'Sua loja';
    // Contagem anônima de instalações (Storefront\Pwa::installs).
    const installs = typeof store.pwa_installs === 'number' ? store.pwa_installs : 0;

    return (
        <div className="space-y-5">
            <SectionIntro
                icon={Smartphone}
                title="Aplicativo"
                description="Seus clientes podem instalar a loja na tela inicial do celular e abrir como um app, sem baixar nada na loja de apps."
            />

            <SettingSwitch
                id="pwa-enabled"
                icon={Download}
                title="Permitir instalar a loja como app"
                description="Quando ligado, o celular do cliente oferece a opção “Adicionar à tela inicial”."
                checked={data.pwa_enabled}
                onCheckedChange={(v) => setField('pwa_enabled', v)}
                className="p-5 shadow-card"
            />

            {/* Avisos no celular (extensão App): com ela ativa, o slot "locked.app" mostra a situação. */}
            <LockedFeature
                module="app"
                product="addon"
                title="Notificações no celular"
                description={
                    installs > 0
                        ? `Seu app já está em ${number(installs)} ${installs === 1 ? 'celular' : 'celulares'}: ative as notificações e avise o cliente a cada etapa do pedido, mande promoções e receba o aviso de pedido novo no celular da equipe.`
                        : 'Avise o cliente no celular a cada etapa do pedido, mande promoções e receba o aviso de pedido novo no celular da equipe.'
                }
                slotProps={{ pwaEnabled: data.pwa_enabled, installs }}
            />

            {!data.pwa_enabled ? (
                <Callout tone="info" icon={Smartphone}>
                    Ligue a opção acima para escolher o nome, o ícone e as cores do aplicativo.
                </Callout>
            ) : (
                <div className="space-y-5 animate-fade-up">
                    <Section title="Nome e descrição" description="Como o app aparece no celular do cliente." icon={Type}>
                        <div className="grid gap-5 sm:grid-cols-2">
                            <Field
                                label="Nome do app"
                                htmlFor="pwa-name"
                                error={errors.pwa_name}
                                hint={
                                    <HintWithCount value={data.pwa_name} max={100}>
                                        Aparece ao instalar.
                                    </HintWithCount>
                                }
                            >
                                <Input
                                    id="pwa-name"
                                    value={data.pwa_name}
                                    onChange={(e) => setField('pwa_name', e.target.value)}
                                    placeholder={name}
                                    maxLength={100}
                                    aria-invalid={!!errors.pwa_name || undefined}
                                />
                            </Field>
                            <Field
                                label="Nome curto"
                                htmlFor="pwa-short-name"
                                error={errors.pwa_short_name}
                                hint={
                                    <HintWithCount value={data.pwa_short_name} max={30}>
                                        Fica embaixo do ícone.
                                    </HintWithCount>
                                }
                            >
                                <Input
                                    id="pwa-short-name"
                                    value={data.pwa_short_name}
                                    onChange={(e) => setField('pwa_short_name', e.target.value)}
                                    placeholder={name.substring(0, 12)}
                                    maxLength={30}
                                    aria-invalid={!!errors.pwa_short_name || undefined}
                                />
                            </Field>
                            <Field
                                label="Descrição"
                                htmlFor="pwa-description"
                                error={errors.pwa_description}
                                hint={<HintWithCount value={data.pwa_description} max={300} />}
                                className="sm:col-span-2"
                            >
                                <Textarea
                                    id="pwa-description"
                                    value={data.pwa_description}
                                    onChange={(e) => setField('pwa_description', e.target.value)}
                                    placeholder={`Faça seu pedido em ${name}`}
                                    maxLength={300}
                                    rows={2}
                                    className="min-h-20 resize-none"
                                    aria-invalid={!!errors.pwa_description || undefined}
                                />
                            </Field>
                        </div>
                    </Section>

                    <Section title="Ícones" description="Se você não enviar, usamos a logo da loja." icon={Smartphone}>
                        <div className="grid gap-6 sm:grid-cols-2">
                            <Field label="Ícone da tela inicial" htmlFor="pwa-icon-192-input" error={errors.pwa_icon_192_file}>
                                <ImagePicker
                                    id="pwa-icon-192-input"
                                    variant="app"
                                    preview={icon192Preview}
                                    pending={icon192Pending}
                                    removed={data.remove_pwa_icon_192}
                                    invalid={!!errors.pwa_icon_192_file}
                                    accept="image/png"
                                    onFile={onIcon192}
                                    onRemove={onRemoveIcon192}
                                    emptyIcon={Smartphone}
                                    hint="PNG 192 × 192 px, até 1 MB."
                                />
                            </Field>
                            <Field label="Ícone da abertura" htmlFor="pwa-icon-512-input" error={errors.pwa_icon_512_file}>
                                <ImagePicker
                                    id="pwa-icon-512-input"
                                    variant="app"
                                    preview={icon512Preview}
                                    pending={icon512Pending}
                                    removed={data.remove_pwa_icon_512}
                                    invalid={!!errors.pwa_icon_512_file}
                                    accept="image/png"
                                    onFile={onIcon512}
                                    onRemove={onRemoveIcon512}
                                    emptyIcon={Smartphone}
                                    hint="PNG 512 × 512 px, até 2 MB. Aparece enquanto o app abre."
                                />
                            </Field>
                        </div>
                    </Section>

                    <Section title="Cores e exibição" description="As cores e o jeito que o app abre no celular." icon={Palette}>
                        <div className="grid gap-5 sm:grid-cols-2">
                            <Field
                                label="Cor da barra do topo"
                                htmlFor="pwa-theme-color"
                                error={errors.pwa_theme_color}
                                hint="Cor da barra de status do celular."
                            >
                                <ColorField
                                    id="pwa-theme-color"
                                    label="a cor da barra do topo"
                                    value={data.pwa_theme_color}
                                    onChange={(v) => setField('pwa_theme_color', v)}
                                    placeholder="#ff7e01"
                                    invalid={!!errors.pwa_theme_color}
                                />
                            </Field>
                            <Field
                                label="Cor de fundo da abertura"
                                htmlFor="pwa-bg-color"
                                error={errors.pwa_background_color}
                                hint="Aparece enquanto o app carrega."
                            >
                                <ColorField
                                    id="pwa-bg-color"
                                    label="a cor de fundo da abertura"
                                    value={data.pwa_background_color}
                                    onChange={(v) => setField('pwa_background_color', v)}
                                    placeholder="#ffffff"
                                    invalid={!!errors.pwa_background_color}
                                />
                            </Field>
                            <Field
                                label="Modo de exibição"
                                htmlFor="pwa-display"
                                error={errors.pwa_display}
                                help="“Como um app” esconde a barra de endereço do navegador."
                            >
                                <SimpleSelect
                                    id="pwa-display"
                                    value={data.pwa_display}
                                    options={DISPLAY_OPTIONS}
                                    onChange={(v) => setField('pwa_display', v)}
                                    invalid={!!errors.pwa_display}
                                />
                            </Field>
                            <Field label="Posição da tela" htmlFor="pwa-orientation" error={errors.pwa_orientation}>
                                <SimpleSelect
                                    id="pwa-orientation"
                                    value={data.pwa_orientation}
                                    options={ORIENTATION_OPTIONS}
                                    onChange={(v) => setField('pwa_orientation', v)}
                                    invalid={!!errors.pwa_orientation}
                                />
                            </Field>
                            <Field
                                label="Categorias"
                                htmlFor="pwa-categories"
                                optional
                                error={errors.pwa_categories}
                                help="Ajudam o celular a classificar o app. Pode deixar como está."
                                hint="Separe por vírgula. Ex.: food,delivery"
                                className="sm:col-span-2"
                            >
                                <Input
                                    id="pwa-categories"
                                    value={data.pwa_categories}
                                    onChange={(e) => setField('pwa_categories', e.target.value)}
                                    placeholder="food,delivery"
                                    maxLength={255}
                                    aria-invalid={!!errors.pwa_categories || undefined}
                                />
                            </Field>
                        </div>
                    </Section>
                </div>
            )}
        </div>
    );
}
