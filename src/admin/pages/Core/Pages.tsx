import { useState, type CSSProperties, type ElementType, type ReactNode } from 'react';
import { router, usePage } from '@inertiajs/react';
import {
    BadgeCheck,
    Blocks,
    Check,
    ChevronDown,
    Clock,
    CodeXml,
    Copy,
    ExternalLink,
    Globe,
    House,
    LayoutGrid,
    LayoutTemplate,
    Lightbulb,
    MapPin,
    MoreHorizontal,
    PanelTop,
    Pencil,
    Plug,
    Power,
    RefreshCw,
    ShoppingBag,
    Smartphone,
    Store,
    Tag,
    TriangleAlert,
    Undo2,
    WandSparkles,
} from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { PageHeader, Section } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { toast } from '@/components/ui/toast-notification';
import { copyText } from '@/lib/clipboard';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

type PageKey = 'store' | 'track';
type Builder = 'blocks' | 'elementor' | 'shortcode';
type Layout = 'canvas' | 'theme';

interface Candidate {
    id: number;
    title: string;
    url: string;
    status: string;
    builder: string;
}

interface StorePage {
    key: PageKey;
    name: string;
    description: string;
    slug: string;
    id: number | null;
    /** published | draft | trash | deleted (configurada, mas excluída) | missing (nunca criada) */
    state: 'published' | 'draft' | 'trash' | 'deleted' | 'missing';
    title: string | null;
    url: string | null;
    edit_url: string | null;
    elementor_url: string | null;
    builder: 'elementor' | 'blocks' | 'shortcode' | 'classic' | 'empty' | null;
    layout: Layout | null;
    has_embed: boolean;
    is_front: boolean;
    candidates: Candidate[];
}

interface Embed {
    key: string;
    title: string;
    description: string;
    shortcode: string;
    example: string;
    block: string;
    icon: string;
    attributes: { name: string; description: string }[];
}

interface LegacyShortcode {
    shortcode: string;
    example: string;
    equivalent: string | null;
    description: string;
}

interface ElementorInfo {
    active: boolean;
    installed: boolean;
    version: string | null;
    activate_url: string | null;
    install_url: string | null;
    widgets: { title: string; description: string }[];
    tags: string[];
}

interface FrontPage {
    mode: 'page' | 'posts';
    page_id: number | null;
    title: string | null;
    is_store: boolean;
    site_url: string;
}

interface Props extends PageProps {
    pages: StorePage[];
    recommended_builder: Builder;
    canvas_available: boolean;
    front_page: FrontPage;
    elementor: ElementorInfo;
    embeds: Embed[];
    legacy: LegacyShortcode[];
    theme: { name: string; is_block: boolean };
    reading_url: string;
}

const EMBED_ICONS: Record<string, ElementType> = { Store, MapPin, Tag, LayoutGrid, ShoppingBag, BadgeCheck, Clock };

const BUILDER_LABELS: Record<string, { label: string; icon: ElementType }> = {
    elementor: { label: 'Elementor', icon: LayoutTemplate },
    blocks: { label: 'Editor de blocos', icon: Blocks },
    shortcode: { label: 'Shortcode', icon: CodeXml },
    classic: { label: 'Editor clássico', icon: Pencil },
    empty: { label: 'Página vazia', icon: Pencil },
};

