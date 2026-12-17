/**
 * dd-dialog="expressão": tela por cima da página (folha do produto, sacola,
 * pedido...). Enquanto a expressão for verdadeira:
 *  - a página de trás não rola;
 *  - o foco entra na tela e não sai dela com Tab (nas abas Pedidos e Promos e
 *    na sacola vazia, a navegação de baixo, que fica à vista, também entra);
 *  - Esc fecha a de cima (evento "dd-escape"; sem preventDefault → Voltar);
 *  - ao fechar, o foco volta para quem abriu.
 */

const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"]), [contenteditable="true"]';

const stack: HTMLElement[] = [];
let locks = 0;

/** A tela aberta de cima (null = só o cardápio). */
export function topDialog(): HTMLElement | null {
    return stack[stack.length - 1] ?? null;
}

/** Quem rola numa tela: o painel (as telas são páginas: a barra e o pé ficam presos). */
export function scrollerOf(root: HTMLElement | null): HTMLElement | null {
    if (!root) return null;
    return root.querySelector<HTMLElement>(':scope > .dd-modal__panel') ?? root;
}

function lock(): void {
    if (locks++ === 0) {
        const bar = window.innerWidth - document.documentElement.clientWidth;
        document.documentElement.style.setProperty('--dd-scrollbar', `${Math.max(0, bar)}px`);
        document.documentElement.classList.add('dd-locked');
    }
}

function unlock(): void {
    if (locks > 0 && --locks === 0) {
        document.documentElement.classList.remove('dd-locked');
        document.documentElement.style.removeProperty('--dd-scrollbar');
    }
}

function visible(el: HTMLElement): boolean {
    return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
}

function focusables(root: HTMLElement): HTMLElement[] {
    return Array.from(root.querySelectorAll<HTMLElement>(FOCUSABLE)).filter(visible);
}

function focusInto(root: HTMLElement): void {
    const target =
        root.querySelector<HTMLElement>('[data-dd-focus]') ?? root.querySelector<HTMLElement>('[role="document"], .dd-modal__panel') ?? root;
    if (target && visible(target)) {
        if (!target.hasAttribute('tabindex') && !target.matches(FOCUSABLE)) target.setAttribute('tabindex', '-1');
        target.focus({ preventScroll: true });
    }
}

function onKeydown(event: KeyboardEvent): void {
    const top = stack[stack.length - 1];
    if (!top) return;

    if (event.key === 'Escape') {
        event.stopPropagation();
        const ev = new CustomEvent('dd-escape', { cancelable: true });
        top.dispatchEvent(ev);
        if (!ev.defaultPrevented) alpine?.store('dd')?.back();
        return;
    }

    if (event.key !== 'Tab') return;
    // Aba (Pedidos, Promos) e sacola vazia: a navegação de baixo continua à vista e no caminho do Tab.
    const nav = top.classList.contains('dd-modal--screen') ? document.querySelector<HTMLElement>('.dd-layer .dd-nav') : null;
    const roots = nav && visible(nav) ? [top, nav] : [top];
    const items = roots.flatMap(focusables);
    if (!items.length) {
        event.preventDefault();
        return;
    }
    const first = items[0];
    const last = items[items.length - 1];
    const active = document.activeElement as HTMLElement | null;
    if (!active || !roots.some((root) => root.contains(active))) {
        event.preventDefault();
        first.focus();
    } else if (event.shiftKey && active === first) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && active === last) {
        event.preventDefault();
        first.focus();
    }
}

let listening = false;

// eslint-disable-next-line @typescript-eslint/no-explicit-any
let alpine: any = null;

// eslint-disable-next-line @typescript-eslint/no-explicit-any
export function registerDialog(Alpine: any): void {
    alpine = Alpine;
    Alpine.directive(
        'dialog',
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        (el: HTMLElement, { expression }: any, { effect, evaluateLater, cleanup }: any) => {
            if (!listening) {
                listening = true;
                document.addEventListener('keydown', onKeydown);
            }
            const read = evaluateLater(expression);
            let open = false;
            let returnTo: HTMLElement | null = null;

            const close = () => {
                const i = stack.indexOf(el);
                if (i >= 0) stack.splice(i, 1);
                unlock();
                const back = returnTo;
                returnTo = null;
                if (back && document.contains(back) && visible(back)) back.focus({ preventScroll: true });
            };

            effect(() => {
                read((value: unknown) => {
                    const next = !!value;
                    if (next === open) return;
                    open = next;
                    if (next) {
                        returnTo = document.activeElement as HTMLElement | null;
                        stack.push(el);
                        lock();
                        requestAnimationFrame(() => requestAnimationFrame(() => open && focusInto(el)));
                    } else {
                        close();
                    }
                });
            });

            cleanup(() => {
                if (open) close();
            });
        },
    );
}
