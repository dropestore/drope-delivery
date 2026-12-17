/**
 * Fidelização › Boas-vindas (grátis): quem ainda não pediu na loja vê um aviso
 * com o cupom do primeiro pedido (porte do módulo "welcome" do SaaS).
 *
 * O cupom é da área Clientes e Cupons: aqui só se escolhe um cupom ligado e
 * marcado como "Só no primeiro pedido". Props: Storefront\Controllers\WelcomeController.
 */
import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { Link, router } from '@inertiajs/react';
import { Braces, Copy, ExternalLink, Loader2, PartyPopper, Plus, Save, Sparkles, TicketPercent, TriangleAlert, X } from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { Field, PageHeader, Section, StickyActions, toneChip } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { toast } from '@/components/ui/toast-notification';
import { currentUrl } from '@/lib/inertia';
import { cn } from '@/lib/utils';
import { Callout, HintWithCount, SimpleSelect } from '@/pages/Owner/Store/settings/ui';

// ─── Tipos (WelcomeController) ──────────────────────────────────────────────

interface WelcomeConfig {
    enabled: boolean;
    coupon_id: number | null;
    title: string;
    message: string;
}

interface CouponOption {
    id: number;
    code: string;
    /** "10% de desconto", "R$ 5,00 no frete", "frete grátis" (o {desconto}). */
    label: string;
    /** Começa a valer nesta data ("Y-m-d"); até lá o aviso não aparece. */
    starts: string | null;
}

interface Selected {
    id: number;
    code: string;
    label: string;
    /** Por que o cupom salvo não serve mais (null = serve). */
    problem: string | null;
}

interface Props {
    config: WelcomeConfig;
    coupons: CouponOption[];
    selected: Selected | null;
    limits: { title: number; message: number };
    defaults: { title: string; message: string };
    store_url: string;
    coupons_href: string;
    coupons_list_href: string;
}

type Errors = Partial<Record<keyof WelcomeConfig, string>>;

const TOKENS: { token: string; label: string }[] = [
    { token: '{codigo}', label: 'código do cupom' },
    { token: '{desconto}', label: 'desconto' },
];

// ─── Apoio ──────────────────────────────────────────────────────────────────

function same(a: WelcomeConfig, b: WelcomeConfig): boolean {
    return a.enabled === b.enabled && a.coupon_id === b.coupon_id && a.title === b.title && a.message === b.message;
}

/** "2026-12-20" → "20/12". */
function dayMonth(ymd: string): string {
    const [, m, d] = ymd.split('-');
    return d && m ? `${d}/${m}` : ymd;
}

/** Troca {codigo} e {desconto} pelos valores do cupom (em destaque), como na loja. */
function renderMessage(message: string, code: string, discount: string): ReactNode[] {
    return message.split(/(\{codigo\}|\{desconto\})/g).map((part, i) => {
        if (part === '{codigo}') {
            return (
                <strong key={i} className="font-mono font-bold tracking-wide text-foreground">
                    {code}
                </strong>
            );
        }
        if (part === '{desconto}') {
            return (
                <strong key={i} className="font-semibold text-foreground">
                    {discount}
                </strong>
            );
        }
        return part;
    });
}

// ─── Partes ─────────────────────────────────────────────────────────────────