/** Endereço sem "http://" e sem a barra final, para caber na tela. */
function prettyUrl(url: string): string {
    return url.replace(/^https?:\/\//, '').replace(/\/$/, '');
}

/** Envia uma ação do assistente; erros de regra já viram toast no painel. */
function send(url: string, data: Record<string, unknown>, setBusy: (v: boolean) => void, onSuccess?: () => void) {
    setBusy(true);
    router.post(url, data, {
        preserveScroll: true,
        onSuccess: () => onSuccess?.(),
        onError: (errors) => {
            if (errors._error === 'network') {
                toast.error('Sem conexão. Confira a internet e tente de novo.');
            } else if (!errors._error) {
                toast.error(Object.values(errors)[0] ?? 'Não foi possível concluir. Tente de novo.');
            }
        },
        onFinish: () => setBusy(false),
    });
}

function copy(text: string, message = 'Copiado!') {
    copyText(text).then(
        () => toast.success(message),
        () => toast.error('Não foi possível copiar. Selecione o texto e copie.'),
    );
}

// ─── Escolha de construtor e visual ─────────────────────────────────────────

function ChoiceCard({
    name,
    active,
    disabled,
    onSelect,
    icon: Icon,
    title,
    description,
    badge,
}: {
    name: string;
    active: boolean;
    disabled?: boolean;
    onSelect: () => void;
    icon: ElementType;
    title: string;
    description: string;
    badge?: string;
}) {
    return (
        <label
            className={cn(
                'relative flex items-start gap-3 rounded-xl border p-3.5 transition-[border-color,box-shadow,background-color] has-focus-visible:ring-3 has-focus-visible:ring-ring',
                disabled ? 'cursor-not-allowed border-border opacity-55' : 'cursor-pointer',
                !disabled && (active ? 'border-brand bg-brand-soft/40 ring-3 ring-brand/15' : 'border-border hover:border-foreground/20 hover:bg-subtle'),
            )}
        >
            <input type="radio" name={name} className="sr-only" checked={active} disabled={disabled} onChange={onSelect} />
            <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-lg', active && !disabled ? 'bg-brand text-brand-foreground' : 'bg-muted text-muted-foreground')}>
                <Icon className="size-4" />
            </span>
            <span className="min-w-0 pr-4">
                <span className="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-foreground">
                    {title}
                    {badge && (
                        <Badge variant="brand" className="h-5 px-1.5 text-[10px]">
                            {badge}
                        </Badge>
                    )}
                </span>
                <span className="mt-0.5 block text-xs leading-snug text-muted-foreground">{description}</span>
            </span>
            {active && !disabled && (
                <span className="absolute top-2.5 right-2.5 flex size-4 items-center justify-center rounded-full bg-brand text-brand-foreground">
                    <Check className="size-2.5" strokeWidth={3.5} />
                </span>
            )}
        </label>
    );
}

function BuilderPicker({
    id,
    builder,
    layout,
    onBuilder,
    onLayout,
    elementorActive,
    canvasAvailable,
    recommended,
}: {
    id: string;
    builder: Builder;
    layout: Layout;
    onBuilder: (b: Builder) => void;
    onLayout: (l: Layout) => void;
    elementorActive: boolean;
    canvasAvailable: boolean;
    recommended: Builder;
}) {
    const canvasOk = builder === 'elementor' || canvasAvailable;
    const options: { value: Builder; title: string; description: string; icon: ElementType; disabled?: boolean }[] = [
        {
            value: 'elementor',
            title: 'Elementor',
            description: elementorActive ? 'Arraste e solte, com o widget da loja já na página.' : 'Ative o Elementor no site para usar.',
            icon: LayoutTemplate,
            disabled: !elementorActive,
        },
        { value: 'blocks', title: 'Editor de blocos', description: 'O editor do WordPress, com o bloco da loja.', icon: Blocks },
        { value: 'shortcode', title: 'Shortcode', description: 'Só o código da loja. Para outros construtores.', icon: CodeXml },
    ];
    // O recomendado vem primeiro.
    options.sort((a, b) => (a.value === recommended ? -1 : b.value === recommended ? 1 : 0));

    return (
        <div className="grid grid-cols-1 gap-4">
            <div className="grid grid-cols-1 gap-2">
                <p className="text-sm font-medium text-foreground">Como montar a página</p>
                <div role="radiogroup" aria-label="Como montar a página" className="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                    {options.map((o) => (
                        <ChoiceCard
                            key={o.value}
                            name={`${id}-builder`}
                            active={builder === o.value}
                            disabled={o.disabled}
                            onSelect={() => onBuilder(o.value)}
                            icon={o.icon}
                            title={o.title}
                            description={o.description}
                            badge={o.value === recommended && !o.disabled ? 'Recomendado' : undefined}
                        />
                    ))}
                </div>
            </div>
            <div className="grid grid-cols-1 gap-2">
                <p className="text-sm font-medium text-foreground">Visual</p>
                <div role="radiogroup" aria-label="Visual da página" className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                    <ChoiceCard
                        name={`${id}-layout`}
                        active={layout === 'canvas' && canvasOk}
                        disabled={!canvasOk}
                        onSelect={() => onLayout('canvas')}
                        icon={Smartphone}
                        title="Tela cheia, como um app"
                        description={canvasOk ? 'Sem o cabeçalho e o rodapé do site. Fica ótimo no celular.' : 'Não disponível neste tema com este jeito de montar.'}
                    />
                    <ChoiceCard
                        name={`${id}-layout`}
                        active={layout === 'theme' || !canvasOk}
                        onSelect={() => onLayout('theme')}
                        icon={PanelTop}
                        title="Dentro do site"
                        description="Com o cabeçalho, o menu e o rodapé do seu tema."
                    />
                </div>
            </div>
        </div>
    );
}

