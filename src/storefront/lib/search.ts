/** Busca no cardápio (no aparelho, sem ir ao servidor): sem acento, todas as palavras. */
import type { Category, Product } from '../types';
import { fold } from './format';

interface Indexed {
    product: Product;
    name: string;
    text: string;
}

let cacheKey: unknown = null;
let index: Indexed[] = [];

/** Palavras de extensões para a busca: product.ext.<id>.terms (ex.: as etiquetas do PRO). */
function extTerms(p: Product): string[] {
    const out: string[] = [];
    for (const data of Object.values(p.ext ?? {})) {
        const terms = (data as { terms?: unknown } | null)?.terms;
        if (Array.isArray(terms)) terms.forEach((t) => typeof t === 'string' && out.push(t));
    }
    return out;
}

function build(products: Product[], categories: Category[]): Indexed[] {
    const catName = new Map<number, string>();
    categories.forEach((c) => catName.set(c.id, c.name));
    return products.map((p) => ({
        product: p,
        name: fold(p.name),
        text: fold([p.name, p.description, p.details, catName.get(p.category_id ?? -1) ?? '', ...extTerms(p), ...(p.diets ?? [])].join(' ')),
    }));
}

export function searchProducts(products: Product[], categories: Category[], query: string, limit = 60): Product[] {
    if (cacheKey !== products) {
        index = build(products, categories);
        cacheKey = products;
    }
    const q = fold(query).trim().replace(/\s+/g, ' ');
    if (q.length < 1) return [];
    const words = q.split(' ');

    const scored: { p: Product; score: number }[] = [];
    for (const item of index) {
        if (!words.every((w) => item.text.includes(w))) continue;
        let score = 0;
        if (item.name.startsWith(q)) score += 100;
        else if (item.name.includes(q)) score += 60;
        for (const w of words) {
            if (item.name.includes(w)) score += 10;
            if (new RegExp(`(^|\\s)${w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`).test(item.name)) score += 5;
        }
        if (item.product.sold_out || item.product.off_hours) score -= 20;
        scored.push({ p: item.product, score });
    }
    scored.sort((a, b) => b.score - a.score || a.p.name.localeCompare(b.p.name, 'pt-BR'));
    return scored.slice(0, limit).map((s) => s.p);
}

/*
 * Destaque das palavras achadas (como o SaaS, <mark> no nome e na descrição).
 * Só desenho: quem decide o que aparece é searchProducts.
 */

/** Palavras que não ganham destaque ("de", "com"...), como no SaaS; se só houver essas, valem elas. */
const STOPWORDS = new Set([
    'a',
    'o',
    'as',
    'os',
    'e',
    'de',
    'da',
    'do',
    'das',
    'dos',
    'com',
    'em',
    'no',
    'na',
    'nos',
    'nas',
    'um',
    'uma',
    'ao',
    'aos',
    'pra',
    'pro',
    'para',
    'por',
    'mais',
]);

/** Palavras da descrição mostradas antes da primeira achada, quando ela fica longe do começo. */
const WORDS_BEFORE_HIT = 3;

interface Folded {
    src: string;
    out: string;
    from: number[];
    to: number[];
}

/** Texto sem acento e em minúsculas, com a posição de cada letra no original. */
function foldMap(text: string): Folded {
    const src = String(text ?? '');
    let out = '';
    const from: number[] = [];
    const to: number[] = [];
    let i = 0;
    for (const ch of src) {
        const f = ch.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
        for (let k = 0; k < f.length; k++) {
            out += f[k];
            from.push(i);
            to.push(i + ch.length);
        }
        i += ch.length;
    }
    return { src, out, from, to };
}

function escapeHtml(text: string): string {
    return text.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] ?? c);
}

/** As palavras digitadas que ganham destaque. */
function hitWords(query: string): string[] {
    const all = fold(query)
        .split(/[^a-z0-9]+/)
        .filter(Boolean);
    const kept = all.filter((w) => !STOPWORDS.has(w));
    return kept.length ? kept : all;
}

/** Trechos achados [início, fim) no texto dobrado: no começo de uma palavra ou, com 4 letras ou mais, em qualquer lugar. */
function hitRanges(folded: string, words: string[]): [number, number][] {
    const ranges: [number, number][] = [];
    for (const w of words) {
        for (let at = folded.indexOf(w); at !== -1; at = folded.indexOf(w, at + 1)) {
            const start = at === 0 || !/[a-z0-9]/.test(folded[at - 1]);
            if (start || w.length >= 4) ranges.push([at, at + w.length]);
        }
    }
    return ranges.sort((a, b) => a[0] - b[0]);
}

/** HTML (já escapado) do texto a partir de `start`, com os trechos achados em <mark class="dd-hit">. */
function markHtml(f: Folded, ranges: [number, number][], start = 0): string {
    let html = '';
    let at = start;
    for (const [a, b] of ranges) {
        const end = f.to[b - 1];
        if (end <= at) continue;
        const from = Math.max(f.from[a], at);
        html += escapeHtml(f.src.slice(at, from)) + '<mark class="dd-hit">' + escapeHtml(f.src.slice(from, end)) + '</mark>';
        at = end;
    }
    return html + escapeHtml(f.src.slice(at));
}

/** Nome com as palavras achadas em destaque (HTML escapado). */
export function highlightName(name: string, query: string): string {
    const f = foldMap(name);
    return markHtml(f, hitRanges(f.out, hitWords(query)));
}

/**
 * Descrição com as palavras achadas em destaque (HTML escapado). Quando o
 * nome não tem nenhuma e a primeira achada fica longe do começo, o trecho
 * começa um pouco antes dela ("… "), para aparecer na linha única do resultado.
 */
export function highlightDesc(description: string, name: string, query: string): string {
    const words = hitWords(query);
    const f = foldMap(description);
    const ranges = hitRanges(f.out, words);
    if (!ranges.length || hitRanges(fold(name), words).length) return markHtml(f, ranges);
    const re = /[a-z0-9]+/g;
    const starts: number[] = [];
    for (let m = re.exec(f.out); m; m = re.exec(f.out)) starts.push(m.index);
    const first = starts.filter((s) => s <= ranges[0][0]).length - 1;
    if (first < WORDS_BEFORE_HIT + 1) return markHtml(f, ranges);
    const begin = f.from[starts[first - WORDS_BEFORE_HIT]];
    return '… ' + markHtml(f, ranges, begin);
}
