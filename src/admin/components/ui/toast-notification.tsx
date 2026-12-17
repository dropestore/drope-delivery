import { useState, useEffect, useCallback, useRef } from 'react';
import { CircleCheck, CircleX, TriangleAlert, Info, X as XIcon } from 'lucide-react';

// ─── Types ──────────────────────────────────────────────────────────────────

type ToastType = 'success' | 'error' | 'warning' | 'info';

interface ToastItem {
    id: string;
    type: ToastType;
    message: string;
    exiting?: boolean;
}

interface ConfirmOptions {
    message: string;
    onConfirm: () => void;
    onCancel?: () => void;
}

// ─── Ícones ──────────────────────────────────────────────────────────────────

const typeConfig: Record<ToastType, { chip: string; bar: string; Icon: typeof Info }> = {
    success: { chip: 'bg-success-soft text-success-text', bar: 'bg-success', Icon: CircleCheck },
    error:   { chip: 'bg-danger-soft text-danger-text',   bar: 'bg-danger',  Icon: CircleX },
    warning: { chip: 'bg-warning-soft text-warning-text', bar: 'bg-warning', Icon: TriangleAlert },
    info:    { chip: 'bg-info-soft text-info-text',       bar: 'bg-info',    Icon: Info },
};

// ─── Global event bus ───────────────────────────────────────────────────────

type ToastListener = (item: ToastItem) => void;
type ConfirmListener = (opts: ConfirmOptions) => void;

let toastListeners: ToastListener[] = [];
let confirmListeners: ConfirmListener[] = [];

function emitToast(type: ToastType, message: string) {
    const item: ToastItem = {
        id: Math.random().toString(36).slice(2) + Date.now().toString(36),
        type,
        message,
    };
    toastListeners.forEach((fn) => fn(item));
}

function emitConfirm(opts: ConfirmOptions) {
    confirmListeners.forEach((fn) => fn(opts));
}

// ─── Global toast API ───────────────────────────────────────────────────────

export const toast = {
    success: (msg: string) => emitToast('success', msg),
    error:   (msg: string) => emitToast('error', msg),
    warning: (msg: string) => emitToast('warning', msg),
    info:    (msg: string) => emitToast('info', msg),
    confirm: (message: string, onConfirm: () => void, onCancel?: () => void) => {
        emitConfirm({ message, onConfirm, onCancel });
    },
};

// Expose globally so non-module code can access it
if (typeof window !== 'undefined') {
    (window as any).toast = toast;
}

// ─── Single toast item component ────────────────────────────────────────────

function ToastItemComponent({
    item,
    onDismiss,
}: {
    item: ToastItem;
    onDismiss: (id: string) => void;
}) {
    const cfg = typeConfig[item.type];
    const Icon = cfg.Icon;
    const timerRef = useRef<ReturnType<typeof setTimeout>>(undefined);
    const duration = item.type === 'error' ? 6000 : 4000;

    useEffect(() => {
        timerRef.current = setTimeout(() => onDismiss(item.id), duration);
        return () => clearTimeout(timerRef.current);
    }, [item.id, onDismiss, duration]);

    return (
        <div
            role={item.type === 'error' ? 'alert' : 'status'}
            className={`relative flex w-[min(22rem,calc(100vw-2rem))] items-start gap-3 overflow-hidden rounded-2xl border border-border bg-popover/95 px-3.5 py-3 text-popover-foreground shadow-float backdrop-blur-xl ${
                item.exiting ? 'animate-[toastOut_250ms_ease-in_forwards]' : 'animate-[toastIn_420ms_cubic-bezier(0.16,1,0.3,1)_forwards]'
            }`}
        >
            <span className={`flex size-8 shrink-0 items-center justify-center rounded-xl ${cfg.chip}`}>
                <Icon className="size-4" />
            </span>
            <p className="flex-1 pt-1.5 text-sm leading-snug font-medium text-foreground">{item.message}</p>
            <button
                onClick={() => onDismiss(item.id)}
                className="mt-0.5 shrink-0 rounded-lg p-1 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                aria-label="Fechar"
            >
                <XIcon className="size-4" />
            </button>
            <span
                className={`absolute bottom-0 left-0 h-0.5 ${cfg.bar} opacity-60`}
                style={{ animation: `toastProgress ${duration}ms linear forwards` }}
            />
        </div>
    );
}