// ─── Cartão de cada página ──────────────────────────────────────────────────

function StateBadge({ page }: { page: StorePage }) {
    switch (page.state) {
        case 'published':
            return page.has_embed ? (
                <Badge variant="success">
                    <span className="size-1.5 rounded-full bg-current" /> No ar
                </Badge>
            ) : (
                <Badge variant="warning">Sem a loja</Badge>
            );
        case 'draft':
            return <Badge variant="warning">Rascunho</Badge>;
        case 'trash':
            return <Badge variant="danger">Na lixeira</Badge>;
        case 'deleted':
            return <Badge variant="danger">Página excluída</Badge>;
        default:
            return <Badge variant="secondary">Ainda não criada</Badge>;
    }
}

function Notice({ tone, icon: Icon, children, action }: { tone: 'warning' | 'info' | 'danger'; icon: ElementType; children: ReactNode; action?: ReactNode }) {
    const tones = {
        warning: 'bg-warning-soft text-warning-text',
        info: 'bg-info-soft text-info-text',
        danger: 'bg-danger-soft text-danger-text',
    };
    return (
        <div className={cn('flex flex-col gap-3 rounded-xl p-3.5 text-sm leading-relaxed sm:flex-row sm:items-center', tones[tone])}>
            <div className="flex min-w-0 flex-1 items-start gap-2.5">
                <Icon className="mt-0.5 size-4 shrink-0" />
                <div className="min-w-0">{children}</div>
            </div>
            {action && <div className="shrink-0">{action}</div>}
        </div>
    );
}

