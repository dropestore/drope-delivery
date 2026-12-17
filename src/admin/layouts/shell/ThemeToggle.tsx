import { Moon, Sun } from 'lucide-react';
import { useTheme } from '@/lib/theme';
import { cn } from '@/lib/utils';

/** Alterna claro/escuro com animação de revelação circular. */
export function ThemeToggle({ className }: { className?: string }) {
    const { theme, setTheme } = useTheme();
    const dark = theme === 'dark';
    return (
        <button
            type="button"
            onClick={(e) => setTheme(dark ? 'light' : 'dark', { x: e.clientX, y: e.clientY })}
            aria-label={dark ? 'Usar tema claro' : 'Usar tema escuro'}
            title={dark ? 'Tema claro' : 'Tema escuro'}
            className={cn(
                'relative flex size-10 items-center justify-center overflow-hidden rounded-xl text-muted-foreground transition-colors hover:bg-muted hover:text-foreground',
                className,
            )}
        >
            <Sun className={cn('absolute size-[1.15rem] transition-all duration-500', dark ? 'translate-y-0 rotate-0 opacity-100' : 'translate-y-6 rotate-90 opacity-0')} />
            <Moon className={cn('absolute size-[1.1rem] transition-all duration-500', dark ? '-translate-y-6 -rotate-90 opacity-0' : 'translate-y-0 rotate-0 opacity-100')} />
        </button>
    );
}
