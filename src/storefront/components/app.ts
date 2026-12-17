/**
 * Página da loja ([drope_delivery]): a barra de categorias acompanha a
 * rolagem (a categoria visível fica marcada e centralizada) e um toque na
 * categoria rola até a seção, descontando o cabeçalho fixo.
 */
import { component } from './magic';

export function ddApp() {
    return component({
        active: 0,
        observer: null as IntersectionObserver | null,
        visible: new Map<number, number>(),
        clickedAt: 0,

        init() {
            // A barra de categorias gruda logo abaixo do cabeçalho: mede a altura real dele.
            const header = this.$el.querySelector<HTMLElement>('[data-dd-header]');
            if (header) {
                const measure = () => this.$el.style.setProperty('--dd-header-h', `${header.offsetHeight}px`);
                measure();
                if ('ResizeObserver' in window) new ResizeObserver(measure).observe(header);
            }

            const sections = Array.from(this.$el.querySelectorAll<HTMLElement>('.dd-section[data-cat]'));
            if (sections.length) {
                this.active = Number(sections[0].dataset.cat);
                if ('IntersectionObserver' in window) {
                    this.observer = new IntersectionObserver((entries) => this.onIntersect(entries), {
                        rootMargin: `-${this.offset() + 8}px 0px -55% 0px`,
                        threshold: [0, 0.01],
                    });
                    sections.forEach((s) => this.observer?.observe(s));
                }
            }

            window.addEventListener('dd:category', (e) => this.scrollTo(Number((e as CustomEvent).detail)));

            // Link com #categoria-xyz: rola depois que a página assenta.
            const hash = window.location.hash;
            if (/^#categoria-[\w-]+$/.test(hash)) {
                const el = this.$el.querySelector<HTMLElement>(hash.replace(/[^#\w-]/g, ''));
                if (el?.dataset.cat) window.setTimeout(() => this.scrollTo(Number(el.dataset.cat), false), 120);
            }
        },

        destroy() {
            this.observer?.disconnect();
        },

        /** Altura do que fica preso no topo (barra do WP + cabeçalho + categorias). */
        offset(): number {
            const root = getComputedStyle(document.documentElement);
            const top = Number.parseFloat(root.getPropertyValue('--dd-sticky-top')) || 0;
            const header = this.$el.querySelector<HTMLElement>('[data-dd-header]');
            const bar = this.$el.querySelector<HTMLElement>('[data-dd-catbar]');
            return top + (header?.offsetHeight ?? 0) + (bar?.offsetHeight ?? 0);
        },

        onIntersect(entries: IntersectionObserverEntry[]) {
            for (const entry of entries) {
                const id = Number((entry.target as HTMLElement).dataset.cat);
                if (entry.isIntersecting) this.visible.set(id, entry.boundingClientRect.top);
                else this.visible.delete(id);
            }
            if (Date.now() - this.clickedAt < 900) return; // rolagem de um toque: não pisca
            let best: number | null = null;
            let bestTop = Infinity;
            this.visible.forEach((top, id) => {
                if (top < bestTop) {
                    bestTop = top;
                    best = id;
                }
            });
            if (best !== null && best !== this.active) {
                this.active = best;
                this.centerPill(best);
            }
        },

        centerPill(id: number) {
            const track = this.$el.querySelector<HTMLElement>('[data-dd-cattrack]');
            const pill = track?.querySelector<HTMLElement>(`[data-cat="${id}"]`);
            if (!track || !pill) return;
            const left = pill.offsetLeft - (track.clientWidth - pill.offsetWidth) / 2;
            track.scrollTo({ left: Math.max(0, left), behavior: 'smooth' });
        },

        scrollTo(id: number, smooth = true) {
            const section = this.$el.querySelector<HTMLElement>(`.dd-section[data-cat="${id}"]`);
            if (!section) return;
            this.active = id;
            this.clickedAt = Date.now();
            this.centerPill(id);
            const y = section.getBoundingClientRect().top + window.scrollY - this.offset() - 8;
            const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            window.scrollTo({ top: Math.max(0, y), behavior: smooth && !reduce ? 'smooth' : 'auto' });
        },
    });
}
