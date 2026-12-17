/**
 * "Liberar recurso": aparece no lugar de uma tela do PRO ou de um addon que o
 * site ainda não tem. Mostra o que o recurso faz e o caminho para liberar
 * (comprar, ativar o plugin ou ativar a licença). Nenhum código do recurso
 * pago está no plugin grátis.
 */
import { Link, usePage } from '@inertiajs/react';
import { ArrowRight, BadgeCheck, BellRing, Check, Clock, Crown, ExternalLink, KeyRound, Lock, Plug, Puzzle, Sparkles } from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { getIcon } from '@/app/icons';
import type { PageProps } from '@/types';

interface LockedFeature {
    key: string;
    title: string;
    description?: string;
    bullets?: string[];
    icon?: string;
    product: string;
    product_name: string;
    product_url: string;
    product_installed: boolean;
    product_active: boolean;
    /** false = a extensão ainda não está à venda ("Em breve"). */
    product_released?: boolean;
    /** Recurso de uma extensão de outro desenvolvedor (Modules::register): nada de oferta da DROPE. */
    third_party?: boolean;
    product_author?: string;
}

interface Props {
    feature: LockedFeature;
    path: string;
    plugins_url?: string;
}

function withUtm(url: string, key: string): string {
    try {
        const u = new URL(url);
        u.searchParams.set('utm_source', 'drope-delivery');
        u.searchParams.set('utm_medium', 'painel');
        u.searchParams.set('utm_campaign', key);
        return u.toString();
    } catch {
        return url;
    }
}

/** Prévia decorativa: um "painel" desfocado com o ícone do recurso por cima. */
function Preview({ icon: Icon, pro }: { icon: ReturnType<typeof getIcon>; pro: boolean }) {
    return (
        <div className="relative hidden min-h-[320px] overflow-hidden rounded-[1.4rem] border border-border bg-subtle lg:block" aria-hidden>
            <div className="bg-dots-pattern absolute inset-0 opacity-70" />
            <div className="absolute inset-6 flex flex-col gap-3 blur-[1.5px]">
                <div className="flex gap-3">
                    {[0, 1, 2].map((i) => (
                        <div key={i} className="h-20 flex-1 rounded-2xl border border-border bg-card p-3">
                            <div className="h-2 w-12 rounded-full bg-muted" />
                            <div className="mt-3 h-4 w-16 rounded-full bg-foreground/10" />
                            <div className="mt-2 h-1.5 w-10 rounded-full bg-success/30" />
                        </div>
                    ))}
                </div>
                <div className="flex-1 rounded-2xl border border-border bg-card p-4">
                    <div className="flex h-full items-end gap-2">
                        {[38, 62, 45, 80, 56, 92, 70, 84, 60, 96].map((h, i) => (
                            <div key={i} className="flex-1 rounded-t-md bg-brand/25" style={{ height: `${h}%` }} />
                        ))}
                    </div>
                </div>
                <div className="space-y-2 rounded-2xl border border-border bg-card p-3">
                    {[70, 54, 82].map((w, i) => (
                        <div key={i} className="flex items-center gap-2">
                            <div className="size-6 rounded-full bg-muted" />
                            <div className="h-2 rounded-full bg-muted" style={{ width: `${w}%` }} />
                        </div>
                    ))}
                </div>
            </div>
            <div className="absolute inset-0 bg-gradient-to-t from-card via-card/40 to-transparent" />
            <div className="absolute inset-0 flex items-center justify-center">
                <div className="relative animate-scale-in">
                    <div
                        className={cn(
                            'flex size-24 items-center justify-center rounded-[1.75rem] text-white animate-float',
                            pro ? 'bg-brand-gradient' : 'bg-violet',
                        )}
                    >
                        <Icon className="size-11" strokeWidth={1.75} />
                    </div>
                    <span className="absolute -right-2 -bottom-2 flex size-9 items-center justify-center rounded-full bg-foreground text-background ring-4 ring-card">
                        <Lock className="size-4" />
                    </span>
                </div>
            </div>
        </div>
    );
}

