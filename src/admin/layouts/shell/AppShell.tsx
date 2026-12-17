import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Bell,
    Building2,
    Check,
    ChevronsUpDown,
    CircleCheck,
    ClipboardList,
    Crown,
    ExternalLink,
    FileText,
    Info,
    KeyRound,
    LayoutDashboard,
    LayoutPanelLeft,
    LifeBuoy,
    Lock,
    LogOut,
    Mail,
    Menu,
    MessageCircle,
    Monitor,
    Moon,
    OctagonAlert,
    Package,
    PanelLeftClose,
    PanelLeftOpen,
    Plus,
    Puzzle,
    Rocket,
    Search,
    ShoppingCart,
    Sun,
    TriangleAlert,
    UserRound,
    X,
    type LucideIcon,
} from 'lucide-react';
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuLinkItem,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Kbd } from '@/components/ui/kbd';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { useTheme, type ThemePreference } from '@/lib/theme';
import { onStoreChange } from '@/lib/realtime';
import { currentUrl } from '@/lib/inertia';
import { boot, panelJson } from '@/lib/panel';
import { wpAdminUrl, wpLogout, wpProfileUrl } from '@/lib/wp';
import { LiveIndicator } from '@/components/panel/live-indicator';
import type { PageProps, PlatformAnnouncement, PlatformSupport, StoreOption, User } from '@/types';
import { CommandPalette } from './CommandPalette';
import { StaffAccountSheet } from './StaffAccountSheet';
import { ThemeToggle } from './ThemeToggle';
import { StoreStatusControl, type StoreStatusData } from './StoreStatus';
import { BrandLockup, BrandMark, BrandWordmark } from './BrandMark';
import { findActive, toNavGroups, type NavGroup, type NavItem, type ServerNavGroup } from './nav';
import { ShellContext, type ShellContextValue } from './context';

/** owner: painel da loja | staff: app da equipe (PDV no celular, PRO). */
type Variant = 'owner' | 'staff';

interface ShellProps {
    variant: Variant;
    /** Menu próprio (ex.: app da equipe). Sem ele, usa o menu que o servidor mandou. */
    nav?: NavGroup[];
    title?: string;
    children: ReactNode;
    /** Tela cheia sem padding/topo (PDV, KDS, gestor de pedidos). */
    fullWidth?: boolean;
    /** Esconde também o menu lateral (modo quiosque — ex.: KDS na TV da cozinha). */
    immersive?: boolean;
    /** Faixas de aviso acima do conteúdo (ex.: alerta do cron no admin). */
    banners?: ReactNode;
    /** Sem o topo do shell: a página tem o próprio (ex.: detalhe do pedido no PDV, com o botão voltar). */
    hideHeader?: boolean;
}

/** Edição do DROPE Delivery neste site (grátis ou PRO) e situação da licença. */
export interface EditionInfo {
    pro: boolean;
    /** PRO instalado e ativo (mesmo sem licença válida). */
    pro_active: boolean;
    /** Licença do PRO válida neste site. */
    licensed: boolean;
    label: string;
    upgrade_url: string;
    /** Aviso sobre a licença (vencendo, vencida, inválida). */
    license_notice?: { tone: 'warning' | 'danger'; text: string } | null;
}

interface SharedProps extends PageProps {
    tenant?: {
        id?: string | number;
        name?: string;
        slug?: string;
        logo?: string | null;
        primary_color?: string;
        uses_tables?: boolean;
        store_url?: string | null;
    } | null;
    store_status?: StoreStatusData | null;
    nav?: ServerNavGroup[];
    edition?: EditionInfo | null;
    stores?: Array<StoreOption & { url?: string; current?: boolean }>;
}

const COLLAPSED_KEY = 'drope-sidebar-collapsed';

function readCollapsed(): boolean {
    try {
        return localStorage.getItem(COLLAPSED_KEY) === '1';
    } catch {
        return false;
    }
}

// ─── Status ao vivo (aberta/fechada e pedidos em andamento) ─────────────────

/**
 * Consulta leve a cada minuto e também a cada pedido novo ou mudança de etapa
 * (pulso da loja), para o número de pedidos em andamento mudar na hora.
 * Só para quem vê pedidos: a rota exige drope_orders (a Cozinha fica com o
 * status que veio junto com a tela).
 */
function useLiveStatus(initial: StoreStatusData | null | undefined, live: boolean) {
    const [status, setStatus] = useState<StoreStatusData | null>(initial ?? null);

    useEffect(() => {
        if (initial) setStatus(initial);
    }, [initial]);

    useEffect(() => {
        if (!live) return;
        let alive = true;
        let debounce: ReturnType<typeof setTimeout> | null = null;
        const fetchNow = async () => {
            if (document.visibilityState !== 'visible') return;
            try {
                const data = await panelJson<StoreStatusData>('GET', '/dashboard/live-status');
                if (alive && data) setStatus(data);
            } catch {
                /* sem internet: tenta de novo no próximo ciclo */
            }
        };
        const timer = setInterval(fetchNow, 60_000);
        const onVisible = () => document.visibilityState === 'visible' && fetchNow();
        document.addEventListener('visibilitychange', onVisible);
        const off = onStoreChange(() => {
            if (debounce) clearTimeout(debounce);
            debounce = setTimeout(fetchNow, 1200);
        });
        return () => {
            alive = false;
            clearInterval(timer);
            if (debounce) clearTimeout(debounce);
            document.removeEventListener('visibilitychange', onVisible);
            off();
        };
    }, [live]);

    return status;
}

// ─── Item de navegação ──────────────────────────────────────────────────────

