import { Link } from '@inertiajs/react';
import { wpLogout, wpProfileUrl } from '@/lib/wp';
import { ChevronRight, LayoutDashboard, LogOut, Monitor, Moon, Sun, UserRound, type LucideIcon } from 'lucide-react';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { Avatar } from '@/components/ui/avatar';
import { useTheme, type ThemePreference } from '@/lib/theme';
import { cn } from '@/lib/utils';
import type { StoreStatusData } from './StoreStatus';

const THEMES: Array<{ value: ThemePreference; label: string; icon: LucideIcon }> = [
    { value: 'light', label: 'Claro', icon: Sun },
    { value: 'dark', label: 'Escuro', icon: Moon },
    { value: 'system', label: 'Automático', icon: Monitor },
];

/**
 * "Conta" do PDV da equipe no celular: o que não cabe na barra de atalhos
 * (loja, quem está usando, aparência, perfil e sair). As telas ficam só na barra,
 * sem repetir a navegação aqui.
 */
export function StaffAccountSheet({
    open,
    onOpenChange,
    storeName,
    logo,
    status,
    userName,
    roleLabel,
    isOwner,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    storeName: string;
    logo?: string | null;
    status: StoreStatusData | null;
    userName: string;
    roleLabel: string;
    isOwner: boolean;
}) {
    const { preference, setTheme } = useTheme();
    const logoUrl = logo ? (logo.startsWith('http') ? logo : `/${logo.replace(/^\//, '')}`) : null;
    const close = () => onOpenChange(false);

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="bottom" showCloseButton={false} className="gap-0 rounded-t-3xl p-0 pb-[calc(1rem+env(safe-area-inset-bottom))] lg:hidden">
                <div className="flex justify-center pt-2.5" aria-hidden>
                    <span className="h-1.5 w-10 rounded-full bg-muted-foreground/30" />
                </div>
                <SheetTitle className="sr-only">Conta</SheetTitle>

                <div className="space-y-5 px-4 pt-3">
                    {/* Loja e quem está usando */}
                    <div className="flex items-center gap-3">
                        <Avatar name={storeName || 'Loja'} src={logoUrl} />
                        <div className="min-w-0 flex-1">
                            <p className="truncate text-base leading-tight font-semibold text-foreground">{storeName || 'Loja'}</p>
                            {status && (
                                <p className={cn('mt-0.5 flex items-center gap-1.5 text-sm font-medium', status.is_open ? 'text-success-text' : 'text-danger-text')}>
                                    <span className={cn('size-2 rounded-full', status.is_open ? 'bg-success' : 'bg-danger')} aria-hidden />
                                    {status.is_open ? 'Aberta agora' : 'Fechada agora'}
                                </p>
                            )}
                        </div>
                    </div>

                    <div className="flex items-center gap-3 rounded-2xl bg-subtle p-3">
                        <Avatar name={userName} size="sm" />
                        <div className="min-w-0">
                            <p className="truncate text-sm font-semibold text-foreground">{userName}</p>
                            <p className="truncate text-xs text-muted-foreground">{roleLabel}</p>
                        </div>
                    </div>

                    {/* Aparência */}
                    <div>
                        <p className="mb-2 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">Aparência</p>
                        <div role="radiogroup" aria-label="Aparência" className="grid grid-cols-3 gap-1 rounded-2xl bg-muted p-1">
                            {THEMES.map((t) => {
                                const active = preference === t.value;
                                return (
                                    <button
                                        key={t.value}
                                        type="button"
                                        role="radio"
                                        aria-checked={active}
                                        onClick={() => setTheme(t.value)}
                                        className={cn(
                                            'flex h-11 items-center justify-center gap-1.5 rounded-xl text-sm font-semibold transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring',
                                            active ? 'bg-card text-foreground' : 'text-muted-foreground',
                                        )}
                                    >
                                        <t.icon className="size-4" />
                                        {t.label}
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    <div className="divide-y divide-border overflow-hidden rounded-2xl border border-border">
                        {isOwner && <SheetLink href="/dashboard" icon={LayoutDashboard} label="Painel da loja" onNavigate={close} />}
                        <a href={wpProfileUrl()} className="flex min-h-13 items-center gap-3 bg-card px-4 text-sm font-medium text-foreground transition-colors hover:bg-muted active:bg-muted">
                            <UserRound className="size-4.5 text-muted-foreground" />
                            <span className="flex-1">Meu perfil e senha</span>
                            <ChevronRight className="size-4 text-muted-foreground" />
                        </a>
                    </div>

                    <button
                        type="button"
                        onClick={wpLogout}
                        className="flex h-12 w-full items-center justify-center gap-2 rounded-2xl bg-danger-soft text-sm font-semibold text-danger-text transition-colors outline-none focus-visible:ring-3 focus-visible:ring-danger/30 active:bg-danger active:text-danger-foreground"
                    >
                        <LogOut className="size-4" />
                        Sair da conta
                    </button>
                </div>
            </SheetContent>
        </Sheet>
    );
}

function SheetLink({ href, icon: Icon, label, onNavigate }: { href: string; icon: LucideIcon; label: string; onNavigate: () => void }) {
    return (
        <Link href={href} onClick={onNavigate} className="flex min-h-13 items-center gap-3 bg-card px-4 text-sm font-medium text-foreground transition-colors hover:bg-muted active:bg-muted">
            <Icon className="size-4.5 shrink-0 text-muted-foreground" />
            <span className="min-w-0 flex-1 truncate">{label}</span>
            <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
        </Link>
    );
}
