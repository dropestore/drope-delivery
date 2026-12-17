/** Mapeia "tons" semânticos para classes utilitárias (sem cores fixas). */
export type Tone = 'brand' | 'success' | 'warning' | 'danger' | 'info' | 'violet' | 'neutral';

export const toneChip: Record<Tone, string> = {
    brand: 'bg-brand-soft text-brand-text',
    success: 'bg-success-soft text-success-text',
    warning: 'bg-warning-soft text-warning-text',
    danger: 'bg-danger-soft text-danger-text',
    info: 'bg-info-soft text-info-text',
    violet: 'bg-violet-soft text-violet-text',
    neutral: 'bg-muted text-muted-foreground',
};

export const toneSolid: Record<Tone, string> = {
    brand: 'bg-brand',
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-danger',
    info: 'bg-info',
    violet: 'bg-violet',
    neutral: 'bg-muted-foreground',
};

export const toneVar: Record<Tone, string> = {
    brand: 'var(--brand)',
    success: 'var(--success)',
    warning: 'var(--warning)',
    danger: 'var(--danger)',
    info: 'var(--info)',
    violet: 'var(--violet)',
    neutral: 'var(--muted-foreground)',
};
