/** Telas simples da camada: Meus pedidos, Promoções e Perfil da loja. */
import type { Promotion, StoreConfig } from '../types';
import { date, money, plural, time, when } from '../lib/format';
import { paymentMethods } from '../lib/payment-methods';
import { local, maskPhone } from '../lib/phone';
import { waLink } from '../lib/whatsapp';
import type { SavedOrder } from '../stores/orders';
import { component } from './magic';

export function ddMyOrders() {
    return component({
        init() {
            this.$watch('$store.dd.route', () => {
                if (this.open) void this.$store.orders.refresh();
            });
            if (this.open) void this.$store.orders.refresh();
        },

        get open(): boolean {
            return this.$store.dd.route.name === 'pedidos';
        },

        when(o: SavedOrder): string {
            return when(o.created_at);
        },

        /** "Em 16/12/2026 às 19:40" (como no SaaS). */
        stamp(o: SavedOrder): string {
            const day = date(o.created_at);
            return day ? `Em ${day} às ${time(o.created_at)}` : when(o.created_at);
        },

        typeText(o: SavedOrder): string {
            return o.order_type === 'delivery' ? 'Entrega' : o.order_type === 'pickup' ? 'Retirada' : 'No local';
        },

        /** Até 3 itens ("1x X-Burger"); o resto vira "+2 item(ns)". */
        firstItems(o: SavedOrder): string[] {
            return o.items.slice(0, 3).map((i) => `${i.quantity}x ${i.name}`);
        },

        moreItems(o: SavedOrder): string {
            const more = o.items.length - 3;
            return more > 0 ? `+${more} ${more === 1 ? 'item' : 'itens'}` : '';
        },

        canReorder(o: SavedOrder): boolean {
            return !o.merged_into && !o.status.cancelled && !!o.cart?.length;
        },

        itemsText(o: SavedOrder): string {
            const list = o.items.slice(0, 3).map((i) => `${i.quantity}x ${i.name}`);
            if (o.items.length > 3) list.push(`+${o.items.length - 3}`);
            return list.join(', ');
        },

        reorder(o: SavedOrder) {
            const added = this.$store.cart.reorder(o.cart ?? []);
            if (!added) {
                this.$store.dd.toast('Os itens deste pedido não estão mais disponíveis.', 'error');
                return;
            }
            this.$store.dd.toast(
                added < (o.cart ?? []).length ? 'Alguns itens não estão mais disponíveis.' : 'Itens na sacola',
                added < (o.cart ?? []).length ? 'info' : 'ok',
            );
            this.$store.dd.go('#/sacola', true);
        },

        clearAll() {
            if (window.confirm('Apagar a lista de pedidos deste aparelho? Os pedidos continuam na loja.')) this.$store.orders.clear();
        },
    });
}

export function ddPromos() {
    return component({
        get open(): boolean {
            return this.$store.dd.route.name === 'promos';
        },

        get list(): Promotion[] {
            return this.$store.dd.config.promotions ?? [];
        },

        /** "Desconto no pedido" | "Desconto na entrega" | "Desconto total" (o rótulo do SaaS). */
        typeLabel(p: Promotion): string {
            return p.type === 'delivery' ? 'Desconto na entrega' : p.type === 'order' ? 'Desconto no pedido' : 'Desconto total';
        },

        /** "10% OFF" | "R$ 5,00 OFF" (o servidor já manda pronto em headline). */
        offText(p: Promotion): string {
            if (p.headline) return p.headline;
            return p.format === 'percentage' ? `${p.amount}% OFF` : `${money(p.amount)} OFF`;
        },

        until(p: Promotion): string {
            return p.valid_until ? `Válido até ${date(p.valid_until)}` : '';
        },

        left(p: Promotion): string {
            if (p.remaining === null || p.remaining === undefined) return '';
            return p.remaining === 0 ? 'Esgotado' : `${p.remaining} ${p.remaining === 1 ? 'uso restante' : 'usos restantes'}`;
        },

        copied: '' as string,

        async copy(code: string) {
            // "Copiado!" no botão (como o SaaS) só quando a cópia deu certo.
            if (!(await this.$store.dd.copy(code, 'Cupom copiado!'))) return;
            this.copied = code;
            window.setTimeout(() => {
                if (this.copied === code) this.copied = '';
            }, 2000);
        },

        use(code: string) {
            this.$store.checkout.useCoupon(code);
            if (this.$store.cart.count > 0) {
                this.$store.dd.go('#/sacola', true);
                this.$store.dd.toast('Cupom guardado: ele entra no checkout.');
            } else {
                this.$store.dd.toast('Cupom guardado! Ele entra no seu próximo pedido.');
                this.$store.dd.home();
            }
        },
    });
}