export default function Locked({ feature, plugins_url }: Props) {
    // Quem libera recursos é quem administra o site; a equipe só vê o aviso, sem propaganda.
    const staff = usePage<PageProps>().props.auth?.user?.can?.options === false;
    const pro = feature.product === 'pro';
    const thirdParty = feature.third_party === true;
    const Icon = getIcon(feature.icon);
    const buyUrl = withUtm(feature.product_url, feature.key);
    const bullets = feature.bullets ?? [];
    // Botão com o nome do plugin ("Ativar o DROPE Delivery WooCommerce"): no celular quebra a linha em vez de
    // passar da largura do cartão.
    const longLabel = 'h-auto min-h-12 shrink py-3 text-center whitespace-normal';

    // Em que passo o lojista está: comprar → ativar o plugin → ativar a licença.
    // Extensão que ainda não está à venda: "Em breve", com a lista de espera.
    const step: 'soon' | 'buy' | 'activate_plugin' | 'license' = feature.product_active
        ? 'license'
        : feature.product_installed
          ? 'activate_plugin'
          : feature.product_released === false
            ? 'soon'
            : 'buy';

    return (
        <OwnerLayout title={feature.title}>
            <div className="mx-auto max-w-6xl">
                <section className="relative overflow-hidden rounded-3xl border border-border bg-card animate-fade-up">
                    <div className="grid grid-cols-1 gap-8 p-6 sm:p-8 lg:grid-cols-[1.1fr_1fr] lg:p-10">
                        <div className="flex min-w-0 flex-col">
                            <div className="flex flex-wrap items-center gap-2">
                                {pro ? (
                                    <span className="bg-ink-gradient inline-flex h-7 items-center gap-1.5 rounded-full px-3 text-xs font-bold text-white">
                                        <Crown className="size-3.5 text-brand" />
                                        Recurso PRO
                                    </span>
                                ) : (
                                    <span className="inline-flex h-7 items-center gap-1.5 rounded-full bg-violet-soft px-3 text-xs font-bold text-violet-text">
                                        <Puzzle className="size-3.5" />
                                        {thirdParty ? (
                                            feature.product_name || 'Extensão'
                                        ) : (
                                            <>Extensão {feature.product_name.replace(/^DROPE Delivery\s*/, '')}</>
                                        )}
                                    </span>
                                )}
                                <span className="inline-flex h-7 items-center gap-1.5 rounded-full border border-border px-3 text-xs font-medium text-muted-foreground">
                                    {step === 'soon' ? <Clock className="size-3" /> : <Lock className="size-3" />}
                                    {step === 'soon' ? 'Em breve' : 'Não liberado neste site'}
                                </span>
                            </div>

                            <h1 className="mt-5 text-3xl leading-tight font-bold tracking-tight text-foreground sm:text-4xl">{feature.title}</h1>
                            {feature.description && (
                                <p className="mt-3 max-w-xl text-[0.95rem] leading-relaxed text-muted-foreground">{feature.description}</p>
                            )}

                            {bullets.length > 0 && (
                                <ul className="mt-6 grid gap-2.5 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                                    {bullets.map((b, i) => (
                                        <li
                                            key={b}
                                            className="stagger flex items-start gap-2.5 text-sm text-foreground animate-fade-up"
                                            style={{ ['--i' as string]: i }}
                                        >
                                            <span className="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full bg-success-soft text-success-text">
                                                <Check className="size-3" strokeWidth={3} />
                                            </span>
                                            {b}
                                        </li>
                                    ))}
                                </ul>
                            )}

                            {staff ? (
                                <p className="mt-8 rounded-2xl border border-border bg-subtle p-4 text-sm leading-relaxed text-muted-foreground">
                                    Este recurso ainda não está liberado nesta loja. Se você precisa dele, fale com o responsável pela loja.
                                </p>
                            ) : thirdParty ? (
                                <>
                                    <div className="mt-8 flex flex-col gap-2.5 sm:flex-row sm:flex-wrap">
                                        {feature.product_url && (
                                            <Button
                                                render={<a href={feature.product_url} target="_blank" rel="noopener noreferrer" />}
                                                nativeButton={false}
                                                variant="brand"
                                                size="lg"
                                            >
                                                Saiba mais
                                                <ExternalLink className="opacity-70" />
                                            </Button>
                                        )}
                                        <Button render={<Link href="/dashboard/extensoes" />} nativeButton={false} variant="outline" size="lg">
                                            Ver extensões
                                            <ArrowRight />
                                        </Button>
                                    </div>
                                    <p className="mt-4 text-xs leading-relaxed text-muted-foreground">
                                        {feature.product_name
                                            ? `Este recurso vem da extensão ${feature.product_name}${feature.product_author ? `, de ${feature.product_author}` : ''}. Ela está ativa, mas não liberou o recurso neste site: veja com quem fez a extensão como liberar.`
                                            : 'Este recurso vem de uma extensão de outro desenvolvedor e não está liberado neste site.'}
                                    </p>
                                </>
                            ) : (
                                <>
                                    <div className="mt-8 flex flex-col gap-2.5 sm:flex-row sm:flex-wrap">
                                        {step === 'buy' && (
                                            <Button
                                                render={<a href={buyUrl} target="_blank" rel="noopener noreferrer" />}
                                                nativeButton={false}
                                                variant="brand"
                                                size="lg"
                                                className={longLabel}
                                            >
                                                <Sparkles />
                                                {pro ? 'Liberar com o PRO' : `Comprar o ${feature.product_name}`}
                                                <ExternalLink className="opacity-70" />
                                            </Button>
                                        )}
                                        {step === 'activate_plugin' && (
                                            <Button
                                                render={<a href={plugins_url ?? '../wp-admin/plugins.php'} />}
                                                nativeButton={false}
                                                variant="brand"
                                                size="lg"
                                                className={longLabel}
                                            >
                                                <Plug />
                                                Ativar o {feature.product_name}
                                            </Button>
                                        )}
                                        {step === 'license' && (
                                            <Button render={<Link href="/dashboard/extensoes" />} nativeButton={false} variant="brand" size="lg">
                                                <KeyRound />
                                                Ativar a licença
                                            </Button>
                                        )}
                                        {step === 'soon' && (
                                            <Button
                                                render={<a href={buyUrl} target="_blank" rel="noopener noreferrer" />}
                                                nativeButton={false}
                                                variant="brand"
                                                size="lg"
                                            >
                                                <BellRing />
                                                Quero ser avisado
                                                <ExternalLink className="opacity-70" />
                                            </Button>
                                        )}
                                        <Button render={<Link href="/dashboard/extensoes" />} nativeButton={false} variant="outline" size="lg">
                                            Ver PRO e extensões
                                            <ArrowRight />
                                        </Button>
                                    </div>

                                    <p className="mt-4 text-xs leading-relaxed text-muted-foreground">
                                        {step === 'soon' &&
                                            `O ${feature.product_name} está chegando. Deixe seu e-mail na DROPE e avisamos no lançamento.`}
                                        {step === 'buy' &&
                                            'Depois da compra, instale o plugin, ative e cole a licença em Extensões. Seus dados continuam aqui.'}
                                        {step === 'activate_plugin' &&
                                            `O ${feature.product_name} já está instalado neste site: falta ativar em Plugins.`}
                                        {step === 'license' &&
                                            `O ${feature.product_name} está ativo: ative a licença deste site para liberar o recurso.`}
                                    </p>
                                </>
                            )}
                        </div>

                        <Preview icon={Icon} pro={pro} />
                    </div>
                </section>

                {!thirdParty && !staff && (
                    <div className="mt-6 grid gap-4 sm:grid-cols-3">
                        {[
                            {
                                icon: BadgeCheck,
                                title: 'Tudo no seu site',
                                text: 'Os pedidos, clientes e o cardápio ficam no seu WordPress. Nada de depender de outra plataforma.',
                            },
                            {
                                icon: Sparkles,
                                title: 'O mesmo painel do SaaS',
                                text: 'Os recursos chegam com o mesmo design e a mesma facilidade do DROPE Delivery SaaS.',
                            },
                            {
                                icon: KeyRound,
                                title: 'Licença por loja',
                                text: 'Em rede (multisite), cada loja ativa a própria licença. Atualizações automáticas pelo painel.',
                            },
                        ].map((card, i) => (
                            <div
                                key={card.title}
                                className="stagger rounded-2xl border border-border bg-card p-5 animate-fade-up"
                                style={{ ['--i' as string]: i + 2 }}
                            >
                                <card.icon className="size-5 text-brand-text" />
                                <p className="mt-3 text-sm font-semibold text-foreground">{card.title}</p>
                                <p className="mt-1 text-[0.8rem] leading-relaxed text-muted-foreground">{card.text}</p>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </OwnerLayout>
    );
}