function Hero({
    enabled,
    savedEnabled,
    onChange,
    error,
}: {
    enabled: boolean;
    savedEnabled: boolean;
    onChange: (v: boolean) => void;
    error?: string;
}) {
    const pending = enabled !== savedEnabled;
    const sub = pending ? 'Salve para aplicar na loja' : enabled ? 'Os clientes novos já veem na loja' : 'Ligue para mostrar na loja';

    return (
        <section className="overflow-hidden rounded-3xl border border-border bg-card animate-fade-up">
            <div className="grid gap-5 p-5 sm:p-6 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center">
                <div className="flex items-start gap-4">
                    <span
                        className={cn(
                            'flex size-14 shrink-0 items-center justify-center rounded-2xl transition-colors duration-300',
                            savedEnabled ? 'bg-brand text-brand-foreground' : toneChip.brand,
                        )}
                    >
                        <Sparkles className="size-7" />
                    </span>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="text-xl font-bold tracking-tight text-foreground">Cupom de boas-vindas</h2>
                            {savedEnabled ? (
                                <Badge variant="success">
                                    <span className="size-1.5 rounded-full bg-success" aria-hidden />
                                    Ligado
                                </Badge>
                            ) : (
                                <Badge variant="secondary">Desligado</Badge>
                            )}
                        </div>
                        <p className="mt-1 max-w-xl text-sm leading-relaxed text-muted-foreground">
                            Mostra um cupom de desconto para quem ainda não pediu na loja. É o jeito mais simples de transformar visita em pedido.
                        </p>
                    </div>
                </div>

                <div className="flex flex-col gap-2 lg:w-72">
                    <label
                        htmlFor="ligar-boas-vindas"
                        className={cn(
                            'flex cursor-pointer items-center justify-between gap-4 rounded-2xl border p-4 transition-colors',
                            enabled ? 'border-success/30 bg-success-soft/60' : 'border-border bg-subtle',
                        )}
                    >
                        <span className="min-w-0">
                            <span className="block text-sm font-semibold text-foreground">{enabled ? 'Ligado na loja' : 'Desligado'}</span>
                            <span className={cn('block text-xs', pending ? 'font-medium text-brand-text' : 'text-muted-foreground')}>{sub}</span>
                        </span>
                        <Switch
                            id="ligar-boas-vindas"
                            checked={enabled}
                            onCheckedChange={(v) => onChange(v)}
                            aria-describedby={error ? 'ligar-boas-vindas-erro' : undefined}
                        />
                    </label>
                    {error && (
                        <p id="ligar-boas-vindas-erro" className="text-xs font-medium text-danger-text animate-fade-in">
                            {error}
                        </p>
                    )}
                </div>
            </div>
        </section>
    );
}

function HowItWorks() {
    const steps: ReactNode[] = [
        <>Quem ainda não pediu na loja, neste celular ou computador, vê um aviso com o cupom ao abrir o cardápio.</>,
        <>
            Com um toque em <strong>“Usar agora”</strong>, o cupom já fica guardado e entra sozinho no checkout.
        </>,
        <>O desconto vale só no primeiro pedido. Depois do pedido, ou se o cliente fechar o aviso, ele some.</>,
    ];
    return (
        <Section title="Como funciona para o cliente" description="Assim o cliente usa na sua loja online.">
            <ol className="grid gap-2.5 sm:grid-cols-3">
                {steps.map((step, i) => (
                    <li key={i} className="flex gap-3 rounded-xl bg-muted/60 p-3.5 sm:flex-col sm:gap-2.5">
                        <span
                            className={cn('flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-bold tabular', toneChip.brand)}
                        >
                            {i + 1}
                        </span>
                        <p className="text-sm leading-relaxed text-foreground">{step}</p>
                    </li>
                ))}
            </ol>
        </Section>
    );
}

/** Prévia: o mesmo aviso da loja (templates/parts/welcome-banner.php). */
function Preview({ config, coupon }: { config: WelcomeConfig; coupon: CouponOption | null }) {
    const code = coupon?.code ?? 'SEUCUPOM';
    const discount = coupon?.label ?? 'um desconto';

    return (
        <div className="space-y-2">
            <div className="relative overflow-hidden rounded-2xl border border-brand/25 bg-card shadow-card">
                <span className="absolute top-3 right-3 flex size-7 items-center justify-center rounded-full text-muted-foreground" aria-hidden>
                    <X className="size-4" />
                </span>
                <div className="flex items-start gap-3 p-4 pr-11">
                    <span className="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-brand-soft text-brand-text">
                        <PartyPopper className="size-5" />
                    </span>
                    <div className="min-w-0">
                        <p className="text-base font-bold tracking-tight text-foreground">{config.title.trim() || 'Boas-vindas!'}</p>
                        <p className="mt-1 text-sm leading-relaxed break-words text-muted-foreground">
                            {config.message.trim() ? renderMessage(config.message, code, discount) : 'Escreva a mensagem ao lado.'}
                        </p>
                    </div>
                </div>
                {/* Picote do cupom */}
                <div className="relative mx-4 border-t-2 border-dashed border-border" aria-hidden>
                    <span className="absolute -top-2.5 -left-7 size-5 rounded-full border border-brand/25 bg-background" />
                    <span className="absolute -top-2.5 -right-7 size-5 rounded-full border border-brand/25 bg-background" />
                </div>
                <div className="flex items-center gap-2.5 p-4">
                    <span className="flex min-w-0 flex-1 items-center justify-between gap-2 rounded-xl border border-dashed border-foreground/25 bg-subtle px-3 py-2">
                        <span className="truncate font-mono text-sm font-bold tracking-wider text-foreground">{code}</span>
                        <Copy className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                    </span>
                    <span className="flex h-10 shrink-0 items-center justify-center rounded-xl bg-brand px-4 text-sm font-semibold text-brand-foreground">
                        Usar agora
                    </span>
                </div>
            </div>
            {!coupon && <p className="text-xs text-muted-foreground">Escolha um cupom para ver o código de verdade.</p>}
        </div>
    );
}

