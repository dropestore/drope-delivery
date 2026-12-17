import { Link } from '@inertiajs/react';
import { currentUrl } from '@/lib/inertia';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { cn } from '@/lib/utils';
import { number } from '@/lib/format';

function pageList(current: number, last: number): (number | '…')[] {
    if (last <= 7) return Array.from({ length: last }, (_, i) => i + 1);
    const pages: (number | '…')[] = [1];
    const start = Math.max(2, current - 1);
    const end = Math.min(last - 1, current + 1);
    if (start > 2) pages.push('…');
    for (let p = start; p <= end; p++) pages.push(p);
    if (end < last - 1) pages.push('…');
    pages.push(last);
    return pages;
}

function defaultUrl(page: number): string {
    if (typeof window === 'undefined') return `?page=${page}`;
    // O painel vive no hash do wp-admin (#/dashboard/...): a página entra na query dele.
    const url = new URL(currentUrl(), 'http://painel.local');
    url.searchParams.set('page', String(page));
    return url.pathname + url.search;
}

/**
 * Paginação padrão (compatível com o paginator do Laravel).
 * Mostra "Mostrando X–Y de Z" + páginas numeradas. Mantém filtros da URL.
 */
export function Pagination({
    currentPage,
    lastPage,
    total,
    from,
    to,
    buildUrl = defaultUrl,
    className,
    noun = 'resultados',
}: {
    currentPage: number;
    lastPage: number;
    total?: number;
    from?: number | null;
    to?: number | null;
    buildUrl?: (page: number) => string;
    className?: string;
    /** Palavra usada no resumo: "pedidos", "clientes"… */
    noun?: string;
}) {
    if (lastPage <= 1 && !total) return null;
    const itemClass =
        'inline-flex h-9 min-w-9 items-center justify-center rounded-xl px-2.5 text-sm font-medium tabular transition-colors';

    return (
        <nav aria-label="Paginação" className={cn('flex flex-col items-center justify-between gap-3 sm:flex-row', className)}>
            {total !== undefined && (
                <p className="text-sm text-muted-foreground">
                    {from && to ? (
                        <>
                            Mostrando <span className="font-medium text-foreground">{number(from)} a {number(to)}</span> de{' '}
                            <span className="font-medium text-foreground">{number(total)}</span> {noun}
                        </>
                    ) : (
                        <>
                            <span className="font-medium text-foreground">{number(total)}</span> {noun}
                        </>
                    )}
                </p>
            )}
            {lastPage > 1 && (
                <div className="flex items-center gap-1">
                    {currentPage > 1 ? (
                        <Link href={buildUrl(currentPage - 1)} preserveScroll preserveState className={cn(itemClass, 'text-muted-foreground hover:bg-muted hover:text-foreground')} aria-label="Página anterior">
                            <ChevronLeft className="size-4" />
                        </Link>
                    ) : (
                        <span className={cn(itemClass, 'text-muted-foreground/40')} aria-hidden>
                            <ChevronLeft className="size-4" />
                        </span>
                    )}
                    {pageList(currentPage, lastPage).map((p, i) =>
                        p === '…' ? (
                            <span key={`e${i}`} className={cn(itemClass, 'text-muted-foreground')}>…</span>
                        ) : (
                            <Link
                                key={p}
                                href={buildUrl(p)}
                                preserveScroll
                                preserveState
                                aria-current={p === currentPage ? 'page' : undefined}
                                className={cn(
                                    itemClass,
                                    p === currentPage ? 'bg-primary text-primary-foreground shadow-card' : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                                )}
                            >
                                {p}
                            </Link>
                        ),
                    )}
                    {currentPage < lastPage ? (
                        <Link href={buildUrl(currentPage + 1)} preserveScroll preserveState className={cn(itemClass, 'text-muted-foreground hover:bg-muted hover:text-foreground')} aria-label="Próxima página">
                            <ChevronRight className="size-4" />
                        </Link>
                    ) : (
                        <span className={cn(itemClass, 'text-muted-foreground/40')} aria-hidden>
                            <ChevronRight className="size-4" />
                        </span>
                    )}
                </div>
            )}
        </nav>
    );
}
