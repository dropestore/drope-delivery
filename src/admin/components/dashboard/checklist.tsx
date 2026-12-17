import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowRight, Check } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type { ChecklistData } from './types';

type Step = ChecklistData['steps'][number];

function StepLink({ step, className, children }: { step: Step; className: string; children: ReactNode }) {
    if (step.external) {
        return (
            <a href={step.href} target="_blank" rel="noreferrer" className={className}>
                {children}
            </a>
        );
    }
    return (
        <Link href={step.href} className={className}>
            {children}
        </Link>
    );
}

/**
 * Passo a passo para deixar a loja pronta: destaca o PRÓXIMO passo (uma ação por vez)
 * e mostra o restante como trilha compacta. Some quando tudo estiver feito.
 */
export function SetupChecklist({ checklist }: { checklist: ChecklistData }) {
    if (checklist.percent >= 100) return null;
    const nextIndex = checklist.steps.findIndex((s) => !s.done);
    const next = nextIndex >= 0 ? checklist.steps[nextIndex] : null;

    return (
        <section
            className="rounded-2xl border border-border bg-card p-5 sm:p-6 animate-fade-up stagger"
            style={{ ['--i' as string]: 1 }}
        >
            <div className="grid gap-6 lg:grid-cols-[minmax(0,19rem)_minmax(0,1fr)] lg:items-center">
                <div className="min-w-0">
                    <h2 className="text-lg leading-snug font-semibold tracking-tight">Deixe sua loja pronta para vender</h2>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {checklist.done} de {checklist.total} etapas concluídas
                    </p>
                    <div
                        className="mt-3 h-1.5 overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        aria-valuenow={checklist.percent}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-label="Progresso da configuração da loja"
                    >
                        <div className="h-full rounded-full bg-foreground transition-[width] duration-700" style={{ width: `${checklist.percent}%` }} />
                    </div>
                </div>

                <div className="flex min-w-0 flex-col gap-3">
                    {next && (
                        <div className="flex flex-col gap-3 rounded-xl bg-muted/70 p-4 sm:flex-row sm:items-center">
                            <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-foreground text-sm font-semibold text-background">
                                {nextIndex + 1}
                            </span>
                            <div className="min-w-0 flex-1">
                                <p className="text-xs text-muted-foreground">Próximo passo</p>
                                <p className="text-[0.95rem] leading-snug font-semibold">{next.title}</p>
                                <p className="mt-0.5 text-sm leading-snug text-muted-foreground">{next.description}</p>
                            </div>
                            <Button
                                className="shrink-0 self-start sm:self-center"
                                nativeButton={false}
                                render={next.external ? <a href={next.href} target="_blank" rel="noreferrer" /> : <Link href={next.href} />}
                            >
                                Fazer agora <ArrowRight />
                            </Button>
                        </div>
                    )}

                    <ol className="flex flex-wrap gap-2" aria-label="Todas as etapas">
                        {checklist.steps.map((s, i) => {
                            const isNext = next?.key === s.key;
                            const chip = (
                                <>
                                    <span
                                        className={cn(
                                            'flex size-5 shrink-0 items-center justify-center rounded-full text-[10px] font-bold',
                                            s.done
                                                ? 'bg-success text-success-foreground'
                                                : isNext
                                                  ? 'bg-foreground text-background'
                                                  : 'bg-muted text-muted-foreground',
                                        )}
                                    >
                                        {s.done ? <Check className="size-3" strokeWidth={3} /> : i + 1}
                                    </span>
                                    <span className={cn('truncate', s.done && 'text-muted-foreground line-through decoration-muted-foreground/40')}>
                                        {s.title}
                                    </span>
                                </>
                            );
                            const cls = cn(
                                'inline-flex max-w-full items-center gap-2 rounded-full border py-1 pr-3 pl-1 text-[0.8rem] font-medium transition-colors',
                                s.done
                                    ? 'border-transparent bg-muted/70'
                                    : isNext
                                      ? 'border-foreground/30 bg-card text-foreground'
                                      : 'border-border bg-card hover:bg-accent',
                            );
                            return (
                                <li key={s.key} className="max-w-full" title={s.done ? 'Concluído' : s.description}>
                                    {s.done ? (
                                        <span className={cls}>
                                            {chip}
                                            <span className="sr-only">(concluído)</span>
                                        </span>
                                    ) : (
                                        <StepLink step={s} className={cls}>
                                            {chip}
                                        </StepLink>
                                    )}
                                </li>
                            );
                        })}
                    </ol>
                </div>
            </div>
        </section>
    );
}
