/// <reference types="vite/client" />
/**
 * Capa do perfil da loja: os modelos prontos (assets/covers/*.svg) com as cores da loja,
 * para a prévia do painel. A vitrine monta a mesma capa em App\Support\ProfileCover:
 * palette() daqui e de lá precisam continuar iguais.
 */
import { useEffect, useMemo, useState } from 'react';
import templateList from '../../../assets/covers/templates.json';

export type ProfileCoverType = 'none' | 'template' | 'photo';

export interface CoverTemplate {
    key: string;
    name: string;
    /** Tipo de loja para o qual o modelo foi desenhado. */
    hint?: string;
}

export const COVER_TEMPLATES: CoverTemplate[] = templateList;

// Os desenhos (~480 KB de SVG) não vão no pacote principal do painel: cada um é baixado quando uma tela mostra a capa.
const LOADERS = import.meta.glob('../../../assets/covers/*.svg', { query: '?raw', import: 'default' }) as Record<string, () => Promise<string>>;
const RAW = new Map<string, string>();
const PENDING = new Map<string, Promise<string>>();

function loadRaw(key: string): Promise<string> {
    const cached = RAW.get(key);
    if (cached !== undefined) return Promise.resolve(cached);
    let pending = PENDING.get(key);
    if (!pending) {
        const loader = LOADERS[`../../../assets/covers/${key}.svg`];
        pending = loader
            ? loader().then(
                  (raw) => {
                      RAW.set(key, raw);
                      return raw;
                  },
                  () => {
                      PENDING.delete(key); // tenta de novo na próxima vez
                      return '';
                  },
              )
            : Promise.resolve('');
        PENDING.set(key, pending);
    }
    return pending;
}

const DEFAULT_COLOR = '#ff7e01';

function hex(value: string | null | undefined): string | null {
    const v = (value ?? '').trim().toLowerCase();
    const short = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/.exec(v);
    if (short) return `#${short[1]}${short[1]}${short[2]}${short[2]}${short[3]}${short[3]}`;
    return /^#[0-9a-f]{6}$/.test(v) ? v : null;
}

function rgb(h: string): [number, number, number] {
    return [parseInt(h.slice(1, 3), 16), parseInt(h.slice(3, 5), 16), parseInt(h.slice(5, 7), 16)];
}

function mix(a: string, b: string, t: number): string {
    const A = rgb(a);
    const B = rgb(b);
    return `#${A.map((v, i) =>
        Math.round(Math.max(0, Math.min(255, v + (B[i] - v) * t)))
            .toString(16)
            .padStart(2, '0'),
    ).join('')}`;
}

function luminance(h: string): number {
    const [r, g, b] = rgb(h).map((v) => {
        const c = v / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function hsl(h: string): [number, number, number] {
    const [r, g, b] = rgb(h).map((v) => v / 255);
    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    const l = (max + min) / 2;
    if (max === min) return [0, 0, l];
    const d = max - min;
    const s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
    const hue = max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
    return [hue * 60, s, l];
}

/** Cores do modelo a partir da cor principal (e da secundária, se for escura). */
export function coverPalette(primary: string | null | undefined, secondary?: string | null): Record<string, string> {
    const base = hex(primary) ?? DEFAULT_COLOR;
    const second = hex(secondary);
    // Marca muito escura (preto, azul-marinho): o tom de contraste clareia em vez de escurecer.
    const dark = luminance(base) < 0.05;
    const [h, s, l] = hsl(base);
    return {
        base,
        deep: dark ? mix(base, '#ffffff', 0.2) : mix(base, '#000000', 0.24),
        deeper: dark ? mix(base, '#ffffff', 0.36) : mix(base, '#000000', 0.46),
        mid: mix(base, '#ffffff', 0.28),
        soft: mix(base, '#ffffff', 0.52),
        light: mix(base, '#ffffff', 0.76),
        paper: mix(base, '#ffffff', 0.91),
        pop: h >= 38 && h <= 80 && s >= 0.35 && l >= 0.35 ? '#ffffff' : '#ffc83d',
        ink: dark ? mix(base, '#ffffff', 0.52) : second !== null && luminance(second) < 0.18 ? second : mix(base, '#000000', 0.46),
    };
}

/**
 * O modelo pronto, com as cores da loja, como imagem (data URI). Imagem e não SVG solto na página:
 * o navegador desenha cada capa uma vez só e a lista de modelos não enche a tela de elementos.
 * Na tag <img> use object-cover com object-bottom, o mesmo enquadramento da vitrine (xMidYMax slice).
 */
export function coverImage(key: string, primary: string | null | undefined, secondary: string | null | undefined): string {
    const raw = RAW.get(key);
    return raw ? paint(raw, primary, secondary) : '';
}

/**
 * coverImage() dentro de um componente: baixa o desenho na primeira vez e devolve '' enquanto ele não chega.
 * Passe null em key quando não houver modelo.
 */
export function useCoverImage(key: string | null | undefined, primary: string | null | undefined, secondary: string | null | undefined): string {
    const [raw, setRaw] = useState<string>(() => (key ? (RAW.get(key) ?? '') : ''));
    useEffect(() => {
        if (!key) {
            setRaw('');
            return;
        }
        const cached = RAW.get(key);
        if (cached !== undefined) {
            setRaw(cached);
            return;
        }
        let alive = true;
        void loadRaw(key).then((value) => {
            if (alive) setRaw(value);
        });
        return () => {
            alive = false;
        };
    }, [key]);
    return useMemo(() => (raw ? paint(raw, primary, secondary) : ''), [raw, primary, secondary]);
}

/** Baixa todos os modelos (ex.: antes de abrir a lista de escolha). */
export function preloadCoverTemplates(): Promise<void> {
    return Promise.all(COVER_TEMPLATES.map((t) => loadRaw(t.key))).then(() => undefined);
}

function paint(raw: string, primary: string | null | undefined, secondary: string | null | undefined): string {
    const colors = coverPalette(primary, secondary);
    // Largura e altura explícitas: sem elas alguns navegadores tratam o SVG em <img> como 300 x 150.
    const size = /viewBox="0 0 (\d+) (\d+)"/.exec(raw);
    const svg = raw
        .trim()
        .replace(/\{\{(\w+)\}\}/g, (_, name: string) => (name === 'uid' ? 'c' : (colors[name] ?? '#000000')))
        .replace(/^<svg\b/, size ? `<svg width="${size[1]}" height="${size[2]}"` : '<svg');
    return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;
}