function LockedTag({ kind, collapsed }: { kind: 'pro' | 'addon'; collapsed: boolean }) {
    if (collapsed) {
        return (
            <span className="absolute -top-0.5 -right-0.5 flex size-4 items-center justify-center rounded-full bg-sidebar text-muted-foreground ring-2 ring-sidebar">
                <Lock className="size-2.5" />
            </span>
        );
    }
    return kind === 'pro' ? (
        <span className="ml-auto inline-flex h-5 items-center gap-1 rounded-full bg-foreground px-1.5 text-[9px] font-extrabold tracking-wider text-background">
            <Crown className="size-2.5 text-brand" />
            PRO
        </span>
    ) : (
        // Extensão: só o ícone (o nome do item já é longo; "Extensão" vem no title e no leitor de tela).
        <span
            className="ml-auto inline-flex h-5 items-center rounded-full bg-violet-soft px-1.5 text-violet-text"
            title="Extensão: libere em Extensões e licenças"
            aria-label="Extensão"
        >
            <Puzzle className="size-3" />
        </span>
    );
}

/**
 * Contador do item do menu: pedidos em andamento (active_orders) ou o que o servidor manda em
 * status.badges pela chave "badge" do item (filtro drope_delivery_nav_badges; ex.: avaliações).
 */
function navBadge(key: string | null | undefined, status: StoreStatusData | null): number | undefined {
    if (!key || !status) return undefined;
    if (key === 'active_orders') return status.active_orders;
    return status.badges?.[key];
}

function NavLink({
    item,
    active,
    collapsed,
    badge,
    onNavigate,
}: {
    item: NavItem;
    active: boolean;
    collapsed: boolean;
    badge?: number;
    onNavigate?: () => void;
}) {
    const Icon = item.icon;
    const link = (
        <Link
            href={item.href}
            onClick={onNavigate}
            viewTransition
            {...(item.external ? { target: '_blank', rel: 'noopener noreferrer' } : {})}
            aria-current={active ? 'page' : undefined}
            className={cn(
                'group/nav relative flex items-center rounded-xl text-[0.85rem] font-medium outline-none transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-ring',
                collapsed ? 'size-11 justify-center' : 'h-10 gap-3 px-3',
                active
                    ? 'bg-primary text-primary-foreground shadow-card'
                    : 'text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
            )}
        >
            <Icon
                className={cn(
                    'shrink-0 transition-transform duration-200 group-hover/nav:scale-110',
                    collapsed ? 'size-[1.2rem]' : 'size-[1.05rem]',
                    item.locked && !active && 'opacity-60',
                )}
                strokeWidth={2}
            />
            {!collapsed && <span className={cn('truncate', item.locked && !active && 'opacity-75')}>{item.label}</span>}
            {item.locked && <LockedTag kind={item.locked} collapsed={collapsed} />}
            {!item.locked && !!badge && badge > 0 && (
                <span
                    className={cn(
                        'flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-[10px] font-bold tabular-nums',
                        collapsed ? 'absolute -top-0.5 -right-0.5 ring-2 ring-sidebar' : 'ml-auto',
                        active ? 'bg-brand text-brand-foreground' : 'bg-brand text-brand-foreground',
                    )}
                >
                    {badge > 99 ? '99+' : badge}
                </span>
            )}
        </Link>
    );
    if (!collapsed) return link;
    return (
        <Tooltip>
            <TooltipTrigger render={<span className="block" />}>{link}</TooltipTrigger>
            <TooltipContent side="right" sideOffset={10}>
                {item.label}
                {item.locked && <span className="ml-1.5 text-[10px] font-bold opacity-70">{item.locked === 'pro' ? 'PRO' : 'EXTENSÃO'}</span>}
            </TooltipContent>
        </Tooltip>
    );
}

// ─── Seletor de loja (topo do menu lateral, painel do lojista) ─────────────

