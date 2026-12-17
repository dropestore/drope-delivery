/**
 * Fidelização: as mecânicas que fazem o cliente voltar, num lugar só.
 *
 * Boas-vindas vem no grátis. Roleta, raspadinha, cartão fidelidade, cashback,
 * indicação e níveis VIP são extensões: ativa abre a tela dela; à venda leva
 * para "Liberar"; ainda não lançada mostra "Em breve" com a lista de espera.
 * Nenhum código das extensões está no plugin grátis.
 */
import { Link } from '@inertiajs/react';
import { ArrowRight, BellRing, Check, Clock, ExternalLink, Layers, Lock, Puzzle, Sparkles, Ticket } from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { PageHeader, toneChip } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { getIcon } from '@/app/icons';
import { cn } from '@/lib/utils';

// ─── Tipos (EngagementController) ───────────────────────────────────────────

interface Mechanic {
    key: string;
    title: string;
    description: string;
    bullets: string[];
    icon: string;
    active: boolean;
    href: string;
    unlock_href: string;
    product_name: string;
    product_url: string;
    installed: boolean;
    released: boolean;
}

interface Props {
    mechanics: Mechanic[];
    welcome: { ready: boolean; href: string; coupons_href: string };
    bundle_url: string;
}

// ─── Apoio ──────────────────────────────────────────────────────────────────

/** Cor de cada mecânica (a vitrine fica viva sem perder o padrão do painel). */
const TONE: Record<string, string> = {
    wheel: toneChip.brand,
    scratch: toneChip.violet,
    loyalty: toneChip.success,
    cashback: toneChip.warning,
    referral: toneChip.info,
    vip: 'bg-foreground text-background',
};

type State = 'active' | 'unlock' | 'soon';

function stateOf(m: Mechanic): State {
    if (m.active) return 'active';
    return m.released || m.installed ? 'unlock' : 'soon';
}

function shortName(productName: string): string {
    return productName.replace(/^DROPE Delivery\s*/, '');
}

// ─── Partes ─────────────────────────────────────────────────────────────────

function WelcomeCard({ welcome }: { welcome: Props['welcome'] }) {
    return (
        <section className="relative overflow-hidden rounded-3xl border border-border bg-card animate-fade-up">
            <div className="bg-dots-pattern pointer-events-none absolute inset-0 opacity-40" aria-hidden />
            <div className="relative flex flex-col gap-5 p-6 sm:p-8 lg:flex-row lg:items-center">
                <span className="bg-brand-gradient flex size-14 shrink-0 items-center justify-center rounded-2xl text-white">
                    <Sparkles className="size-7" />
                </span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="text-lg font-bold tracking-tight text-foreground">Boas-vindas</h2>
                        <Badge variant="success">Grátis</Badge>
                        {!welcome.ready && (
                            <Badge variant="secondary">
                                <Clock />
                                Em breve
                            </Badge>
                        )}
                    </div>
                    <p className="mt-1.5 max-w-2xl text-sm leading-relaxed text-muted-foreground">
                        Quem entra na loja pela primeira vez vê uma mensagem com o cupom do primeiro pedido. É o jeito mais simples de transformar
                        visita em pedido.
                    </p>
                    {!welcome.ready && (
                        <p className="mt-1 text-xs text-muted-foreground">Enquanto isso, crie um cupom que vale só no primeiro pedido e divulgue.</p>
                    )}
                </div>
                <div className="flex shrink-0 flex-wrap gap-2">
                    {welcome.ready ? (
                        <Button render={<Link href={welcome.href} />} nativeButton={false} variant="brand">
                            Configurar
                            <ArrowRight />
                        </Button>
                    ) : (
                        <Button render={<Link href={welcome.coupons_href} />} nativeButton={false} variant="outline">
                            <Ticket />
                            Criar cupom de primeiro pedido
                        </Button>
                    )}
                </div>
            </div>
        </section>
    );
}

