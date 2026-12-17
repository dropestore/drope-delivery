import { copyText } from '@/lib/clipboard';
import { useMemo, useState, type CSSProperties } from 'react';
import { Link, router } from '@inertiajs/react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { ArrowRight, CalendarClock, Check, Copy, Eye, EyeOff, Gift, Lightbulb, MoreHorizontal, PartyPopper, Pencil, Plus, Repeat, TicketPercent, Trash2, Trophy, Zap } from 'lucide-react';
import { EmptyState, PageHeader, SearchInput, Segmented, StatCard } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';
import { Switch } from '@/components/ui/switch';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { toast } from '@/components/ui/toast-notification';
import { cn } from '@/lib/utils';
import { number, plural } from '@/lib/format';
import type { PageProps } from '@/types';
import { STATUS_INFO, TYPE_INFO, couponSentence, couponStatus, daysLeft, discountValue, type CouponStatusKey } from './coupon-utils';

interface Category {
    id: number;
    name: string;
}

interface Coupon {
    id: number;
    code: string;
    type: 'delivery' | 'order' | 'total';
    format: 'value' | 'percentage';
    amount: number;
    description?: string | null;
    valid_from?: string | null;
    valid_until: string | null;
    usage_count: number;
    usage_limit: number | null;
    usage_limit_per_customer?: number | null;
    min_order_value?: number | null;
    min_order_scope?: string | null;
    excluded_product_ids?: number[] | null;
    is_active: boolean;
    is_public: boolean;
    /** Só vale no primeiro pedido do cliente. */
    first_order_only?: boolean;
    category: Category | null;
}

interface Props extends PageProps {
    coupons: Coupon[];
    /** Cupons de prêmios ativos (roleta, raspadinha, fidelidade, indicação): não vêm na lista. */
    reward_coupons_count?: number;
}

type FilterKey = 'all' | 'active' | 'paused' | 'ended';

function CopyCodeButton({ code }: { code: string }) {
    const [copied, setCopied] = useState(false);

    function handleCopy() {
        copyText(code).then(
            () => {
                setCopied(true);
                toast.success(`Código ${code} copiado! Agora é só colar e enviar para o cliente.`);
                setTimeout(() => setCopied(false), 1600);
            },
            () => toast.error('Não foi possível copiar o código.'),
        );
    }

    return (
        <button
            type="button"
            onClick={handleCopy}
            title="Copiar código"
            aria-label={`Copiar código ${code}`}
            className="group/code inline-flex h-8 max-w-full min-w-0 items-center gap-2 rounded-lg border border-dashed border-foreground/20 bg-subtle px-2.5 font-mono text-sm font-bold tracking-wider text-foreground transition-colors hover:border-brand hover:bg-brand-soft focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none"
        >
            <span className="truncate">{code}</span>
            {copied ? (
                <Check className="size-3.5 shrink-0 text-success-text" />
            ) : (
                <Copy className="size-3.5 shrink-0 text-muted-foreground group-hover/code:text-brand-text" />
            )}
        </button>
    );
}

