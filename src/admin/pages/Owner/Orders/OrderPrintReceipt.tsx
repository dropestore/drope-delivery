/**
 * Comanda/recibo para impressora térmica.
 *
 * EXCEÇÃO DO DESIGN SYSTEM: todo o HTML gerado aqui é SÓ PARA IMPRESSÃO e
 * precisa ser monocromático (preto no branco), independente do tema claro/escuro
 * do painel. Por isso as cores fixas (#000, #555…) dentro de `buildReceiptHTML`
 * são intencionais — não troque por tokens do tema.
 */
import type { OrderWithDetail } from '@/types/orders';

interface Props {
    order: OrderWithDetail;
    storeName: string;
    storePhone?: string;
}

function formatCents(cents: number): string {
    return 'R$ ' + ((Number(cents) || 0) / 100).toFixed(2).replace('.', ',');
}

/**
 * HTML-escape any value interpolated into the receipt. The receipt is written
 * into an about:blank window/iframe that inherits the dashboard origin, so an
 * unescaped customer name/observation like `<img onerror=...>` would run as
 * the logged-in owner (stored XSS). Everything dynamic MUST go through esc().
 */
function esc(value: unknown): string {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * Lines printed on the receipt. Source of truth = the live `order.items`
 * (what the detail panel shows and edits), plus extra-fee lines that only
 * exist in `items_snapshot`. Falls back to the snapshot for orders without
 * item rows. Using the snapshot first made removed items keep printing when
 * the in-memory snapshot was stale.
 */
function receiptLines(order: any): any[] {
    const snapshot: any[] = Array.isArray(order.items_snapshot) ? order.items_snapshot : [];
    const items: any[] = Array.isArray(order.items) ? order.items : [];

    if (items.length === 0) {
        return snapshot;
    }

    const lines = items
        .filter((item: any) => !item?.is_extra_fee) // a taxa vem do retrato, marcada como taxa
        .map((item: any) => {
            const extras: any[] = item.extras_snapshot ?? item.extras ?? [];
            const extrasPerUnit = extras.reduce((s: number, e: any) => s + (Number(e.price) || 0) * (Number(e.quantity) || 1), 0);
            const qty = Number(item.quantity) || 1;
            const realUnits = item.pricing_kind === 'pack' ? qty * (Number(item.pack_units) || 1) : qty;
            return {
                product_name: item.product_name ?? item.product?.name ?? 'Item',
                quantity: qty,
                unit_price: (Number(item.price) || 0) + extrasPerUnit,
                subtotal: (Number(item.price) || 0) * qty + extrasPerUnit * realUnits,
                extras_snapshot: extras,
                observations: item.observations,
                pricing_kind: item.pricing_kind,
                pack_units: item.pack_units,
                is_extra_fee: false,
            };
        });

    return [...lines, ...snapshot.filter((s: any) => s?.is_extra_fee)];
}

function formatDateTime(dateStr: string): string {
    const d = new Date(dateStr);
    return (
        d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' }) +
        ' - ' +
        d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
    );
}

/** Pedido agendado: "sáb, 19/12 às 19:30". */
function scheduledText(dateStr: string): string {
    const d = new Date(dateStr);
    const day = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'][d.getDay()] ?? '';
    return `${day}, ${d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' })} às ${d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}`;
}

// Os mesmos rótulos do cupom do PRO (drope-delivery-pro/src/admin/components/printing/receipt.ts).
function paymentMethodLabel(method: string, serverLabel?: string | null): string {
    // O nome do servidor (payment_method_label) vale primeiro: tem o das formas de extensões.
    if (serverLabel) return serverLabel;
    switch (method) {
        case 'pix':
            return 'Pix';
        case 'cash':
            return 'Dinheiro';
        case 'credit_card':
            return 'Cartão de crédito';
        case 'debit_card':
            return 'Cartão de débito';
        case 'card_on_delivery':
            return 'Cartão (na entrega)';
        case 'pix_on_delivery':
            return 'Pix (na entrega)';
        default:
            return method || '-';
    }
}

function paymentStatusLabel(status: string): string {
    switch (status) {
        case 'paid':
            return 'Pago';
        case 'pending':
            return 'A receber';
        case 'failed':
            return 'Recusado';
        case 'refunded':
            return 'Devolvido';
        case 'expired':
            return 'Expirado';
        default:
            return status;
    }
}

function orderTypeLabel(type: string): string {
    switch (type) {
        case 'delivery':
            return 'Entrega';
        case 'pickup':
            return 'Retirada';
        case 'dine_in':
            return 'Pedido na loja';
        default:
            return type;
    }
}

export function buildReceiptHTML(
    order: any,
    storeName: string,
    storePhone?: string,
    printerSettings?: { paper_width?: number; font_size?: number; show_service_fee?: string | boolean },
    branding?: { appName?: string; appUrl?: string },
): string {
    const paperWidth = printerSettings?.paper_width ?? 80; // mm
    const fontSize = printerSettings?.font_size ?? 12; // px
    const sep = '<p style="text-align:center;margin:3px 0;overflow:hidden;">--------------------------------</p>';

    // Markup só de impressão: preto no branco de propósito (ver comentário no topo).
    let html = `
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title> </title>
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  @page { margin: 0mm 0mm 0mm 0mm; size: ${paperWidth}mm auto; }
  body { font-family: monospace; font-size: ${fontSize}px; width: ${paperWidth}mm; margin: 0; padding: 1mm 2mm; color: #000; line-height: 1.3; }
  .center { text-align: center; }
  .bold { font-weight: bold; }
  .row { display: flex; justify-content: space-between; margin: 2px 0; }
  .item-obs { padding-left: 16px; font-style: italic; color: #555; }
  .item-extra { padding-left: 16px; color: #555; }
  @media print { body { margin: 0; padding: 2mm; } }
</style>
</head>
<body>
`;

    // Header
    html += `<p class="center bold" style="font-size:14px;">${esc(storeName)}</p>`;
    if (storePhone) {
        html += `<p class="center">${esc(storePhone)}</p>`;
    }
    html += sep;

    // Order number + type
    html += `<p class="center bold">${esc(order.order_number)} | ${esc(orderTypeLabel(order.order_type))}</p>`;
    // Pedido agendado: dia e hora que o cliente escolheu, em destaque
    if (order.scheduled_for) {
        html += `<p class="center bold">AGENDADO: ${esc(scheduledText(order.scheduled_for))}</p>`;
    }
    html += sep;

    // Date + customer
    html += `<p>${esc(formatDateTime(order.created_at))}</p>`;
    const name = order.customer_name ?? order.customer?.name;
    if (name) html += `<p>${esc(name)}</p>`;
    const phone = order.customer_phone ?? order.customer?.phone;
    if (phone) html += `<p>${esc(phone)}</p>`;

    // Address
    if (order.order_type === 'delivery' && order.address_snapshot) {
        const a = order.address_snapshot;
        let addr = a.street ?? '';
        if (a.number) addr += ', ' + a.number;
        if (addr) html += `<p>${esc(addr)}</p>`;
        if (a.complement) html += `<p>${esc(a.complement)}</p>`;
        if (a.bairro || a.neighborhood) html += `<p>${esc(a.bairro || a.neighborhood)}</p>`;
    }

    // Mesa do pedido (extensão Mesas), como no recibo do PRO. Sem cadastro (pedido antigo do SaaS): a mesa vinha na observação.
    if (order.order_type === 'dine_in' && order.table?.number) {
        html += `<p>Mesa: ${esc(order.table.number)}${order.table.name ? ` · ${esc(order.table.name)}` : ''}</p>`;
    } else if (order.order_type === 'dine_in' && order.observations) {
        html += `<p>Mesa: ${esc(order.observations)}</p>`;
    }

    html += sep;

    // Items — live order.items (+ extra fees), see receiptLines()
    for (const snap of receiptLines(order)) {
        if (snap.is_extra_fee) {
            const feeTotal = snap.subtotal ?? (snap.unit_price ?? snap.price ?? 0) * (snap.quantity ?? 1);
            html += `<div class="row"><span>${esc(snap.product_name ?? snap.name ?? 'Taxa')}</span><span>${formatCents(feeTotal)}</span></div>`;
            continue;
        }
        const qty = snap.quantity ?? 1;
        const name = snap.product_name ?? snap.name ?? 'Item';
        const kindPrefix = snap.pricing_kind === 'pack' ? `Pack ${snap.pack_units ?? ''}un ` : snap.pricing_kind === 'wholesale' ? 'Atacado ' : '';
        const itemTotal = snap.subtotal ?? (snap.unit_price ?? snap.price ?? 0) * qty;
        html += `<div class="row"><span>${esc(qty)} x ${esc(kindPrefix + name)}</span><span>${formatCents(itemTotal)}</span></div>`;
        const extras = snap.extras_snapshot ?? [];
        for (const e of extras) {
            const extraQty = Number(e.quantity) || 1;
            html += `<p class="item-extra">+ ${extraQty > 1 ? esc(extraQty) + 'x ' : ''}${esc(e.name)}${e.price > 0 ? ' (' + formatCents(e.price * extraQty) + ')' : ''}</p>`;
        }
        if (snap.observations) {
            html += `<p class="item-obs">Observação: ${esc(snap.observations)}</p>`;
        }
    }

    html += sep;

    // Totals
    html += `<div class="row"><span>Subtotal:</span><span>${formatCents(order.subtotal)}</span></div>`;
    if (order.delivery_fee > 0) {
        html += `<div class="row"><span>Entrega:</span><span>${formatCents(order.delivery_fee)}</span></div>`;
    }
    // discount = cupom + saldo usado (cashback, prêmios, crédito da loja) + desconto do caixa.
    const couponPart = Number(order.coupon_discount) || 0;
    const walletPart = Number(order.wallet_discount) || 0;
    const otherPart = (Number(order.discount) || 0) - couponPart - walletPart;
    if (couponPart > 0) {
        html += `<div class="row"><span>Cupom:</span><span>- ${formatCents(couponPart)}</span></div>`;
    }
    if (walletPart > 0) {
        html += `<div class="row"><span>Saldo usado:</span><span>- ${formatCents(walletPart)}</span></div>`;
    }
    if (otherPart > 0) {
        html += `<div class="row"><span>Desconto:</span><span>- ${formatCents(otherPart)}</span></div>`;
    }
    if (order.card_surcharge > 0) {
        html += `<div class="row"><span>Taxa cartão:</span><span>${formatCents(order.card_surcharge)}</span></div>`;
    }
    html += `<div class="row bold" style="margin-top:4px;border-top:1px dashed #999;padding-top:4px;"><span>TOTAL:</span><span>${formatCents(order.total)}</span></div>`;
    // Optional 10% service fee (informative — not charged). Off unless the store turned it on.
    if (printerSettings?.show_service_fee === true || printerSettings?.show_service_fee === '1') {
        const serviceFee10 = Math.round(order.subtotal * 0.1);
        html += `<div class="row" style="margin-top:4px;color:#666;"><span>Taxa opcional (10%):</span><span>${formatCents(serviceFee10)}</span></div>`;
        html += `<div class="row" style="color:#666;"><span>Total + 10%:</span><span>${formatCents(order.total + serviceFee10)}</span></div>`;
    }

    html += sep;

    // Payment — same wording as the PRO receipt. The old "Pago online / Pagamento na
    // entrega" line called every unpaid order "na entrega", even an online Pix still waiting.
    html += `<p>Pagamento: ${esc(paymentMethodLabel(order.payment_method, order.payment_method_label))}</p>`;
    html += `<p class="bold">${order.payment_status === 'paid' ? 'PAGO' : `Situação: ${esc(paymentStatusLabel(order.payment_status))}`}</p>`;
    const trocoFor = Number(order.troco_amount) || 0;
    if (order.payment_method === 'cash' && order.payment_status !== 'paid') {
        if (trocoFor > 0) {
            html += `<p class="bold">Troco para: ${formatCents(trocoFor)}</p>`;
            if (trocoFor - order.total > 0) {
                html += `<p class="bold">Levar de troco: ${formatCents(trocoFor - order.total)}</p>`;
            }
        } else {
            html += `<p>Sem necessidade de troco</p>`;
        }
    }

    html += sep;
    const appName = branding?.appName?.trim();
    const appUrl = branding?.appUrl?.trim();
    if (appName) {
        html += `<p class="center bold" style="font-size:11px;">${esc(appName)}</p>`;
    }
    if (appUrl) {
        html += `<p class="center" style="color:#888;font-size:10px;">${esc(appUrl)}</p>`;
    }
    html += `</body></html>`;

    return html;
}

/**
 * Manual print — opens receipt in a new window for preview.
 * Does NOT call window.print() so it won't auto-print with --kiosk-printing.
 * Lojista can print manually with Ctrl+P if needed.
 *
 * Antes, avisa as extensões com o evento cancelável "drope-delivery:print"
 * (detail: order, html, storeName, storePhone, printerSettings, branding). Quem
 * chamar preventDefault() assume a impressão (o PRO usa o layout e as vias da
 * loja). Contrato em docs/extensoes.md.
 */
export function printReceipt(
    order: OrderWithDetail,
    storeName: string,
    storePhone?: string,
    printerSettings?: { paper_width?: number; font_size?: number; show_service_fee?: string | boolean },
    branding?: { appName?: string; appUrl?: string },
) {
    const html = buildReceiptHTML(order, storeName, storePhone, printerSettings, branding);
    const detail = { order, html, storeName, storePhone, printerSettings, branding };
    if (!window.dispatchEvent(new CustomEvent('drope-delivery:print', { cancelable: true, detail }))) return;
    const previewWindow = window.open('', '_blank', 'width=350,height=700');
    if (!previewWindow) {
        // Popup blocked — fallback to iframe print
        const iframe = document.createElement('iframe');
        iframe.style.position = 'fixed';
        iframe.style.right = '0';
        iframe.style.bottom = '0';
        iframe.style.width = '0';
        iframe.style.height = '0';
        iframe.style.border = 'none';
        document.body.appendChild(iframe);
        const doc = iframe.contentDocument || iframe.contentWindow?.document;
        if (doc) {
            doc.open();
            doc.write(html);
            doc.close();
            setTimeout(() => {
                iframe.contentWindow?.print();
                setTimeout(() => document.body.removeChild(iframe), 2000);
            }, 300);
        }
        return;
    }
    previewWindow.document.write(html);
    previewWindow.document.close();
    previewWindow.focus();
}

// A impressão automática (cupom saindo sozinho) não fica no núcleo: é do PRO,
// pelos eventos do gestor (drope-delivery:order-arrived/-released/-status).

// Keep component export for backwards compatibility (renders nothing now)
export function OrderPrintReceipt(_props: Props) {
    return null;
}
