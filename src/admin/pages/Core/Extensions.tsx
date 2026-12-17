/**
 * Extensões e licenças: o DROPE Delivery PRO, as extensões oficiais (por
 * categoria), o pacote Completo, extensões de outros desenvolvedores e a
 * licença de cada um NESTA loja.
 *
 * Os cartões de licença vêm dos próprios plugins pagos (filtro
 * drope_delivery_license_cards): o plugin grátis não fala com servidor de
 * licença nenhum.
 */
import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    BadgeCheck,
    BellRing,
    Check,
    Clock,
    Code2,
    Crown,
    ExternalLink,
    History,
    KeyRound,
    Layers,
    Lock,
    Mail,
    Plug,
    Puzzle,
    RefreshCw,
    ShieldCheck,
    Sparkles,
    Store,
    Unplug,
} from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { Field, PageHeader, Section, Segmented } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { toast } from '@/components/ui/toast-notification';
import { getIcon } from '@/app/icons';
import { longDate, parseISODate, timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';

// ─── Tipos (ExtensionsController + DropeLicensing\License::card) ────────────

interface ModuleItem {
    key: string;
    title: string;
    icon: string;
    active: boolean;
    bullets: string[];
}

interface Product {
    key: string;
    name: string;
    description: string;
    url: string;
    installed: boolean;
    active: boolean;
    registered: boolean;
    licensed: boolean;
    version: string | null;
    modules: ModuleItem[];
    kind: 'pro' | 'addon';
    /** Grupo na vitrine (Modules::CATEGORIES). */
    category: string;
    /** false = ainda não está à venda ("Em breve"). */
    released: boolean;
}

interface ThirdParty {
    id: string;
    name: string;
    version: string;
    author: string;
    url: string;
    licensed: boolean;
}

type LicenseStatus = 'inactive' | 'valid' | 'grace' | 'pending' | 'moved' | 'invalid';
type LicenseMode = 'key' | 'plan';

interface LicenseCard {
    id: string;
    name: string;
    version: string;
    status: LicenseStatus;
    usable: boolean;
    mode: '' | LicenseMode;
    modes: LicenseMode[];
    key_hint: string;
    email: string;
    title: string;
    expires_at: string;
    support_until: string;
    renew_url: string | null;
    message: string;
    checked_at: string | null;
    grace_until: string | null;
    buy_url: string;
    account_url?: string;
    route: string;
    legacy: boolean;
}

interface Props {
    products: Product[];
    third_party: ThirdParty[];
    rejected: string[];
    plugins_url: string;
    store_url: string;
    bundle_url: string;
    categories: Record<string, string>;
    licenses: LicenseCard[];
}

// ─── Apoio ──────────────────────────────────────────────────────────────────

type Step = 'soon' | 'buy' | 'activate_plugin' | 'license' | 'ready';

function stepOf(p: Product): Step {
    if (p.licensed) return 'ready';
    if (p.active) return 'license';
    if (p.installed) return 'activate_plugin';
    return p.released ? 'buy' : 'soon';
}

/** Uma frase por grupo da vitrine (o nome do grupo vem do servidor). */
const CATEGORY_HINTS: Record<string, string> = {
    fidelizacao: 'Para o cliente voltar e pedir de novo.',
    vendas: 'Mais pedidos, mais alcance e menos venda perdida.',
    operacao: 'Cozinha e salão mais rápidos.',
    integracoes: 'A loja conversa com outros sistemas.',
};

/** Pasta do plugin = id da extensão e do cartão de licença. */
function pluginId(p: Product): string {
    return p.kind === 'pro' ? 'drope-delivery-pro' : p.key;
}

const STATUS: Record<
    LicenseStatus,
    {
        label: string;
        variant: 'success' | 'warning' | 'danger' | 'info' | 'secondary';
    }
> = {
    valid: { label: 'Valendo', variant: 'success' },
    grace: { label: 'Sem confirmação', variant: 'warning' },
    pending: { label: 'Confirmando', variant: 'info' },
    moved: { label: 'Endereço mudou', variant: 'warning' },
    invalid: { label: 'Não está valendo', variant: 'danger' },
    inactive: { label: 'Sem licença', variant: 'secondary' },
};

function fmtDate(value: string, empty: string): string {
    if (!value) return empty;
    if (value === 'none') return 'Sem suporte';
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return longDate(parseISODate(value));
    return value;
}

function isPast(value: string): boolean {
    return /^\d{4}-\d{2}-\d{2}$/.test(value) && parseISODate(value).getTime() + 86_400_000 < Date.now();
}

function withUtm(url: string, content: string): string {
    try {
        const u = new URL(url);
        if (!u.searchParams.has('utm_source')) u.searchParams.set('utm_source', 'drope-delivery');
        u.searchParams.set('utm_medium', 'painel');
        u.searchParams.set('utm_content', content);
        return u.toString();
    } catch {
        return url;
    }
}

function scrollToCard(id: string) {
    const el = document.getElementById(`licenca-${id}`);
    if (!el) return;
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    el.querySelector<HTMLInputElement>('input')?.focus({ preventScroll: true });
}

// ─── Licença ────────────────────────────────────────────────────────────────

function Detail({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-[0.7rem] font-medium tracking-wide text-muted-foreground uppercase">{label}</dt>
            <dd className="mt-0.5 text-sm font-medium break-words text-foreground">{children}</dd>
        </div>
    );
}

function Callout({ tone, icon: Icon, children }: { tone: 'warning' | 'danger' | 'info'; icon: typeof AlertTriangle; children: ReactNode }) {
    const tones = {
        warning: 'border-warning/25 bg-warning-soft text-warning-text',
        danger: 'border-danger/25 bg-danger-soft text-danger-text',
        info: 'border-info/25 bg-info-soft text-info-text',
    };
    return (
        <div className={cn('flex items-start gap-2.5 rounded-xl border px-3.5 py-3 text-sm leading-relaxed', tones[tone])}>
            <Icon className="mt-0.5 size-4 shrink-0" />
            <div className="min-w-0">{children}</div>
        </div>
    );
}

function ActivationForm({ card, autoFocus = false }: { card: LicenseCard; autoFocus?: boolean }) {
    const modes = card.modes.length ? card.modes : (['key'] as LicenseMode[]);
    const form = useForm({
        mode: modes[0] as LicenseMode,
        key: '',
        email: card.email ?? '',
    });
    const plan = form.data.mode === 'plan';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(card.route, {
            preserveScroll: true,
            onSuccess: () => form.reset('key'),
        });
    };

    return (
        <form onSubmit={submit} className="space-y-4" noValidate>
            {modes.length > 1 && (
                <Segmented
                    value={form.data.mode}
                    onChange={(v) => {
                        form.setData('mode', v);
                        form.clearErrors();
                    }}
                    options={[
                        { value: 'key', label: 'Chave de licença', icon: KeyRound },
                        { value: 'plan', label: 'Plano DROPE', icon: Crown },
                    ]}
                />
            )}

            {plan ? (
                <Field
                    label="E-mail da sua conta na DROPE"
                    htmlFor={`${card.id}-email`}
                    error={form.errors.email}
                    hint="Para quem assina um plano DROPE: a licença vale enquanto o plano estiver ativo."
                >
                    <Input
                        id={`${card.id}-email`}
                        autoFocus={autoFocus}
                        type="email"
                        autoComplete="email"
                        placeholder="voce@sualoja.com.br"
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                        aria-invalid={!!form.errors.email}
                    />
                </Field>
            ) : (
                <div className="grid gap-4 sm:grid-cols-[1.4fr_1fr]">
                    <Field
                        label="Chave da licença"
                        htmlFor={`${card.id}-key`}
                        error={form.errors.key}
                        hint="Está no e-mail da compra e em Minha conta, na DROPE."
                    >
                        <Input
                            id={`${card.id}-key`}
                            autoFocus={autoFocus}
                            className="font-mono tracking-wide"
                            autoComplete="off"
                            spellCheck={false}
                            placeholder="XXXXXXXX-XXXXXXXX-XXXXXXXX"
                            value={form.data.key}
                            onChange={(e) => form.setData('key', e.target.value)}
                            aria-invalid={!!form.errors.key}
                        />
                    </Field>
                    <Field label="E-mail da compra" optional htmlFor={`${card.id}-kemail`} error={form.errors.email}>
                        <Input
                            id={`${card.id}-kemail`}
                            type="email"
                            autoComplete="email"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                        />
                    </Field>
                </div>
            )}

            {form.errors.mode && <p className="text-sm font-medium text-danger-text">{form.errors.mode}</p>}

            <div className="flex flex-wrap items-center gap-2">
                <Button type="submit" variant="brand" disabled={form.processing || (plan ? !form.data.email.trim() : !form.data.key.trim())}>
                    {form.processing ? <RefreshCw className="animate-spin" /> : <ShieldCheck />}
                    {form.processing ? 'Ativando…' : 'Ativar licença'}
                </Button>
                {card.buy_url && (
                    <Button
                        render={<a href={withUtm(card.buy_url, `licenca-${card.id}`)} target="_blank" rel="noopener noreferrer" />}
                        nativeButton={false}
                        variant="ghost"
                    >
                        Não tem licença? Comprar
                        <ExternalLink className="opacity-60" />
                    </Button>
                )}
            </div>
        </form>
    );
}

