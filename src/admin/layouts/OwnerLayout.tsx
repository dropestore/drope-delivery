import type { ReactNode } from 'react';
import { AppShell } from './shell/AppShell';

interface Props {
    children: ReactNode;
    title?: string;
    /** Tela cheia: sem topo e sem padding (PDV, gestor de pedidos). O menu vira uma barra de ícones. */
    fullWidth?: boolean;
    /** Modo quiosque: esconde também o menu lateral (ex.: KDS na TV da cozinha). */
    immersive?: boolean;
}

/** Layout do painel da loja (o menu vem do servidor, já filtrado pelo acesso do usuário). */
export default function OwnerLayout({ children, title, fullWidth = false, immersive = false }: Props) {
    return (
        <AppShell variant="owner" title={title} fullWidth={fullWidth || immersive} immersive={immersive}>
            {children}
        </AppShell>
    );
}
