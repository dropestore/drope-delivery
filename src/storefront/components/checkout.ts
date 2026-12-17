/**
 * Tela da sacola/checkout/pagamento (#/sacola, #/checkout, #/pagamento).
 * O estado fica em $store.checkout (co); aqui só o que é da tela.
 */
import type { CartItem, Product } from '../types';
import { component } from './magic';

export function ddCheckout() {
    return component({
        get co() {
            return this.$store.checkout;
        },

        get step(): string {
            return this.$store.checkout.step;
        },

        get open(): boolean {
            return this.step !== '';
        },

        get stepIndex(): number {
            return ['sacola', 'checkout', 'pagamento'].indexOf(this.step);
        },

        init() {
            this.$watch('$store.dd.route', () => this.onRoute());
            this.$watch('$store.checkout.payment', () => this.onPayment());
            this.onRoute();
        },

        onRoute() {
            const co = this.$store.checkout;
            const step = co.step;
            if (!step) {
                co.confirmOpen = false;
                return;
            }
            // A confirmação é do passo de pagamento: o Voltar do navegador sai dela junto (menos enviando).
            if (step !== 'pagamento' && !co.placing) co.confirmOpen = false;
            // Sem itens não há checkout: volta para a sacola (que mostra "vazia").
            if ((step === 'checkout' || step === 'pagamento') && !this.$store.cart.items.length) {
                this.$store.dd.go('#/sacola', true);
                return;
            }
            if (step === 'pagamento') this.$nextTick(() => this.onPayment());
            // A rolagem é do $store.dd (Voltar devolve o ponto; passo novo abre no topo).
            // O foco vai para o começo do passo, como numa página nova (quem usa teclado ou leitor de tela).
            this.$nextTick(() => {
                const active = document.activeElement as HTMLElement | null;
                const panel = this.$refs.panel;
                if (panel && (!active || !panel.contains(active) || active.offsetParent === null)) panel.focus({ preventScroll: true });
            });
        },

        onPayment() {
            const co = this.$store.checkout;
            // Forma de pagamento de extensão (api.payments.register, ex.: o cartão do gateway): desenha no dd-ref="payext".
            if (co.extHandler) {
                if (co.step === 'pagamento') this.$nextTick(() => void co.mountExt(this.$refs.payext ?? null));
            } else if (co.extFor) {
                co.unmountExt();
            }
        },

        close() {
            this.$store.dd.home();
        },

        tab(step: string) {
            const order = ['sacola', 'checkout', 'pagamento'];
            const target = order.indexOf(step);
            if (target < 0 || target === this.stepIndex) return;
            if (target < this.stepIndex) {
                this.$store.dd.backTo(this.stepIndex - target, `#/${step}`);
                return;
            }
            if (step === 'checkout') this.$store.checkout.goCheckout();
            else if (step === 'pagamento') void this.$store.checkout.toPayment();
        },

        // ── Sacola ──────────────────────────────────────────────────────

        thumb(item: CartItem): string {
            return this.$store.dd.product(item.product_id)?.thumb || item.image || '';
        },

        /** "Peça também": mais pedidos/destaques que não estão na sacola. */
        get suggestions(): Product[] {
            const dd = this.$store.dd;
            const inCart = new Set(this.$store.cart.items.map((i) => i.product_id));
            const seen = new Set<number>();
            return dd
                .products([...(dd.menu.most_ordered ?? []), ...(dd.menu.featured ?? [])])
                .filter((p) => {
                    if (seen.has(p.id) || inCart.has(p.id) || p.sold_out || p.off_hours || p.pricing === 'consultation') return false;
                    seen.add(p.id);
                    return true;
                })
                .slice(0, 8);
        },

        quickAdd(p: Product) {
            const needs = p.groups.some((g) => g.required);
            if (needs) {
                this.$store.dd.go(`#/produto/${p.id}`);
                return;
            }
            if (this.$store.cart.add(p, {}, 1)) this.$store.dd.toast(`${p.name} na sacola`);
        },
    });
}