function PageCard({ page, index, props }: { page: StorePage; index: number; props: Props }) {
    const { elementor, canvas_available: canvasAvailable, recommended_builder: recommended } = props;
    const [busy, setBusy] = useState(false);
    const [builder, setBuilder] = useState<Builder>(recommended);
    const [layout, setLayout] = useState<Layout>('canvas');
    const [redoOpen, setRedoOpen] = useState(false);
    const [redoBuilder, setRedoBuilder] = useState<Builder>(recommended);
    const [redoLayout, setRedoLayout] = useState<Layout>('canvas');

    const exists = page.state === 'published' || page.state === 'draft';
    const effectiveLayout = (b: Builder, l: Layout): Layout => (l === 'canvas' && b !== 'elementor' && !canvasAvailable ? 'theme' : l);
    const Icon = page.key === 'store' ? Store : MapPin;
    const builderInfo = page.builder ? BUILDER_LABELS[page.builder] : null;

    function create(b: Builder, l: Layout, onSuccess?: () => void) {
        send('/dashboard/paginas', { page: page.key, builder: b, layout: effectiveLayout(b, l) }, setBusy, onSuccess);
    }

    function openRedo() {
        const current: Builder = page.builder === 'elementor' || page.builder === 'blocks' || page.builder === 'shortcode' ? page.builder : recommended;
        setRedoBuilder(current === 'elementor' && !elementor.active ? 'blocks' : current);
        setRedoLayout(page.layout ?? 'canvas');
        setRedoOpen(true);
    }

    const menu =
        page.state !== 'missing' && page.state !== 'deleted' ? (
            <DropdownMenu>
                <DropdownMenuTrigger render={<Button type="button" variant="ghost" size="icon-sm" aria-label={`Mais opções da página ${page.name}`} />}>
                    <MoreHorizontal />
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem onClick={openRedo}>
                        <RefreshCw /> Refazer a página…
                    </DropdownMenuItem>
                    {page.state === 'draft' && (
                        <DropdownMenuItem onClick={() => send('/dashboard/paginas/publicar', { page: page.key }, setBusy)}>
                            <Globe /> Publicar agora
                        </DropdownMenuItem>
                    )}
                    {exists && page.edit_url && page.elementor_url && (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem render={<a href={page.edit_url} target="_blank" rel="noreferrer" />}>
                                <Pencil /> Abrir no editor do WordPress
                            </DropdownMenuItem>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        ) : undefined;

    return (
        <Section
            title={
                <span className="flex flex-wrap items-center gap-2">
                    <span className="flex size-7 items-center justify-center rounded-lg bg-muted text-foreground">
                        <Icon className="size-4" />
                    </span>
                    {page.name}
                    <StateBadge page={page} />
                </span>
            }
            description={page.description}
            action={menu}
            className="animate-fade-up stagger"
            style={{ '--i': index + 1 } as CSSProperties}
        >
            {exists && (
                <div className="grid grid-cols-1 gap-4">
                    {page.url && (
                        <div className="flex items-center gap-2 rounded-xl border border-border bg-muted/40 py-1.5 pr-1.5 pl-3">
                            <Globe className="size-4 shrink-0 text-muted-foreground" />
                            <a href={page.url} target="_blank" rel="noreferrer" className="min-w-0 flex-1 truncate text-sm font-medium text-foreground hover:underline">
                                {prettyUrl(page.url)}
                            </a>
                            {page.state === 'published' && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    aria-label={`Copiar o link da página ${page.name}`}
                                    onClick={() => copy(page.url!, page.key === 'store' ? 'Link da loja copiado!' : 'Link copiado!')}
                                >
                                    <Copy />
                                    <span className="hidden sm:inline">Copiar link</span>
                                </Button>
                            )}
                        </div>
                    )}

                    <div className="flex flex-wrap gap-2">
                        {builderInfo && (
                            <Badge variant="outline" className="h-7 px-2.5">
                                <builderInfo.icon /> {builderInfo.label}
                            </Badge>
                        )}
                        {page.layout && (
                            <Badge variant="outline" className="h-7 px-2.5">
                                {page.layout === 'canvas' ? <Smartphone /> : <PanelTop />}
                                {page.layout === 'canvas' ? 'Tela cheia' : 'Dentro do site'}
                            </Badge>
                        )}
                        {page.is_front && (
                            <Badge variant="brand" className="h-7 px-2.5">
                                <House /> Página inicial do site
                            </Badge>
                        )}
                    </div>

                    {page.state === 'draft' && (
                        <Notice
                            tone="warning"
                            icon={TriangleAlert}
                            action={
                                <Button size="sm" variant="outline" disabled={busy} onClick={() => send('/dashboard/paginas/publicar', { page: page.key }, setBusy)}>
                                    <Globe /> Publicar
                                </Button>
                            }
                        >
                            Esta página é um rascunho: só você vê. Publique para os clientes verem.
                        </Notice>
                    )}

                    {!page.has_embed && (
                        <Notice
                            tone="warning"
                            icon={TriangleAlert}
                            action={
                                <Button size="sm" variant="outline" disabled={busy} onClick={openRedo}>
                                    <RefreshCw /> Refazer
                                </Button>
                            }
                        >
                            {page.key === 'store' ? 'A loja' : 'O acompanhamento do pedido'} não está mais nesta página (o bloco, o widget ou o shortcode foi tirado). Refaça a página para
                            colocar de volta. O endereço continua o mesmo.
                        </Notice>
                    )}

                    {page.builder === 'elementor' && !elementor.active && (
                        <Notice tone="info" icon={LayoutTemplate}>
                            Esta página foi montada no Elementor, que está desativado. Ela continua mostrando {page.key === 'store' ? 'a loja' : 'o acompanhamento'}; para
                            mudar o visual, ative o Elementor ou refaça a página no editor de blocos.
                        </Notice>
                    )}

                    <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                        {page.url && (
                            <Button variant="outline" nativeButton={false} render={<a href={page.url} target="_blank" rel="noreferrer" />}>
                                <ExternalLink />
                                {page.state === 'draft' ? 'Ver prévia' : 'Ver página'}
                            </Button>
                        )}
                        {page.elementor_url ? (
                            <Button variant="brand" nativeButton={false} render={<a href={page.elementor_url} target="_blank" rel="noreferrer" />}>
                                <LayoutTemplate />
                                Editar no Elementor
                            </Button>
                        ) : (
                            page.edit_url && (
                                <Button variant="outline" nativeButton={false} render={<a href={page.edit_url} target="_blank" rel="noreferrer" />}>
                                    <Pencil />
                                    Editar página
                                </Button>
                            )
                        )}
                    </div>
                </div>
            )}

            {page.state === 'trash' && (
                <Notice
                    tone="danger"
                    icon={TriangleAlert}
                    action={
                        <Button size="sm" variant="outline" disabled={busy} onClick={() => send('/dashboard/paginas/publicar', { page: page.key }, setBusy)}>
                            <Undo2 /> Restaurar
                        </Button>
                    }
                >
                    A página está na lixeira, então os clientes não conseguem abrir. Restaure para ela voltar no mesmo endereço.
                </Notice>
            )}

            {(page.state === 'missing' || page.state === 'deleted') && (
                <div className="grid grid-cols-1 gap-5">
                    {page.state === 'deleted' && (
                        <Notice tone="danger" icon={TriangleAlert}>
                            A página que estava aqui foi excluída. Crie de novo com um clique.
                        </Notice>
                    )}

                    {page.candidates.length > 0 && (
                        <div className="rounded-xl border border-border p-3.5">
                            <p className="text-sm font-semibold text-foreground">
                                {page.candidates.length === 1 ? 'Achamos uma página que já mostra' : 'Achamos páginas que já mostram'} {page.key === 'store' ? 'a loja' : 'o acompanhamento'}
                            </p>
                            <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">Use uma delas para manter o endereço que os clientes já conhecem.</p>
                            <ul className="mt-3 divide-y divide-border">
                                {page.candidates.map((c) => (
                                    <li key={c.id} className="flex flex-col gap-2 py-2.5 first:pt-0 last:pb-0 sm:flex-row sm:items-center">
                                        <div className="min-w-0 flex-1">
                                            <p className="flex items-center gap-2 truncate text-sm font-medium text-foreground">
                                                {c.title}
                                                {c.status !== 'publish' && <Badge variant="warning">Rascunho</Badge>}
                                            </p>
                                            <a href={c.url} target="_blank" rel="noreferrer" className="block truncate text-xs text-muted-foreground hover:underline">
                                                {prettyUrl(c.url)}
                                            </a>
                                        </div>
                                        <Button size="sm" variant="outline" disabled={busy} onClick={() => send('/dashboard/paginas/usar', { page: page.key, id: c.id }, setBusy)}>
                                            <Check /> Usar esta página
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <BuilderPicker
                        id={`create-${page.key}`}
                        builder={builder}
                        layout={layout}
                        onBuilder={setBuilder}
                        onLayout={setLayout}
                        elementorActive={elementor.active}
                        canvasAvailable={canvasAvailable}
                        recommended={recommended}
                    />

                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <p className="text-xs text-muted-foreground">
                            Endereço: <span className="font-medium text-foreground">{prettyUrl(props.front_page.site_url)}/{page.slug}</span>
                        </p>
                        <Button variant="brand" disabled={busy} onClick={() => create(builder, layout)}>
                            <WandSparkles />
                            {busy ? 'Criando…' : `Criar a página “${page.name}”`}
                        </Button>
                    </div>
                </div>
            )}

            {/* Refazer: troca o conteúdo, mantém o endereço */}
            <Dialog open={redoOpen} onOpenChange={setRedoOpen}>
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Refazer a página “{page.title ?? page.name}”</DialogTitle>
                        <DialogDescription>
                            O conteúdo atual da página é trocado pelo da loja, do jeito que você escolher. O endereço continua o mesmo, então os links que você já divulgou
                            seguem funcionando.
                        </DialogDescription>
                    </DialogHeader>
                    <BuilderPicker
                        id={`redo-${page.key}`}
                        builder={redoBuilder}
                        layout={redoLayout}
                        onBuilder={setRedoBuilder}
                        onLayout={setRedoLayout}
                        elementorActive={elementor.active}
                        canvasAvailable={canvasAvailable}
                        recommended={recommended}
                    />
                    <DialogFooter>
                        <DialogClose render={<Button type="button" variant="outline" />}>Cancelar</DialogClose>
                        <Button type="button" variant="brand" disabled={busy} onClick={() => create(redoBuilder, redoLayout, () => setRedoOpen(false))}>
                            <RefreshCw />
                            {busy ? 'Refazendo…' : 'Refazer a página'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Section>
    );
}

// ─── Página inicial ─────────────────────────────────────────────────────────

function FrontPageSection({ props, index }: { props: Props; index: number }) {
    const { front_page: front, pages, reading_url: readingUrl } = props;
    const store = pages.find((p) => p.key === 'store');
    const ready = store?.state === 'published';
    const [confirm, setConfirm] = useState<boolean | null>(null);
    const [busy, setBusy] = useState(false);

    const current = front.is_store ? `o cardápio (${store?.title ?? 'Cardápio'})` : front.mode === 'page' && front.title ? `a página “${front.title}”` : 'os posts mais recentes do blog';

    return (
        <Section
            title="Página inicial do site"
            description="Quem digitar o endereço do seu site pode cair direto no cardápio."
            className="animate-fade-up stagger"
            style={{ '--i': index } as CSSProperties}
        >
            <div className="flex items-center justify-between gap-4 rounded-xl border border-border p-4">
                <div className="min-w-0">
                    <p className="text-sm font-semibold text-foreground">Abrir o cardápio em {prettyUrl(front.site_url)}</p>
                    <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">Hoje a página inicial mostra {current}.</p>
                </div>
                <Switch
                    checked={front.is_store}
                    disabled={busy || (!ready && !front.is_store)}
                    onCheckedChange={(v: boolean) => setConfirm(v)}
                    aria-label="Usar o cardápio como página inicial do site"
                />
            </div>
            <p className="mt-3 text-xs leading-relaxed text-muted-foreground">
                {ready ? 'Dá para desfazer quando quiser: a página inicial de antes fica guardada.' : 'Crie e publique a página do cardápio para usar esta opção.'}{' '}
                <a href={readingUrl} target="_blank" rel="noreferrer" className="font-medium text-foreground underline-offset-2 hover:underline">
                    Ver as configurações de leitura do WordPress
                </a>
                .
            </p>

            <Dialog open={confirm !== null} onOpenChange={(open) => !open && setConfirm(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{confirm ? 'Usar o cardápio como página inicial?' : 'Voltar a página inicial de antes?'}</DialogTitle>
                        <DialogDescription>
                            {confirm
                                ? `Quem entrar em ${prettyUrl(front.site_url)} vai ver o cardápio na hora. Hoje a página inicial mostra ${current}; isso fica guardado e volta se você desligar.`
                                : 'A página inicial volta a ser a que estava antes de você ligar esta opção. O cardápio continua no endereço dele.'}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose render={<Button type="button" variant="outline" />}>Cancelar</DialogClose>
                        <Button
                            type="button"
                            variant="brand"
                            disabled={busy}
                            onClick={() => send('/dashboard/paginas/inicial', { enable: !!confirm }, setBusy, () => setConfirm(null))}
                        >
                            <House />
                            {confirm ? 'Usar como página inicial' : 'Voltar a de antes'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Section>
    );
}

// ─── Elementor ──────────────────────────────────────────────────────────────

function ElementorSection({ elementor, index }: { elementor: ElementorInfo; index: number }) {
    return (
        <Section
            title={
                <span className="flex flex-wrap items-center gap-2">
                    Elementor
                    {elementor.active ? (
                        <Badge variant="success">Ativo{elementor.version ? ` · versão ${elementor.version}` : ''}</Badge>
                    ) : elementor.installed ? (
                        <Badge variant="warning">Desativado</Badge>
                    ) : (
                        <Badge variant="secondary">Não instalado</Badge>
                    )}
                </span>
            }
            description={
                elementor.active
                    ? 'No editor do Elementor, procure a categoria “DROPE Delivery”. Cada widget tem cores, fontes e espaçamentos próprios.'
                    : 'Com o Elementor (grátis), você monta as páginas arrastando e soltando, com os widgets do DROPE Delivery.'
            }
            className="animate-fade-up stagger"
            style={{ '--i': index } as CSSProperties}
        >
            {!elementor.active && (
                <div className="mb-4 flex flex-col gap-3 rounded-xl bg-muted/60 p-4 sm:flex-row sm:items-center">
                    <p className="min-w-0 flex-1 text-sm leading-relaxed text-muted-foreground">
                        {elementor.installed
                            ? 'O Elementor está instalado, mas desativado. Ative para usar os widgets abaixo.'
                            : 'Não usa o Elementor? Tudo bem: os mesmos itens existem como blocos do editor do WordPress e como shortcodes.'}
                    </p>
                    {elementor.activate_url && (
                        <Button variant="outline" nativeButton={false} render={<a href={elementor.activate_url} />}>
                            <Power /> Ativar o Elementor
                        </Button>
                    )}
                    {elementor.install_url && (
                        <Button variant="outline" nativeButton={false} render={<a href={elementor.install_url} target="_blank" rel="noreferrer" />}>
                            <Plug /> Instalar o Elementor
                        </Button>
                    )}
                </div>
            )}

            <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">Widgets</p>
            <ul className="mt-2 grid grid-cols-1 gap-x-4 gap-y-2.5 sm:grid-cols-2">
                {elementor.widgets.map((w) => (
                    <li key={w.title} className="flex items-start gap-2.5">
                        <span className={cn('mt-0.5 flex size-4 shrink-0 items-center justify-center rounded-full', elementor.active ? 'bg-success text-success-foreground' : 'bg-muted text-muted-foreground')}>
                            <Check className="size-2.5" strokeWidth={3.5} />
                        </span>
                        <span className="min-w-0">
                            <span className="block text-sm font-medium text-foreground">{w.title}</span>
                            <span className="block text-xs leading-snug text-muted-foreground">{w.description}</span>
                        </span>
                    </li>
                ))}
            </ul>

            <p className="mt-5 text-xs font-semibold tracking-wide text-muted-foreground uppercase">Tags dinâmicas</p>
            <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                Em qualquer texto ou link do Elementor, clique no ícone de dados dinâmicos e escolha uma destas. Elas mudam sozinhas quando você muda o painel.
            </p>
            <div className="mt-2.5 flex flex-wrap gap-1.5">
                {elementor.tags.map((t) => (
                    <Badge key={t} variant="outline" className="h-7 px-2.5">
                        {t}
                    </Badge>
                ))}
            </div>
        </Section>
    );
}

// ─── Blocos e shortcodes ────────────────────────────────────────────────────

function EmbedsSection({ embeds, legacy, index }: { embeds: Embed[]; legacy: LegacyShortcode[]; index: number }) {
    return (
        <Section
            title="Blocos e shortcodes"
            description="Coloque partes da loja em qualquer página ou post. No editor de blocos, procure por “DROPE Delivery”; em outros construtores, cole o shortcode."
            flush
            className="animate-fade-up stagger overflow-hidden"
            style={{ '--i': index } as CSSProperties}
        >
            <ul className="mt-1 divide-y divide-border border-t border-border">
                {embeds.map((e) => {
                    const Icon = EMBED_ICONS[e.icon] ?? Store;
                    const code = `[${e.shortcode}]`;
                    return (
                        <li key={e.key} className="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-start">
                            <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-muted text-foreground">
                                <Icon className="size-4.5" />
                            </span>
                            <div className="min-w-0 flex-1">
                                <p className="text-sm font-semibold text-foreground">{e.title}</p>
                                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">{e.description}</p>
                                {e.attributes.length > 0 && (
                                    <ul className="mt-2 space-y-1">
                                        {e.attributes.map((a) => (
                                            <li key={a.name} className="text-xs leading-relaxed text-muted-foreground">
                                                <code className="rounded bg-muted px-1 py-0.5 font-mono text-[11px] text-foreground">{a.name}</code> {a.description}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {e.example !== code && (
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        Exemplo: <code className="font-mono text-[11px] break-words text-foreground">{e.example}</code>
                                    </p>
                                )}
                                <p className="mt-1.5 text-[11px] text-muted-foreground">
                                    Bloco: <span className="font-medium text-foreground">{e.title}</span> <span className="font-mono">({e.block})</span>
                                </p>
                            </div>
                            <div className="flex shrink-0 items-center gap-1.5 self-start rounded-lg border border-border bg-muted/40 py-1 pr-1 pl-2.5">
                                <code className="font-mono text-xs text-foreground">{code}</code>
                                <Button type="button" variant="ghost" size="icon-xs" aria-label={`Copiar ${code}`} onClick={() => copy(code, 'Shortcode copiado!')}>
                                    <Copy />
                                </Button>
                            </div>
                        </li>
                    );
                })}
            </ul>

            {legacy.length > 0 && (
                <details className="group border-t border-border">
                    <summary className="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-3.5 text-sm font-medium text-foreground hover:bg-muted/40 [&::-webkit-details-marker]:hidden">
                        <span>
                            Shortcodes da versão 2.x <span className="font-normal text-muted-foreground">(continuam funcionando)</span>
                        </span>
                        <ChevronDown className="size-4 text-muted-foreground transition-transform group-open:rotate-180" />
                    </summary>
                    <ul className="divide-y divide-border border-t border-border">
                        {legacy.map((l) => (
                            <li key={l.shortcode} className="flex flex-col gap-1 px-5 py-3 sm:flex-row sm:items-center sm:gap-4">
                                <code className="w-fit shrink-0 rounded bg-muted px-1.5 py-0.5 font-mono text-xs text-foreground">{l.example}</code>
                                <p className="min-w-0 flex-1 text-xs leading-relaxed text-muted-foreground">
                                    {l.description}
                                    {l.equivalent && <span className="text-foreground"> Igual a “{l.equivalent}”.</span>}
                                </p>
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </Section>
    );
}

// ─── Tela ───────────────────────────────────────────────────────────────────

export default function Pages() {
    const props = usePage<Props>().props;
    const { pages, elementor, embeds, legacy, theme, recommended_builder: recommended } = props;
    const [busy, setBusy] = useState(false);

    const missing = pages.filter((p) => p.state === 'missing' || p.state === 'deleted');

    return (
        <OwnerLayout title="Páginas e Elementor">
            <PageHeader
                title="Páginas e Elementor"
                description="As páginas da sua loja no site: crie com um clique, edite no Elementor ou no editor de blocos e coloque partes da loja em qualquer página."
                actions={
                    missing.length > 0 && (
                        <Button variant="brand" disabled={busy} onClick={() => send('/dashboard/paginas/todas', { builder: recommended }, setBusy)}>
                            <WandSparkles />
                            {busy ? 'Criando…' : missing.length > 1 ? 'Criar as duas páginas' : 'Criar a página que falta'}
                        </Button>
                    )
                }
            >
                <div className="flex flex-wrap gap-2">
                    <Badge variant="outline" className="h-7 px-3">
                        <LayoutTemplate /> Elementor: {elementor.active ? 'ativo' : elementor.installed ? 'desativado' : 'não instalado'}
                    </Badge>
                    {theme.name && (
                        <Badge variant="outline" className="h-7 px-3">
                            Tema: {theme.name}
                        </Badge>
                    )}
                </div>
            </PageHeader>

            <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_300px] lg:items-start">
                <div className="grid min-w-0 grid-cols-1 gap-5">
                    {pages.map((page, i) => (
                        <PageCard key={page.key} page={page} index={i} props={props} />
                    ))}
                    <FrontPageSection props={props} index={pages.length + 1} />
                    <ElementorSection elementor={elementor} index={pages.length + 2} />
                    <EmbedsSection embeds={embeds} legacy={legacy} index={pages.length + 3} />
                </div>

                <aside className="animate-fade-up stagger space-y-4 lg:sticky lg:top-24" style={{ '--i': 2 } as CSSProperties}>
                    <div className="rounded-2xl bg-info-soft p-4 text-sm leading-relaxed text-info-text">
                        <div className="flex items-center gap-2 font-semibold">
                            <Lightbulb className="size-4" />
                            Dicas
                        </div>
                        <ul className="mt-2 list-disc space-y-1.5 pl-5 opacity-90">
                            <li>O endereço da página Cardápio é o link da sua loja: divulgue no Instagram, no WhatsApp e no Google.</li>
                            <li>“Tela cheia” deixa a loja com cara de aplicativo no celular.</li>
                            <li>Trocou de tema ou de construtor? Use “Refazer a página”: o endereço continua o mesmo.</li>
                        </ul>
                    </div>
                    <div className="rounded-2xl border border-border bg-card p-4">
                        <p className="text-sm font-semibold text-foreground">Produtos, preços e horários</p>
                        <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                            Tudo o que a loja mostra vem do painel do DROPE Delivery. Mudou aqui, muda na página na hora, sem editar nada no site.
                        </p>
                    </div>
                </aside>
            </div>
        </OwnerLayout>
    );
}
