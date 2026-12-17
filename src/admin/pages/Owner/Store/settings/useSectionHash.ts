import { useCallback, useEffect, useMemo, useState } from 'react';
import { LEGACY_SECTION_IDS, type SectionDef, type SectionId } from './sections';

/**
 * O painel usa o "#" para as telas ("#/dashboard/store"). A seção vem depois de um segundo
 * "#": "#/dashboard/store#entrega". Assim dá para abrir uma seção direto por link
 * (ex.: os "Primeiros passos" do Início apontam para /dashboard/store#pagamentos).
 */
function splitHash(): { base: string; fragment: string } {
    const hash = window.location.hash.replace(/^#/, '');
    const i = hash.indexOf('#');
    if (i === -1) return { base: hash, fragment: '' };
    let fragment = hash.slice(i + 1);
    try {
        fragment = decodeURIComponent(fragment);
    } catch {
        /* fragmento inválido: usa como veio */
    }
    return { base: hash.slice(0, i), fragment: fragment.trim().toLowerCase() };
}

export function useSectionHash(sections: SectionDef[]) {
    const ids = useMemo(() => sections.map((s) => s.id), [sections]);

    /** "entrega", "delivery" (nome antigo)… → id da seção, ou null. */
    const resolve = useCallback(
        (raw: string | null | undefined): SectionId | null => {
            const key = (raw ?? '').trim().toLowerCase();
            if (!key) return null;
            const id = (LEGACY_SECTION_IDS[key] ?? key) as SectionId;
            return ids.includes(id) ? id : null;
        },
        [ids],
    );

    const [section, setSection] = useState<SectionId>(() => resolve(splitHash().fragment) ?? ids[0]);

    // Seção trocada pelo endereço (link colado, voltar/avançar): o roteador não recarrega a tela, ela só muda de seção.
    useEffect(() => {
        const onHash = () => {
            const id = resolve(splitHash().fragment);
            if (id) setSection(id);
        };
        window.addEventListener('hashchange', onHash);
        return () => window.removeEventListener('hashchange', onHash);
    }, [resolve]);

    const select = useCallback((id: SectionId) => {
        setSection(id);
        const { base } = splitHash();
        // Só reescreve o endereço enquanto esta tela está aberta.
        if (base.split('?')[0] !== '/dashboard/store') return;
        const target = `#${base}#${id}`;
        if (window.location.hash === target) return;
        // replaceState: trocar de seção não cria entradas no "voltar" do navegador
        // e não dispara o hashchange (que recarregaria a tela).
        window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}${target}`);
    }, []);

    const active = ids.includes(section) ? section : ids[0];
    return [active, select, resolve] as const;
}
