import { useCallback, useRef, useState } from 'react';
import { toast } from '@/components/ui/toast-notification';
import { panelJson } from '@/lib/panel';
import type { DeliveryZone } from './types';

let keySeq = 0;
function newKey(): string {
    keySeq += 1;
    return `zone-${Date.now().toString(36)}-${keySeq}`;
}

/** Modos de zona que esta tela edita (os outros são de extensões). */
export const ZONE_MODES = ['bairro', 'cep'] as const;

export function isZoneMode(mode: string): mode is (typeof ZONE_MODES)[number] {
    return (ZONE_MODES as readonly string[]).includes(mode);
}

/** "Vila  Madalena" e "vila madalena" são o mesmo bairro (igual ao servidor: sem acento, maiúscula ou espaço a mais). */
export function bairroKey(value: string | null | undefined): string {
    return (value ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();
}

function emptyZone(mode: string, patch: Partial<DeliveryZone> = {}): DeliveryZone {
    return {
        name: '',
        mode,
        bairro: mode === 'bairro' ? '' : null,
        cep_min: mode === 'cep' ? '' : null,
        cep_max: mode === 'cep' ? '' : null,
        min_km: null,
        max_km: null,
        fee: 0,
        min_order_value: null,
        estimated_minutes: null,
        is_active: true,
        _dirty: true,
        _key: newKey(),
        ...patch,
    };
}

/** O que vai para a API (/dashboard/delivery-zones). Taxa em centavos. */
function payload(zone: DeliveryZone): Record<string, unknown> {
    if (zone.mode === 'bairro') {
        const bairro = (zone.bairro ?? '').trim();
        return { mode: 'bairro', bairro, name: bairro, fee: zone.fee, is_active: zone.is_active };
    }
    if (zone.mode === 'cep') {
        // Nome em branco: o servidor monta "CEP 00000-000 a 00000-000".
        return { mode: 'cep', cep_min: zone.cep_min ?? '', cep_max: zone.cep_max ?? '', name: '', fee: zone.fee, is_active: zone.is_active };
    }
    return {
        mode: zone.mode,
        name: zone.name,
        fee: zone.fee,
        min_km: zone.min_km,
        max_km: zone.max_km,
        is_active: zone.is_active,
    };
}

type ApiError = Error & { status?: number; errors?: Record<string, string> };

/** Bairros e faixas de CEP: editados na tela e gravados pela API do painel ao salvar. */
export function useDeliveryZones(initial: DeliveryZone[]) {
    const [zones, setZones] = useState<DeliveryZone[]>(() => initial.map((z) => ({ ...z, _dirty: false, _key: newKey() })));
    const [saving, setSaving] = useState(false);

    // Sempre a lista mais recente (o salvamento roda depois do PATCH da loja).
    const zonesRef = useRef(zones);
    zonesRef.current = zones;

    const add = useCallback((mode: string) => {
        setZones((prev) => [...prev, emptyZone(mode)]);
    }, []);

    /** Vários bairros de uma vez (um por linha). Devolve quantos entraram e quantos já existiam. */
    const addMany = useCallback((names: string[], fee: number): { added: number; skipped: number } => {
        const seen = new Set(zonesRef.current.filter((z) => z.mode === 'bairro').map((z) => bairroKey(z.bairro)));
        const fresh: DeliveryZone[] = [];
        let skipped = 0;
        for (const raw of names) {
            const name = raw.replace(/\s+/g, ' ').trim().slice(0, 100);
            const key = bairroKey(name);
            if (!key) continue;
            if (seen.has(key)) {
                skipped += 1;
                continue;
            }
            seen.add(key);
            fresh.push(emptyZone('bairro', { bairro: name, name, fee }));
        }
        if (fresh.length > 0) setZones((prev) => [...prev, ...fresh]);
        return { added: fresh.length, skipped };
    }, []);

    const update = useCallback((key: string, patch: Partial<DeliveryZone>) => {
        setZones((prev) =>
            prev.map((z) => {
                if (z._key !== key) return z;
                const errors = { ...(z._errors ?? {}) };
                for (const field of Object.keys(patch)) delete errors[field];
                if ('bairro' in patch) delete errors.name;
                return { ...z, ...patch, _dirty: true, _errors: errors };
            }),
        );
    }, []);

    const remove = useCallback(async (key: string) => {
        const zone = zonesRef.current.find((z) => z._key === key);
        if (!zone) return;
        if (!zone.id) {
            setZones((prev) => prev.filter((z) => z._key !== key));
            return;
        }
        setZones((prev) => prev.map((z) => (z._key === key ? { ...z, _deleting: true } : z)));
        try {
            await panelJson('DELETE', `/dashboard/delivery-zones/${zone.id}`);
            setZones((prev) => prev.filter((z) => z._key !== key));
            toast.success(zone.mode === 'bairro' ? 'Bairro excluído.' : 'Faixa de CEP excluída.');
        } catch (e) {
            setZones((prev) => prev.map((z) => (z._key === key ? { ...z, _deleting: false } : z)));
            toast.error(
                (e as ApiError).status === 404
                    ? 'Esta área já tinha sido excluída. Recarregue a página.'
                    : 'Não foi possível excluir. Tente de novo.',
            );
        }
    }, []);

    /** Grava as áreas novas e alteradas. Devolve true se todas deram certo. */
    const save = useCallback(async (): Promise<boolean> => {
        const pending = zonesRef.current.filter((z) => z._dirty && !z._deleting);
        if (pending.length === 0) return true;
        setSaving(true);
        let failed = 0;
        let firstMessage: string | null = null;
        try {
            for (const zone of pending) {
                try {
                    const saved = zone.id
                        ? await panelJson<DeliveryZone>('PATCH', `/dashboard/delivery-zones/${zone.id}`, payload(zone))
                        : await panelJson<DeliveryZone>('POST', '/dashboard/delivery-zones', payload(zone));
                    setZones((prev) =>
                        prev.map((z) => {
                            if (z._key !== zone._key) return z;
                            // Editado de novo enquanto salvava: fica pendente, mas já com o id.
                            const changedMeanwhile = z !== zone;
                            return changedMeanwhile ? { ...z, id: saved.id } : { ...saved, _key: z._key, _dirty: false, _errors: undefined };
                        }),
                    );
                } catch (e) {
                    failed += 1;
                    const err = e as ApiError;
                    const errors = err.errors && Object.keys(err.errors).length > 0 ? err.errors : { fee: err.message };
                    firstMessage ??= Object.values(errors)[0] ?? err.message;
                    setZones((prev) => prev.map((z) => (z._key === zone._key ? { ...z, _errors: errors } : z)));
                }
            }
        } finally {
            setSaving(false);
        }
        if (failed > 0) {
            toast.error(
                failed === 1
                    ? `Uma área de entrega não foi salva: ${firstMessage ?? 'confira os campos marcados.'}`
                    : `${failed} áreas de entrega não foram salvas. Confira os campos marcados.`,
            );
            return false;
        }
        return true;
    }, []);

    return {
        zones,
        saving,
        dirty: zones.some((z) => z._dirty),
        hasErrors: zones.some((z) => z._errors && Object.keys(z._errors).length > 0),
        add,
        addMany,
        update,
        remove,
        save,
    };
}

export type DeliveryZonesApi = ReturnType<typeof useDeliveryZones>;
