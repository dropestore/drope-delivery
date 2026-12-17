import { createContext, useContext } from 'react';
import { Menu } from 'lucide-react';
import { cn } from '@/lib/utils';

export interface ShellContextValue {
    /** Abre o menu de navegação (gaveta lateral). */
    openMenu: () => void;
    /** Abre a busca rápida (Ctrl/⌘+K). */
    openSearch: () => void;
    /** Página em tela cheia (sem topo do shell). */
    fullWidth: boolean;
    /** Modo quiosque (sem menu lateral). */
    immersive: boolean;
    /** Barra de atalhos embaixo no celular (PDV da equipe): ela já navega, então não há botão de menu. */
    tabBar: boolean;
}

export const ShellContext = createContext<ShellContextValue | null>(null);

/** Acesso ao shell a partir das páginas (ex.: telas cheias que precisam abrir o menu). */
export function useShell(): ShellContextValue {
    return (
        useContext(ShellContext) ?? {
            openMenu: () => {},
            openSearch: () => {},
            fullWidth: false,
            immersive: false,
            tabBar: false,
        }
    );
}

/**
 * Botão "Menu" (ícone de três linhas) para páginas em tela cheia (PDV, KDS, gestor de pedidos).
 * Em `fullWidth` aparece só no celular/tablet (no desktop o menu lateral recolhido continua visível);
 * em `immersive` aparece sempre, pois não há menu lateral. Com a barra de atalhos (equipe) não aparece.
 */
export function ShellMenuButton({ className }: { className?: string }) {
    const { openMenu, immersive, tabBar } = useShell();
    if (tabBar) return null;
    return (
        <button
            type="button"
            onClick={openMenu}
            aria-label="Abrir menu"
            className={cn(
                'flex size-10 shrink-0 items-center justify-center rounded-xl text-foreground transition-colors hover:bg-muted',
                !immersive && 'lg:hidden',
                className,
            )}
        >
            <Menu className="size-5" />
        </button>
    );
}
