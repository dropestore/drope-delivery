/**
 * Tela "Pague com PIX" (mesmo visual da loja do SaaS): contagem regressiva,
 * PIX Copia e Cola com botão de copiar, QR Code (sempre visível no
 * computador; no celular, atrás do botão "Exibir QR Code") e, no Pix da chave
 * da loja, o valor, a chave e o favorecido.
 *
 * O QR é desenhado aqui (SVG, biblioteca uqr), a partir do próprio código:
 * nada de imagem de serviço externo. Todo texto entra como texto (nunca HTML).
 */

import { encode } from 'uqr';
import { post } from '../lib/api';

export interface RequestOptions {
    /** Ignorado: a rota usa o endereço da REST de lib/api (setApiBase), o mesmo do resto da loja. */
    apiBase?: string;
}

/** Pix como vem do servidor: online (do gateway que cobra o Pix) ou da chave da loja. */
export interface PixData {
    type?: 'pix_online' | 'pix_manual' | string;
    /** Copia e cola (Pix online). */
    qr_code?: string | null;
    /** Copia e cola (Pix da chave da loja). */
    payload?: string | null;
    /** PNG do QR em base64 (do gateway): só usado se não houver código. */
    qr_code_base64?: string | null;
    ticket_url?: string | null;
    /** Vencimento (ISO 8601). Sem ele, não há contagem (Pix da chave da loja). */
    expires_at?: string | null;
    /** Segundos até vencer, contados pelo servidor (corrige relógio errado do aparelho). */
    expires_in?: number | null;
    /** Valor em centavos. */
    amount?: number | null;
    /** Pix da chave da loja: chave, tipo, favorecido e cidade. */
    key?: string | null;
    key_type?: string | null;
    beneficiary?: string | null;
    city?: string | null;
    /** Pix online sem código (o gateway falhou): a tela oferece gerar (onRenew). */
    unavailable?: boolean;
    /** Outras chaves do servidor (gateway, reference...): ignoradas aqui. */
    [key: string]: unknown;
}

export interface PixOptions {
    /** Título (padrão: "Pague com PIX"). */
    title?: string;
    /** Linha abaixo do título. */
    subtitle?: string;
    /** Mostra o quadro "Valor do pagamento" (padrão: só no Pix da chave da loja). */
    showAmount?: boolean;
    /** Texto pequeno no fim do quadro. */
    hint?: string | null;
    /** Elemento extra (ex.: botão "Enviar comprovante") logo abaixo do botão de copiar. */
    extra?: HTMLElement | null;
    /** O prazo terminou (chamado uma vez). */
    onExpire?: () => void;
    /**
     * Mostra o botão "Gerar novo código" quando vence. Devolva o novo Pix (ou
     * chame update() você mesmo). Erro → a mensagem aparece no quadro.
     */
    onRenew?: () => Promise<PixData | null | void> | PixData | null | void;
    /** O cliente copiou o código. */
    onCopy?: () => void;
}

export interface PixView {
    /** Troca o Pix mostrado (ex.: novo código) e reinicia a contagem. */
    update(data: PixData): void;
    /** Para a contagem e limpa o elemento. */
    destroy(): void;
}

/** Resposta de POST /store/orders/{token}/pix. */
export interface PixRenewResult {
    paid: boolean;
    pix: PixData | null;
    payment: unknown;
}

const SVG_NS = 'http://www.w3.org/2000/svg';

const ICON_PIX =
    'M242.4 292.5C247.8 287.1 257.1 287.1 262.5 292.5L339.5 369.5C344.9 374.9 344.9 384.1 339.5 389.5L262.5 466.5C257.1 471.9 247.8 471.9 242.4 466.5L165.4 389.5C160 384.1 160 374.9 165.4 369.5L242.4 292.5zM292.5 242.4C287.1 247.8 287.1 257.1 292.5 262.5L369.5 339.5C374.9 344.9 384.1 344.9 389.5 339.5L466.5 262.5C471.9 257.1 471.9 247.8 466.5 242.4L389.5 165.4C384.1 160 374.9 160 369.5 165.4L292.5 242.4zM45.5 242.4C40.1 247.8 40.1 257.1 45.5 262.5L122.5 339.5C127.9 344.9 137.1 344.9 142.5 339.5L219.5 262.5C224.9 257.1 224.9 247.8 219.5 242.4L142.5 165.4C137.1 160 127.9 160 122.5 165.4L45.5 242.4zM242.4 45.5C247.8 40.1 257.1 40.1 262.5 45.5L339.5 122.5C344.9 127.9 344.9 137.1 339.5 142.5L262.5 219.5C257.1 224.9 247.8 224.9 242.4 219.5L165.4 142.5C160 137.1 160 127.9 165.4 122.5L242.4 45.5z';
