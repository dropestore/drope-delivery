/**
 * Folha do produto (#/produto/{id}): adicionais, sabores, observação e
 * quantidade. Regras iguais às do SaaS/servidor:
 *  - grupo com máximo 1 = escolha única (toca de novo para tirar, se opcional);
 *  - obrigatório pede pelo menos max(1, mínimo);
 *  - sabores por "maior"/"média" trocam o preço base.
 */
import type { Group, Option, Product, Selection } from '../types';
import { money } from '../lib/format';
import { lineTotal } from '../lib/pricing';
import { waLink } from '../lib/whatsapp';
import { component } from './magic';

export function ddProduct() {
    return component({
        product: null as Product | null,
        qty: 1,
        sel: {} as Selection,
        obs: '',
        tried: false,

        init() {
            this.$watch('$store.dd.route', () => this.sync());
            window.addEventListener('dd:menu', () => this.sync());
            this.sync();
        },

        get open(): boolean {
            return this.$store.dd.route.name === 'produto' && this.product !== null;
        },

        sync() {
            const route = this.$store.dd.route;
            if (route.name !== 'produto') return;
            const product = this.$store.dd.product(route.param);
            if (!product) {
                this.product = null;
                this.$store.dd.toast('Este produto não está mais no cardápio.', 'info');
                this.$store.dd.back();
                return;
            }
            if (!this.product || this.product.id !== product.id) {
                this.product = product;
                this.reset();
            } else {
                this.product = product;
            }
        },

        reset() {
            this.qty = 1;
            this.sel = {};
            this.obs = '';
            this.tried = false;
            this.$nextTick(() => {
                if (this.$refs.scroll) this.$refs.scroll.scrollTop = 0;
            });
        },

        close() {
            this.$store.dd.back();
        },

        // ── Opções ──────────────────────────────────────────────────────

        qtyOf(group: Group, option: Option): number {
            return this.sel[group.id]?.[option.id] ?? 0;
        },

        count(group: Group): number {
            return Object.values(this.sel[group.id] ?? {}).reduce((a, b) => a + b, 0);
        },

        groupDone(group: Group): boolean {
            return this.count(group) >= Math.max(1, group.min);
        },

        get missing(): number[] {
            return (this.product?.groups ?? []).filter((g) => g.required && !this.groupDone(g)).map((g) => g.id);
        },

        get canAdd(): boolean {
            return this.missing.length === 0;
        },

        canInc(group: Group, option: Option): boolean {
            return option.available && (group.max === 0 || this.count(group) < group.max);
        },

        toggle(group: Group, option: Option) {
            if (!option.available) return;
            if (this.qtyOf(group, option) > 0) {
                if (group.required) return; // escolha única obrigatória: troca, não tira
                this.sel[group.id] = {};
                return;
            }
            this.sel[group.id] = { [option.id]: 1 };
        },

        inc(group: Group, option: Option) {
            if (!this.canInc(group, option)) return;
            const current = this.qtyOf(group, option);
            this.sel[group.id] = { ...(this.sel[group.id] ?? {}), [option.id]: current + 1 };
        },

        dec(group: Group, option: Option) {
            const current = this.qtyOf(group, option);
            if (current <= 0) return;
            const next = { ...(this.sel[group.id] ?? {}) };
            if (current === 1) delete next[option.id];
            else next[option.id] = current - 1;
            this.sel[group.id] = next;
        },

        isFlavorPricing(group: Group): boolean {
            return group.type === 'flavor' && group.pricing_mode !== 'sum';
        },

        ruleText(group: Group): string {
            const { min, max } = group;
            const need = group.required ? Math.max(1, min) : min;
            let text: string;
            if (need > 0 && max > 0 && need === max) text = `Escolha ${need} ${need === 1 ? 'opção' : 'opções'}`;
            else if (need > 0 && max > 0) text = `Escolha de ${need} a ${max} opções`;
            else if (need > 0) text = `Escolha pelo menos ${need} ${need === 1 ? 'opção' : 'opções'}`;
            else if (max === 1) text = 'Escolha até 1 opção';
            else if (max > 1) text = `Escolha até ${max} opções`;
            else text = 'Escolha quantas quiser';
            if (this.isFlavorPricing(group)) {
                text += group.pricing_mode === 'highest' ? ' · vale o preço do sabor mais caro' : ' · preço pela média dos sabores';
            }
            if (this.atLimit(group)) text += ' · limite atingido';
            return text;
        },

        optionPrice(group: Group, option: Option): string {
            return this.isFlavorPricing(group) ? money(option.price) : `+ ${money(option.price)}`;
        },

        /** Estados do controle de escolha: escolhido, esgotado (indisponível) e limite atingido. */
        optionClass(group: Group, option: Option): string {
            const on = this.qtyOf(group, option) > 0;
            const classes = [on ? 'is-on' : '', group.max === 1 ? 'is-single' : ''];
            if (!option.available) classes.push('is-soldout', 'is-disabled');
            else if (!on && this.atLimit(group)) classes.push('is-limit');
            return classes.filter(Boolean).join(' ');
        },

        /** Escolha múltipla que chegou no máximo: as outras opções ficam apagadas e o "+" para. */
        atLimit(group: Group): boolean {
            return group.max > 1 && this.count(group) >= group.max;
        },

        /** Escolha única: só a opção escolhida (ou a primeira) fica no caminho do Tab; as setas andam entre elas. */
        tabStop(group: Group, option: Option): boolean {
            const on = group.options.find((o) => o.available && this.qtyOf(group, o) > 0);
            return (on ?? group.options.find((o) => o.available))?.id === option.id;
        },

        /** Setas numa escolha única: vai para a opção vizinha e já escolhe (como um rádio). */
        radioMove(event: KeyboardEvent, group: Group, option: Option, step: number) {
            if (group.max !== 1) return;
            const options = group.options.filter((o) => o.available);
            if (!options.length) return;
            event.preventDefault();
            const at = options.findIndex((o) => o.id === option.id);
            const next = options[(at + step + options.length) % options.length];
            this.sel[group.id] = { [next.id]: 1 };
            const box = (event.currentTarget as HTMLElement).closest('[role="radiogroup"]');
            this.$nextTick(() => box?.querySelector<HTMLElement>('[data-dd-opt="' + next.id + '"]')?.focus());
        },

        // ── Quantidade e botão ──────────────────────────────────────────

        get maxQty(): number {
            const stock = this.product?.stock;
            return stock !== null && stock !== undefined && stock > 0 ? Math.min(99, stock) : 99;
        },

        get blocked(): boolean {
            return !!this.product && (this.product.off_hours || this.product.sold_out);
        },

        get consult(): boolean {
            return this.product?.pricing === 'consultation';
        },

        get total(): number {
            return this.product ? lineTotal(this.product, this.qty, this.sel) : 0;
        },

        get addLabel(): string {
            const p = this.product;
            if (!p) return '';
            if (this.consult) return this.$store.dd.config.whatsapp ? 'Consultar preço no WhatsApp' : 'Preço sob consulta';
            if (p.off_hours) return 'Fora do horário';
            if (p.sold_out) return 'Esgotado';
            if (!this.canAdd) return 'Escolha os obrigatórios';
            return `Adicionar · ${money(this.total)}`;
        },

        add() {
            const p = this.product;
            if (!p) return;
            if (this.consult) {
                const phone = this.$store.dd.config.whatsapp;
                if (phone) window.open(waLink(phone, `Olá! Quero saber o preço de: ${p.name}`), '_blank', 'noopener');
                return;
            }
            if (this.blocked) return;
            if (!this.canAdd) {
                this.tried = true;
                const first = this.missing[0];
                this.$nextTick(() => {
                    const el = document.getElementById(`dd-group-${first}`);
                    el?.scrollIntoView({ block: 'start', behavior: 'smooth' });
                });
                return;
            }
            if (this.$store.cart.add(p, this.sel, this.qty, this.obs)) {
                this.$store.dd.toast(`${p.name} na sacola`);
                this.close();
            }
        },
    });
}
