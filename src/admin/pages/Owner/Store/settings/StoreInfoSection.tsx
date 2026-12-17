import { useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { Check, Copy, ExternalLink, FilePlus2, Globe, ImageIcon, Link2, Loader2, MapPin, PencilLine, Store, TriangleAlert } from 'lucide-react';
import { Field, Section } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { restFetch } from '@/lib/panel';
import { useSettings } from './context';
import { copyStoreLink, displayUrl } from './StorePreviewCard';
import { Callout, HintWithCount, ImagePicker, maskCep, SectionIntro, SimpleSelect } from './ui';

const STATES = [
    'AC',
    'AL',
    'AP',
    'AM',
    'BA',
    'CE',
    'DF',
    'ES',
    'GO',
    'MA',
    'MT',
    'MS',
    'MG',
    'PA',
    'PB',
    'PR',
    'PE',
    'PI',
    'RJ',
    'RN',
    'RS',
    'RO',
    'RR',
    'SC',
    'SP',
    'SE',
    'TO',
];
const STATE_OPTIONS = STATES.map((uf) => ({ value: uf, label: uf }));

type CepStatus = { state: 'idle' } | { state: 'loading' } | { state: 'found'; text: string } | { state: 'error'; text: string };

interface CepAddress {
    cep: string;
    street: string;
    bairro: string;
    city: string;
    state: string;
}

export function StoreInfoSection({
    logoPreview,
    faviconPreview,
    logoPending,
    faviconPending,
    onLogo,
    onFavicon,
    onRemoveLogo,
    onRemoveFavicon,
}: {
    logoPreview: string | null;
    faviconPreview: string | null;
    logoPending: boolean;
    faviconPending: boolean;
    onLogo: (file: File) => void;
    onFavicon: (file: File) => void;
    onRemoveLogo: () => void;
    onRemoveFavicon: () => void;
}) {
    const { data, setField, errors, store, storeUrl } = useSettings();
    const [cep, setCep] = useState<CepStatus>({ state: 'idle' });
    const lastLookup = useRef<string>('');

    async function lookupCep(digits: string) {
        if (digits.length !== 8 || digits === lastLookup.current) return;
        lastLookup.current = digits;
        setCep({ state: 'loading' });
        try {
            const res = await restFetch(`store/cep/${digits}`);
            const body = (await res.json().catch(() => null)) as (CepAddress & { message?: string }) | null;
            if (lastLookup.current !== digits) return; // o CEP mudou enquanto buscava
            if (!res.ok || !body) {
                setCep({ state: 'error', text: body?.message ?? 'Não foi possível consultar o CEP agora. Preencha o endereço manualmente.' });
                return;
            }
            if (body.city) setField('city', body.city);
            if (body.state) setField('state', body.state);
            if (!data.address.trim() && body.street) {
                setField('address', body.bairro ? `${body.street}, nº - ${body.bairro}` : `${body.street}, nº`);
            }
            setCep({ state: 'found', text: [body.street, body.bairro, body.city && `${body.city}/${body.state}`].filter(Boolean).join(' · ') });
        } catch {
            if (lastLookup.current === digits) setCep({ state: 'error', text: 'Sem conexão para consultar o CEP. Preencha o endereço manualmente.' });
        }
    }

    const cepHint =
        cep.state === 'loading' ? (
            <span className="inline-flex items-center gap-1.5">
                <Loader2 className="size-3 animate-spin" />
                Buscando o endereço…
            </span>
        ) : cep.state === 'found' ? (
            <span className="inline-flex items-start gap-1.5 text-success-text">
                <Check className="mt-0.5 size-3 shrink-0" strokeWidth={3} />
                <span>{cep.text}</span>
            </span>
        ) : cep.state === 'error' ? (
            <span className="text-warning-text">{cep.text}</span>
        ) : (
            'Digite o CEP e a cidade e o estado são preenchidos sozinhos.'
        );

    return (
        <div className="space-y-5">
            <SectionIntro icon={Store} title="Dados da loja" description="As informações básicas que seus clientes veem na loja online." />

            <Section
                title="Logo e ícone da aba"
                description="A logo aparece no topo da sua loja. O ícone aparece na aba do navegador, ao lado do nome."
                icon={ImageIcon}
            >
                <div className="grid gap-6 sm:grid-cols-2">
                    <Field label="Logo" htmlFor="store-logo" error={errors.logo_file}>
                        <ImagePicker
                            id="store-logo"
                            preview={logoPreview}
                            pending={logoPending}
                            removed={data.remove_logo}
                            invalid={!!errors.logo_file}
                            accept="image/jpeg,image/png,image/webp,image/gif"
                            onFile={onLogo}
                            onRemove={onRemoveLogo}
                            hint="JPG, PNG ou WebP, até 2 MB. Prefira uma imagem quadrada."
                        />
                    </Field>
                    <Field
                        label="Ícone da aba (favicon)"
                        htmlFor="store-favicon"
                        help="É o desenho pequeno que aparece na aba do navegador quando o cliente abre sua loja."
                        error={errors.favicon_file}
                    >
                        <ImagePicker
                            id="store-favicon"
                            variant="icon"
                            contain
                            preview={faviconPreview}
                            pending={faviconPending}
                            removed={data.remove_favicon}
                            invalid={!!errors.favicon_file}
                            accept=".ico,.png,.jpg,.jpeg,.webp,image/x-icon,image/png,image/jpeg,image/webp"
                            onFile={onFavicon}
                            onRemove={onRemoveFavicon}
                            emptyIcon={Globe}
                            hint="ICO ou PNG, de preferência 32 × 32 px, até 1 MB. Sem ícone, a loja usa o do site."
                        />
                    </Field>
                </div>
            </Section>

            <Section title="Informações da loja" description="Nome, apresentação e contatos mostrados para o cliente." icon={Store}>
                <div className="grid gap-5 sm:grid-cols-2">
                    <Field
                        label="Nome da loja"
                        htmlFor="store-name"
                        required
                        error={errors.name}
                        hint="Aparece no topo da loja online."
                        className="sm:col-span-2"
                    >
                        <Input
                            id="store-name"
                            value={data.name}
                            onChange={(e) => setField('name', e.target.value)}
                            placeholder="Ex.: Pizzaria do João"
                            maxLength={100}
                            aria-invalid={!!errors.name || undefined}
                        />
                    </Field>

                    <Field
                        label="Apresentação"
                        htmlFor="store-description"
                        optional
                        error={errors.description}
                        hint={
                            <HintWithCount value={data.description} max={300}>
                                Uma frase sobre a loja. Aparece no perfil da loja.
                            </HintWithCount>
                        }
                        className="sm:col-span-2"
                    >
                        <Textarea
                            id="store-description"
                            value={data.description}
                            onChange={(e) => setField('description', e.target.value)}
                            placeholder="Ex.: Hambúrguer artesanal feito na hora, desde 2015."
                            maxLength={300}
                            rows={2}
                            className="min-h-20 resize-none"
                            aria-invalid={!!errors.description || undefined}
                        />
                    </Field>

                    <Field label="WhatsApp" htmlFor="store-whatsapp" error={errors.whatsapp} hint="Para o cliente falar com você. Inclua o DDD.">
                        <Input
                            id="store-whatsapp"
                            type="tel"
                            inputMode="tel"
                            value={data.whatsapp}
                            onChange={(e) => setField('whatsapp', e.target.value)}
                            placeholder="(11) 99999-9999"
                            maxLength={25}
                            aria-invalid={!!errors.whatsapp || undefined}
                        />
                    </Field>

                    <Field label="E-mail" htmlFor="store-email" optional error={errors.email} hint="E-mail de contato da loja.">
                        <Input
                            id="store-email"
                            type="email"
                            value={data.email}
                            onChange={(e) => setField('email', e.target.value)}
                            placeholder="contato@minhaloja.com.br"
                            maxLength={100}
                            aria-invalid={!!errors.email || undefined}
                        />
                    </Field>
                </div>
            </Section>

            <Section title="Link da loja" description="O endereço que você divulga para os clientes fazerem pedidos." icon={Link2}>
                {store.store_page ? (
                    <div className="space-y-3">
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                            <div className="flex min-w-0 flex-1 items-center gap-2 rounded-xl border border-border bg-subtle px-3.5 py-2.5">
                                <Globe className="size-4 shrink-0 text-muted-foreground" />
                                <a
                                    href={storeUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="min-w-0 truncate font-mono text-xs text-foreground hover:underline md:text-[0.8rem]"
                                    title={storeUrl}
                                >
                                    {displayUrl(storeUrl)}
                                </a>
                            </div>
                            <div className="flex shrink-0 gap-2">
                                <Button type="button" variant="outline" onClick={() => copyStoreLink(storeUrl)} className="flex-1 sm:flex-none">
                                    <Copy />
                                    Copiar
                                </Button>
                                <Button
                                    variant="outline"
                                    render={<a href={storeUrl} target="_blank" rel="noopener noreferrer" />}
                                    nativeButton={false}
                                    className="flex-1 sm:flex-none"
                                >
                                    <ExternalLink />
                                    Abrir
                                </Button>
                            </div>
                        </div>
                        <p className="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs leading-relaxed text-muted-foreground">
                            <span>
                                É a página “<strong className="font-semibold text-foreground">{store.store_page.title || 'Loja'}</strong>” do seu
                                site.
                            </span>
                            {store.store_page.edit_url && (
                                <a
                                    href={store.store_page.edit_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1 font-medium text-info-text hover:underline"
                                >
                                    <PencilLine className="size-3" />
                                    Mudar o endereço ou o título da página
                                </a>
                            )}
                        </p>
                    </div>
                ) : (
                    <Callout
                        tone="warning"
                        icon={TriangleAlert}
                        title="A página da loja ainda não foi criada"
                        action={
                            <Button size="sm" variant="outline" render={<Link href="/dashboard/paginas" />} nativeButton={false}>
                                <FilePlus2 />
                                Criar as páginas da loja
                            </Button>
                        }
                    >
                        Crie a página do cardápio para ter o link que você divulga aos clientes. Leva um clique.
                    </Callout>
                )}
            </Section>

            <Section title="Endereço" description="Onde fica a sua loja. Aparece para quem vai retirar o pedido." icon={MapPin}>
                <div className="grid gap-5 sm:grid-cols-[11rem_minmax(0,1fr)]">
                    <Field label="CEP" htmlFor="store-cep" error={errors.cep} hint={cepHint} className="sm:col-span-2 sm:max-w-md">
                        <Input
                            id="store-cep"
                            inputMode="numeric"
                            autoComplete="postal-code"
                            value={data.cep}
                            onChange={(e) => {
                                const masked = maskCep(e.target.value);
                                setField('cep', masked);
                                const digits = masked.replace(/\D/g, '');
                                if (digits.length === 8) void lookupCep(digits);
                                else if (cep.state !== 'idle') setCep({ state: 'idle' });
                            }}
                            placeholder="00000-000"
                            maxLength={9}
                            className="tabular sm:max-w-44"
                            aria-invalid={!!errors.cep || undefined}
                        />
                    </Field>
                    <Field label="Endereço" htmlFor="store-address" error={errors.address} hint="Rua, número e bairro." className="sm:col-span-2">
                        <Textarea
                            id="store-address"
                            value={data.address}
                            onChange={(e) => setField('address', e.target.value)}
                            placeholder="Ex.: Rua das Flores, 120 - Centro"
                            maxLength={300}
                            rows={2}
                            className="min-h-20 resize-none"
                            aria-invalid={!!errors.address || undefined}
                        />
                    </Field>
                    <Field label="Estado" htmlFor="store-state" error={errors.state}>
                        <SimpleSelect
                            id="store-state"
                            value={STATES.includes(data.state) ? data.state : null}
                            options={STATE_OPTIONS}
                            placeholder="UF"
                            onChange={(v) => setField('state', v)}
                            invalid={!!errors.state}
                        />
                    </Field>
                    <Field label="Cidade" htmlFor="store-city" error={errors.city}>
                        <Input
                            id="store-city"
                            value={data.city}
                            onChange={(e) => setField('city', e.target.value)}
                            placeholder="Ex.: São Paulo"
                            maxLength={100}
                            autoComplete="address-level2"
                            aria-invalid={!!errors.city || undefined}
                        />
                    </Field>
                </div>
            </Section>
        </div>
    );
}
