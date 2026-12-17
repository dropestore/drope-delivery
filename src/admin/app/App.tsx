/**
 * Raiz do painel: mostra a tela que o roteador pediu, com barra de progresso,
 * toasts e uma proteção contra erros (uma tela quebrada não derruba o painel).
 */
import { Component, useEffect, useRef, useState, useSyncExternalStore, type ReactNode } from 'react';
import { RefreshCw, TriangleAlert } from 'lucide-react';
import { ToastContainer, toast } from '@/components/ui/toast-notification';
import { router, setFlashHandler, setPageResolver, useRouterState } from '@/lib/inertia';
import { boot } from '@/lib/panel';
import { BrandMark } from '@/layouts/shell/BrandMark';
import { loadPage, loadedPage, onPagesChange, PageNotFoundError } from './pages';

setPageResolver((name) => loadPage(name));

setFlashHandler((flash) => {
    if (flash.success) toast.success(flash.success);
    if (flash.error) toast.error(flash.error);
    if (flash.warning) toast.warning(flash.warning);
    if (flash.info) toast.info(flash.info);
});

// ─── Barra de progresso (aparece só se a troca demorar) ─────────────────────

function ProgressBar({ active }: { active: boolean }) {
    const [visible, setVisible] = useState(false);
    const [width, setWidth] = useState(0);
    const timers = useRef<number[]>([]);

    useEffect(() => {
        timers.current.forEach(clearTimeout);
        timers.current = [];
        if (active) {
            timers.current.push(
                window.setTimeout(() => {
                    setVisible(true);
                    setWidth(18);
                    timers.current.push(window.setTimeout(() => setWidth(62), 120));
                    timers.current.push(window.setTimeout(() => setWidth(84), 900));
                }, 180),
            );
        } else {
            setWidth(100);
            timers.current.push(
                window.setTimeout(() => {
                    setVisible(false);
                    setWidth(0);
                }, 260),
            );
        }
        return () => timers.current.forEach(clearTimeout);
    }, [active]);

    return (
        <div aria-hidden className="pointer-events-none fixed inset-x-0 top-0 z-[100] h-0.5" style={{ opacity: visible ? 1 : 0, transition: 'opacity 200ms' }}>
            <div className="h-full bg-brand shadow-[0_0_8px_var(--brand)]" style={{ width: `${width}%`, transition: 'width 400ms cubic-bezier(0.16,1,0.3,1)' }} />
        </div>
    );
}

// ─── Telas de estado ────────────────────────────────────────────────────────

function Splash() {
    return (
        <div className="flex min-h-dvh items-center justify-center bg-background">
            <div className="flex flex-col items-center gap-4 animate-fade-in">
                <BrandMark className="size-14 animate-pulse" />
                <div className="h-1 w-28 overflow-hidden rounded-full bg-muted">
                    <div className="shimmer h-full w-full" />
                </div>
            </div>
        </div>
    );
}

function ErrorScreen({ title, message, onRetry }: { title: string; message: string; onRetry?: () => void }) {
    const cfg = window.DropeDeliveryBoot;
    return (
        <div className="flex min-h-dvh items-center justify-center bg-background p-6">
            <div className="w-full max-w-md rounded-3xl border border-border bg-card p-8 text-center animate-scale-in">
                <span className="mx-auto flex size-14 items-center justify-center rounded-2xl bg-danger-soft text-danger-text">
                    <TriangleAlert className="size-7" />
                </span>
                <h1 className="mt-5 text-lg font-bold text-foreground">{title}</h1>
                <p className="mt-2 text-sm leading-relaxed text-muted-foreground">{message}</p>
                <div className="mt-6 flex flex-col gap-2 sm:flex-row sm:justify-center">
                    {onRetry && (
                        <button
                            type="button"
                            onClick={onRetry}
                            className="inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-brand px-4 text-sm font-semibold text-brand-foreground hover:bg-brand/90"
                        >
                            <RefreshCw className="size-4" />
                            Tentar de novo
                        </button>
                    )}
                    <a
                        href={'#' + (cfg?.homePath ?? '/dashboard')}
                        className="inline-flex h-10 items-center justify-center rounded-xl border border-border px-4 text-sm font-semibold text-foreground hover:bg-muted"
                    >
                        Ir para o início
                    </a>
                    {cfg?.adminUrl && (
                        <a href={cfg.adminUrl} className="inline-flex h-10 items-center justify-center rounded-xl px-4 text-sm font-medium text-muted-foreground hover:text-foreground">
                            Painel do WordPress
                        </a>
                    )}
                </div>
            </div>
        </div>
    );
}

