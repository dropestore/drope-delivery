import type { ElementType } from 'react';
import { Check } from 'lucide-react';
import { LockedFeature, useModuleActive } from '@/components/panel';
import { useSettings } from './context';
import { SectionIntro } from './ui';

/**
 * Seção inteira de um recurso pago (Agendamento, Pixels). Com o recurso liberado, a extensão
 * preenche o slot e recebe o formulário da tela ({ data, setField, errors, store, … }): os campos
 * dela vão no mesmo "Salvar" (servidor: filtros drope_delivery_store_settings_props e _save).
 */
export function LockedSection({
    icon,
    title,
    description,
    module,
    slot,
    lockedTitle,
    lockedDescription,
    bullets,
}: {
    icon: ElementType;
    title: string;
    description: string;
    module: string;
    slot: string;
    lockedTitle: string;
    lockedDescription: string;
    bullets: string[];
}) {
    const settings = useSettings();
    const active = useModuleActive(module);

    return (
        <div className="space-y-5">
            <SectionIntro icon={icon} title={title} description={description} />
            <LockedFeature module={module} slot={slot} slotProps={{ ...settings }} title={lockedTitle} description={lockedDescription} />
            {!active && bullets.length > 0 && (
                <ul className="grid gap-2.5 rounded-2xl border border-border bg-card p-5 sm:grid-cols-2">
                    {bullets.map((b) => (
                        <li key={b} className="flex items-start gap-2.5 text-sm text-muted-foreground">
                            <Check className="mt-0.5 size-4 shrink-0 text-success" strokeWidth={2.5} />
                            <span>{b}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
