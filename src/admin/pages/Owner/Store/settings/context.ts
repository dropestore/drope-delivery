import { createContext, useContext } from 'react';
import type { SectionId } from './sections';
import type { FormErrors, SecretHint, SetField, StoreFormData, StoreOptions, StoreSettings } from './types';

export interface SettingsContextValue {
    /** Dados salvos no servidor (props atuais). */
    store: StoreSettings;
    /** Segredos salvos: só se existem e o final mascarado. */
    secrets: Record<string, SecretHint>;
    options: StoreOptions;
    /** Valores atuais do formulário. */
    data: StoreFormData;
    /** Valores do último salvamento (para saber o que mudou). */
    baseline: StoreFormData;
    setField: SetField;
    errors: FormErrors;
    /** Endereço público da loja (página do cardápio). */
    storeUrl: string;
    /** Abre outra seção das configurações. */
    goTo: (id: SectionId) => void;
    /** Há algo salvando agora. */
    busy: boolean;
}

export const SettingsContext = createContext<SettingsContextValue | null>(null);

export function useSettings(): SettingsContextValue {
    const ctx = useContext(SettingsContext);
    if (!ctx) throw new Error('useSettings precisa estar dentro de <SettingsContext.Provider>.');
    return ctx;
}

/** Erro de um campo ou do primeiro item dele ("payment_methods" ou "payment_methods.0"). */
export function fieldError(errors: FormErrors, field: string): string | undefined {
    return errors[field] ?? Object.entries(errors).find(([k]) => k.startsWith(`${field}.`))?.[1];
}

/** Segredo salvo? */
export function secretSet(secrets: Record<string, SecretHint>, key: string): boolean {
    return !!secrets[key]?.set;
}