function MechanicCard({ mechanic, index }: { mechanic: Mechanic; index: number }) {
    const state = stateOf(mechanic);
    const Icon = getIcon(mechanic.icon);

    return (
        <article
            id={`mecanica-${mechanic.key}`}
            className="stagger flex flex-col rounded-2xl border border-border bg-card p-5 animate-fade-up"
            style={{ ['--i' as string]: index }}
        >
            <div className="flex items-start justify-between gap-3">
                <span
                    className={cn(
                        'flex size-11 shrink-0 items-center justify-center rounded-2xl',
                        state === 'soon' ? 'bg-muted text-muted-foreground' : (TONE[mechanic.key] ?? toneChip.brand),
                    )}
                >
                    <Icon className="size-5" />
                </span>
                {state === 'active' ? (
                    <Badge variant="success">
                        <Check />
                        Ativa
                    </Badge>
                ) : state === 'soon' ? (
                    <Badge variant="secondary">
                        <Clock />
                        Em breve
                    </Badge>
                ) : (
                    <Badge variant="outline">
                        <Lock />
                        Extensão
                    </Badge>
                )}
            </div>

            <h3 className="mt-4 text-[0.95rem] font-semibold text-foreground">{mechanic.title}</h3>
            <p className="mt-1 text-[0.8rem] leading-relaxed text-muted-foreground">{mechanic.description}</p>

            {mechanic.bullets.length > 0 && (
                <ul className="mt-3 grid gap-1.5">
                    {mechanic.bullets.map((b) => (
                        <li key={b} className="flex items-start gap-2 text-[0.8rem] text-foreground">
                            <Check
                                className={cn('mt-0.5 size-3.5 shrink-0', state === 'active' ? 'text-success-text' : 'text-muted-foreground')}
                                strokeWidth={3}
                            />
                            {b}
                        </li>
                    ))}
                </ul>
            )}

            <div className="mt-auto flex flex-wrap items-center gap-2 pt-5">
                {state === 'active' && (
                    <Button render={<Link href={mechanic.href} />} nativeButton={false}>
                        Abrir
                        <ArrowRight />
                    </Button>
                )}
                {state === 'unlock' && (
                    <Button render={<Link href={mechanic.unlock_href} />} nativeButton={false} variant="brand">
                        <Sparkles />
                        Liberar
                    </Button>
                )}
                {state === 'soon' && (
                    <Button
                        render={<a href={mechanic.product_url} target="_blank" rel="noopener noreferrer" />}
                        nativeButton={false}
                        variant="ghost"
                        size="sm"
                    >
                        <BellRing />
                        Quero ser avisado
                    </Button>
                )}
                {state !== 'active' && (
                    <span className="ml-auto inline-flex items-center gap-1 text-xs text-muted-foreground">
                        <Puzzle className="size-3.5" />
                        {shortName(mechanic.product_name)}
                    </span>
                )}
            </div>
        </article>
    );
}

function BundleCta({ url }: { url: string }) {
    return (
        <section className="bg-ink-gradient relative overflow-hidden rounded-3xl text-white animate-fade-up">
            <div className="pointer-events-none absolute -top-24 -right-16 size-72 rounded-full bg-brand/25 blur-3xl" aria-hidden />
            <div className="relative flex flex-col gap-5 p-6 sm:p-8 lg:flex-row lg:items-center lg:justify-between">
                <div className="max-w-2xl">
                    <span className="inline-flex h-7 items-center gap-1.5 rounded-full bg-white/10 px-3 text-xs font-bold">
                        <Layers className="size-3.5 text-brand" />
                        DROPE Delivery Completo
                    </span>
                    <h2 className="mt-4 text-xl leading-tight font-bold tracking-tight">Todas as mecânicas de fidelização, numa licença só.</h2>
                    <p className="mt-2 text-[0.9rem] leading-relaxed text-white/70">
                        Roleta, raspadinha, cartão fidelidade, cashback, indicação e VIP, mais o PRO e as outras extensões. Sai bem mais em conta do
                        que comprar uma por uma.
                    </p>
                </div>
                <Button
                    render={<a href={url} target="_blank" rel="noopener noreferrer" />}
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

export default function Engagement({ mechanics, welcome, bundle_url }: Props) {
    const activeCount = mechanics.filter((m) => m.active).length;
    // O pacote só aparece quando está à venda (bundle_url) e se houver mecânica que a loja ainda não tem.
    const showBundle = bundle_url !== '' && mechanics.some((m) => m.released && !m.active);

    return (
        <OwnerLayout title="Fidelização">
            <div className="mx-auto max-w-6xl space-y-6">
                <PageHeader
                    title="Fidelização"
                    description={
                        activeCount > 0
                            ? `Prêmios, jogos e vantagens para o cliente voltar. ${activeCount === 1 ? '1 mecânica ativa' : `${activeCount} mecânicas ativas`} nesta loja.`
                            : 'Prêmios, jogos e vantagens para o cliente voltar e pedir de novo.'
                    }
                    actions={
                        <Button render={<Link href="/dashboard/extensoes" />} nativeButton={false} variant="outline">
                            <Puzzle />
                            Todas as extensões
                        </Button>
                    }
                />

                <WelcomeCard welcome={welcome} />

                <div>
                    <div className="mb-3">
                        <h2 className="text-[0.95rem] font-semibold tracking-tight text-foreground">Mecânicas</h2>
                        <p className="mt-0.5 text-[0.8rem] text-muted-foreground">
                            Cada uma é uma extensão: use só as que combinam com a sua loja. Todas funcionam com ou sem o PRO.
                        </p>
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                        {mechanics.map((m, i) => (
                            <MechanicCard key={m.key} mechanic={m} index={i} />
                        ))}
                    </div>
                </div>

                {showBundle && <BundleCta url={bundle_url} />}
            </div>
        </OwnerLayout>
    );
}
