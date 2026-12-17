import { useState, type CSSProperties, type ElementType } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    Bike,
    Camera,
    Check,
    CircleDashed,
    Clock,
    Copy,
    CreditCard,
    ExternalLink,
    ImageUp,
    LayoutTemplate,
    MessageCircle,
    PartyPopper,
    Rocket,
    UtensilsCrossed,
    WandSparkles,
} from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast-notification';
import { copyText } from '@/lib/clipboard';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

type Builder = 'blocks' | 'elementor' | 'shortcode';

interface Step {
    key: string;
    title: string;
    description: string;
    href: string;
    done: boolean;
    external?: boolean;
}

interface PageInfo {
    state: 'published' | 'draft' | 'trash' | 'deleted' | 'missing';
    url: string | null;
    name: string;
}

interface Props extends PageProps {
    store_name: string;
    store_url: string;
    steps: Step[];
    progress: { done: number; total: number; percent: number };
    pages: { store: PageInfo; track: PageInfo };
    can_pages: boolean;
    recommended_builder: Builder;
    elementor_active: boolean;
}

const STEP_ICONS: Record<string, ElementType> = {
    pages: LayoutTemplate,
    logo: ImageUp,
    hours: Clock,
    payments: CreditCard,
    delivery: Bike,
    products: UtensilsCrossed,
    photos: Camera,
    crm: MessageCircle,
    first_order: Rocket,
};

const BUILDER_TEXT: Record<Builder, string> = {
    elementor: 'com o Elementor',
    blocks: 'no editor de blocos do WordPress',
    shortcode: 'com o shortcode da loja',
};

