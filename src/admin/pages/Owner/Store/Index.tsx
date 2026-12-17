import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { router, usePage } from '@inertiajs/react';
import { CalendarClock, ChartLine, ExternalLink, Loader2, Save } from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { PageHeader, StickyActions } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast-notification';
import { currentUrl } from '@/lib/inertia';
import { SettingsContext, type SettingsContextValue } from './settings/context';
import { SECTIONS, SECTION_FIELDS, sectionOfField, type SectionId } from './settings/sections';
import { SettingsNavDesktop, SettingsNavMobile, type SectionStatus } from './settings/SettingsNav';
import { StorePreviewCard } from './settings/StorePreviewCard';
import {
    buildInitialForm,
    FILE_FIELDS,
    NO_FILES,
    savedImage,
    SECRET_FIELDS,
    type FileKind,
    type FormErrors,
    type PendingFiles,
    type SetField,
    type StoreFormData,
    type StorePageProps,
    type StoreSettings,
} from './settings/types';
import { useDeliveryZones } from './settings/useDeliveryZones';
import { useSectionHash } from './settings/useSectionHash';
import { StoreInfoSection } from './settings/StoreInfoSection';
import { AppearanceSection } from './settings/AppearanceSection';
import { OrdersSection } from './settings/OrdersSection';
import { LockedSection } from './settings/LockedSection';
import { DeliverySection } from './settings/DeliverySection';
import { PaymentMethodsSection } from './settings/PaymentMethodsSection';
import { OnlinePaymentsSection } from './settings/OnlinePaymentsSection';
import { PrintingSection } from './settings/PrintingSection';
import { SeoSection } from './settings/SeoSection';
import { AppSection } from './settings/AppSection';

const MB = 1024 * 1024;

/** Limite de cada imagem (o mesmo do servidor). A foto da capa é reduzida antes do envio. */
const FILE_LIMITS: Record<FileKind, number> = {
    logo: 2 * MB,
    favicon: 1 * MB,
    ogImage: 2 * MB,
    pwaIcon192: 1 * MB,
    pwaIcon512: 2 * MB,
    cover: 10 * MB,
};

const FILE_SECTION: Record<FileKind, SectionId> = {
    logo: 'loja',
    favicon: 'loja',
    ogImage: 'google',
    pwaIcon192: 'aplicativo',
    pwaIcon512: 'aplicativo',
    cover: 'aparencia',
};

const FILE_KINDS = Object.keys(NO_FILES) as FileKind[];

/** Mexer num campo some com o erro dos campos ligados a ele. */
const RELATED: Record<string, string[]> = {
    pix_key_type: ['pix_key'],
    remove_pix_key: ['pix_key'],
    payment_methods: ['pix_key'],
    gateways: ['payment_methods'],
    card_surcharge_type: ['card_surcharge_value'],
    profile_cover: ['profile_cover_photo'],
};

function sameValue(a: unknown, b: unknown): boolean {
    return a === b || JSON.stringify(a) === JSON.stringify(b);
}

function formatMb(bytes: number): string {
    return `${(bytes / MB).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} MB`;
}

/** Monta o envio com arquivos (o painel manda como multipart para data[...]). */
function appendForm(form: FormData, key: string, value: unknown) {
    if (value === undefined) return;
    if (value === null) {
        form.append(key, '');
    } else if (value instanceof Blob) {
        form.append(key, value);
    } else if (Array.isArray(value)) {
        // Lista vazia ainda precisa chegar (ex.: tirar todas as bandeiras).
        if (value.length === 0) form.append(key, '');
        else value.forEach((v, i) => appendForm(form, `${key}[${i}]`, v));
    } else if (typeof value === 'object') {
        const entries = Object.entries(value as Record<string, unknown>);
        if (entries.length === 0) form.append(key, '');
        else entries.forEach(([k, v]) => appendForm(form, `${key}[${k}]`, v));
    } else if (typeof value === 'boolean') {
        form.append(key, value ? '1' : '0');
    } else {
        form.append(key, String(value));
    }
}

