/**
 * Encaixes: pontos das telas do núcleo onde o PRO, os addons e extensões de
 * terceiros podem acrescentar conteúdo sem copiar a tela inteira.
 *
 *   // no núcleo
 *   <Slot name="order.detail.after" order={order} />
 *
 *   // numa extensão
 *   DropeDelivery.extend({ slots: { 'order.detail.after': ({ order }) => <MeuCartao pedido={order} /> } });
 *
 * Cada encaixe roda isolado: se uma extensão quebrar, a tela continua.
 */
import { Component, Fragment, useSyncExternalStore, type ComponentType, type ReactNode } from 'react';

export type SlotComponent = ComponentType<any>;

const slots = new Map<string, SlotComponent[]>();
const listeners = new Set<() => void>();
let version = 0;

export function registerSlot(name: string, comp: SlotComponent) {
    const list = slots.get(name) ?? [];
    if (!list.includes(comp)) list.push(comp);
    slots.set(name, list);
    version++;
    listeners.forEach((fn) => fn());
}

function subscribe(fn: () => void) {
    listeners.add(fn);
    return () => listeners.delete(fn);
}

/** Há algo registrado no encaixe? (para esconder um título/divisória vazios) */
export function useSlotFilled(name: string): boolean {
    useSyncExternalStore(subscribe, () => version, () => version);
    return (slots.get(name)?.length ?? 0) > 0;
}

class SlotBoundary extends Component<{ name: string; children: ReactNode }, { failed: boolean }> {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidCatch(error: unknown) {
        console.error(`[DROPE Delivery] Erro numa extensão no encaixe "${this.props.name}":`, error);
    }

    render() {
        return this.state.failed ? null : this.props.children;
    }
}

export function Slot({ name, fallback = null, ...props }: { name: string; fallback?: ReactNode } & Record<string, unknown>) {
    useSyncExternalStore(subscribe, () => version, () => version);
    const list = slots.get(name);
    if (!list || list.length === 0) return <>{fallback}</>;
    return (
        <>
            {list.map((Comp, i) => (
                <Fragment key={i}>
                    <SlotBoundary name={name}>
                        <Comp {...props} />
                    </SlotBoundary>
                </Fragment>
            ))}
        </>
    );
}