const ICON_CLOCK = 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z';
const ICON_COPY =
    'M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3';
const ICON_CHECK = 'M5 13l4 4L19 7';
const ICON_REFRESH = 'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15';
const ICON_GRID =
    'M4 3h5a1 1 0 011 1v5a1 1 0 01-1 1H4a1 1 0 01-1-1V4a1 1 0 011-1zM15 3h5a1 1 0 011 1v5a1 1 0 01-1 1h-5a1 1 0 01-1-1V4a1 1 0 011-1zM4 14h5a1 1 0 011 1v5a1 1 0 01-1 1H4a1 1 0 01-1-1v-5a1 1 0 011-1zM15 14h5a1 1 0 011 1v5a1 1 0 01-1 1h-5a1 1 0 01-1-1v-5a1 1 0 011-1z';

const KEY_LABELS: Record<string, string> = {
    phone: 'Telefone',
    email: 'E-mail',
    cpf: 'CPF',
    cnpj: 'CNPJ',
    random: 'Chave aleatória',
};

// ── QR Code ──────────────────────────────────────────────────────────────

/**
 * Desenha o QR Code do texto (Pix copia e cola) como SVG dentro de `el`.
 * Devolve o <svg> criado.
 */
export function renderPixQr(el: HTMLElement, text: string, size = 208): SVGSVGElement {
    const svg = qrSvg(text, size);
    el.replaceChildren(svg);
    return svg;
}

/** <svg> do QR Code (correção de erro M, borda de 2 módulos). */
export function qrSvg(text: string, size = 208): SVGSVGElement {
    const qr = encode(text, { ecc: 'M', border: 2 });
    let d = '';
    for (let y = 0; y < qr.size; y++) {
        const row = qr.data[y];
        for (let x = 0; x < qr.size; x++) {
            if (row[x]) {
                // Junta módulos vizinhos da mesma linha num retângulo só (SVG menor).
                let w = 1;
                while (x + w < qr.size && row[x + w]) w++;
                d += `M${x} ${y}h${w}v1h-${w}z`;
                x += w - 1;
            }
        }
    }

    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', `0 0 ${qr.size} ${qr.size}`);
    svg.setAttribute('width', String(size));
    svg.setAttribute('height', String(size));
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', 'QR Code do Pix');
    svg.setAttribute('shape-rendering', 'crispEdges');
    svg.classList.add('dd-pay-qr-svg');

    const bg = document.createElementNS(SVG_NS, 'rect');
    bg.setAttribute('width', String(qr.size));
    bg.setAttribute('height', String(qr.size));
    bg.setAttribute('fill', '#ffffff');

    const path = document.createElementNS(SVG_NS, 'path');
    path.setAttribute('d', d);
    path.setAttribute('fill', '#000000');

    svg.append(bg, path);
    return svg;
}

// ── Tela do Pix ──────────────────────────────────────────────────────────

/**
 * Monta a tela do Pix em `el` (o conteúdo de `el` é trocado).
 * As opções podem vir junto com os dados ({qr_code, expires_at, onExpire}).
 */