export default function StoreIndex() {
    const page = usePage<StorePageProps>();
    const { store, secrets = {}, options, deliveryZones: initialZones = [], reviewed = {} } = page.props;
    const modules = page.props.modules;
    const storeUrl = store.store_url || '/';

    // ─── Seções (menu) ─────────────────────────────────────────────────────
    const [section, selectSection, resolveSection] = useSectionHash(SECTIONS);

    // ─── Formulário ────────────────────────────────────────────────────────
    const [data, setData] = useState<StoreFormData>(() => buildInitialForm(store));
    /** O que está salvo: base para saber o que mudou. */
    const [baseline, setBaseline] = useState<StoreFormData>(() => buildInitialForm(store));
    const dataRef = useRef(data);
    dataRef.current = data;

    // Erros do servidor (somem do campo assim que ele é editado).
    const serverErrors = useMemo(() => (page.props.errors ?? {}) as Record<string, string>, [page.props.errors]);
    const [edited, setEdited] = useState<Set<string>>(() => new Set());
    useEffect(() => setEdited(new Set()), [serverErrors]);
    const errors: FormErrors = useMemo(
        () => Object.fromEntries(Object.entries(serverErrors).filter(([key]) => !edited.has(key) && !edited.has(key.split('.')[0]))),
        [serverErrors, edited],
    );
    const markEdited = useCallback(
        (field: string) => {
            if (!Object.keys(serverErrors).some((k) => k === field || k.startsWith(`${field}.`))) return;
            setEdited((prev) => (prev.has(field) ? prev : new Set(prev).add(field)));
        },
        [serverErrors],
    );

    const setField: SetField = useCallback(
        (key, value) => {
            setData((prev) => ({ ...prev, [key]: value }));
            markEdited(key);
            for (const other of RELATED[key] ?? []) markEdited(other);
        },
        [markEdited],
    );

    // ─── Imagens escolhidas (vão junto no próximo "Salvar") ───────────────
    const [files, setFiles] = useState<PendingFiles>(NO_FILES);
    const filesRef = useRef(files);
    filesRef.current = files;
    const [blobs, setBlobs] = useState<Partial<Record<FileKind, string>>>({});
    const blobsRef = useRef(blobs);
    blobsRef.current = blobs;
    useEffect(() => () => Object.values(blobsRef.current).forEach((url) => url && URL.revokeObjectURL(url)), []);

    function preview(kind: FileKind): string | null {
        if (blobs[kind]) return blobs[kind] ?? null;
        const remove = FILE_FIELDS[kind].remove;
        if (remove && data[remove]) return null;
        return savedImage(store, kind);
    }

    function dropBlob(kind: FileKind) {
        setBlobs((prev) => {
            if (!prev[kind]) return prev;
            URL.revokeObjectURL(prev[kind] as string);
            const next = { ...prev };
            delete next[kind];
            return next;
        });
    }

    function pickFile(kind: FileKind, file: File) {
        const serverMax = options?.max_upload ?? 0;
        const limit = Math.min(FILE_LIMITS[kind], serverMax > 0 ? serverMax : Infinity);
        if (file.size > limit) {
            toast.error(`Esta imagem tem ${formatMb(file.size)}. O máximo é ${formatMb(limit)}.`);
            return;
        }
        setFiles((f) => ({ ...f, [kind]: file }));
        dropBlob(kind);
        setBlobs((prev) => ({ ...prev, [kind]: URL.createObjectURL(file) }));
        markEdited(FILE_FIELDS[kind].field);
        const remove = FILE_FIELDS[kind].remove;
        if (remove && dataRef.current[remove]) setField(remove, false as never);
    }

    function removeImage(kind: FileKind) {
        setFiles((f) => ({ ...f, [kind]: null }));
        dropBlob(kind);
        markEdited(FILE_FIELDS[kind].field);
        const remove = FILE_FIELDS[kind].remove;
        if (remove && savedImage(store, kind)) setField(remove, true as never);
    }

    // ─── Bairros e faixas de CEP (API própria) ────────────────────────────
    const zonesApi = useDeliveryZones(initialZones);

    // ─── O que mudou ──────────────────────────────────────────────────────
    const dirtyKeys = useMemo(() => {
        const out = new Set<string>();
        for (const key of new Set([...Object.keys(data), ...Object.keys(baseline)])) {
            if (!sameValue(data[key], baseline[key])) out.add(key);
        }
        return out;
    }, [data, baseline]);

    const pendingFiles = FILE_KINDS.some((k) => !!files[k]);
    const dirty = dirtyKeys.size > 0 || pendingFiles || zonesApi.dirty;

    const errorKeys = Object.keys(errors).filter((k) => !!errors[k]);
    const sectionStatus: Partial<Record<SectionId, SectionStatus>> = {};
    for (const s of SECTIONS) {
        sectionStatus[s.id] = {
            dirty:
                SECTION_FIELDS[s.id].some((f) => dirtyKeys.has(f)) ||
                FILE_KINDS.some((k) => FILE_SECTION[k] === s.id && !!files[k]) ||
                (s.id === 'entrega' && zonesApi.dirty),
            error: errorKeys.some((k) => sectionOfField(k) === s.id) || (s.id === 'entrega' && zonesApi.hasErrors),
            locked: !!s.module && !modules?.[s.module],
        };
    }

    // ─── Salvar ────────────────────────────────────────────────────────────
    const [saving, setSaving] = useState(false);
    const busy = saving || zonesApi.saving;

    /**
     * Depois de salvar: a base vira o que o servidor guardou (já normalizado: telefone, cores,
     * redes sociais…). No formulário, cada campo que não foi mexido desde o envio também.
     * Campos alterados que não foram enviados (ex.: "Está tudo certo") continuam como estão.
     */
    const applyFresh = useCallback((fresh: StoreSettings | undefined, sent: Set<string>, submitted: StoreFormData, dirtyAtSubmit: Set<string>) => {
        if (!fresh) return;
        const next = buildInitialForm(fresh);
        setBaseline(next);
        setData((prev) => {
            const merged: StoreFormData = { ...prev };
            for (const key of Object.keys(next)) {
                if (sameValue(prev[key], submitted[key]) && (sent.has(key) || !dirtyAtSubmit.has(key))) merged[key] = next[key];
            }
            return merged;
        });
    }, []);

    async function save(only?: Record<string, unknown>) {
        if (busy) return;
        const submitted = dataRef.current;
        const dirtyAtSubmit = new Set(dirtyKeys);
        const filesAtSubmit = only ? NO_FILES : filesRef.current;
        const hasFiles = FILE_KINDS.some((k) => !!filesAtSubmit[k]);
        const zonesPending = !only && zonesApi.dirty;

        // Só o que mudou (o servidor mantém o resto como está).
        const payload: Record<string, unknown> = {};
        if (only) {
            Object.assign(payload, only);
        } else {
            for (const key of dirtyAtSubmit) payload[key] = submitted[key];
            // Segredos em branco não vão (em branco = manter o salvo).
            for (const key of SECRET_FIELDS) {
                if (key in payload && !String(payload[key] ?? '').trim()) delete payload[key];
            }
            // Foto nova da capa vai com o tipo "foto".
            if (filesAtSubmit.cover && !('profile_cover' in payload)) payload.profile_cover = submitted.profile_cover;
        }

        if (Object.keys(payload).length === 0 && !hasFiles) {
            if (zonesPending && (await zonesApi.save())) toast.success('Áreas de entrega salvas.');
            return;
        }

        let body: Record<string, unknown> | FormData = payload;
        if (hasFiles) {
            const form = new FormData();
            for (const [key, value] of Object.entries(payload)) appendForm(form, key, value);
            for (const kind of FILE_KINDS) {
                const file = filesAtSubmit[kind];
                if (file) form.append(FILE_FIELDS[kind].field, file);
            }
            body = form;
        }

        const sent = new Set(Object.keys(payload));
        await router.patch('/dashboard/store', body, {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onSuccess: async (savedPage) => {
                applyFresh((savedPage.props as unknown as Partial<StorePageProps>).store, sent, submitted, dirtyAtSubmit);
                // Imagens enviadas: a prévia passa a ser a salva (a não ser que outra tenha sido escolhida enquanto salvava).
                const current = filesRef.current;
                const done = FILE_KINDS.filter((k) => !!filesAtSubmit[k] && current[k] === filesAtSubmit[k]);
                if (done.length > 0) {
                    setFiles((f) => {
                        const next = { ...f };
                        for (const k of done) next[k] = null;
                        return next;
                    });
                    done.forEach(dropBlob);
                }
                if (zonesPending) await zonesApi.save();
            },
            onError: (errs) => {
                if (errs._error) return; // falha de rede ou do servidor: o aviso já apareceu
                toast.error('Não foi possível salvar. Confira os campos marcados em vermelho.');
                const keys = Object.keys(errs);
                const inCurrent = keys.some((k) => sectionOfField(k) === sectionRef.current);
                const first = SECTIONS.find((s) => keys.some((k) => sectionOfField(k) === s.id));
                if (!inCurrent && first) goToRef.current(first.id);
            },
            onFinish: () => setSaving(false),
        });
    }

    function confirmReview(kind: 'payments' | 'delivery') {
        void save(kind === 'payments' ? { payment_methods: data.payment_methods } : { delivery_pricing_mode: data.delivery_pricing_mode });
    }

    /** Liberado quando o dono já confirmou que quer sair ou descartar. */
    const leaveAllowed = useRef(false);

    function discard() {
        toast.confirm('Descartar as alterações que ainda não foram salvas?', () => {
            leaveAllowed.current = true;
            // Recarrega a tela do zero com o que está salvo (a seção fica pelo #).
            void router.reload({
                preserveState: false,
                preserveScroll: true,
                onFinish: () => {
                    leaveAllowed.current = false;
                },
            });
        });
    }

    // ─── Navegação entre seções ────────────────────────────────────────────
    const contentRef = useRef<HTMLDivElement>(null);
    const goTo = useCallback(
        (id: SectionId) => {
            selectSection(id);
            const el = contentRef.current;
            if (!el) return;
            const offset = window.matchMedia('(min-width: 1024px)').matches ? 96 : 132;
            const top = el.getBoundingClientRect().top;
            if (top < offset) window.scrollTo({ top: window.scrollY + top - offset, behavior: 'smooth' });
        },
        [selectSection],
    );

    const sectionRef = useRef(section);
    sectionRef.current = section;
    const goToRef = useRef(goTo);
    goToRef.current = goTo;
    const resolveRef = useRef(resolveSection);
    resolveRef.current = resolveSection;
    const saveRef = useRef(save);
    saveRef.current = save;
    const dirtyRef = useRef(dirty);
    dirtyRef.current = dirty;

    // ─── Proteções: sair sem salvar e atalho Ctrl/⌘+S ──────────────────────
    useEffect(() => {
        const offBefore = router.on('before', (event) => {
            const visit = (event.detail as { visit?: { url?: string; method?: string } }).visit;
            if (!visit?.url || leaveAllowed.current || visit.method !== 'get') return;
            const [targetPath, fragment = ''] = visit.url.split('#');
            const herePath = currentUrl().split('#')[0].split('?')[0];
            if (targetPath.split('?')[0] === herePath) {
                // Link para uma seção desta mesma tela: só troca a seção.
                const id = resolveRef.current(fragment);
                if (id) {
                    event.preventDefault();
                    goToRef.current(id);
                    return;
                }
            }
            if (!dirtyRef.current) return;
            event.preventDefault();
            toast.confirm('Você tem alterações não salvas. Sair sem salvar?', () => {
                leaveAllowed.current = true;
                void router.visit(visit.url as string);
            });
        });
        const onBeforeUnload = (e: BeforeUnloadEvent) => {
            if (!dirtyRef.current || leaveAllowed.current) return;
            e.preventDefault();
            e.returnValue = '';
        };
        const onKeyDown = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 's') {
                e.preventDefault();
                if (dirtyRef.current) void saveRef.current();
            }
        };
        window.addEventListener('beforeunload', onBeforeUnload);
        window.addEventListener('keydown', onKeyDown);
        return () => {
            offBefore();
            window.removeEventListener('beforeunload', onBeforeUnload);
            window.removeEventListener('keydown', onKeyDown);
        };
    }, []);

    const ctx: SettingsContextValue = { store, secrets, options, data, baseline, setField, errors, storeUrl, goTo, busy };

    function renderSection() {
        switch (section) {
            case 'loja':
                return (
                    <StoreInfoSection
                        logoPreview={preview('logo')}
                        faviconPreview={preview('favicon')}
                        logoPending={!!files.logo}
                        faviconPending={!!files.favicon}
                        onLogo={(f) => pickFile('logo', f)}
                        onFavicon={(f) => pickFile('favicon', f)}
                        onRemoveLogo={() => removeImage('logo')}
                        onRemoveFavicon={() => removeImage('favicon')}
                    />
                );
            case 'aparencia':
                return (
                    <AppearanceSection
                        logoPreview={preview('logo')}
                        coverPreview={preview('cover')}
                        coverPending={!!files.cover}
                        onCover={(f) => pickFile('cover', f)}
                    />
                );
            case 'pedidos':
                return <OrdersSection />;
            case 'agendamento':
                return (
                    <LockedSection
                        icon={CalendarClock}
                        title="Agendamento de pedidos"
                        description="O cliente escolhe o dia e o horário para receber ou retirar o pedido, mesmo com a loja fechada."
                        module="scheduling"
                        slot="store.settings.scheduling"
                        lockedTitle="Pedidos agendados"
                        lockedDescription="Deixe o cliente pedir agora para receber depois: no almoço de amanhã, no jantar de sábado."
                        bullets={[
                            'Horários disponíveis por dia',
                            'Limite de pedidos por horário',
                            'Pedidos agendados com a loja fechada',
                            'Lembrete antes da hora',
                        ]}
                    />
                );
            case 'entrega':
                return <DeliverySection zonesApi={zonesApi} reviewPending={!reviewed.delivery} onConfirmReview={() => confirmReview('delivery')} />;
            case 'pagamentos':
                return (
                    <PaymentMethodsSection
                        reviewPending={!reviewed.payments}
                        onConfirmReview={() => confirmReview('payments')}
                        sectionDirty={!!sectionStatus.pagamentos?.dirty}
                    />
                );
            case 'online':
                return <OnlinePaymentsSection />;
            case 'google':
                return (
                    <SeoSection
                        ogImagePreview={preview('ogImage')}
                        ogImagePending={!!files.ogImage}
                        onOgImage={(f) => pickFile('ogImage', f)}
                        onRemoveOgImage={() => removeImage('ogImage')}
                    />
                );
            case 'aplicativo':
                return (
                    <AppSection
                        icon192Preview={preview('pwaIcon192')}
                        icon512Preview={preview('pwaIcon512')}
                        icon192Pending={!!files.pwaIcon192}
                        icon512Pending={!!files.pwaIcon512}
                        onIcon192={(f) => pickFile('pwaIcon192', f)}
                        onIcon512={(f) => pickFile('pwaIcon512', f)}
                        onRemoveIcon192={() => removeImage('pwaIcon192')}
                        onRemoveIcon512={() => removeImage('pwaIcon512')}
                    />
                );
            case 'rastreamento':
                return (
                    <LockedSection
                        icon={ChartLine}
                        title="Pixels e rastreamento"
                        description="Meça de onde vêm as vendas e alimente os anúncios com as compras da loja."
                        module="pixels"
                        slot="store.settings.pixels"
                        lockedTitle="Pixels e conversões"
                        lockedDescription="Google Analytics, Google Ads, Meta, TikTok e outros, com a compra registrada também pelo servidor."
                        bullets={[
                            'Compra registrada no servidor (sem perder venda)',
                            'Eventos do funil completo',
                            'Vários pixels por loja',
                            'Google, Meta, TikTok, Kwai e Pinterest',
                        ]}
                    />
                );
            case 'impressao':
                return <PrintingSection />;
        }
    }

    const pendingSections = SECTIONS.filter((s) => sectionStatus[s.id]?.dirty);

    return (
        <OwnerLayout title="Configurações">
            <SettingsContext.Provider value={ctx}>
                <div className="mx-auto w-full max-w-6xl">
                    <PageHeader
                        title="Configurações da loja"
                        description="Ajuste como a sua loja funciona e aparece para os clientes. Escolha um assunto e altere o que precisar."
                        actions={
                            <Button variant="outline" render={<a href={storeUrl} target="_blank" rel="noopener noreferrer" />} nativeButton={false}>
                                <ExternalLink />
                                Ver minha loja
                            </Button>
                        }
                    />

                    <SettingsNavMobile sections={SECTIONS} active={section} onSelect={goTo} status={sectionStatus} />

                    <form
                        noValidate
                        onSubmit={(e: FormEvent) => {
                            e.preventDefault();
                            void save();
                        }}
                        className="grid gap-6 lg:grid-cols-[17.5rem_minmax(0,1fr)] xl:gap-8"
                    >
                        <aside className="hidden lg:block">
                            <div className="sticky top-24 max-h-[calc(100dvh-7rem)] space-y-4 overflow-y-auto scrollbar-hide pb-2">
                                <SettingsNavDesktop sections={SECTIONS} active={section} onSelect={goTo} status={sectionStatus} />
                                <StorePreviewCard logoPreview={preview('logo')} coverPreview={preview('cover')} />
                            </div>
                        </aside>

                        <div ref={contentRef} className="min-w-0">
                            <div key={section} className="animate-fade-up">
                                {renderSection()}
                            </div>

                            <StickyActions
                                show={dirty || saving || zonesApi.saving}
                                message={
                                    saving || zonesApi.saving ? (
                                        // No celular o botão já diz "Salvando…".
                                        <span className="max-sm:hidden">Salvando suas alterações…</span>
                                    ) : (
                                        // No celular a frase quebra em duas linhas em vez de virar reticências.
                                        <span className="block whitespace-normal max-sm:leading-tight sm:truncate">
                                            <span className="font-semibold text-foreground">Alterações não salvas</span>
                                            {pendingSections.length > 0 && (
                                                <span className="max-sm:hidden"> em {pendingSections.map((s) => s.short ?? s.label).join(', ')}</span>
                                            )}
                                        </span>
                                    )
                                }
                            >
                                <Button type="button" variant="ghost" onClick={discard} disabled={busy}>
                                    Descartar
                                </Button>
                                <Button type="submit" variant="brand" disabled={busy}>
                                    {saving || zonesApi.saving ? <Loader2 className="animate-spin" /> : <Save />}
                                    {saving || zonesApi.saving ? (
                                        'Salvando…'
                                    ) : (
                                        <>
                                            <span className="sm:hidden">Salvar</span>
                                            <span className="max-sm:hidden">Salvar alterações</span>
                                        </>
                                    )}
                                </Button>
                            </StickyActions>
                        </div>
                    </form>
                </div>
            </SettingsContext.Provider>
        </OwnerLayout>
    );
}