class PageErrorBoundary extends Component<{ children: ReactNode; resetKey: number }, { error: Error | null }> {
    state: { error: Error | null } = { error: null };

    static getDerivedStateFromError(error: Error) {
        return { error };
    }

    componentDidUpdate(prev: { resetKey: number }) {
        if (prev.resetKey !== this.props.resetKey && this.state.error) this.setState({ error: null });
    }

    componentDidCatch(error: Error) {
        console.error('[DROPE Delivery] Erro na tela: ' + (error?.stack ?? error));
    }

    render() {
        if (this.state.error) {
            const notFound = this.state.error instanceof PageNotFoundError;
            return (
                <ErrorScreen
                    title={notFound ? 'Tela indisponível' : 'Esta tela encontrou um problema'}
                    message={
                        notFound
                            ? 'Esta tela faz parte de uma extensão que não está ativa ou precisa ser atualizada.'
                            : 'Recarregue a página. Se continuar, atualize o DROPE Delivery e as extensões.'
                    }
                    onRetry={() => window.location.reload()}
                />
            );
        }
        return this.props.children;
    }
}

// ─── Tela atual ─────────────────────────────────────────────────────────────

function usePagesVersion() {
    return useSyncExternalStore(
        (fn) => onPagesChange(fn),
        () => pagesVersion,
        () => pagesVersion,
    );
}
let pagesVersion = 0;
onPagesChange(() => pagesVersion++);

function CurrentPage() {
    const { page, key, error } = useRouterState();
    usePagesVersion();
    const [, force] = useState(0);
    const [loadError, setLoadError] = useState<Error | null>(null);

    const name = page?.component ?? '';
    const Comp = name ? loadedPage(name) : undefined;

    useEffect(() => {
        if (!name || Comp) return;
        let alive = true;
        setLoadError(null);
        loadPage(name)
            .then(() => alive && force((n) => n + 1))
            .catch((e: Error) => alive && setLoadError(e));
        return () => {
            alive = false;
        };
    }, [name, Comp]);

    if (error && !page) {
        return (
            <ErrorScreen
                title={error.status === 403 ? 'Sem permissão' : 'Não foi possível abrir o painel'}
                message={error.message}
                onRetry={() => router.reload()}
            />
        );
    }
    if (!page) return <Splash />;
    if (loadError) {
        return (
            <PageErrorBoundary resetKey={key}>
                <Thrower error={loadError} />
            </PageErrorBoundary>
        );
    }
    if (!Comp) return <Splash />;

    return (
        <PageErrorBoundary resetKey={key}>
            <Comp key={key} {...page.props} />
        </PageErrorBoundary>
    );
}

function Thrower({ error }: { error: Error }): null {
    throw error;
}

export function App() {
    const { loading } = useRouterState();
    useEffect(() => {
        // Sem conexão/voltou: o painel avisa uma vez.
        const offline = () => toast.warning('Sem internet. Os pedidos novos aparecem quando a conexão voltar.');
        window.addEventListener('offline', offline);
        return () => window.removeEventListener('offline', offline);
    }, []);

    return (
        <>
            <ProgressBar active={loading} />
            <CurrentPage />
            <ToastContainer />
        </>
    );
}

export function bootError(message: string) {
    return <ErrorScreen title="Painel indisponível" message={message} onRetry={() => window.location.reload()} />;
}

export { boot };
