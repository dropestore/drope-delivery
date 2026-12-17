/**
 * Pagamentos na loja: a tela do Pix (online ou da chave da loja). Sem
 * framework: funções que montam a tela num elemento.
 *
 * O cartão online não mora aqui: o formulário é do gateway que cobra o
 * cartão e chega como forma de pagamento de extensão (api.payments.register,
 * registrada pelo Pagamento online do DROPE Delivery PRO).
 *
 * Os elementos precisam estar dentro de .dd-sf (o CSS da loja só vale lá).
 * Valores sempre em centavos. Textos para o cliente já em pt-BR.
 *
 * ── Pix ────────────────────────────────────────────────────────────────────
 *
 *   const view = renderPix(el, {
 *       ...order.pix,        // GET /store/orders/{token} → pix (online ou chave da loja)
 *       amount?,             // centavos (mostrado no Pix da chave da loja)
 *       onExpire?,           // venceu (uma vez)
 *       onRenew?,            // botão "Gerar novo código Pix": devolva o novo pix
 *   });
 *   view.update(newPix);     // troca o código e reinicia a contagem
 *   view.destroy();
 *
 *   onRenew: async () => {
 *       const r = await renewPix(orderToken);   // { paid, pix, payment }
 *       if (r.paid) { recarregar o pedido; return null; }
 *       return r.pix;
 *   }
 *
 *   renderPixQr(el, copiaECola, 208) desenha só o QR Code (SVG).
 *
 *   Pix online: o pedido é confirmado sozinho (aviso do gateway, e
 *   conferência quando a loja consulta GET /store/orders/{token}/payment).
 */

import './payments.css';

export { qrSvg, renderPix, renderPixQr, renewPix } from './pix';
export type { PixData, PixOptions, PixRenewResult, PixView, RequestOptions } from './pix';