function LicensePanel({ card, highlight, defaultOpen }: { card: LicenseCard; highlight: boolean; defaultOpen: boolean }) {
    const meta = STATUS[card.status] ?? STATUS.inactive;
    const needsForm = card.status === 'inactive' || card.status === 'invalid';
    // Sem licença: uma linha com "Ativar licença"; o formulário abre ao clicar (ou já aberto se é a única).
    const [open, setOpen] = useState<null | 'auto' | 'click'>(defaultOpen || highlight ? 'auto' : null);
    useEffect(() => {
        if (highlight) setOpen((o) => o ?? 'auto');
    }, [highlight]);
    const collapsed = card.status === 'inactive' && open === null;
    const [busy, setBusy] = useState<null | 'verify' | 'remove'>(null);
    const [removeFailed, setRemoveFailed] = useState(false);
    const expired = isPast(card.expires_at);

    const verify = () => {
        setBusy('verify');
        router.post(`${card.route}/verificar`, {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    const remove = (force: boolean) => {
        const message = force
            ? 'Remover a licença desta loja sem liberar no servidor? Para usar a licença em outra loja depois, fale com a DROPE.'
            : `Desativar a licença do ${card.name} nesta loja? Os recursos dele param aqui e a licença fica livre para outra loja.`;
        toast.confirm(message, () => {
            setBusy('remove');
            router.visit(card.route, {
                method: 'delete',
                data: force ? { force: 1 } : {},
                preserveScroll: true,
                onError: () => setRemoveFailed(true),
                onSuccess: () => setRemoveFailed(false),
                onFinish: () => setBusy(null),
            });
        });
    };

    return (
        <article
            id={`licenca-${card.id}`}
            className={cn(
                'scroll-mt-24 rounded-2xl border bg-card transition-shadow duration-500',
                highlight ? 'border-brand/50 ring-4 ring-brand/15' : 'border-border',
            )}
        >
            <header className={cn('flex flex-wrap items-center gap-3 px-5 py-4', !collapsed && 'border-b border-border')}>
                <span
                    className={cn(
                        'flex size-10 shrink-0 items-center justify-center rounded-xl',
                        card.usable ? 'bg-success-soft text-success-text' : 'bg-muted text-muted-foreground',
                    )}
                >
                    {card.usable ? <BadgeCheck className="size-5" /> : <KeyRound className="size-5" />}
                </span>
                <div className="min-w-0 flex-1">
                    {/* Sem cortar: no celular o nome de toda extensão começava igual ("DROPE Delivery ..."). */}
                    <h3 className="text-[0.95rem] font-semibold break-words text-foreground">{card.name}</h3>
                    <p className="text-xs text-muted-foreground">Versão {card.version} · licença desta loja</p>
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                    {card.legacy && card.status !== 'inactive' && (
                        <Badge variant="outline">
                            <History />
                            Do DROPE Delivery 2.x
                        </Badge>
                    )}
                    <Badge variant={meta.variant}>
                        {card.status === 'pending' ? <RefreshCw className="animate-spin" /> : card.usable ? <Check /> : <Lock />}
                        {meta.label}
                    </Badge>
                    {collapsed && (
                        <Button variant="brand" size="sm" className="ml-1" onClick={() => setOpen('click')} aria-expanded={false}>
                            <ShieldCheck />
                            Ativar licença
                        </Button>
                    )}
                </div>
            </header>

            {!collapsed && (
                <div className="space-y-4 p-5">
                    {card.status === 'grace' && (
                        <Callout tone="warning" icon={AlertTriangle}>
                            Não conseguimos confirmar a licença no servidor da DROPE agora
                            {card.grace_until ? (
                                <>
                                    . Os recursos seguem liberados até <strong>{longDate(card.grace_until)}</strong>.
                                </>
                            ) : (
                                '.'
                            )}{' '}
                            Tentamos de novo sozinhos
                            {card.message ? ` (${card.message})` : ''}.
                        </Callout>
                    )}
                    {card.status === 'pending' && (
                        <Callout tone="info" icon={RefreshCw}>
                            Trouxemos a licença do DROPE Delivery 2.x deste site. Estamos confirmando com a DROPE: em instantes ela aparece como
                            valendo.
                        </Callout>
                    )}
                    {card.status === 'moved' && (
                        <Callout tone="warning" icon={AlertTriangle}>
                            O endereço deste site mudou desde a ativação. Clique em <strong>Verificar agora</strong> para ativar a licença no endereço
                            novo
                            {card.grace_until ? <> (os recursos seguem liberados até {longDate(card.grace_until)})</> : null}.
                        </Callout>
                    )}
                    {card.status === 'invalid' && (
                        <Callout tone="danger" icon={Lock}>
                            <p>
                                {expired ? 'A licença venceu.' : 'A licença não está valendo nesta loja.'}
                                {card.message ? ` ${card.message}` : ''}
                            </p>
                            {card.renew_url && (
                                <a
                                    href={withUtm(card.renew_url, `renovar-${card.id}`)}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="mt-1 inline-flex items-center gap-1 font-semibold underline underline-offset-2"
                                >
                                    Renovar a licença <ExternalLink className="size-3.5" />
                                </a>
                            )}
                        </Callout>
                    )}

                    {card.status !== 'inactive' && (
                        <dl className="grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-4">
                            <Detail label={card.mode === 'plan' ? 'Plano DROPE' : 'Chave'}>
                                {card.mode === 'plan' ? (
                                    <span className="inline-flex items-center gap-1.5">
                                        <Mail className="size-3.5 text-muted-foreground" />
                                        {card.email}
                                    </span>
                                ) : (
                                    <span className="font-mono tracking-wider">{card.key_hint || '—'}</span>
                                )}
                            </Detail>
                            <Detail label="Vencimento">{fmtDate(card.expires_at, 'Sem vencimento')}</Detail>
                            <Detail label="Suporte e atualizações">
                                {fmtDate(card.support_until, card.mode === 'plan' ? 'Com o plano' : 'Ilimitado')}
                            </Detail>
                            <Detail label="Conferida">{card.checked_at ? timeAgo(card.checked_at) : 'Ainda não'}</Detail>
                        </dl>
                    )}

                    {needsForm ? (
                        <div className={cn(card.status !== 'inactive' && 'border-t border-border pt-4')}>
                            {card.status === 'inactive' && (
                                <p className="mb-4 text-sm leading-relaxed text-muted-foreground">
                                    Ative a licença para liberar o {card.name} nesta loja. Em rede (multisite), cada loja ativa a própria.
                                </p>
                            )}
                            <ActivationForm card={card} autoFocus={open === 'click'} />
                        </div>
                    ) : (
                        <div className="flex flex-wrap items-center gap-2 border-t border-border pt-4">
                            <Button variant="outline" size="sm" onClick={verify} disabled={busy !== null}>
                                <RefreshCw className={cn(busy === 'verify' && 'animate-spin')} />
                                Verificar agora
                            </Button>
                            <Button variant="ghost" size="sm" onClick={() => remove(false)} disabled={busy !== null}>
                                <Unplug />
                                Desativar nesta loja
                            </Button>
                            {removeFailed && (
                                <Button variant="destructive" size="sm" onClick={() => remove(true)} disabled={busy !== null}>
                                    Remover mesmo assim
                                </Button>
                            )}
                            {card.title && <span className="ml-auto text-xs text-muted-foreground">{card.title}</span>}
                        </div>
                    )}
                    {card.status === 'invalid' && (
                        <div className="flex justify-end">
                            <Button variant="ghost" size="xs" onClick={() => remove(false)} disabled={busy !== null}>
                                Tirar esta licença da loja
                            </Button>
                        </div>
                    )}
                </div>
            )}
        </article>
    );
}

// ─── Produtos ───────────────────────────────────────────────────────────────

function ModuleChip({ module, unlocked, soon, focused }: { module: ModuleItem; unlocked: boolean; soon: boolean; focused?: boolean }) {
    const Icon = getIcon(module.icon);
    return (
        <li
            className={cn(
                'flex items-center gap-2.5 rounded-xl border px-3 py-2 text-[0.8rem] font-medium',
                unlocked ? 'border-success/25 bg-success-soft/50 text-foreground' : 'border-border bg-card text-foreground',
                focused && 'ring-2 ring-brand/40',
            )}
        >
            <Icon className={cn('size-4 shrink-0', unlocked ? 'text-success-text' : 'text-muted-foreground')} />
            <span className="min-w-0 flex-1 truncate">{module.title}</span>
            {unlocked ? (
                <Check className="size-3.5 shrink-0 text-success-text" strokeWidth={3} />
            ) : soon ? (
                <span className="shrink-0 rounded-full bg-muted px-1.5 py-0.5 text-[10px] font-semibold text-muted-foreground">em breve</span>
            ) : (
                <Lock className="size-3.5 shrink-0 text-muted-foreground/70" />
            )}
        </li>
    );
}

function ProductCta({ product, pluginsUrl, size = 'default' }: { product: Product; pluginsUrl: string; size?: 'default' | 'lg' }) {
    const step = stepOf(product);
    const pro = product.kind === 'pro';

    if (step === 'ready') {
        return (
            <Badge variant="success" className="h-8 px-3 text-[0.8rem]">
                <BadgeCheck />
                Ativo nesta loja{product.version ? ` · v${product.version}` : ''}
            </Badge>
        );
    }
    if (step === 'license') {
        return (
            <Button variant="brand" size={size} onClick={() => scrollToCard(pluginId(product))}>
                <KeyRound />
                Ativar a licença
            </Button>
        );
    }
    if (step === 'activate_plugin') {
        return (
            <Button render={<a href={pluginsUrl} />} nativeButton={false} variant="brand" size={size}>
                <Plug />
                Ativar o plugin
            </Button>
        );
    }
    if (step === 'soon') {
        // Ainda não está à venda: a lista de espera na DROPE mede o interesse e avisa no lançamento.
        return (
            <>
                <Badge variant="secondary" className="h-8 px-3 text-[0.8rem]">
                    <Clock />
                    Em breve
                </Badge>
                <Button
                    render={<a href={withUtm(product.url, `aviso-${product.key}`)} target="_blank" rel="noopener noreferrer" />}
                    nativeButton={false}
                    variant="ghost"
                    size="sm"
                >
                    <BellRing />
                    Quero ser avisado
                </Button>
            </>
        );
    }
    return (
        <Button
            render={<a href={withUtm(product.url, product.key)} target="_blank" rel="noopener noreferrer" />}
            nativeButton={false}
            variant={pro ? 'brand' : 'default'}
            size={size}
        >
            <Sparkles />
            {pro ? 'Quero o PRO' : 'Comprar extensão'}
            <ExternalLink className="opacity-70" />
        </Button>
    );
}

function stepHint(product: Product): string | null {
    switch (stepOf(product)) {
        case 'activate_plugin':
            return 'Instalado neste site: falta ativar em Plugins.';
        case 'license':
            return 'Plugin ativo: falta a licença desta loja.';
        case 'buy':
            return product.kind === 'pro' ? 'Compre, instale e ative a licença. Seus pedidos e clientes continuam aqui.' : null;
        default:
            return null;
    }
}

function ProHero({
    product,
    pluginsUrl,
    highlight,
    focusModule,
}: {
    product: Product;
    pluginsUrl: string;
    highlight: boolean;
    focusModule: string | null;
}) {
    const ready = stepOf(product) === 'ready';
    const active = product.modules.filter((m) => m.active).length;
    const hint = stepHint(product);

    return (
        <section
            id="produto-pro"
            className={cn(
                'relative scroll-mt-24 overflow-hidden rounded-3xl border bg-card animate-fade-up',
                highlight ? 'border-brand/50 ring-4 ring-brand/15' : 'border-border',
            )}
        >
            <div className="bg-dots-pattern pointer-events-none absolute inset-0 opacity-40" aria-hidden />
            <div className="relative grid gap-8 p-6 sm:p-8 lg:grid-cols-[1fr_1.15fr] lg:p-10">
                <div className="flex flex-col">
                    <span className="bg-ink-gradient inline-flex h-7 w-fit items-center gap-1.5 rounded-full px-3 text-xs font-bold text-white">
                        <Crown className="size-3.5 text-brand" />
                        DROPE Delivery PRO
                    </span>
                    <h2 className="mt-5 text-2xl leading-tight font-bold tracking-tight text-foreground sm:text-3xl">
                        {ready ? 'O PRO está ligado nesta loja.' : 'Tudo do DROPE Delivery SaaS, no seu WordPress.'}
                    </h2>
                    <p className="mt-3 max-w-xl text-[0.95rem] leading-relaxed text-muted-foreground">{product.description}</p>

                    <div className="mt-6 flex flex-wrap items-center gap-2.5">
                        <ProductCta product={product} pluginsUrl={pluginsUrl} size="lg" />
                        {!ready && stepOf(product) === 'buy' && (
                            <span className="text-xs text-muted-foreground">
                                Já tem licença do DROPE Delivery 2.x ou o plano DROPE? Ela vale no PRO.
                            </span>
                        )}
                    </div>
                    {hint && stepOf(product) !== 'buy' && <p className="mt-3 text-xs text-muted-foreground">{hint}</p>}

                    <ul className="mt-auto grid gap-2 pt-8 text-[0.8rem] text-muted-foreground sm:grid-cols-3">
                        {[
                            { icon: Store, text: 'Seus dados no seu site' },
                            { icon: KeyRound, text: 'Licença por loja' },
                            { icon: RefreshCw, text: 'Atualização pelo painel' },
                        ].map((item) => (
                            <li key={item.text} className="flex items-center gap-2">
                                <item.icon className="size-4 text-brand-text" />
                                {item.text}
                            </li>
                        ))}
                    </ul>
                </div>

                <div>
                    <div className="mb-3 flex items-baseline justify-between gap-2">
                        <p className="text-sm font-semibold text-foreground">O que o PRO libera</p>
                        <p className="text-xs text-muted-foreground tabular-nums">
                            {ready ? `${active} de ${product.modules.length} prontos` : `${product.modules.length} recursos`}
                        </p>
                    </div>
                    <ul className="grid gap-2 sm:grid-cols-2">
                        {product.modules.map((m) => (
                            <ModuleChip key={m.key} module={m} unlocked={m.active} soon={ready && !m.active} focused={focusModule === m.key} />
                        ))}
                    </ul>
                </div>
            </div>
        </section>
    );
}

function AddonCard({
    product,
    pluginsUrl,
    highlight,
    focusModule,
    index,
}: {
    product: Product;
    pluginsUrl: string;
    highlight: boolean;
    focusModule: string | null;
    index: number;
}) {
    const step = stepOf(product);
    const ready = step === 'ready';
    const hint = stepHint(product);
    const Icon = getIcon(product.modules[0]?.icon ?? 'Puzzle');
    // Extensão de um recurso só: os pontos fortes dele vendem mais que um chip repetindo o nome.
    const single = product.modules.length === 1 ? product.modules[0] : null;

    return (
        <article
            id={`produto-${product.key}`}
            className={cn(
                'stagger flex scroll-mt-24 flex-col rounded-2xl border bg-card p-5 animate-fade-up',
                highlight || (single && focusModule === single.key) ? 'border-brand/50 ring-4 ring-brand/15' : 'border-border',
            )}
            style={{ ['--i' as string]: index }}
        >
            <div className="flex items-start gap-3">
                <span
                    className={cn(
                        'flex size-11 shrink-0 items-center justify-center rounded-2xl',
                        ready
                            ? 'bg-success-soft text-success-text'
                            : step === 'soon'
                              ? 'bg-muted text-muted-foreground'
                              : 'bg-violet-soft text-violet-text',
                    )}
                >
                    <Icon className="size-5" />
                </span>
                <div className="min-w-0 flex-1">
                    <h3 className="text-[0.95rem] font-semibold text-foreground">{product.name.replace(/^DROPE Delivery\s*/, '')}</h3>
                    <p className="mt-1 text-[0.8rem] leading-relaxed text-muted-foreground">{product.description}</p>
                </div>
            </div>

            {single && single.bullets.length > 0 ? (
                <ul className="mt-4 grid gap-1.5">
                    {single.bullets.map((b) => (
                        <li key={b} className="flex items-start gap-2 text-[0.8rem] text-foreground">
                            <Check
                                className={cn('mt-0.5 size-3.5 shrink-0', ready ? 'text-success-text' : 'text-muted-foreground')}
                                strokeWidth={3}
                            />
                            {b}
                        </li>
                    ))}
                </ul>
            ) : (
                <ul className="mt-4 grid gap-1.5">
                    {product.modules.map((m) => (
                        <ModuleChip key={m.key} module={m} unlocked={m.active} soon={ready && !m.active} focused={focusModule === m.key} />
                    ))}
                </ul>
            )}

            <div className="mt-auto flex flex-wrap items-center gap-2 pt-5">
                <ProductCta product={product} pluginsUrl={pluginsUrl} />
                {hint && <span className="text-xs text-muted-foreground">{hint}</span>}
            </div>
        </article>
    );
}

/** O pacote com o PRO e todas as extensões: a melhor oferta da loja. */
function BundleBanner({ url, count }: { url: string; count: number }) {
    return (
        <section id="produto-completo" className="bg-ink-gradient relative scroll-mt-24 overflow-hidden rounded-3xl text-white animate-fade-up">
            <div className="pointer-events-none absolute -top-24 -right-16 size-72 rounded-full bg-brand/25 blur-3xl" aria-hidden />
            <div className="relative flex flex-col gap-6 p-6 sm:p-8 lg:flex-row lg:items-center lg:justify-between">
                <div className="max-w-2xl">
                    <span className="inline-flex h-7 items-center gap-1.5 rounded-full bg-white/10 px-3 text-xs font-bold">
                        <Layers className="size-3.5 text-brand" />
                        DROPE Delivery Completo
                    </span>
                    <h2 className="mt-4 text-xl leading-tight font-bold tracking-tight sm:text-2xl">O PRO e todas as extensões, numa licença só.</h2>
                    <p className="mt-2 text-[0.9rem] leading-relaxed text-white/70">
                        {count > 1 ? `O PRO e as ${count} extensões` : 'O PRO e as extensões'} de fidelização, vendas, operação e integrações. Sai bem
                        mais em conta do que comprar uma por uma.
                    </p>
                </div>
                <Button
                    render={<a href={withUtm(url, 'completo')} target="_blank" rel="noopener noreferrer" />}
                    nativeButton={false}
                    variant="brand"
                    size="lg"
                    className="shrink-0"
                >
                    <Sparkles />
                    Conhecer o Completo
                    <ExternalLink className="opacity-70" />
                </Button>
            </div>
        </section>
    );
}

// ─── Página ─────────────────────────────────────────────────────────────────

export default function Extensions({ products, third_party, rejected, plugins_url, store_url, bundle_url, categories, licenses }: Props) {
    const { url } = usePage();
    const focusModule = useMemo(() => {
        const query = url.split('?')[1] ?? '';
        return new URLSearchParams(query).get('recurso');
    }, [url]);

    const pro = products.find((p) => p.kind === 'pro');
    const addons = useMemo(() => products.filter((p) => p.kind === 'addon'), [products]);
    // Vitrine por grupo, na ordem do servidor; extensão sem grupo conhecido vai para "Outras".
    const groups = useMemo(() => {
        const byCategory = new Map<string, Product[]>();
        for (const addon of addons) {
            const key = categories[addon.category] ? addon.category : 'outras';
            byCategory.set(key, [...(byCategory.get(key) ?? []), addon]);
        }
        const keys = [...Object.keys(categories), 'outras'].filter((k) => byCategory.has(k));
        return keys.map((key) => ({ key, label: categories[key] ?? 'Outras extensões', items: byCategory.get(key) ?? [] }));
    }, [addons, categories]);
    // O pacote só aparece quando está à venda (bundle_url) e com extensões à venda que a loja ainda não tem.
    const releasedAddons = addons.filter((p) => p.released).length;
    const showBundle = bundle_url !== '' && addons.some((p) => p.released && !p.licensed);
    const focusProduct = focusModule ? products.find((p) => p.modules.some((m) => m.key === focusModule)) : undefined;
    const focusTitle = focusProduct?.modules.find((m) => m.key === focusModule)?.title;
    const scrolled = useRef(false);

    // Veio de um cadeado ("Liberar"): leva até o produto que libera o recurso.
    useEffect(() => {
        if (!focusProduct || scrolled.current) return;
        scrolled.current = true;
        const target = focusProduct.kind === 'pro' ? 'produto-pro' : `produto-${focusProduct.key}`;
        const timer = window.setTimeout(() => document.getElementById(target)?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 250);
        return () => window.clearTimeout(timer);
    }, [focusProduct]);

    const pendingLicenses = licenses.filter((l) => !l.usable).length;
    const inactiveLicenses = licenses.filter((l) => l.status === 'inactive').length;
    // O PRO primeiro; depois os addons em ordem alfabética.
    const sortedLicenses = useMemo(
        () =>
            [...licenses].sort((a, b) =>
                a.id === 'drope-delivery-pro' ? -1 : b.id === 'drope-delivery-pro' ? 1 : a.name.localeCompare(b.name, 'pt-BR'),
            ),
        [licenses],
    );

    return (
        <OwnerLayout title="Extensões e licenças">
            <div className="mx-auto max-w-6xl">
                <PageHeader
                    title="Extensões e licenças"
                    description="O DROPE Delivery PRO e as extensões liberam mais recursos nesta loja. Cada loja ativa a própria licença."
                    actions={
                        <Button
                            render={<a href={withUtm(store_url, 'cabecalho')} target="_blank" rel="noopener noreferrer" />}
                            nativeButton={false}
                            variant="outline"
                        >
                            <Store />
                            Loja da DROPE
                            <ExternalLink className="opacity-60" />
                        </Button>
                    }
                />

                <div className="space-y-6">
                    {rejected.map((message) => (
                        <Callout key={message} tone="warning" icon={AlertTriangle}>
                            {message}
                        </Callout>
                    ))}

                    {focusProduct && focusTitle && stepOf(focusProduct) !== 'ready' && (
                        <div className="flex items-center gap-3 rounded-2xl border border-brand/30 bg-brand-soft px-4 py-3 text-sm text-brand-text animate-fade-up">
                            <Lock className="size-4 shrink-0" />
                            <p>
                                <strong>{focusTitle}</strong> faz parte do {focusProduct.name}
                                {stepOf(focusProduct) === 'soon' ? ', que chega em breve.' : '.'}
                            </p>
                        </div>
                    )}

                    {licenses.length > 0 && (
                        <Section
                            title="Licenças desta loja"
                            description={
                                pendingLicenses > 0
                                    ? `${pendingLicenses === 1 ? 'Uma licença precisa' : `${pendingLicenses} licenças precisam`} de atenção.`
                                    : 'Tudo certo: as licenças dos plugins pagos estão valendo.'
                            }
                            contentClassName="space-y-4"
                        >
                            {sortedLicenses.map((card) => (
                                <LicensePanel
                                    key={card.id}
                                    card={card}
                                    highlight={!!focusProduct && pluginId(focusProduct) === card.id && !card.usable}
                                    defaultOpen={inactiveLicenses === 1}
                                />
                            ))}
                        </Section>
                    )}

                    {pro && <ProHero product={pro} pluginsUrl={plugins_url} highlight={focusProduct?.key === pro.key} focusModule={focusModule} />}

                    {showBundle && <BundleBanner url={bundle_url} count={releasedAddons} />}

                    {groups.length > 0 && (
                        <div className="space-y-8 pt-2">
                            <div>
                                <h2 className="text-lg font-bold tracking-tight text-foreground">Extensões</h2>
                                <p className="mt-0.5 text-sm text-muted-foreground">
                                    Recursos à parte, para quem precisa: funcionam com ou sem o PRO. Pague só pelo que usar.
                                </p>
                            </div>
                            {groups.map((group) => (
                                <div key={group.key} id={`grupo-${group.key}`} className="scroll-mt-24">
                                    <div className="mb-3 flex flex-wrap items-baseline gap-x-3 gap-y-0.5">
                                        <h3 className="text-[0.95rem] font-semibold tracking-tight text-foreground">{group.label}</h3>
                                        {CATEGORY_HINTS[group.key] && (
                                            <p className="text-[0.8rem] text-muted-foreground">{CATEGORY_HINTS[group.key]}</p>
                                        )}
                                    </div>
                                    <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                                        {group.items.map((addon, i) => (
                                            <AddonCard
                                                key={addon.key}
                                                product={addon}
                                                pluginsUrl={plugins_url}
                                                highlight={focusProduct?.key === addon.key}
                                                focusModule={focusModule}
                                                index={i}
                                            />
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    <Section
                        title="Extensões de outros desenvolvedores"
                        description="Plugins de terceiros que se conectam ao DROPE Delivery."
                        flush={third_party.length > 0}
                    >
                        {third_party.length > 0 ? (
                            <ul className="divide-y divide-border">
                                {third_party.map((ext) => (
                                    <li key={ext.id} className="flex flex-wrap items-center gap-3 px-5 py-3.5">
                                        <span className="flex size-9 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                                            <Puzzle className="size-4" />
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-semibold text-foreground">
                                                {ext.name} <span className="font-normal text-muted-foreground">v{ext.version}</span>
                                            </p>
                                            {ext.author && (
                                                <p className="truncate text-xs text-muted-foreground">
                                                    por{' '}
                                                    {ext.url ? (
                                                        <a
                                                            href={ext.url}
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                            className="underline-offset-2 hover:underline"
                                                        >
                                                            {ext.author}
                                                        </a>
                                                    ) : (
                                                        ext.author
                                                    )}
                                                </p>
                                            )}
                                        </div>
                                        <Badge variant={ext.licensed ? 'success' : 'warning'}>{ext.licensed ? 'Ativo' : 'Sem licença'}</Badge>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <div className="flex items-start gap-3 text-sm text-muted-foreground">
                                <Code2 className="mt-0.5 size-4 shrink-0" />
                                <p className="leading-relaxed">
                                    Nenhuma instalada. Desenvolvedores podem criar extensões próprias: o DROPE Delivery tem ganchos para pedidos,
                                    telas novas no painel e encaixes nas telas existentes.
                                </p>
                            </div>
                        )}
                    </Section>

                    <p className="flex items-center justify-center gap-1.5 pb-2 text-center text-xs text-muted-foreground">
                        <Clock className="size-3.5" />
                        As licenças são conferidas em segundo plano, uma vez por dia. A loja nunca espera por isso.
                    </p>
                </div>
            </div>
        </OwnerLayout>
    );
}