export default function CouponsIndex({ coupons, reward_coupons_count }: Props) {
    const rewardCount = Number(reward_coupons_count) || 0;
    const [togglingId, setTogglingId] = useState<number | null>(null);
    const [deletingId, setDeletingId] = useState<number | null>(null);
    const [filter, setFilter] = useState<FilterKey>('all');
    const [search, setSearch] = useState('');

    const handleToggle = (coupon: Coupon) => {
        setTogglingId(coupon.id);
        router.patch(
            `/dashboard/coupons/${coupon.id}/toggle-active`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setTogglingId(null),
            },
        );
    };

    const handleDelete = (coupon: Coupon) => {
        toast.confirm(`Excluir o cupom "${coupon.code}"? Ele deixa de funcionar na hora. Isso não pode ser desfeito.`, () => {
            setDeletingId(coupon.id);
            router.delete(`/dashboard/coupons/${coupon.id}`, {
                preserveScroll: true,
                onFinish: () => setDeletingId(null),
            });
        });
    };

    // Situação de cada cupom (calculada uma vez)
    const rows = useMemo(
        () =>
            coupons.map((c) => {
                const like = {
                    ...c,
                    category_name: c.category?.name ?? null,
                    excluded_count: c.excluded_product_ids?.length ?? 0,
                };
                return { coupon: c, status: couponStatus(like) as CouponStatusKey, sentence: couponSentence(like), left: daysLeft(c.valid_until) };
            }),
        [coupons],
    );

    const counts = useMemo(() => {
        const working = rows.filter((r) => r.status === 'active' || r.status === 'scheduled').length;
        const paused = rows.filter((r) => r.status === 'paused').length;
        const ended = rows.filter((r) => r.status === 'expired' || r.status === 'soldout').length;
        const uses = coupons.reduce((s, c) => s + (c.usage_count || 0), 0);
        const publicActive = rows.filter((r) => r.coupon.is_public && r.status === 'active').length;
        const expiringSoon = rows.filter((r) => r.status === 'active' && r.left !== null && r.left <= 7).length;
        return { working, paused, ended, uses, publicActive, expiringSoon };
    }, [rows, coupons]);

    const visible = rows.filter((r) => {
        if (filter === 'active' && !(r.status === 'active' || r.status === 'scheduled')) return false;
        if (filter === 'paused' && r.status !== 'paused') return false;
        if (filter === 'ended' && !(r.status === 'expired' || r.status === 'soldout')) return false;
        if (search.trim() && !r.coupon.code.toLowerCase().includes(search.trim().toLowerCase())) return false;
        return true;
    });

    // Dica contextual
    const tip = useMemo(() => {
        if (coupons.length === 0) return null;
        if (counts.working === 0) {
            return {
                icon: Zap,
                title: 'Nenhum cupom funcionando agora',
                message: 'Todos estão pausados, vencidos ou esgotados. Ative um cupom ou crie um novo para atrair clientes.',
            };
        }
        if (counts.expiringSoon > 0) {
            return {
                icon: CalendarClock,
                title: `${plural(counts.expiringSoon, 'cupom vence', 'cupons vencem')} nos próximos 7 dias`,
                message: 'Se ainda quiser usar, edite o cupom e aumente a data de validade.',
            };
        }
        if (counts.publicActive === 0) {
            return {
                icon: Eye,
                title: 'Nenhum cupom aparece na sua loja',
                message: 'Seus cupons só funcionam para quem recebe o código. Ligue "Mostrar na loja" em um cupom para todo cliente ver a promoção.',
            };
        }
        const top = [...rows].sort((a, b) => b.coupon.usage_count - a.coupon.usage_count)[0];
        if (top && top.coupon.usage_count >= 3) {
            const used = `Já foi usado ${plural(top.coupon.usage_count, 'vez', 'vezes')}`;
            const working = top.status === 'active' || top.status === 'scheduled';
            const why = top.status === 'soldout' ? 'esgotou' : top.status === 'paused' ? 'está pausado' : 'venceu';
            return {
                icon: Trophy,
                title: `${top.coupon.code} é o seu cupom campeão`,
                message: working
                    ? `${used}. Que tal divulgar de novo nas redes sociais?`
                    : `${used}, mas ${why}. Que tal criar um parecido para repetir o sucesso?`,
            };
        }
        return null;
    }, [coupons, counts, rows]);

    const isEmpty = coupons.length === 0;

    return (
        <OwnerLayout title="Cupons">
            <PageHeader
                icon={TicketPercent}
                title="Cupons de desconto"
                description="Crie códigos de desconto para atrair novos clientes e trazer de volta quem sumiu. O cliente digita o código na hora de pagar."
                actions={
                    <Button variant="brand" render={<Link href="/dashboard/coupons/create" />} nativeButton={false}>
                        <Plus /> Novo cupom
                    </Button>
                }
            />

            {rewardCount > 0 && (
                <div className="mb-5 flex animate-fade-up flex-col gap-2 rounded-2xl bg-violet-soft p-4 text-violet-text sm:flex-row sm:items-center sm:justify-between">
                    <p className="flex items-start gap-2.5 text-sm leading-relaxed">
                        <Gift className="mt-0.5 size-4 shrink-0" />
                        <span>
                            {rewardCount === 1
                                ? '1 cupom de prêmio ativo é gerado automaticamente pela Fidelização e não aparece nesta lista.'
                                : `${number(rewardCount)} cupons de prêmios ativos são gerados automaticamente pela Fidelização e não aparecem nesta lista.`}
                        </span>
                    </p>
                    <Link
                        href="/dashboard/fidelidade"
                        className="inline-flex shrink-0 items-center gap-1 self-start rounded-md pl-6.5 text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:self-center sm:pl-0"
                    >
                        Ver Fidelização <ArrowRight className="size-3.5" />
                    </Link>
                </div>
            )}

            {isEmpty ? (
                <div className="animate-fade-up rounded-2xl border border-border bg-card shadow-card">
                    <EmptyState
                        icon={TicketPercent}
                        title="Nenhum cupom ainda"
                        description='Crie seu primeiro cupom, por exemplo "BEMVINDO10" com 10% de desconto no primeiro pedido. É rápido e ajuda a vender mais.'
                        action={
                            <Button variant="brand" render={<Link href="/dashboard/coupons/create" />} nativeButton={false}>
                                <Plus /> Criar primeiro cupom
                            </Button>
                        }
                    />
                </div>
            ) : (
                <div className="space-y-5">
                    <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                        <StatCard
                            label="Funcionando"
                            value={counts.working}
                            icon={Zap}
                            tone="success"
                            footer={`de ${plural(coupons.length, 'cupom', 'cupons')} criados`}
                            style={{ '--i': 0 } as CSSProperties}
                        />
                        <StatCard
                            label="Vezes usados"
                            value={counts.uses}
                            icon={Repeat}
                            tone="brand"
                            footer="Somando todos os cupons"
                            style={{ '--i': 1 } as CSSProperties}
                        />
                        <StatCard
                            label="Visíveis na loja"
                            value={counts.publicActive}
                            icon={Eye}
                            tone="info"
                            hint="Cupons marcados para aparecer na página de promoções da loja, para qualquer cliente ver."
                            footer="Aparecem para todos"
                            style={{ '--i': 2 } as CSSProperties}
                        />
                        <StatCard
                            label="Vencem em 7 dias"
                            value={counts.expiringSoon}
                            icon={CalendarClock}
                            tone={counts.expiringSoon > 0 ? 'warning' : 'neutral'}
                            footer={counts.expiringSoon > 0 ? 'Confira se quer prorrogar' : 'Nada vencendo agora'}
                            style={{ '--i': 3 } as CSSProperties}
                        />
                    </div>

                    {tip && (
                        <div
                            className="flex animate-fade-up items-start gap-3 rounded-2xl bg-info-soft p-4 text-info-text stagger"
                            style={{ '--i': 4 } as CSSProperties}
                        >
                            <Lightbulb className="mt-0.5 size-5 shrink-0" />
                            <div>
                                <p className="flex items-center gap-1.5 text-sm font-semibold">
                                    <tip.icon className="size-3.5" /> {tip.title}
                                </p>
                                <p className="mt-0.5 text-sm leading-relaxed opacity-90">{tip.message}</p>
                            </div>
                        </div>
                    )}

                    <div
                        className="flex animate-fade-up flex-col gap-2 stagger sm:flex-row sm:items-center sm:justify-between"
                        style={{ '--i': 5 } as CSSProperties}
                    >
                        <div className="-mx-4 overflow-x-auto px-4 pb-1 scrollbar-hide sm:mx-0 sm:px-0 sm:pb-0">
                            <Segmented<FilterKey>
                                value={filter}
                                onChange={setFilter}
                                options={[
                                    { value: 'all', label: 'Todos', count: coupons.length },
                                    { value: 'active', label: 'Funcionando', count: counts.working },
                                    { value: 'paused', label: 'Pausados', count: counts.paused },
                                    { value: 'ended', label: 'Encerrados', count: counts.ended },
                                ]}
                            />
                        </div>
                        {coupons.length > 4 && (
                            <SearchInput
                                value={search}
                                onChange={setSearch}
                                placeholder="Buscar pelo código…"
                                aria-label="Buscar cupom pelo código"
                                className="sm:max-w-xs"
                            />
                        )}
                    </div>

                    {visible.length === 0 ? (
                        <div className="rounded-2xl border border-border bg-card shadow-card">
                            <EmptyState
                                compact
                                icon={TicketPercent}
                                title="Nenhum cupom neste filtro"
                                description={search ? `Nenhum código com "${search}".` : 'Escolha outro filtro acima para ver seus cupons.'}
                                action={
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            setFilter('all');
                                            setSearch('');
                                        }}
                                    >
                                        Ver todos
                                    </Button>
                                }
                            />
                        </div>
                    ) : (
                        <ul className="grid grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-3">
                            {visible.map(({ coupon, status, sentence, left }, i) => {
                                const info = STATUS_INFO[status];
                                const live = status === 'active' || status === 'scheduled';
                                const toggling = togglingId === coupon.id;
                                const checked = toggling ? !coupon.is_active : coupon.is_active;
                                const usagePct = coupon.usage_limit ? Math.min(100, (coupon.usage_count / coupon.usage_limit) * 100) : 0;
                                return (
                                    <li key={coupon.id} className="animate-fade-up stagger" style={{ '--i': Math.min(i + 6, 14) } as CSSProperties}>
                                        <article
                                            className={cn(
                                                'lift relative flex h-full overflow-hidden rounded-2xl border border-border bg-card shadow-card hover:border-foreground/15',
                                                deletingId === coupon.id && 'pointer-events-none opacity-50',
                                            )}
                                        >
                                            {/* Canhoto do ticket */}
                                            <div
                                                className={cn(
                                                    'relative flex w-24 shrink-0 flex-col items-center justify-center gap-0.5 px-2 py-5 text-center sm:w-28',
                                                    live ? 'bg-brand text-brand-foreground' : 'bg-muted text-muted-foreground',
                                                )}
                                            >
                                                <span className="text-[1.6rem] leading-none font-black tracking-tight tabular sm:text-3xl">
                                                    {discountValue(coupon.format, coupon.amount, coupon.type)}
                                                </span>
                                                <span className="mt-1 text-[10px] font-bold tracking-wider uppercase opacity-90">
                                                    {coupon.format === 'percentage' && coupon.type === 'delivery' && coupon.amount >= 100
                                                        ? 'entrega'
                                                        : 'de desconto'}
                                                </span>
                                                <span className="mt-2 rounded-full bg-card/20 px-2 py-0.5 text-[10px] font-semibold">
                                                    {TYPE_INFO[coupon.type].title}
                                                </span>
                                            </div>
                                            {/* Picote */}
                                            <div className="relative w-0 border-l-2 border-dashed border-border" aria-hidden>
                                                <span className="absolute -top-2.5 -left-2.5 size-5 rounded-full border border-border bg-background" />
                                                <span className="absolute -bottom-2.5 -left-2.5 size-5 rounded-full border border-border bg-background" />
                                            </div>

                                            {/* Corpo */}
                                            <div className="flex min-w-0 flex-1 flex-col gap-3 p-4">
                                                <div className="flex items-start justify-between gap-2">
                                                    <CopyCodeButton code={coupon.code} />
                                                    <DropdownMenu>
                                                        <DropdownMenuTrigger
                                                            render={
                                                                <Button
                                                                    variant="ghost"
                                                                    size="icon-sm"
                                                                    aria-label={`Ações do cupom ${coupon.code}`}
                                                                    className="-mt-0.5 -mr-1.5 shrink-0"
                                                                />
                                                            }
                                                        >
                                                            <MoreHorizontal />
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent>
                                                            <DropdownMenuItem onClick={() => router.visit(`/dashboard/coupons/${coupon.id}/edit`)}>
                                                                <Pencil /> Editar cupom
                                                            </DropdownMenuItem>
                                                            <DropdownMenuSeparator />
                                                            <DropdownMenuItem variant="destructive" onClick={() => handleDelete(coupon)}>
                                                                <Trash2 /> Excluir cupom
                                                            </DropdownMenuItem>
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                </div>

                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <Badge variant={info.variant}>{info.label}</Badge>
                                                    {coupon.is_public ? (
                                                        <Badge variant="info">
                                                            <Eye /> Na loja
                                                        </Badge>
                                                    ) : (
                                                        <Badge variant="outline">
                                                            <EyeOff /> Só com código
                                                        </Badge>
                                                    )}
                                                    {coupon.first_order_only && (
                                                        <Badge variant="violet">
                                                            <PartyPopper /> 1º pedido
                                                        </Badge>
                                                    )}
                                                    {status === 'active' && left !== null && left <= 7 && (
                                                        <Badge variant="warning">
                                                            {left === 0 ? 'Vence hoje' : left === 1 ? 'Vence amanhã' : `Vence em ${left} dias`}
                                                        </Badge>
                                                    )}
                                                </div>

                                                <p className="text-sm leading-relaxed text-muted-foreground first-letter:uppercase">{sentence}</p>

                                                <div className="mt-auto space-y-3">
                                                    {coupon.usage_limit ? (
                                                        <div>
                                                            <div className="mb-1.5 flex items-center justify-between text-xs">
                                                                <span className="text-muted-foreground">Usos</span>
                                                                <span className="font-semibold text-foreground tabular">
                                                                    {number(coupon.usage_count)} de {number(coupon.usage_limit)}
                                                                </span>
                                                            </div>
                                                            <Progress
                                                                value={usagePct}
                                                                className="h-1.5"
                                                                indicatorClassName={usagePct >= 100 ? 'bg-warning' : 'bg-brand'}
                                                            />
                                                        </div>
                                                    ) : (
                                                        <p className="text-xs text-muted-foreground">
                                                            {coupon.usage_count > 0 ? (
                                                                <>
                                                                    Usado{' '}
                                                                    <strong className="text-foreground tabular">
                                                                        {plural(coupon.usage_count, 'vez', 'vezes')}
                                                                    </strong>{' '}
                                                                    · sem limite
                                                                </>
                                                            ) : (
                                                                'Ainda não foi usado · sem limite de usos'
                                                            )}
                                                        </p>
                                                    )}

                                                    <div className="flex items-center justify-between gap-2 border-t border-border pt-3">
                                                        <div className="flex items-center gap-2 text-sm font-medium text-foreground">
                                                            <Switch
                                                                size="sm"
                                                                checked={checked}
                                                                disabled={toggling}
                                                                onCheckedChange={() => handleToggle(coupon)}
                                                                aria-label={coupon.is_active ? `Pausar cupom ${coupon.code}` : `Ativar cupom ${coupon.code}`}
                                                            />
                                                            <span aria-hidden>{checked ? 'Ligado' : 'Desligado'}</span>
                                                        </div>
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            render={<Link href={`/dashboard/coupons/${coupon.id}/edit`} />}
                                                            nativeButton={false}
                                                        >
                                                            <Pencil /> Editar
                                                        </Button>
                                                    </div>
                                                </div>
                                            </div>
                                        </article>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            )}
        </OwnerLayout>
    );
}