function StoreSwitcher({
    collapsed,
    storeName,
    logo,
    stores,
    activeStoreId,
    status,
    canManage,
}: {
    collapsed: boolean;
    storeName: string;
    logo?: string | null;
    /** Rede (multisite): outras lojas da rede em que o usuário entra. */
    stores: Array<StoreOption & { url?: string }>;
    activeStoreId: string | null;
    status: StoreStatusData | null;
    canManage: boolean;
}) {
    const logoUrl = logo || null;
    const trigger = (
        <DropdownMenuTrigger
            render={
                <button
                    type="button"
                    className={cn(
                        'group flex w-full items-center gap-3 rounded-2xl border border-border bg-subtle text-left transition-colors hover:bg-muted',
                        collapsed ? 'size-11 justify-center border-transparent bg-transparent p-0' : 'p-2.5',
                    )}
                />
            }
        >
            <span className="relative">
                <Avatar name={storeName} src={logoUrl} size="sm" />
                {status && (
                    <span
                        className={cn(
                            'absolute -right-0.5 -bottom-0.5 size-3 rounded-full ring-2 ring-sidebar',
                            status.is_open ? 'bg-success' : 'bg-danger',
                        )}
                    />
                )}
            </span>
            {!collapsed && (
                <>
                    <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm font-semibold text-foreground">{storeName || 'Minha loja'}</span>
                        <span className="block truncate text-xs text-muted-foreground">
                            {status ? (status.is_open ? 'Aberta agora' : 'Fechada agora') : 'Painel da loja'}
                        </span>
                    </span>
                    <ChevronsUpDown className="size-4 shrink-0 text-muted-foreground" />
                </>
            )}
        </DropdownMenuTrigger>
    );

    return (
        <DropdownMenu>
            {trigger}
            <DropdownMenuContent side={collapsed ? 'right' : 'bottom'} align="start" className="w-64">
                {stores.length > 1 && (
                    <>
                        <DropdownMenuLabel>Lojas da rede</DropdownMenuLabel>
                        {stores.map((s) => (
                            <DropdownMenuItem
                                key={s.id}
                                onClick={() => String(s.id) !== String(activeStoreId) && s.url && (window.location.href = s.url)}
                            >
                                <Avatar name={s.name} size="xs" />
                                <span className="flex-1 truncate">{s.name}</span>
                                {String(s.id) === String(activeStoreId) && <Check className="text-brand!" />}
                            </DropdownMenuItem>
                        ))}
                        <DropdownMenuSeparator />
                    </>
                )}
                {status?.url && (
                    <DropdownMenuItem onClick={() => window.open(status.url, '_blank', 'noopener')}>
                        <ExternalLink />
                        Ver minha loja online
                    </DropdownMenuItem>
                )}
                {canManage && (
                    <>
                        <DropdownMenuItem onClick={() => router.visit('/dashboard/store')}>
                            <Building2 />
                            Configurações da loja
                        </DropdownMenuItem>
                        <DropdownMenuItem onClick={() => router.visit('/dashboard/paginas')}>
                            <FileText />
                            Páginas e Elementor
                        </DropdownMenuItem>
                    </>
                )}
                <DropdownMenuSeparator />
                <DropdownMenuItem onClick={() => (window.location.href = wpAdminUrl())}>
                    <LayoutPanelLeft />
                    Painel do WordPress
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

// ─── Loja da equipe (fixa: o funcionário trabalha em uma loja) ─────────────

function StaffStoreCard({
    collapsed,
    storeName,
    logo,
    status,
}: {
    collapsed: boolean;
    storeName: string;
    logo?: string | null;
    status: StoreStatusData | null;
}) {
    const logoUrl = logo || null;
    const avatar = (
        <span className="relative">
            <Avatar name={storeName} src={logoUrl} size="sm" />
            {status && (
                <span
                    className={cn(
                        'absolute -right-0.5 -bottom-0.5 size-3 rounded-full ring-2 ring-sidebar',
                        status.is_open ? 'bg-success' : 'bg-danger',
                    )}
                />
            )}
        </span>
    );
    if (collapsed) {
        return (
            <Tooltip>
                <TooltipTrigger render={<span className="flex size-11 items-center justify-center" />}>{avatar}</TooltipTrigger>
                <TooltipContent side="right">{storeName}</TooltipContent>
            </Tooltip>
        );
    }
    return (
        <div className="flex w-full items-center gap-3 rounded-2xl border border-border bg-subtle p-2.5">
            {avatar}
            <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-semibold text-foreground">{storeName || 'Loja'}</span>
                <span
                    className={cn(
                        'block truncate text-xs font-medium',
                        status ? (status.is_open ? 'text-success-text' : 'text-danger-text') : 'text-muted-foreground',
                    )}
                >
                    {status ? (status.is_open ? 'Aberta agora' : 'Fechada agora') : 'PDV da equipe'}
                </span>
            </span>
        </div>
    );
}

// ─── Aviso da plataforma (escrito pelo admin) ──────────────────────────────

const ANNOUNCEMENT_KEY = 'drope-announcement-dismissed';

const ANNOUNCEMENT_TONE: Record<PlatformAnnouncement['tone'], { className: string; icon: LucideIcon }> = {
    info: { className: 'border-info/20 bg-info-soft text-info-text', icon: Info },
    success: { className: 'border-success/20 bg-success-soft text-success-text', icon: CircleCheck },
    warning: { className: 'border-warning/25 bg-warning-soft text-warning-text', icon: TriangleAlert },
    danger: { className: 'border-danger/20 bg-danger-soft text-danger-text', icon: OctagonAlert },
};

function readDismissedAnnouncement(): string | null {
    try {
        return localStorage.getItem(ANNOUNCEMENT_KEY);
    } catch {
        return null;
    }
}

/** Só links seguros: http(s), caminho do próprio site ou e-mail. */
function announcementHref(url: string | null | undefined): string | null {
    const v = url?.trim();
    if (!v) return null;
    return /^(https?:\/\/|mailto:)/i.test(v) || (v.startsWith('/') && !v.startsWith('//')) ? v : null;
}

function AnnouncementBar({ announcement }: { announcement: PlatformAnnouncement }) {
    const id = String(announcement.id);
    const [dismissed, setDismissed] = useState(() => readDismissedAnnouncement() === id);
    if (!announcement.text?.trim() || (announcement.dismissible && dismissed)) return null;

    const tone = ANNOUNCEMENT_TONE[announcement.tone] ?? ANNOUNCEMENT_TONE.info;
    const Icon = tone.icon;
    const href = announcementHref(announcement.link_url);
    const external = !!href && /^https?:\/\//i.test(href);

    const dismiss = () => {
        setDismissed(true);
        try {
            localStorage.setItem(ANNOUNCEMENT_KEY, id);
        } catch {
            /* sem localStorage: some só até recarregar */
        }
    };

    return (
        <div
            role="region"
            aria-label="Aviso"
            className={cn('flex items-start gap-3 border-b px-4 py-2.5 text-sm sm:items-center sm:px-8', tone.className)}
        >
            <Icon className="mt-0.5 size-4 shrink-0 sm:mt-0" aria-hidden />
            <p className="min-w-0 flex-1 leading-relaxed">
                {announcement.text}
                {href && (
                    <>
                        {' '}
                        <a
                            href={href}
                            {...(external ? { target: '_blank', rel: 'noopener noreferrer' } : {})}
                            className="font-bold whitespace-nowrap underline underline-offset-2 hover:no-underline"
                        >
                            {announcement.link_label?.trim() || 'Saiba mais'}
                        </a>
                    </>
                )}
            </p>
            {announcement.dismissible && (
                <button
                    type="button"
                    onClick={dismiss}
                    className="shrink-0 rounded-lg p-1 hover:bg-foreground/5"
                    title="Dispensar"
                    aria-label="Dispensar aviso"
                >
                    <X className="size-3.5" />
                </button>
            )}
        </div>
    );
}

// ─── Menu do usuário ────────────────────────────────────────────────────────

interface HelpLink {
    href: string;
    label: string;
    icon: LucideIcon;
    /** Abre em outra aba (sites e WhatsApp; e-mail não). */
    newTab: boolean;
}

/** Canais de suporte da plataforma que estão preenchidos. */
function helpLinks(support: PlatformSupport | null | undefined): HelpLink[] {
    if (!support) return [];
    const out: HelpLink[] = [];
    const url = support.url?.trim();
    if (url && (/^https?:\/\//i.test(url) || url.startsWith('/'))) out.push({ href: url, label: 'Central de ajuda', icon: LifeBuoy, newTab: true });
    const whatsapp = support.whatsapp?.replace(/\D/g, '');
    if (whatsapp) out.push({ href: `https://wa.me/${whatsapp}`, label: 'Falar no WhatsApp', icon: MessageCircle, newTab: true });
    const email = support.email?.trim();
    if (email) out.push({ href: `mailto:${email}`, label: 'Enviar e-mail', icon: Mail, newTab: false });
    return out;
}

function UserMenu({
    name,
    email,
    roleLabel,
    collapsed,
    side = 'top',
    support,
}: {
    name: string;
    email?: string | null;
    roleLabel: string;
    collapsed?: boolean;
    side?: 'top' | 'bottom' | 'right';
    /** Canais de ajuda (só no painel do lojista). */
    support?: PlatformSupport | null;
}) {
    const { preference, setTheme } = useTheme();
    const help = helpLinks(support);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                render={
                    <button
                        type="button"
                        className={cn(
                            'flex w-full items-center gap-3 rounded-2xl text-left transition-colors hover:bg-sidebar-accent',
                            collapsed ? 'size-11 justify-center' : 'p-2',
                        )}
                        aria-label="Menu da conta"
                    />
                }
            >
                <Avatar name={name} size="sm" />
                {!collapsed && (
                    <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm font-semibold text-foreground">{name}</span>
                        <span className="block truncate text-xs text-muted-foreground">{roleLabel}</span>
                    </span>
                )}
            </DropdownMenuTrigger>
            <DropdownMenuContent side={side} align="start" className="w-64">
                <div className="flex items-center gap-3 px-2.5 py-2">
                    <Avatar name={name} size="sm" />
                    <div className="min-w-0">
                        <p className="truncate text-sm font-semibold text-foreground">{name}</p>
                        {email && <p className="truncate text-xs text-muted-foreground">{email}</p>}
                    </div>
                </div>
                <DropdownMenuSeparator />
                <DropdownMenuLinkItem href={wpProfileUrl()}>
                    <UserRound />
                    Meu perfil e senha
                </DropdownMenuLinkItem>
                <DropdownMenuLinkItem href={wpAdminUrl()}>
                    <LayoutPanelLeft />
                    Painel do WordPress
                </DropdownMenuLinkItem>
                {help.length > 0 && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel>Ajuda</DropdownMenuLabel>
                        {help.map((h) => (
                            <DropdownMenuLinkItem key={h.href} href={h.href} {...(h.newTab ? { target: '_blank', rel: 'noopener noreferrer' } : {})}>
                                <h.icon />
                                {h.label}
                            </DropdownMenuLinkItem>
                        ))}
                    </>
                )}
                <DropdownMenuSeparator />
                <DropdownMenuLabel>Aparência</DropdownMenuLabel>
                <DropdownMenuRadioGroup value={preference} onValueChange={(v) => setTheme(v as ThemePreference)}>
                    <DropdownMenuRadioItem value="light">
                        <Sun />
                        Claro
                    </DropdownMenuRadioItem>
                    <DropdownMenuRadioItem value="dark">
                        <Moon />
                        Escuro
                    </DropdownMenuRadioItem>
                    <DropdownMenuRadioItem value="system">
                        <Monitor />
                        Automático (sistema)
                    </DropdownMenuRadioItem>
                </DropdownMenuRadioGroup>
                <DropdownMenuSeparator />
                <DropdownMenuItem variant="destructive" onClick={wpLogout}>
                    <LogOut />
                    Sair da conta
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

// ─── Cartão da edição (grátis / PRO / licença) ─────────────────────────────

function EditionCard({ edition }: { edition: EditionInfo }) {
    if (edition.license_notice) {
        const danger = edition.license_notice.tone === 'danger';
        return (
            <Link
                href="/dashboard/extensoes"
                className={cn(
                    'block rounded-2xl border p-3.5 transition-colors',
                    danger ? 'border-danger/25 bg-danger-soft hover:border-danger/40' : 'border-warning/30 bg-warning-soft hover:border-warning/50',
                )}
            >
                <span className={cn('flex items-center gap-1.5 text-xs font-bold', danger ? 'text-danger-text' : 'text-warning-text')}>
                    <KeyRound className="size-3.5" />
                    Licença
                </span>
                <span className={cn('mt-1 block text-[11px] leading-snug font-medium', danger ? 'text-danger-text' : 'text-warning-text')}>
                    {edition.license_notice.text}
                </span>
            </Link>
        );
    }

    if (edition.pro) return null;

    return (
        <div className="bg-ink-gradient relative overflow-hidden rounded-2xl p-4 text-white">
            <Crown className="absolute -top-2 -right-2 size-16 rotate-12 text-white/10" />
            <p className="text-xs font-medium text-white/70">{edition.label}</p>
            <p className="mt-0.5 text-sm leading-snug font-bold">Libere entregadores, fidelidade, relatórios e muito mais.</p>
            <Link
                href="/dashboard/extensoes"
                className="mt-3 flex h-9 items-center justify-center gap-1.5 rounded-xl bg-brand text-xs font-bold text-brand-foreground transition-colors hover:bg-brand/90"
            >
                <Rocket className="size-3.5" />
                Conhecer o PRO
            </Link>
        </div>
    );
}

// ─── Menu lateral ───────────────────────────────────────────────────────────

function Sidebar({
    variant,
    groups,
    activeHref,
    collapsed,
    onToggle,
    onSearch,
    onNavigate,
    shared,
    status,
    mobile,
}: {
    variant: Variant;
    groups: NavGroup[];
    activeHref: string | null;
    collapsed: boolean;
    onToggle?: () => void;
    onSearch: () => void;
    onNavigate?: () => void;
    shared: SharedProps;
    status: StoreStatusData | null;
    mobile?: boolean;
}) {
    const user = shared.auth.user;
    const roleLabel = ROLE_LABELS[user.role as string] ?? 'Equipe';
    const stores = shared.stores ?? [];
    const activeStoreId = shared.active_store_id != null ? String(shared.active_store_id) : null;
    // Primeira tela do cargo (o atendente começa nos pedidos: o Início é de quem vê relatórios).
    const home = variant === 'staff' ? '/pdv' : boot().homePath || '/dashboard';

    return (
        <div className="flex h-full flex-col bg-sidebar">
            {/* Marca */}
            <div className={cn('flex h-16 shrink-0 items-center gap-2.5', collapsed ? 'justify-center px-2' : 'px-4')}>
                <Link href={home} className="flex min-w-0 items-center gap-2.5" onClick={onNavigate}>
                    {collapsed ? (
                        <BrandMark className="size-9 shrink-0" />
                    ) : variant === 'staff' ? (
                        <>
                            <BrandMark className="size-9 shrink-0" />
                            <BrandWordmark subtitle="PDV da equipe" />
                        </>
                    ) : (
                        <BrandLockup markClassName="size-9 shrink-0" />
                    )}
                </Link>
                {!collapsed && onToggle && (
                    <button
                        type="button"
                        onClick={onToggle}
                        className="ml-auto flex size-8 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-sidebar-accent hover:text-foreground"
                        aria-label="Recolher menu"
                        title="Recolher menu"
                    >
                        <PanelLeftClose className="size-4" />
                    </button>
                )}
                {mobile && onNavigate && (
                    <button
                        type="button"
                        onClick={onNavigate}
                        className="ml-auto flex size-9 items-center justify-center rounded-lg text-muted-foreground hover:bg-sidebar-accent"
                        aria-label="Fechar menu"
                    >
                        <X className="size-5" />
                    </button>
                )}
            </div>

            {/* Loja (lojista) */}
            {variant === 'owner' && (
                <div className={cn('shrink-0 pb-2', collapsed ? 'flex justify-center px-2' : 'px-3')}>
                    <StoreSwitcher
                        collapsed={collapsed}
                        storeName={shared.tenant?.name ?? ''}
                        logo={shared.tenant?.logo}
                        stores={stores}
                        activeStoreId={activeStoreId}
                        status={status}
                        canManage={user.role === 'owner' || user.role === 'manager'}
                    />
                </div>
            )}

            {/* Loja (equipe) */}
            {variant === 'staff' && (
                <div className={cn('shrink-0 pb-2', collapsed ? 'flex justify-center px-2' : 'px-3')}>
                    <StaffStoreCard collapsed={collapsed} storeName={shared.tenant?.name ?? ''} logo={shared.tenant?.logo} status={status} />
                </div>
            )}

            {/* Busca (a equipe tem poucas telas, todas no menu: sem busca) */}
            {variant !== 'staff' && (
                <div className={cn('shrink-0 pb-2', collapsed ? 'flex justify-center px-2' : 'px-3')}>
                    {collapsed ? (
                        <Tooltip>
                            <TooltipTrigger
                                render={
                                    <button
                                        type="button"
                                        onClick={onSearch}
                                        className="flex size-11 items-center justify-center rounded-xl text-sidebar-foreground hover:bg-sidebar-accent"
                                        aria-label="Buscar"
                                    />
                                }
                            >
                                <Search className="size-[1.15rem]" />
                            </TooltipTrigger>
                            <TooltipContent side="right">Buscar (Ctrl+K)</TooltipContent>
                        </Tooltip>
                    ) : (
                        <button
                            type="button"
                            onClick={onSearch}
                            className="flex h-10 w-full items-center gap-2.5 rounded-xl border border-border bg-card px-3 text-sm text-muted-foreground shadow-card transition-colors hover:border-foreground/20 hover:text-foreground"
                        >
                            <Search className="size-4" />
                            <span className="flex-1 text-left">Buscar…</span>
                            <Kbd>Ctrl K</Kbd>
                        </button>
                    )}
                </div>
            )}

            {/* Navegação */}
            <nav
                className={cn('flex-1 overflow-y-auto overscroll-contain pb-4 scrollbar-hide', collapsed ? 'px-2' : 'px-3')}
                aria-label="Menu principal"
            >
                {groups.map((group, gi) => (
                    <div key={group.label} className={cn(gi > 0 && 'mt-4')}>
                        {collapsed ? (
                            gi > 0 && <div className="mx-auto mb-3 h-px w-6 bg-sidebar-border" />
                        ) : (
                            <p className="mb-1 px-3 text-[11px] font-semibold tracking-wider text-muted-foreground/80 uppercase">{group.label}</p>
                        )}
                        <div className={cn('flex flex-col gap-0.5', collapsed && 'items-center gap-1')}>
                            {group.items.map((item) => (
                                <NavLink
                                    key={item.href}
                                    item={item}
                                    active={activeHref === item.href}
                                    collapsed={collapsed}
                                    badge={navBadge(item.badge, status)}
                                    onNavigate={onNavigate}
                                />
                            ))}
                        </div>
                    </div>
                ))}
            </nav>

            {/* Rodapé */}
            <div className={cn('shrink-0 space-y-2 border-t border-sidebar-border py-3', collapsed ? 'flex flex-col items-center px-2' : 'px-3')}>
                {!collapsed && variant === 'owner' && shared.edition && <EditionCard edition={shared.edition} />}
                {collapsed && onToggle && (
                    <Tooltip>
                        <TooltipTrigger
                            render={
                                <button
                                    type="button"
                                    onClick={onToggle}
                                    className="flex size-11 items-center justify-center rounded-xl text-muted-foreground hover:bg-sidebar-accent hover:text-foreground"
                                    aria-label="Expandir menu"
                                />
                            }
                        >
                            <PanelLeftOpen className="size-[1.15rem]" />
                        </TooltipTrigger>
                        <TooltipContent side="right">Expandir menu</TooltipContent>
                    </Tooltip>
                )}
                <UserMenu
                    name={user.name}
                    email={user.email}
                    roleLabel={roleLabel}
                    collapsed={collapsed}
                    side={collapsed ? 'right' : 'top'}
                    support={variant === 'owner' ? shared.support : null}
                />
            </div>
        </div>
    );
}

// ─── Barra inferior (celular, lojista) ──────────────────────────────────────

function MobileTabBar({ activeHref, onMenu, active, can }: { activeHref: string | null; onMenu: () => void; active?: number; can?: User['can'] }) {
    // Só os atalhos que o cargo pode abrir (sem permissão = sem atalho; o servidor confere de novo).
    const items = [
        { href: '/dashboard', label: 'Início', icon: LayoutDashboard, allowed: can?.reports !== false },
        { href: '/dashboard/gerenciar-pedidos', label: 'Pedidos', icon: ClipboardList, badge: active, allowed: can?.orders !== false },
        { href: '/dashboard/pos', label: 'Vender', icon: ShoppingCart, primary: true, allowed: can?.orders !== false },
        { href: '/dashboard/products', label: 'Cardápio', icon: Package, allowed: can?.catalog !== false },
    ].filter((it) => it.allowed);
    return (
        <nav className="fixed inset-x-0 bottom-0 z-40 border-t border-border bg-card pb-[env(safe-area-inset-bottom)] lg:hidden" aria-label="Atalhos">
            <div
                className="mx-auto grid h-16 max-w-md items-center px-2"
                style={{ gridTemplateColumns: `repeat(${items.length + 1}, minmax(0, 1fr))` }}
            >
                {items.map((it) => {
                    const Icon = it.icon;
                    const isActive = activeHref === it.href;
                    if (it.primary) {
                        return (
                            <Link key={it.href} href={it.href} className="flex flex-col items-center justify-center" aria-label={it.label}>
                                <span className="-mt-7 flex size-14 items-center justify-center rounded-2xl bg-brand text-brand-foreground ring-4 ring-background transition-transform active:scale-95">
                                    <Icon className="size-6" />
                                </span>
                                <span className="mt-0.5 text-[10px] font-semibold text-foreground">{it.label}</span>
                            </Link>
                        );
                    }
                    return (
                        <Link
                            key={it.href}
                            href={it.href}
                            className={cn(
                                'relative flex flex-col items-center justify-center gap-1 text-[10px] font-semibold',
                                isActive ? 'text-foreground' : 'text-muted-foreground',
                            )}
                        >
                            <Icon className={cn('size-5', isActive && 'text-brand')} />
                            {it.label}
                            {!!it.badge && it.badge > 0 && (
                                <span className="absolute top-0 left-1/2 ml-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-brand px-1 text-[9px] font-bold text-brand-foreground">
                                    {it.badge}
                                </span>
                            )}
                        </Link>
                    );
                })}
                <button
                    type="button"
                    onClick={onMenu}
                    className="flex flex-col items-center justify-center gap-1 text-[10px] font-semibold text-muted-foreground"
                >
                    <Menu className="size-5" />
                    Menu
                </button>
            </div>
        </nav>
    );
}

// ─── Barra inferior (celular, equipe) ───────────────────────────────────────

/** Atalhos do PDV da equipe: as telas (já filtradas por cargo e loja) e a Conta (loja, aparência, sair). */
function StaffTabBar({
    items,
    activeHref,
    onAccount,
    active,
    badges,
}: {
    items: NavItem[];
    activeHref: string | null;
    onAccount: () => void;
    active?: number;
    /** Contadores das extensões (status.badges), pela chave "badge" do item. */
    badges?: Record<string, number>;
}) {
    return (
        <nav className="fixed inset-x-0 bottom-0 z-40 border-t border-border bg-card pb-[env(safe-area-inset-bottom)] lg:hidden" aria-label="Atalhos">
            <div
                className="mx-auto grid h-16 max-w-md items-center px-2"
                style={{ gridTemplateColumns: `repeat(${items.length + 1}, minmax(0, 1fr))` }}
            >
                {items.map((it) => {
                    const Icon = it.icon;
                    const isActive = activeHref === it.href;
                    const badge = it.badge === 'active_orders' ? active : it.badge ? badges?.[it.badge] : undefined;
                    return (
                        <Link
                            key={it.href}
                            href={it.href}
                            aria-current={isActive ? 'page' : undefined}
                            className={cn(
                                'relative flex flex-col items-center justify-center gap-1 text-[10px] font-semibold',
                                isActive ? 'text-foreground' : 'text-muted-foreground',
                            )}
                        >
                            <span
                                className={cn(
                                    'flex h-7 w-12 items-center justify-center rounded-full transition-colors',
                                    isActive && 'bg-brand text-brand-foreground',
                                )}
                            >
                                <Icon className="size-5" />
                            </span>
                            <span className="max-w-full truncate px-0.5">{it.label}</span>
                            {!!badge && badge > 0 && (
                                <span className="absolute top-0.5 left-1/2 ml-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-danger px-1 text-[9px] font-bold text-white tabular-nums ring-2 ring-card">
                                    {badge > 99 ? '99+' : badge}
                                </span>
                            )}
                        </Link>
                    );
                })}
                <button
                    type="button"
                    onClick={onAccount}
                    className="flex flex-col items-center justify-center gap-1 text-[10px] font-semibold text-muted-foreground"
                >
                    <span className="flex h-7 w-12 items-center justify-center">
                        <UserRound className="size-5" />
                    </span>
                    Conta
                </button>
            </div>
        </nav>
    );
}

// ─── Shell ──────────────────────────────────────────────────────────────────

const ROLE_LABELS: Record<string, string> = {
    owner: 'Administrador',
    manager: 'Gerente',
    attendant: 'Atendente',
    kitchen: 'Cozinha',
    driver: 'Entregador',
};

export function AppShell({ variant, nav: navProp, title, children, fullWidth = false, immersive = false, banners, hideHeader = false }: ShellProps) {
    const shared = usePage<SharedProps>().props;
    const nav = useMemo(() => navProp ?? toNavGroups(shared.nav), [navProp, shared.nav]);
    const [path, setPath] = useState(() => currentUrl());
    const [collapsedPref, setCollapsedPref] = useState<boolean>(readCollapsed);
    const [mobileOpen, setMobileOpen] = useState(false);
    const [accountOpen, setAccountOpen] = useState(false);
    const [paletteOpen, setPaletteOpen] = useState(false);

    const status = useLiveStatus(shared.store_status, shared.auth.user.can?.orders !== false);

    useEffect(() => {
        return router.on('navigate', () => setPath(currentUrl()));
    }, []);

    // O servidor já filtrou pelo que o usuário pode acessar; aqui só os
    // atalhos da equipe (app do PRO) por cargo.
    const role = String(shared.auth.user.role);
    const isManager = role === 'owner' || role === 'manager' || !!shared.auth.user.is_manager;
    const groups = useMemo(() => {
        return nav
            .map((g) => ({
                ...g,
                items: g.items.filter((it) => (!it.manager || isManager) && (!it.ownerOnly || role === 'owner')),
            }))
            .filter((g) => g.items.length > 0);
    }, [nav, isManager, role]);
    const staffTabs = useMemo(() => (variant === 'staff' ? groups.flatMap((g) => g.items).filter((it) => !it.ownerOnly) : []), [variant, groups]);

    const active = useMemo(() => findActive(nav, path), [nav, path]);
    const collapsed = fullWidth ? true : collapsedPref;

    const tabBar = variant === 'staff' && !immersive;
    const shellCtx = useMemo<ShellContextValue>(
        () => ({ openMenu: () => setMobileOpen(true), openSearch: () => setPaletteOpen(true), fullWidth, immersive, tabBar }),
        [fullWidth, immersive, tabBar],
    );

    const toggleCollapsed = useCallback(() => {
        setCollapsedPref((c) => {
            const next = !c;
            try {
                localStorage.setItem(COLLAPSED_KEY, next ? '1' : '0');
            } catch {
                /* ignore */
            }
            return next;
        });
    }, []);

    // Atalho Ctrl/⌘+K
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setPaletteOpen((o) => !o);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const appName = shared.brand?.name || 'DROPE Delivery';
    const pageTitle = title ?? active?.item.label;
    const headTitle = [pageTitle, shared.tenant?.name].filter(Boolean).join(' · ') || appName;
    const staff = variant === 'staff';
    const sidebarWidth = collapsed ? 'lg:w-[76px]' : 'lg:w-[272px]';
    const contentPad = immersive ? '' : collapsed ? 'lg:pl-[76px]' : 'lg:pl-[272px]';
    const user = shared.auth.user;

    return (
        <ShellContext.Provider value={shellCtx}>
            <TooltipProvider delay={250}>
                <Head title={headTitle} />
                <div className={cn('min-h-dvh bg-background', fullWidth && 'h-dvh overflow-hidden')}>
                    {/* Menu lateral (desktop) */}
                    {!immersive && (
                        <aside
                            className={cn(
                                'fixed inset-y-0 left-0 z-30 hidden border-r border-sidebar-border transition-[width] duration-300 ease-[cubic-bezier(0.16,1,0.3,1)] lg:block',
                                sidebarWidth,
                            )}
                            style={{ viewTransitionName: 'sidebar' }}
                        >
                            <Sidebar
                                variant={variant}
                                groups={groups}
                                activeHref={active?.item.href ?? null}
                                collapsed={collapsed}
                                onToggle={fullWidth ? undefined : toggleCollapsed}
                                onSearch={() => setPaletteOpen(true)}
                                shared={shared}
                                status={status}
                            />
                        </aside>
                    )}

                    {/* Menu (celular) */}
                    <Sheet open={mobileOpen} onOpenChange={setMobileOpen}>
                        <SheetContent
                            side="left"
                            showCloseButton={false}
                            className="w-[86vw] max-w-[320px] gap-0 border-r border-sidebar-border bg-sidebar p-0 pt-(--app-top) pb-[env(safe-area-inset-bottom)]"
                        >
                            <SheetHeader className="sr-only">
                                <SheetTitle>Menu</SheetTitle>
                            </SheetHeader>
                            <Sidebar
                                variant={variant}
                                groups={groups}
                                activeHref={active?.item.href ?? null}
                                collapsed={false}
                                onSearch={() => {
                                    setMobileOpen(false);
                                    setPaletteOpen(true);
                                }}
                                onNavigate={() => setMobileOpen(false)}
                                shared={shared}
                                status={status}
                                mobile
                            />
                        </SheetContent>
                    </Sheet>

                    {/* Faixa da barra de status (app instalado no iPhone: o PDV usa viewport-fit=cover e barra
                    translúcida, e a página começa embaixo dela). Cobre a barra e o trecho logo abaixo, que o
                    iOS 26 desfoca, com a cor do topo; o conteúdo começa depois (--app-top, em app.css).
                    Sem pointer-events-none de propósito: o iOS pode usar um elemento fixo e opaco no topo para
                    pintar a barra com a cor dele. Fora do app instalado a altura é 0. */}
                    <div aria-hidden className="fixed inset-x-0 top-0 z-30 h-(--app-top) bg-card" />

                    <div
                        className={cn(
                            'flex min-w-0 flex-col pt-(--app-top) transition-[padding] duration-300 ease-[cubic-bezier(0.16,1,0.3,1)]',
                            contentPad,
                            fullWidth ? 'h-dvh' : 'min-h-dvh',
                        )}
                    >
                        {/* Avisos (licença, configuração pendente) são para quem administra; a equipe só vende */}
                        {!immersive && !staff && shared.announcement && (
                            <AnnouncementBar key={String(shared.announcement.id)} announcement={shared.announcement} />
                        )}
                        {banners}

                        {/* Topo. Equipe: só o nome da tela e o selo ao vivo (a barra de baixo navega e a Conta
                        guarda aparência e sair). */}
                        {!fullWidth && !hideHeader && staff && (
                            <header className="sticky top-(--app-top) z-20 flex h-16 shrink-0 items-center gap-2 border-b border-border/70 bg-card px-4 sm:px-6 lg:px-8">
                                <h1 className="min-w-0 truncate text-base font-semibold tracking-tight text-foreground">{pageTitle}</h1>
                                <div className="ml-auto flex items-center gap-2">
                                    <LiveIndicator />
                                    <Button render={<Link href="/pdv" />} nativeButton={false} variant="brand" className="hidden md:inline-flex">
                                        <Plus />
                                        Novo pedido
                                    </Button>
                                    <ThemeToggle className="hidden lg:flex" />
                                </div>
                            </header>
                        )}
                        {!fullWidth && !hideHeader && !staff && (
                            <header className="sticky top-(--app-top) z-20 flex h-16 shrink-0 items-center gap-2 border-b border-border/70 bg-background px-3 sm:px-5 lg:px-8">
                                <button
                                    type="button"
                                    onClick={() => setMobileOpen(true)}
                                    className="flex size-10 items-center justify-center rounded-xl text-foreground hover:bg-muted lg:hidden"
                                    aria-label="Abrir menu"
                                >
                                    <Menu className="size-5" />
                                </button>
                                <div className="flex min-w-0 items-center gap-2 text-sm">
                                    <span className="hidden whitespace-nowrap text-muted-foreground sm:inline">
                                        {active?.group.label ?? 'Painel'}
                                    </span>
                                    <span className="hidden text-muted-foreground/50 sm:inline">/</span>
                                    <span className="truncate font-semibold text-foreground">{pageTitle}</span>
                                </div>

                                <div className="ml-auto flex items-center gap-1.5 sm:gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setPaletteOpen(true)}
                                        className="hidden h-10 w-56 items-center gap-2 rounded-xl border border-border bg-card px-3 text-sm text-muted-foreground shadow-card transition-colors hover:border-foreground/20 hover:text-foreground xl:flex"
                                    >
                                        <Search className="size-4" />
                                        <span className="flex-1 text-left">Buscar no painel…</span>
                                        <Kbd>Ctrl K</Kbd>
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setPaletteOpen(true)}
                                        className="flex size-10 items-center justify-center rounded-xl text-muted-foreground hover:bg-muted hover:text-foreground xl:hidden"
                                        aria-label="Buscar"
                                    >
                                        <Search className="size-[1.1rem]" />
                                    </button>

                                    {variant === 'owner' && status && (
                                        <>
                                            <div className="hidden sm:block">
                                                <StoreStatusControl status={status} />
                                            </div>
                                            <div className="sm:hidden">
                                                <StoreStatusControl status={status} compact />
                                            </div>
                                            <Link
                                                href="/dashboard/gerenciar-pedidos"
                                                className="relative hidden size-10 items-center justify-center rounded-xl text-muted-foreground hover:bg-muted hover:text-foreground sm:flex"
                                                aria-label="Pedidos em andamento"
                                                title="Pedidos em andamento"
                                            >
                                                <Bell className={cn('size-[1.1rem]', status.active_orders > 0 && 'animate-wiggle')} />
                                                {status.active_orders > 0 && (
                                                    <span className="absolute top-1.5 right-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-brand px-1 text-[9px] font-bold text-brand-foreground ring-2 ring-background">
                                                        {status.active_orders > 99 ? '99+' : status.active_orders}
                                                    </span>
                                                )}
                                            </Link>
                                            <Button
                                                render={<Link href="/dashboard/pos" />}
                                                nativeButton={false}
                                                variant="brand"
                                                className="hidden md:inline-flex"
                                            >
                                                <Plus />
                                                Novo pedido
                                            </Button>
                                        </>
                                    )}
                                    <ThemeToggle />
                                </div>
                            </header>
                        )}

                        {/* Conteúdo */}
                        {fullWidth ? (
                            <div
                                className={cn('min-h-0 flex-1 overflow-hidden', staff && 'pb-[calc(4rem+env(safe-area-inset-bottom))] lg:pb-0')}
                                style={{ viewTransitionName: 'page' }}
                            >
                                {children}
                            </div>
                        ) : (
                            <main
                                className={cn(
                                    'mx-auto w-full max-w-[1480px] flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8',
                                    variant === 'owner' && 'pb-28 lg:pb-10',
                                    staff && 'pt-4 pb-28 lg:pt-8 lg:pb-10',
                                )}
                                style={{ viewTransitionName: 'page' }}
                            >
                                {children}
                            </main>
                        )}
                    </div>

                    {variant === 'owner' && !fullWidth && (
                        <MobileTabBar
                            activeHref={active?.item.href ?? null}
                            onMenu={() => setMobileOpen(true)}
                            active={status?.active_orders}
                            can={shared.auth.user.can}
                        />
                    )}
                    {/* Equipe: a barra fica também no PDV (tela cheia), que é a tela principal do funcionário */}
                    {tabBar && (
                        <>
                            <StaffTabBar
                                items={staffTabs}
                                activeHref={active?.item.href ?? null}
                                onAccount={() => setAccountOpen(true)}
                                active={status?.active_orders}
                                badges={status?.badges}
                            />
                            <StaffAccountSheet
                                open={accountOpen}
                                onOpenChange={setAccountOpen}
                                storeName={shared.tenant?.name ?? ''}
                                logo={shared.tenant?.logo}
                                status={status}
                                userName={user.name}
                                roleLabel={ROLE_LABELS[String(user.role)] ?? 'Equipe'}
                                isOwner={user.role === 'owner' || user.role === 'manager'}
                            />
                        </>
                    )}

                    <CommandPalette
                        open={paletteOpen}
                        onOpenChange={setPaletteOpen}
                        groups={groups}
                        storeUrl={variant === 'owner' ? status?.url : null}
                    />
                </div>
            </TooltipProvider>
        </ShellContext.Provider>
    );
}
