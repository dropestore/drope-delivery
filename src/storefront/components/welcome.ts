/**
 * Boas-vindas (grátis): aviso com o cupom de primeiro pedido para quem nunca
 * pediu neste aparelho.
 *
 * Os dados vêm de $store.dd.config.welcome: o servidor só manda quando o
 * cupom vale (ligado, de primeiro pedido, na validade e com vaga) e a loja
 * confere de novo a cada atualização da configuração (a página pode vir de um
 * cache). Nada disso é do cliente: o HTML da página é o mesmo para todos.
 *
 * Some ao fechar (para este cupom, neste aparelho) e depois do primeiro pedido.
 */
import type { WelcomeNotice } from '../types';
import { load, save } from '../lib/storage';
import { component } from './magic';

const CLOSED = 'welcome_closed';

/** Hoje no relógio do aparelho ("2026-12-16"). */
function today(): string {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

export function ddWelcome() {
    return component({
        closedCode: '',

        init() {
            this.closedCode = String(load<{ code?: string } | null>(CLOSED, null)?.code ?? '');
        },

        get w(): WelcomeNotice | null {
            const w = this.$store.dd.config.welcome;
            if (!w || !w.code) return null;
            // Página do cache de ontem: o cupom pode ter vencido desde então.
            return w.until && w.until < today() ? null : w;
        },

        get show(): boolean {
            const w = this.w;
            return !!w && !this.$store.orders.ordered && this.closedCode !== w.code;
        },

        /** O cupom já está guardado para o checkout. */
        get saved(): boolean {
            const w = this.w;
            return !!w && this.$store.checkout.coupon === w.code;
        },

        copy() {
            if (this.w) void this.$store.dd.copy(this.w.code, 'Cupom copiado!');
        },

        /** "Usar agora": guarda o cupom; com itens na sacola, já abre a sacola. */
        use() {
            const w = this.w;
            if (!w) return;
            this.$store.checkout.useCoupon(w.code);
            if (this.$store.cart.count > 0) {
                this.$store.dd.go('#/sacola');
                this.$store.dd.toast('Cupom guardado: ele entra no checkout.');
            } else {
                this.$store.dd.toast('Cupom guardado! Ele entra sozinho no seu pedido.');
            }
        },

        close() {
            const code = this.w?.code ?? '';
            this.closedCode = code;
            save(CLOSED, { code, at: Date.now() });
        },
    });
}
