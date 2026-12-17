/** Tipos das "mágicas" do Alpine dentro dos componentes (this.$store, this.$refs...). */
import type { CartStore } from '../stores/cart';
import type { CheckoutStore } from '../stores/checkout';
import type { DdStore } from '../stores/dd';
import type { OrdersStore } from '../stores/orders';

export interface Stores {
    dd: DdStore;
    cart: CartStore;
    checkout: CheckoutStore;
    orders: OrdersStore;
}

export interface Magic {
    $store: Stores;
    $refs: Record<string, HTMLElement | undefined>;
    $el: HTMLElement;
    $root: HTMLElement;
    $watch: (expression: string, callback: (value: unknown, old: unknown) => void) => void;
    $nextTick: (callback?: () => void) => Promise<void>;
    $dispatch: (event: string, detail?: unknown) => void;
}

/** Define um componente com this tipado (estado + mágicas). */
export function component<T extends object>(definition: T & ThisType<T & Magic>): T {
    return definition;
}
