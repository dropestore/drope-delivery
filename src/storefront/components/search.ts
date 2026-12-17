/**
 * Busca (#/busca): filtra o cardápio no aparelho enquanto digita. Desenho do
 * SaaS: página branca, a dica antes de digitar e, nos resultados, a palavra
 * achada em destaque no nome e na descrição.
 */
import type { Product } from '../types';
import { highlightDesc, highlightName, searchProducts } from '../lib/search';
import { component } from './magic';

export function ddSearch() {
    return component({
        q: '',

        get open(): boolean {
            return this.$store.dd.route.name === 'busca';
        },

        get results(): Product[] {
            const menu = this.$store.dd.menu;
            return searchProducts(menu.products ?? [], menu.categories ?? [], this.q);
        },

        /** "1 produto encontrado" / "3 produtos encontrados" (como o SaaS). */
        get countText(): string {
            const n = this.results.length;
            return n === 1 ? '1 produto encontrado' : `${n} produtos encontrados`;
        },

        nameHtml(p: Product): string {
            return highlightName(p.name, this.q);
        },

        descHtml(p: Product): string {
            return highlightDesc(p.description ?? '', p.name, this.q);
        },

        clear() {
            this.q = '';
            this.$refs.input?.focus();
        },

        close() {
            this.$store.dd.back();
        },
    });
}
