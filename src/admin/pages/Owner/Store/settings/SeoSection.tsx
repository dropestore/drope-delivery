import { AtSign, ExternalLink, ImageIcon, MessageCircle, Search, Share2 } from 'lucide-react';
import { Field, Section } from '@/components/panel';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useSettings } from './context';
import { SOCIAL_NETWORKS, SocialIcon, shortUrl, socialPreview, type SocialKey } from './social';
import { displayUrl } from './StorePreviewCard';
import { GroupLabel, HintWithCount, ImagePicker, SectionIntro } from './ui';

/** Redes sociais da loja: aparecem no perfil da loja online. */
function SocialLinksSection() {
    const { data, setField, errors, storeUrl } = useSettings();
    const links = data.social_links;
    const setLink = (key: SocialKey, value: string) => setField('social_links', { ...links, [key]: value });

    const filled = SOCIAL_NETWORKS.map((n) => ({ net: n, url: socialPreview(n.key, links[n.key] ?? '') })).filter(
        (item): item is { net: (typeof SOCIAL_NETWORKS)[number]; url: string } => !!item.url && item.url !== 'invalid',
    );

    return (
        <Section
            title="Redes sociais"
            description="Aparecem no perfil da loja para o cliente seguir você. Digite o @ ou cole o link do perfil; deixe em branco a rede que a loja não usa."
            icon={AtSign}
        >
            <div className="space-y-5">
                <div className="grid gap-x-5 gap-y-4 md:grid-cols-2">
                    {SOCIAL_NETWORKS.map((n) => {
                        const value = links[n.key] ?? '';
                        const preview = socialPreview(n.key, value);
                        const error = errors[`social_links.${n.key}`];
                        const hint =
                            preview === 'invalid' ? (
                                n.key === 'site' ? (
                                    'Confira o endereço. Ex.: www.sualoja.com.br'
                                ) : (
                                    'Confira: digite o @ do perfil ou cole o link.'
                                )
                            ) : preview ? (
                                <span className="flex min-w-0 items-center gap-1">
                                    <span className="shrink-0">Abre</span>
                                    <a
                                        href={preview}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="inline-flex min-w-0 items-center gap-1 font-medium text-info-text hover:underline"
                                    >
                                        <span className="truncate">{shortUrl(preview)}</span>
                                        <ExternalLink className="size-3 shrink-0" />
                                    </a>
                                </span>
                            ) : undefined;

                        return (
                            <Field key={n.key} label={n.label} htmlFor={`social-${n.key}`} error={error} hint={hint}>
                                <div className="relative">
                                    <span
                                        className="pointer-events-none absolute top-1/2 left-2 flex size-6 -translate-y-1/2 items-center justify-center rounded-full text-white"
                                        style={{ backgroundColor: n.color }}
                                    >
                                        <SocialIcon network={n.key} className="size-3" />
                                    </span>
                                    <Input
                                        id={`social-${n.key}`}
                                        value={value}
                                        onChange={(e) => setLink(n.key, e.target.value)}
                                        placeholder={n.placeholder}
                                        className="pl-10"
                                        inputMode="url"
                                        autoCapitalize="none"
                                        autoCorrect="off"
                                        spellCheck={false}
                                        maxLength={255}
                                        aria-invalid={!!error || undefined}
                                    />
                                </div>
                            </Field>
                        );
                    })}
                </div>

                {filled.length > 0 && (
                    <div className="flex flex-col gap-3 rounded-2xl border border-border bg-subtle p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-2.5">
                            <GroupLabel>Como aparece no perfil da loja</GroupLabel>
                            {/* Igual ao perfil: logotipo em branco no círculo da cor de cada rede. */}
                            <div className="flex flex-wrap items-center gap-2">
                                {filled.map(({ net }) => (
                                    <span
                                        key={net.key}
                                        title={net.label}
                                        className="flex size-8 items-center justify-center rounded-full text-white"
                                        style={{ backgroundColor: net.color }}
                                    >
                                        <SocialIcon network={net.key} className="size-4" />
                                    </span>
                                ))}
                            </div>
                        </div>
                        <a
                            href={storeUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex shrink-0 items-center gap-1.5 text-sm font-medium text-info-text hover:underline"
                        >
                            Ver a loja
                            <ExternalLink className="size-3.5" />
                        </a>
                    </div>
                )}
            </div>
        </Section>
    );
}

export function SeoSection({
    ogImagePreview,
    ogImagePending,
    onOgImage,
    onRemoveOgImage,
}: {
    ogImagePreview: string | null;
    ogImagePending: boolean;
    onOgImage: (file: File) => void;
    onRemoveOgImage: () => void;
}) {
    const { data, setField, errors, store, storeUrl } = useSettings();
    const name = data.name.trim() || store.name || 'Sua loja';
    const title = data.seo_title || `${name} | Delivery online`;
    const description = data.seo_description || data.description || 'Faça seu pedido online!';
    const host = displayUrl(storeUrl).split('/')[0];

    return (
        <div className="space-y-5">
            <SectionIntro
                icon={Search}
                title="Google e redes sociais"
                description="Os perfis da loja nas redes sociais, como ela aparece nas buscas do Google e quando alguém compartilha o link no WhatsApp, Instagram ou Facebook."
            />

            <SocialLinksSection />

            <Section title="Busca no Google" description="O título e o texto que aparecem nos resultados de busca." icon={Search}>
                <div className="space-y-5">
                    <Field
                        label="Título"
                        htmlFor="seo-title"
                        error={errors.seo_title}
                        hint={
                            <HintWithCount value={data.seo_title} max={120}>
                                Aparece na aba do navegador e no Google.
                            </HintWithCount>
                        }
                    >
                        <Input
                            id="seo-title"
                            value={data.seo_title}
                            onChange={(e) => setField('seo_title', e.target.value)}
                            placeholder={`${name} | Delivery online`}
                            maxLength={120}
                            aria-invalid={!!errors.seo_title || undefined}
                        />
                    </Field>
                    <Field
                        label="Descrição"
                        htmlFor="seo-description"
                        error={errors.seo_description}
                        hint={
                            <HintWithCount value={data.seo_description} max={300}>
                                Um resumo da loja que aparece abaixo do título.
                            </HintWithCount>
                        }
                    >
                        <Textarea
                            id="seo-description"
                            value={data.seo_description}
                            onChange={(e) => setField('seo_description', e.target.value)}
                            placeholder="Faça seu pedido online! Cardápio completo, pagamento via Pix e entrega rápida."
                            maxLength={300}
                            rows={3}
                            className="min-h-24 resize-none"
                            aria-invalid={!!errors.seo_description || undefined}
                        />
                    </Field>
                    <Field
                        label="Palavras-chave"
                        htmlFor="seo-keywords"
                        optional
                        error={errors.seo_keywords}
                        hint="Separe por vírgula. Ex.: hambúrguer, pizza, delivery."
                    >
                        <Input
                            id="seo-keywords"
                            value={data.seo_keywords}
                            onChange={(e) => setField('seo_keywords', e.target.value)}
                            placeholder="delivery, lanchonete, hambúrguer, pizza, pedido online"
                            maxLength={255}
                            aria-invalid={!!errors.seo_keywords || undefined}
                        />
                    </Field>

                    <div className="space-y-2.5 rounded-2xl border border-border bg-subtle p-4">
                        <GroupLabel>Prévia no Google</GroupLabel>
                        <div className="max-w-xl rounded-xl bg-card p-4 shadow-card">
                            <p className="truncate text-xs text-success-text">{displayUrl(storeUrl)}</p>
                            <p className="mt-1 truncate text-lg leading-tight font-medium text-info-text">{title}</p>
                            <p className="mt-1 line-clamp-2 text-sm text-muted-foreground">{description}</p>
                        </div>
                    </div>
                </div>
            </Section>

            <Section
                title="Imagem de compartilhamento"
                description="A imagem que aparece quando o link da loja é enviado no WhatsApp ou nas redes sociais."
                icon={Share2}
            >
                <div className="grid gap-6 md:grid-cols-2">
                    <Field label="Imagem" htmlFor="seo-og-image" error={errors.seo_og_image_file}>
                        <ImagePicker
                            id="seo-og-image"
                            variant="wide"
                            preview={ogImagePreview}
                            pending={ogImagePending}
                            removed={data.remove_seo_og_image}
                            invalid={!!errors.seo_og_image_file}
                            accept="image/jpeg,image/png,image/webp"
                            onFile={onOgImage}
                            onRemove={onRemoveOgImage}
                            emptyIcon={ImageIcon}
                            hint="Tamanho ideal: 1200 × 630 px. JPG, PNG ou WebP até 2 MB. Sem imagem, usamos a logo."
                        />
                    </Field>

                    <div className="space-y-2.5">
                        <GroupLabel className="flex items-center gap-1.5">
                            <MessageCircle className="size-3.5" />
                            Prévia no WhatsApp
                        </GroupLabel>
                        <div className="rounded-2xl bg-success-soft p-3">
                            <div className="ml-auto max-w-xs overflow-hidden rounded-xl bg-card shadow-card">
                                <div className="aspect-[1200/630] w-full bg-muted">
                                    {ogImagePreview ? (
                                        <img src={ogImagePreview} alt="" className="size-full object-cover" />
                                    ) : (
                                        <div className="flex size-full items-center justify-center text-muted-foreground/60">
                                            <ImageIcon className="size-7" strokeWidth={1.5} />
                                        </div>
                                    )}
                                </div>
                                <div className="space-y-0.5 bg-muted/60 px-3 py-2">
                                    <p className="truncate text-xs font-semibold text-foreground">{title}</p>
                                    <p className="line-clamp-2 text-[11px] text-muted-foreground">{description}</p>
                                    <p className="truncate text-[11px] text-muted-foreground/80">{host}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </Section>
        </div>
    );
}