export function renderPix(el: HTMLElement, data: PixData & PixOptions, options: PixOptions = {}): PixView {
    const opts: PixOptions = { ...pickOptions(data), ...options };
    let pix: PixData = data;
    let deadline = 0;
    let timer = 0;
    let expiredFired = false;
    let copiedTimer = 0;
    let destroyed = false;
    let renewLabel = 'Gerar novo código Pix';

    // Estrutura.
    const root = div('dd-pay dd-pay-pix');

    const head = div('dd-pay-head');
    const iconBox = div('dd-pay-icon dd-pay-tint');
    iconBox.append(icon(ICON_PIX, '0 0 512 512', 'dd-pay-icon-pix', true));
    const titles = div('dd-pay-titles');
    const title = text('h3', 'dd-pay-title', opts.title ?? 'Pague com PIX');
    const subtitle = text('p', 'dd-pay-subtitle', opts.subtitle ?? 'Copie o código e pague pelo app do seu banco');
    titles.append(title, subtitle);
    head.append(iconBox, titles);

    const amountBox = div('dd-pay-amount dd-pay-tint');
    const amountLabel = text('p', 'dd-pay-amount-label', 'Valor do pagamento');
    const amountValue = text('p', 'dd-pay-amount-value', '');
    amountBox.append(amountLabel, amountValue);

    const timerBox = div('dd-pay-timer dd-pay-tint');
    const timerText = text('p', 'dd-pay-timer-text', '');
    const timerLabel = text('span', 'dd-pay-timer-label', 'Pague em até ');
    const timerValue = text('span', 'dd-pay-timer-value', '--:--');
    timerText.append(timerLabel, timerValue);
    timerBox.append(icon(ICON_CLOCK, '0 0 24 24', 'dd-pay-timer-icon'), timerText);

    const expiredBox = div('dd-pay-expired');
    expiredBox.setAttribute('role', 'alert');
    const expiredTitle = text('p', 'dd-pay-expired-title', 'Tempo expirado');
    const expiredText = text('p', 'dd-pay-expired-text', '');
    const renewButton = button('dd-pay-btn dd-pay-btn-renew', ICON_REFRESH, 'Gerar novo código Pix');
    const renewError = text('p', 'dd-pay-error', '');
    expiredBox.append(expiredTitle, expiredText, renewButton, renewError);

    const codeSection = div('dd-pay-code');
    const codeLabel = text('p', 'dd-pay-label', 'PIX Copia e Cola');
    const codeBox = div('dd-pay-code-box');
    const codeText = text('p', 'dd-pay-code-text', '');
    codeBox.append(codeText);
    const copyButton = button('dd-pay-btn dd-pay-btn-copy', ICON_COPY, 'Copiar código PIX');
    codeSection.append(codeLabel, codeBox, copyButton);
    if (opts.extra) codeSection.append(opts.extra);

    const qrSection = div('dd-pay-qr');
    const qrToggle = button('dd-pay-qr-toggle', ICON_GRID, 'Exibir QR Code');
    qrToggle.setAttribute('aria-expanded', 'false');
    const qrPanel = div('dd-pay-qr-panel');
    const qrLabel = text('p', 'dd-pay-label dd-pay-qr-label', 'Ou escaneie o QR Code');
    const qrBox = div('dd-pay-qr-box');
    qrPanel.append(qrLabel, qrBox);
    qrSection.append(qrToggle, qrPanel);

    const footer = div('dd-pay-footer');
    const footerKey = text('span', 'dd-pay-footer-key', '');
    const footerName = text('span', 'dd-pay-footer-name', '');
    footer.append(footerKey, footerName);

    const hint = text('p', 'dd-pay-hint', '');

    root.append(head, amountBox, timerBox, expiredBox, codeSection, qrSection, footer, hint);
    el.replaceChildren(root);

    // Ações.
    copyButton.addEventListener('click', () => {
        const code = codeOf(pix);
        if (!code) return;
        void copyText(code, codeText).then((ok) => {
            if (!ok || destroyed) return;
            setCopied(true);
            opts.onCopy?.();
            window.clearTimeout(copiedTimer);
            copiedTimer = window.setTimeout(() => setCopied(false), 3000);
        });
    });

    qrToggle.addEventListener('click', () => {
        const open = !qrSection.classList.contains('is-open');
        qrSection.classList.toggle('is-open', open);
        qrToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        setLabel(qrToggle, open ? 'Ocultar QR Code' : 'Exibir QR Code');
    });

    renewButton.addEventListener('click', () => {
        if (!opts.onRenew || renewButton.disabled) return;
        renewButton.disabled = true;
        renewError.textContent = '';
        setLabel(renewButton, 'Gerando novo código…');
        Promise.resolve()
            .then(() => opts.onRenew?.())
            .then((next) => {
                if (destroyed) return;
                if (next && typeof next === 'object' && codeOf(next as PixData)) view.update(next as PixData);
            })
            .catch((error: unknown) => {
                if (destroyed) return;
                renewError.textContent =
                    error instanceof Error && error.message ? error.message : 'Não foi possível gerar outro código agora. Tente de novo.';
            })
            .finally(() => {
                if (destroyed) return;
                renewButton.disabled = false;
                setLabel(renewButton, renewLabel);
            });
    });

    function setCopied(on: boolean): void {
        copyButton.classList.toggle('is-copied', on);
        copyButton.replaceChildren(icon(on ? ICON_CHECK : ICON_COPY, '0 0 24 24'), text('span', '', on ? 'Código copiado!' : 'Copiar código PIX'));
    }

    function fill(): void {
        const code = codeOf(pix);
        const manual = isManual(pix);

        codeText.textContent = code;
        const base64 = typeof pix.qr_code_base64 === 'string' ? pix.qr_code_base64.replace(/\s+/g, '') : '';
        if (code) {
            renderPixQr(qrBox, code, 208);
        } else if (base64 && /^[A-Za-z0-9+/]+={0,2}$/.test(base64)) {
            const img = document.createElement('img');
            img.alt = 'QR Code do Pix';
            img.width = 208;
            img.height = 208;
            img.src = `data:image/png;base64,${base64}`;
            qrBox.replaceChildren(img);
        } else {
            qrBox.replaceChildren();
        }
        const hasCode = !!code || qrBox.childElementCount > 0;

        const showAmount = opts.showAmount ?? manual;
        const amount = Number(pix.amount);
        amountBox.hidden = !(showAmount && Number.isFinite(amount) && amount > 0);
        amountValue.textContent = Number.isFinite(amount) ? money(amount) : '';

        const keyType = String(pix.key_type ?? '');
        footer.hidden = !(manual && (pix.key || pix.beneficiary));
        footerKey.textContent = pix.key ? `${KEY_LABELS[keyType] ?? 'Chave'}: ${pix.key}` : '';
        footerName.textContent = String(pix.beneficiary ?? '');

        const hintText =
            opts.hint !== undefined
                ? opts.hint
                : manual
                  ? 'Depois de pagar, envie o comprovante para a loja confirmar o seu pedido.'
                  : 'Assim que o pagamento for aprovado, o pedido é confirmado automaticamente. Você pode acompanhar tudo em tempo real.';
        hint.textContent = hintText ?? '';

        renewButton.hidden = !opts.onRenew;
        window.clearInterval(timer);
        expiredFired = false;

        if (!hasCode) {
            // Nenhum código (o gateway falhou quando o pedido foi feito): oferece gerar.
            deadline = 0;
            expiredTitle.textContent = 'Código Pix indisponível';
            expiredText.textContent = opts.onRenew
                ? 'Não foi possível gerar o código Pix. Tente de novo.'
                : 'Fale com a loja para combinar o pagamento.';
            renewLabel = 'Gerar código Pix';
            setLabel(renewButton, renewLabel);
            setExpired(true);
            return;
        }

        expiredTitle.textContent = 'Tempo expirado';
        expiredText.textContent = opts.onRenew
            ? 'Este código Pix venceu. Gere um novo para pagar.'
            : 'Faça um novo pedido para gerar outro código Pix.';
        renewLabel = 'Gerar novo código Pix';
        setLabel(renewButton, renewLabel);

        // Prazo.
        deadline = deadlineOf(pix);
        timerBox.hidden = !deadline;
        if (deadline) {
            tick();
            timer = window.setInterval(tick, 1000);
        } else {
            setExpired(false);
        }
    }

    function tick(): void {
        const left = Math.max(0, Math.round((deadline - Date.now()) / 1000));
        timerValue.textContent = `${pad(Math.floor(left / 60))}:${pad(left % 60)}`;
        if (left <= 0) {
            window.clearInterval(timer);
            setExpired(true);
            if (!expiredFired) {
                expiredFired = true;
                opts.onExpire?.();
            }
        } else {
            setExpired(false);
        }
    }

    function setExpired(expired: boolean): void {
        root.classList.toggle('is-expired', expired);
        expiredBox.hidden = !expired;
        timerBox.hidden = expired || !deadline;
        codeSection.hidden = expired || !codeOf(pix);
        qrSection.hidden = expired;
        hint.hidden = expired || !hint.textContent;
    }

    // Volta à aba depois de pagar no app do banco: o relógio do setInterval pode ter parado.
    const onVisible = (): void => {
        if (!document.hidden && deadline && !destroyed) tick();
    };
    document.addEventListener('visibilitychange', onVisible);

    const view: PixView = {
        update(next: PixData): void {
            if (destroyed) return;
            pix = next;
            renewError.textContent = '';
            fill();
        },
        destroy(): void {
            if (destroyed) return;
            destroyed = true;
            window.clearInterval(timer);
            window.clearTimeout(copiedTimer);
            document.removeEventListener('visibilitychange', onVisible);
            root.remove();
        },
    };

    fill();
    return view;
}