// ─── Página ─────────────────────────────────────────────────────────────────

export default function WelcomePage(props: Props) {
    const { coupons, selected, limits, store_url: storeUrl, coupons_href: newCouponHref, coupons_list_href: couponsHref } = props;

    const [data, setData] = useState<WelcomeConfig>(props.config);
    const [baseline, setBaseline] = useState<WelcomeConfig>(props.config);
    const [errors, setErrors] = useState<Errors>({});
    const [saving, setSaving] = useState(false);
    const messageRef = useRef<HTMLTextAreaElement>(null);

    const dirty = !same(data, baseline);
    const coupon = coupons.find((c) => c.id === data.coupon_id) ?? null;
    // O cupom salvo saiu da lista (desligado, venceu, esgotou...): avisa e pede outro.
    const missing = data.coupon_id !== null && !coupon;
    const problem = missing && selected && selected.id === data.coupon_id ? selected.problem : null;
    const options = coupons.map((c) => ({
        value: String(c.id),
        label: `${c.code} · ${c.label}${c.starts ? ` · a partir de ${dayMonth(c.starts)}` : ''}`,
    }));

    function set(patch: Partial<WelcomeConfig>) {
        setData((cur) => ({ ...cur, ...patch }));
        setErrors((cur) => {
            const out = { ...cur };
            for (const key of Object.keys(patch) as (keyof WelcomeConfig)[]) delete out[key];
            if ('coupon_id' in patch) delete out.enabled;
            return out;
        });
    }

    function insert(token: string) {
        const el = messageRef.current;
        const text = data.message;
        const start = el?.selectionStart ?? text.length;
        const end = el?.selectionEnd ?? text.length;
        const next = (text.slice(0, start) + token + text.slice(end)).slice(0, limits.message);
        set({ message: next });
        requestAnimationFrame(() => {
            if (!el) return;
            el.focus();
            const pos = Math.min(start + token.length, next.length);
            el.setSelectionRange(pos, pos);
        });
    }

    // ─── Salvar ───────────────────────────────────────────────────────────
    function save(e?: FormEvent) {
        e?.preventDefault();
        if (saving) return;
        if (data.enabled && data.coupon_id === null) {
            setErrors({ coupon_id: 'Escolha o cupom de primeiro pedido.' });
            toast.error('Escolha o cupom de primeiro pedido para ligar as boas-vindas.');
            document.getElementById('welcome-coupon')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }

        const submitted = data;
        setSaving(true);
        void router.patch(
            '/dashboard/fidelidade/boas-vindas',
            { ...data },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: (page) => {
                    const fresh = (page.props as unknown as Props).config;
                    setBaseline(fresh);
                    // O servidor limpa o texto: adota o que voltou, se nada mudou enquanto salvava.
                    setData((cur) => (same(cur, submitted) ? fresh : cur));
                    setErrors({});
                },
                onError: (errs) => {
                    const real = { ...(errs as Errors & { _error?: string }) };
                    const generic = '_error' in real;
                    delete real._error;
                    setErrors(real);
                    if (!generic) toast.error('Confira os campos marcados.');
                },
                onFinish: () => setSaving(false),
            },
        );
    }

    function discard() {
        toast.confirm('Descartar as mudanças nas boas-vindas?', () => {
            setData(baseline);
            setErrors({});
        });
    }

    // ─── Proteções: sair sem salvar e Ctrl/⌘+S ────────────────────────────
    const saveRef = useRef(save);
    saveRef.current = save;
    const dirtyRef = useRef(dirty);
    dirtyRef.current = dirty;
    const leaveAllowed = useRef(false);

    useEffect(() => {
        // A tela onde o efeito nasceu: no Voltar do navegador, o endereço já é o do destino.
        const herePath = currentUrl().split('#')[0].split('?')[0];
        const offBefore = router.on('before', (event) => {
            const visit = (event.detail as { visit?: { url?: string | URL; method?: string } }).visit;
            if (!visit?.url || leaveAllowed.current || visit.method !== 'get' || !dirtyRef.current) return;
            const url = String(visit.url);
            if (url.split('#')[0].split('?')[0] === herePath) return; // já está aqui
            event.preventDefault();
            toast.confirm('Você mudou as boas-vindas e não salvou. Sair sem salvar?', () => {
                leaveAllowed.current = true;
                void router.visit(url);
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
                if (dirtyRef.current) saveRef.current();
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

    // ─── Tela ─────────────────────────────────────────────────────────────
    return (
        <OwnerLayout title="Boas-vindas">
            <PageHeader
                back={{ href: '/dashboard/fidelidade', label: 'Fidelização' }}
                title="Boas-vindas"
                description="Um aviso com o cupom do primeiro pedido para quem entra na loja pela primeira vez."
                actions={
                    <Button variant="outline" render={<a href={storeUrl} target="_blank" rel="noopener noreferrer" />} nativeButton={false}>
                        <ExternalLink />
                        Ver na loja
                    </Button>
                }
            />

            <form onSubmit={save} className="space-y-5">
                <Hero enabled={data.enabled} savedEnabled={baseline.enabled} onChange={(v) => set({ enabled: v })} error={errors.enabled} />

                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem] xl:grid-cols-[minmax(0,1fr)_22rem]">
                    <aside className="min-w-0 animate-fade-up lg:sticky lg:top-24 lg:order-2" aria-label="Prévia para o cliente">
                        <p className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">Prévia</p>
                        <Preview config={data} coupon={coupon} />
                        <p className="mt-2.5 text-[11px] leading-relaxed text-muted-foreground">
                            A prévia muda enquanto você edita. Salve para valer na loja.
                        </p>
                    </aside>

                    <div className="min-w-0 space-y-5 lg:order-1">
                        <HowItWorks />

                        <Section title="Cupom" description="Precisa ser um cupom ligado e marcado como “Só no primeiro pedido do cliente”.">
                            {coupons.length === 0 ? (
                                <div className="flex flex-col items-start gap-4 rounded-2xl border border-dashed border-border bg-subtle p-4">
                                    <div className="flex items-start gap-3">
                                        <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-soft text-brand-text">
                                            <TicketPercent className="size-5" />
                                        </span>
                                        <div className="min-w-0">
                                            <p className="text-sm font-semibold text-foreground">Você ainda não tem um cupom de primeiro pedido</p>
                                            <ol className="mt-1.5 list-decimal space-y-1 pl-4 text-sm leading-relaxed text-muted-foreground">
                                                <li>Crie um cupom (ex.: BEMVINDO com 10% de desconto).</li>
                                                <li>Deixe ligada a opção “Só no primeiro pedido do cliente”.</li>
                                                <li>Volte aqui e escolha o cupom.</li>
                                            </ol>
                                        </div>
                                    </div>
                                    <Button variant="brand" size="sm" render={<Link href={newCouponHref} />} nativeButton={false}>
                                        <Plus /> Criar cupom de primeiro pedido
                                    </Button>
                                    {errors.coupon_id && <p className="text-xs font-medium text-danger-text">{errors.coupon_id}</p>}
                                </div>
                            ) : (
                                <div className="grid gap-3">
                                    <Field
                                        label="Cupom de boas-vindas"
                                        htmlFor="welcome-coupon"
                                        error={errors.coupon_id}
                                        hint="A lista mostra só os cupons da loja ligados, de primeiro pedido e que ainda valem."
                                    >
                                        <SimpleSelect
                                            id="welcome-coupon"
                                            value={coupon ? String(coupon.id) : null}
                                            onChange={(v) => set({ coupon_id: Number(v) })}
                                            options={options}
                                            placeholder="Escolha um cupom"
                                            invalid={!!errors.coupon_id}
                                            className="sm:max-w-md"
                                        />
                                    </Field>
                                    {coupon?.starts && (
                                        <p className="text-xs text-muted-foreground">
                                            Este cupom começa a valer em {dayMonth(coupon.starts)}. O aviso aparece na loja a partir desse dia.
                                        </p>
                                    )}
                                    <div className="flex flex-wrap gap-x-4 gap-y-2">
                                        <Link
                                            href={newCouponHref}
                                            className="inline-flex w-fit items-center gap-1.5 text-sm font-semibold text-brand-text hover:underline"
                                        >
                                            <Plus className="size-4" /> Criar outro cupom
                                        </Link>
                                        <Link
                                            href={couponsHref}
                                            className="inline-flex w-fit items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground hover:underline"
                                        >
                                            Ver todos os cupons
                                        </Link>
                                    </div>
                                </div>
                            )}
                            {missing && (
                                <Callout tone="warning" icon={TriangleAlert} className="mt-4" title="O cupom escolhido não está disponível">
                                    {problem ?? 'Ele foi desligado, venceu, esgotou ou deixou de ser só de primeiro pedido.'} Escolha outro para o
                                    aviso voltar a aparecer.
                                </Callout>
                            )}
                            {data.enabled && data.coupon_id === null && coupons.length > 0 && !errors.coupon_id && (
                                <p className="mt-3 text-xs font-medium text-warning-text">Escolha um cupom: sem ele o aviso não aparece na loja.</p>
                            )}
                        </Section>

                        <Section title="Mensagem" description="O aviso que aparece para quem ainda não pediu.">
                            <div className="grid gap-4">
                                <Field
                                    label="Título"
                                    htmlFor="welcome-title"
                                    error={errors.title}
                                    hint={
                                        <HintWithCount value={data.title} max={limits.title}>
                                            Curto, como uma saudação.
                                        </HintWithCount>
                                    }
                                >
                                    <Input
                                        id="welcome-title"
                                        value={data.title}
                                        onChange={(e) => set({ title: e.target.value })}
                                        maxLength={limits.title}
                                        placeholder="Ex.: Boas-vindas!"
                                        aria-invalid={!!errors.title}
                                    />
                                </Field>
                                <Field
                                    label="Texto"
                                    htmlFor="welcome-message"
                                    error={errors.message}
                                    hint={
                                        <HintWithCount value={data.message} max={limits.message}>
                                            Use {'{codigo}'} para o código do cupom e {'{desconto}'} para o desconto.
                                        </HintWithCount>
                                    }
                                >
                                    <Textarea
                                        ref={messageRef}
                                        id="welcome-message"
                                        value={data.message}
                                        onChange={(e) => set({ message: e.target.value })}
                                        maxLength={limits.message}
                                        rows={3}
                                        placeholder="Ex.: Use o cupom {codigo} e ganhe {desconto} no seu primeiro pedido."
                                        aria-invalid={!!errors.message}
                                        className="min-h-24 resize-none"
                                    />
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="mr-1 text-xs text-muted-foreground">Inserir:</span>
                                        {TOKENS.map((t) => (
                                            <button
                                                key={t.token}
                                                type="button"
                                                onClick={() => insert(t.token)}
                                                title={`Inserir ${t.label}`}
                                                className="inline-flex h-7 items-center gap-1 rounded-full border border-border bg-card px-2.5 font-mono text-xs font-semibold text-foreground transition-colors outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring"
                                            >
                                                <Braces className="size-3 text-muted-foreground" />
                                                {t.token}
                                            </button>
                                        ))}
                                    </div>
                                </Field>
                                {!data.message.includes('{codigo}') && data.message.trim() !== '' && (
                                    <p className="text-xs leading-relaxed text-muted-foreground">
                                        Dica: com {'{codigo}'} na mensagem, o cliente vê o código do cupom no texto (ele também aparece no cupom,
                                        embaixo).
                                    </p>
                                )}
                            </div>
                        </Section>
                    </div>
                </div>

                <StickyActions
                    show={dirty}
                    message={
                        <span className="block whitespace-normal max-sm:leading-tight sm:truncate">
                            <span className="font-semibold text-foreground">Alterações não salvas</span>
                            <span className="max-sm:hidden"> nas boas-vindas</span>
                        </span>
                    }
                >
                    <Button type="button" variant="ghost" size="sm" onClick={discard} disabled={saving}>
                        Descartar
                    </Button>
                    <Button type="submit" variant="brand" size="sm" disabled={saving}>
                        {saving ? <Loader2 className="animate-spin" /> : <Save />}
                        {saving ? 'Salvando…' : 'Salvar'}
                    </Button>
                </StickyActions>
            </form>
        </OwnerLayout>
    );
}