export function ddProfile() {
    return component({
        /** O mapa (Google) só carrega quando o cliente pede: nada de chamada de fora sem um toque. */
        mapOn: false,

        get open(): boolean {
            return this.$store.dd.route.name === 'perfil';
        },

        get c(): StoreConfig {
            return this.$store.dd.config;
        },

        get addressText(): string {
            const a = this.c.address;
            return [a.line, [a.city, a.state].filter(Boolean).join(' - '), a.cep].filter(Boolean).join(' · ');
        },

        get mapsQuery(): string {
            const a = this.c.address;
            return [a.line, a.city, a.state].filter(Boolean).join(', ');
        },

        /** "Como chegar": rota no Google Maps (link; abre fora da loja). */
        get directionsUrl(): string {
            return this.mapsQuery ? `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(this.mapsQuery)}` : '';
        },

        get mapEmbedUrl(): string {
            return this.mapsQuery ? `https://maps.google.com/maps?q=${encodeURIComponent(this.mapsQuery)}&output=embed&z=15&hl=pt-BR` : '';
        },

        get whatsappUrl(): string {
            return this.c.whatsapp ? waLink(this.c.whatsapp, 'Olá!') : '';
        },

        get whatsappText(): string {
            return maskPhone(local(this.c.whatsapp));
        },

        get phoneUrl(): string {
            const d = (this.c.phone || '').replace(/\D+/g, '');
            return d ? `tel:+${d.length <= 11 ? `55${d}` : d}` : '';
        },

        get phoneText(): string {
            return maskPhone(local(this.c.phone));
        },

        /** Minutos da entrega no topo (os mesmos do cartão "Entrega" do cardápio). */
        get deliveryMinutes(): number {
            if (!this.c.order.modes.includes('delivery') || this.c.delivery?.delivery_enabled === false) return 0;
            return this.c.order.delivery_minutes || this.c.delivery?.estimated_minutes || 0;
        },

        /** "Pedidos até 23h" (aberta) ou "Abre hoje às 18h" (fechada). */
        get statusNote(): string {
            const st = this.c.status;
            if (this.$store.dd.isOpen) return st?.closes_at && !st.always_open ? `Pedidos até ${clock(st.closes_at)}` : '';
            return st?.opens_label ? `Abre ${st.opens_label}` : '';
        },

        get modeChips(): { key: string; label: string; tone: string }[] {
            const names: Record<string, [string, string]> = {
                delivery: ['Entrega', 'blue'],
                pickup: ['Retirada', 'violet'],
                dine_in: ['Consumo no local', 'amber'],
            };
            return this.c.order.modes.filter((m) => names[m]).map((m) => ({ key: m, label: names[m][0], tone: names[m][1] }));
        },

        /** Formas de pagamento em chips, como no SaaS: Pix, Dinheiro e Cartão juntam as variações; as outras (extensões) vão com o nome. */
        get payChips(): { key: string; label: string; tone: string; icon: string }[] {
            const out: { key: string; label: string; tone: string; icon: string }[] = [];
            const seen = new Set<string>();
            for (const m of this.c.payments?.methods ?? []) {
                const kind = payKind(m.key);
                const chip =
                    kind === 'pix'
                        ? { key: 'pix', label: 'Pix', tone: 'teal', icon: 'pix' }
                        : kind === 'money'
                          ? { key: 'money', label: 'Dinheiro', tone: 'green', icon: 'money' }
                          : kind === 'card'
                            ? { key: 'card', label: 'Cartão', tone: 'blue', icon: 'card' }
                            : VOUCHER.test(m.label)
                              ? { key: m.key, label: m.label, tone: 'violet', icon: 'ticket' }
                              : { key: m.key, label: m.label, tone: 'gray', icon: 'card' };
                if (seen.has(chip.key)) continue;
                seen.add(chip.key);
                out.push(chip);
            }
            const order: Record<string, number> = { pix: 0, money: 1, card: 2 };
            return out.sort((x, y) => (order[x.key] ?? 9) - (order[y.key] ?? 9));
        },

        get deliveryText(): string {
            const d = this.c.delivery;
            if (!d || !this.c.order.modes.includes('delivery') || d.delivery_enabled === false) return '';
            if (d.mode === 'fixed') return d.fixed_fee > 0 ? `Taxa de entrega ${money(d.fixed_fee)}` : 'Entrega grátis';
            if (d.mode === 'bairro') return `Entregamos em ${plural(d.bairros.length, 'bairro', 'bairros')}`;
            return 'Taxa de entrega calculada pelo endereço';
        },

        get hasHours(): boolean {
            return this.c.hours.some((d) => d.slots.length > 0);
        },

        copyAddress() {
            void this.$store.dd.copy(this.addressText, 'Endereço copiado');
        },
    });
}

/** Vale-refeição e afins (chip roxo com o tíquete, como o Voucher do SaaS). */
const VOUCHER = /\b(vale|voucher|ticket|vr|va|alelo|sodexo|pluxee)\b/i;

/** Forma de pagamento → pix | money | card | other (chave do núcleo ou ícone da extensão). */
function payKind(key: string): string {
    if (key === 'pix' || key === 'pix_on_delivery' || key === 'pix_online' || key === 'pix_manual') return 'pix';
    if (key === 'cash' || key === 'money') return 'money';
    if (key === 'credit_card' || key === 'debit_card' || key === 'card_on_delivery' || key === 'card_online' || key === 'card') return 'card';
    const icon = paymentMethods.get(key)?.icon ?? '';
    return icon === 'pix' || icon === 'money' || icon === 'card' ? icon : 'other';
}

/** "23:00" → "23h"; "18:30" → "18:30"; "00:00" → "meia-noite". */
function clock(hhmm: string): string {
    const m = /^(\d{1,2}):(\d{2})/.exec(hhmm);
    if (!m) return hhmm;
    if (m[1] === '00' && m[2] === '00') return 'meia-noite';
    if (hhmm.startsWith('23:59')) return 'meia-noite';
    return m[2] === '00' ? `${Number(m[1])}h` : `${Number(m[1])}:${m[2]}`;
}
