/** Links e mensagens do WhatsApp (o cliente manda pelo próprio WhatsApp). */
import type { PublicOrder } from '../types';
import { money } from './format';

export const PAYMENT_LABELS: Record<string, string> = {
    pix: 'Pix',
    credit_card: 'Cartão de crédito',
    debit_card: 'Cartão de débito',
    pix_on_delivery: 'Pix na entrega',
    cash: 'Dinheiro',
    card_on_delivery: 'Cartão na entrega',
    store_credit: 'Saldo da loja',
};

export const TYPE_LABELS: Record<string, string> = {
    delivery: 'Entrega',
    pickup: 'Retirada',
    dine_in: 'Consumo no local',
};

export function waLink(phone: string, text = ''): string {
    let d = String(phone ?? '').replace(/\D+/g, '');
    if (d.length === 10 || d.length === 11) d = `55${d}`;
    const q = text ? `?text=${encodeURIComponent(text)}` : '';
    return d ? `https://wa.me/${d}${q}` : `https://wa.me/${q}`;
}

export function addressLine(a: PublicOrder['address']): string {
    if (!a) return '';
    const first = [a.street, a.number].filter(Boolean).join(', ');
    const parts = [first, a.complement, a.bairro, [a.city, a.state].filter(Boolean).join(' - ')].filter((s) => s && String(s).trim());
    return parts.join(' · ');
}

/** Resumo do pedido para mandar à loja ("Enviar pedido no WhatsApp"). */
export function orderMessage(order: PublicOrder, trackingUrl: string): string {
    const lines: string[] = [];
    lines.push(`*Pedido #${order.order_number}*`);
    lines.push('');
    for (const item of order.items) {
        // Taxa extra (embalagem, serviço...): sem quantidade, como no recibo do painel.
        lines.push(`${item.is_extra_fee ? 'Taxa: ' : `${item.quantity}x `}${item.product_name} — ${money(item.total)}`);
        for (const extra of item.extras ?? []) {
            lines.push(`   + ${extra.quantity > 1 ? `${extra.quantity}x ` : ''}${extra.name}`);
        }
        if (item.observations) lines.push(`   Obs.: ${item.observations}`);
    }
    lines.push('');
    lines.push(`Subtotal: ${money(order.subtotal)}`);
    if (order.order_type === 'delivery') lines.push(`Entrega: ${order.delivery_fee > 0 ? money(order.delivery_fee) : 'Grátis'}`);
    if (order.coupon_discount > 0) lines.push(`Cupom${order.coupon_code ? ` ${order.coupon_code}` : ''}: -${money(order.coupon_discount)}`);
    const wallet = Math.max(0, order.wallet_discount ?? 0);
    const other = order.discount - order.coupon_discount - wallet;
    if (other > 0) lines.push(`Desconto: -${money(other)}`);
    if (wallet > 0) lines.push(`Saldo usado: -${money(wallet)}`);
    if (order.card_surcharge > 0) lines.push(`Taxa do cartão: ${money(order.card_surcharge)}`);
    lines.push(`*Total: ${money(order.total)}*`);
    lines.push('');
    lines.push(`Pagamento: ${order.payment_method_label || PAYMENT_LABELS[order.payment_method] || order.payment_method}`);
    if (order.payment_method === 'cash' && order.troco_amount) lines.push(`Troco para: ${money(order.troco_amount)}`);
    lines.push(`Tipo: ${TYPE_LABELS[order.order_type] ?? order.order_type}`);
    if (order.order_type === 'delivery' && order.address) {
        lines.push(`Endereço: ${addressLine(order.address)}`);
        if (order.address.reference) lines.push(`Referência: ${order.address.reference}`);
    }
    if (order.customer_name) lines.push(`Nome: ${order.customer_name}`);
    if (order.observations) lines.push(`Observações: ${order.observations}`);
    lines.push('');
    lines.push(`Acompanhe: ${trackingUrl}`);
    return lines.join('\n');
}