/**
 * POST /store/orders/{token}/pix: devolve o Pix ainda válido ou gera um novo
 * (antes confere no gateway se o anterior já foi pago: aí vem paid=true e
 * pix=null). Erro HTTP → ApiError (lib/api) com a mensagem do servidor.
 */
export function renewPix(orderToken: string, _options: RequestOptions = {}): Promise<PixRenewResult> {
    return post<PixRenewResult>(`store/orders/${encodeURIComponent(orderToken)}/pix`, {}, { timeout: 45000 });
}

// ── Internos ─────────────────────────────────────────────────────────────

function pickOptions(source: PixOptions): PixOptions {
    const out: PixOptions = {};
    const keys: (keyof PixOptions)[] = ['title', 'subtitle', 'showAmount', 'hint', 'extra', 'onExpire', 'onRenew', 'onCopy'];
    for (const key of keys) {
        if (source[key] !== undefined) (out as Record<string, unknown>)[key] = source[key];
    }
    return out;
}

function codeOf(pix: PixData): string {
    return String(pix.qr_code || pix.payload || '').trim();
}

function isManual(pix: PixData): boolean {
    return pix.type === 'pix_manual' || (!pix.qr_code && !!pix.payload);
}

function deadlineOf(pix: PixData): number {
    if (typeof pix.expires_in === 'number' && Number.isFinite(pix.expires_in)) {
        return Date.now() + Math.max(0, pix.expires_in) * 1000;
    }
    if (pix.expires_at) {
        const at = Date.parse(pix.expires_at);
        if (Number.isFinite(at)) return at;
    }
    return 0;
}