function prettyUrl(url: string): string {
    return url.replace(/^https?:\/\//, '').replace(/\/$/, '');
}

function copyLink(url: string) {
    copyText(url).then(
        () => toast.success('Link da loja copiado!'),
        () => toast.error('Não foi possível copiar. Selecione o link e copie.'),
    );
}

function StepAction({ step }: { step: Step }) {
    const label = step.done ? 'Ver' : 'Fazer agora';
    const variant = step.done ? 'ghost' : 'outline';
    if (step.external) {
        return (
            <Button variant={variant} size="sm" nativeButton={false} render={<a href={step.href} target="_blank" rel="noreferrer" />}>
                {label} <ExternalLink />
            </Button>
        );
    }
    return (
        <Button variant={variant} size="sm" nativeButton={false} render={<Link href={step.href} />}>
            {label} <ArrowRight />
        </Button>
    );
}

/** Passo 1: as páginas da loja, com o botão que cria as duas na hora. */
function PagesStep({ props, step }: { props: Props; step: Step | undefined }) {
    const { pages, can_pages: canPages, recommended_builder: builder, store_url: storeUrl } = props;
    const [busy, setBusy] = useState(false);
    const done = step?.done ?? pages.store.state === 'published';
    const liveUrl = pages.store.state === 'published' && pages.store.url ? pages.store.url : storeUrl;

    function createPages() {
        setBusy(true);
        router.post(
            '/dashboard/paginas/todas',
            { builder },
            {
                preserveScroll: true,
                onError: (errors) => {
                    if (errors._error === 'network') toast.error('Sem conexão. Confira a internet e tente de novo.');
                    else if (!errors._error) toast.error(Object.values(errors)[0] ?? 'Não foi possível criar as páginas. Tente de novo.');
                },
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <section
            className={cn('rounded-2xl border bg-card p-5 animate-fade-up stagger sm:p-6', done ? 'border-border' : 'border-foreground/25')}
            style={{ '--i': 1 } as CSSProperties}
        >
            <div className="flex items-start gap-4">
                <span
                    className={cn(
                        'flex size-10 shrink-0 items-center justify-center rounded-full text-sm font-semibold',
                        done ? 'bg-success text-success-foreground' : 'bg-foreground text-background',
                    )}
                >
                    {done ? <Check className="size-5" strokeWidth={3} /> : 1}
                </span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="text-[1.05rem] font-semibold tracking-tight text-foreground">{done ? 'Sua loja já está no site' : 'Crie as páginas da loja'}</h2>
                        {done && <Badge variant="success">Pronto</Badge>}
                    </div>

                    {done ? (
                        <>
                            <p className="mt-1 text-sm leading-relaxed text-muted-foreground">
                                As páginas Cardápio e Acompanhar pedido estão no ar. Este é o link da sua loja: é ele que você divulga.
                            </p>
                            <div className="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center">
                                <div className="flex min-w-0 flex-1 items-center gap-2 rounded-xl border border-border bg-muted/40 py-1.5 pr-1.5 pl-3">
                                    <a href={liveUrl} target="_blank" rel="noreferrer" className="min-w-0 flex-1 truncate text-sm font-medium text-foreground hover:underline">
                                        {prettyUrl(liveUrl)}
                                    </a>
                                    <Button type="button" variant="ghost" size="sm" aria-label="Copiar o link da loja" onClick={() => copyLink(liveUrl)}>
                                        <Copy />
                                        <span className="hidden sm:inline">Copiar</span>
                                    </Button>
                                </div>
                                <Button variant="outline" nativeButton={false} render={<a href={liveUrl} target="_blank" rel="noreferrer" />}>
                                    <ExternalLink /> Ver a loja
                                </Button>
                            </div>
                            {canPages && (
                                <Link href="/dashboard/paginas" className="mt-3 inline-flex items-center gap-1 text-sm font-medium text-foreground underline-offset-2 hover:underline">
                                    Ajustar as páginas e o Elementor <ArrowRight className="size-3.5" />
                                </Link>
                            )}
                        </>
                    ) : canPages ? (
                        <>
                            <p className="mt-1 text-sm leading-relaxed text-muted-foreground">
                                Com um clique, criamos a página <strong className="font-semibold text-foreground">Cardápio</strong> (onde o cliente faz o pedido) e a{' '}
                                <strong className="font-semibold text-foreground">Acompanhar pedido</strong>, montadas {BUILDER_TEXT[builder]} e em tela cheia, como um app.
                            </p>
                            <div className="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center">
                                <Button variant="brand" size="lg" disabled={busy} onClick={createPages}>
                                    <WandSparkles />
                                    {busy ? 'Criando as páginas…' : 'Criar as páginas agora'}
                                </Button>
                                <Button variant="ghost" size="lg" nativeButton={false} render={<Link href="/dashboard/paginas" />}>
                                    Prefiro escolher como
                                </Button>
                            </div>
                            <p className="mt-3 text-xs leading-relaxed text-muted-foreground">Dá para trocar depois, sem perder o endereço das páginas.</p>
                        </>
                    ) : (
                        <p className="mt-1 text-sm leading-relaxed text-muted-foreground">
                            Peça para o administrador do site criar as páginas da loja em DROPE Delivery › Páginas e Elementor.
                        </p>
                    )}
                </div>
            </div>
        </section>
    );
}

export default function Welcome() {
    const props = usePage<Props>().props;
    const { store_name: storeName, store_url: storeUrl, steps, progress } = props;

    const pagesStep = steps.find((s) => s.key === 'pages');
    const others = steps.filter((s) => s.key !== 'pages');
    const allDone = progress.total > 0 && progress.done >= progress.total;

    return (
        <OwnerLayout title="Boas-vindas">
            <div className="mx-auto grid max-w-4xl grid-cols-1 gap-5">
                <header className="animate-fade-up rounded-2xl border border-border bg-card p-6 sm:p-8">
                    <Badge variant="brand" className="h-7 px-3">
                        <PartyPopper /> DROPE Delivery instalado
                    </Badge>
                    <h1 className="mt-4 text-2xl font-semibold tracking-tight text-foreground sm:text-[1.85rem] sm:leading-tight">
                        Boas-vindas! Vamos deixar a {storeName} pronta para vender.
                    </h1>
                    <p className="mt-2 max-w-2xl text-sm leading-relaxed text-muted-foreground">
                        São poucos passos e você pode parar e voltar quando quiser: o que já foi feito fica marcado. Os passos também aparecem no Início do painel.
                    </p>
                    <div className="mt-6 max-w-md">
                        <div className="flex items-center justify-between text-xs font-medium text-muted-foreground">
                            <span>
                                {progress.done} de {progress.total} passos prontos
                            </span>
                            <span className="tabular">{progress.percent}%</span>
                        </div>
                        <div
                            className="mt-2 h-2 overflow-hidden rounded-full bg-muted"
                            role="progressbar"
                            aria-valuenow={progress.percent}
                            aria-valuemin={0}
                            aria-valuemax={100}
                            aria-label="Progresso da configuração da loja"
                        >
                            <div className="h-full rounded-full bg-foreground transition-[width] duration-700" style={{ width: `${progress.percent}%` }} />
                        </div>
                    </div>
                </header>

                <PagesStep props={props} step={pagesStep} />

                <section className="animate-fade-up stagger overflow-hidden rounded-2xl border border-border bg-card" style={{ '--i': 2 } as CSSProperties}>
                    <header className="px-5 pt-5 pb-3 sm:px-6">
                        <h2 className="text-[0.95rem] font-semibold tracking-tight text-foreground">Depois, deixe a loja do seu jeito</h2>
                        <p className="mt-0.5 text-[0.8rem] leading-relaxed text-muted-foreground">Cada passo abre a tela certa do painel.</p>
                    </header>
                    <ol className="divide-y divide-border border-t border-border">
                        {others.map((step, i) => {
                            const Icon = STEP_ICONS[step.key] ?? CircleDashed;
                            return (
                                <li key={step.key} className="flex items-center gap-3 px-5 py-4 sm:gap-4 sm:px-6">
                                    <span
                                        className={cn(
                                            'flex size-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold',
                                            step.done ? 'bg-success text-success-foreground' : 'bg-muted text-muted-foreground',
                                        )}
                                        aria-hidden="true"
                                    >
                                        {step.done ? <Check className="size-4" strokeWidth={3} /> : i + 2}
                                    </span>
                                    <span className="hidden size-9 shrink-0 items-center justify-center rounded-xl bg-muted text-foreground sm:flex">
                                        <Icon className="size-4.5" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className={cn('text-sm font-semibold', step.done ? 'text-muted-foreground line-through decoration-muted-foreground/40' : 'text-foreground')}>
                                            {step.title}
                                            {step.done && <span className="sr-only"> (concluído)</span>}
                                        </p>
                                        <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">{step.description}</p>
                                    </div>
                                    <StepAction step={step} />
                                </li>
                            );
                        })}
                    </ol>
                </section>

                <section
                    className="animate-fade-up stagger flex flex-col gap-4 rounded-2xl bg-muted/60 p-5 sm:flex-row sm:items-center sm:p-6"
                    style={{ '--i': 3 } as CSSProperties}
                >
                    <div className="min-w-0 flex-1">
                        <p className="text-sm font-semibold text-foreground">{allDone ? 'Tudo pronto! Agora é divulgar.' : 'Quando terminar, divulgue o link da loja'}</p>
                        <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                            Coloque <span className="font-medium text-foreground">{prettyUrl(storeUrl)}</span> na bio do Instagram, no status do WhatsApp e no Google.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" onClick={() => copyLink(storeUrl)}>
                            <Copy /> Copiar o link
                        </Button>
                        <Button variant="default" nativeButton={false} render={<Link href="/dashboard" />}>
                            Ir para o Início <ArrowRight />
                        </Button>
                    </div>
                </section>
            </div>
        </OwnerLayout>
    );
}