// ─── Confirm modal component ────────────────────────────────────────────────

function ConfirmModal({
    opts,
    onClose,
}: {
    opts: ConfirmOptions;
    onClose: () => void;
}) {
    function handleConfirm() {
        onClose();
        opts.onConfirm();
    }

    function handleCancel() {
        onClose();
        opts.onCancel?.();
    }

    return (
        <div className="fixed inset-0 z-[9999] flex items-center justify-center p-4" role="alertdialog" aria-modal="true">
            <div className="absolute inset-0 bg-black/45 backdrop-blur-sm animate-[fadeIn_150ms_ease-out]" onClick={handleCancel} />
            <div className="relative w-full max-w-sm rounded-3xl border border-border bg-popover p-6 text-popover-foreground shadow-float animate-[scaleIn_220ms_cubic-bezier(0.16,1,0.3,1)]">
                <div className="flex size-12 items-center justify-center rounded-2xl bg-warning-soft text-warning-text">
                    <TriangleAlert className="size-5" />
                </div>
                <p className="mt-4 text-base font-semibold text-foreground">Tem certeza?</p>
                <p className="mt-1 text-sm leading-relaxed text-muted-foreground">{opts.message}</p>
                <div className="mt-6 flex items-center justify-end gap-2">
                    <button
                        onClick={handleCancel}
                        className="h-10 rounded-xl px-4 text-sm font-semibold text-foreground transition-colors hover:bg-muted"
                    >
                        Cancelar
                    </button>
                    <button
                        autoFocus
                        onClick={handleConfirm}
                        className="h-10 rounded-xl bg-primary px-5 text-sm font-semibold text-primary-foreground shadow-card transition-transform hover:opacity-90 active:scale-[0.97]"
                    >
                        Confirmar
                    </button>
                </div>
            </div>
        </div>
    );
}

// ─── Container — mount once at app root ─────────────────────────────────────

export function ToastContainer() {
    const [toasts, setToasts] = useState<ToastItem[]>([]);
    const [confirmOpts, setConfirmOpts] = useState<ConfirmOptions | null>(null);

    const dismiss = useCallback((id: string) => {
        setToasts((prev) =>
            prev.map((t) => (t.id === id ? { ...t, exiting: true } : t)),
        );
        setTimeout(() => {
            setToasts((prev) => prev.filter((t) => t.id !== id));
        }, 300);
    }, []);

    useEffect(() => {
        const handleToast: ToastListener = (item) => {
            setToasts((prev) => [...prev, item]);
        };
        const handleConfirm: ConfirmListener = (opts) => {
            setConfirmOpts(opts);
        };

        toastListeners.push(handleToast);
        confirmListeners.push(handleConfirm);

        return () => {
            toastListeners = toastListeners.filter((fn) => fn !== handleToast);
            confirmListeners = confirmListeners.filter((fn) => fn !== handleConfirm);
        };
    }, []);

    return (
        <>
            {/* Toast stack — top right */}
            <div className="pointer-events-none fixed top-4 right-4 z-[9998] flex flex-col gap-2 max-sm:top-auto max-sm:right-1/2 max-sm:bottom-24 max-sm:translate-x-1/2" aria-live="polite">
                {toasts.map((t) => (
                    <div key={t.id} className="pointer-events-auto">
                        <ToastItemComponent item={t} onDismiss={dismiss} />
                    </div>
                ))}
            </div>

            {/* Confirm modal */}
            {confirmOpts && (
                <ConfirmModal opts={confirmOpts} onClose={() => setConfirmOpts(null)} />
            )}

            {/* Keyframe animations injected via style tag */}
            <style>{`
                @keyframes toastIn {
                    from { opacity: 0; transform: translateY(-8px) scale(0.96); }
                    to   { opacity: 1; transform: translateY(0) scale(1); }
                }
                @keyframes toastOut {
                    from { opacity: 1; transform: scale(1); }
                    to   { opacity: 0; transform: scale(0.96); }
                }
                @keyframes toastProgress {
                    from { width: 100%; }
                    to   { width: 0%; }
                }
                @keyframes fadeIn {
                    from { opacity: 0; }
                    to   { opacity: 1; }
                }
                @keyframes scaleIn {
                    from { opacity: 0; transform: scale(0.95); }
                    to   { opacity: 1; transform: scale(1); }
                }
            `}</style>
        </>
    );
}

export default ToastContainer;