/** Copia o texto. Sem a API da área de transferência (site sem HTTPS), usa o jeito antigo; se nada der, seleciona o código. */
async function copyText(value: string, fallbackTarget: HTMLElement): Promise<boolean> {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(value);
            return true;
        }
    } catch {
        /* tenta o jeito antigo */
    }
    try {
        const area = document.createElement('textarea');
        area.value = value;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.top = '-1000px';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        area.setSelectionRange(0, value.length);
        const ok = document.execCommand('copy');
        area.remove();
        if (ok) return true;
    } catch {
        /* seleciona para o cliente copiar */
    }
    const range = document.createRange();
    range.selectNodeContents(fallbackTarget);
    const selection = window.getSelection();
    selection?.removeAllRanges();
    selection?.addRange(range);
    return false;
}

function div(className: string): HTMLDivElement {
    const el = document.createElement('div');
    el.className = className;
    return el;
}

function text<K extends keyof HTMLElementTagNameMap>(tag: K, className: string, value: string): HTMLElementTagNameMap[K] {
    const el = document.createElement(tag);
    if (className) el.className = className;
    el.textContent = value;
    return el;
}

function button(className: string, iconPath: string, label: string): HTMLButtonElement {
    const el = document.createElement('button');
    el.type = 'button';
    el.className = className;
    if (iconPath) el.append(icon(iconPath, '0 0 24 24'));
    el.append(text('span', '', label));
    return el;
}

function setLabel(el: HTMLElement, label: string): void {
    const span = el.querySelector('span');
    if (span) span.textContent = label;
}

function icon(d: string, viewBox: string, className = '', filled = false): SVGSVGElement {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', viewBox);
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    svg.classList.add('dd-pay-svg');
    if (className) svg.classList.add(className);
    const path = document.createElementNS(SVG_NS, 'path');
    path.setAttribute('d', d);
    if (filled) {
        path.setAttribute('fill', 'currentColor');
    } else {
        path.setAttribute('fill', 'none');
        path.setAttribute('stroke', 'currentColor');
        path.setAttribute('stroke-width', '2');
        path.setAttribute('stroke-linecap', 'round');
        path.setAttribute('stroke-linejoin', 'round');
    }
    svg.append(path);
    return svg;
}

function pad(n: number): string {
    return String(n).padStart(2, '0');
}

const BRL = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });

function money(cents: number): string {
    return BRL.format(Math.round(cents) / 100);
}
