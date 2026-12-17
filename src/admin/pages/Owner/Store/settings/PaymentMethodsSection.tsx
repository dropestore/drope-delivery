import {
    Banknote,
    Check,
    CircleCheck,
    CreditCard,
    Globe,
    HandCoins,
    Loader2,
    Percent,
    PlugZap,
    QrCode,
    Smartphone,
    TriangleAlert,
    Wallet,
} from 'lucide-react';
import { Field, Section, Segmented, useModuleActive } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';
import { fieldError, secretSet, useSettings } from './context';
import { OnlineOrphansNotice } from './OnlinePaymentsSection';
import { Callout, CentsInput, SectionIntro, SecretInput, SettingSwitch, SimpleSelect } from './ui';

const ONLINE_METHODS = [
    { value: 'pix', label: 'Pix online', description: 'O cliente paga com QR Code ao finalizar e o pedido é confirmado sozinho.', icon: QrCode },
    {
        value: 'credit_card',
        label: 'Cartão de crédito online',
        description: 'O cliente digita o cartão e paga pelo site, à vista ou parcelado.',
        icon: CreditCard,
    },
] as const;

const ON_DELIVERY_METHODS = [
    {
        value: 'cash',
        label: 'Dinheiro',
        description: 'O cliente paga em dinheiro ao receber ou retirar (e diz se precisa de troco).',
        icon: Banknote,
    },
    {
        value: 'card_on_delivery',
        label: 'Cartão na maquininha',
        description: 'O cliente paga com cartão na hora da entrega ou da retirada.',
        icon: Smartphone,
    },
    { value: 'pix_on_delivery', label: 'Pix na entrega', description: 'O cliente paga com a sua chave Pix ao receber o pedido.', icon: QrCode },
];

const PIX_KEY_TYPES = [
    { value: 'cpf', label: 'CPF' },
    { value: 'cnpj', label: 'CNPJ' },
    { value: 'email', label: 'E-mail' },
    { value: 'phone', label: 'Telefone' },
    { value: 'random', label: 'Chave aleatória' },
];

const PIX_PLACEHOLDER: Record<string, string> = {
    cpf: '000.000.000-00',
    cnpj: '00.000.000/0000-00',
    email: 'financeiro@sualoja.com.br',
    phone: '(11) 99999-9999',
    random: '123e4567-e89b-12d3-a456-426614174000',
};

type SurchargeType = 'none' | 'fixed' | 'percent';

export function PaymentMethodsSection({
    reviewPending,
    onConfirmReview,
    sectionDirty,
}: {
    /** O passo "Escolha as formas de pagamento" dos Primeiros passos ainda não foi conferido. */
    reviewPending: boolean;
    onConfirmReview: () => void;
    sectionDirty: boolean;
}) {
    const { data, baseline, setField, errors, store, secrets, options, goTo, busy } = useSettings();
    const methods = data.payment_methods;
    const has = (m: string) => methods.includes(m);

    function toggle(method: string, on: boolean) {
        setField('payment_methods', on ? [...methods.filter((m) => m !== method), method] : methods.filter((m) => m !== method));
    }

    // Os gateways são do PRO (campo "gateways"). Conta colada e ainda não salva também libera:
    // o servidor confere ao salvar.
    const gatewaysActive = useModuleActive('gateways');
    const gatewaysPending = gatewaysActive && JSON.stringify(data.gateways ?? null) !== JSON.stringify(baseline.gateways ?? null);
    const ready = (m: 'pix' | 'credit_card') => !!store.online_ready?.[m] || gatewaysPending;
    const anyReady = ready('pix') || ready('credit_card');
    const onlineBroken = ONLINE_METHODS.some((m) => has(m.value) && !ready(m.value));
    const onlineHelp = gatewaysActive
        ? {
              title: onlineBroken ? 'Falta conectar a conta de pagamento' : 'Conecte uma conta de pagamento para ligar',
              body: 'O Pix online e o cartão online precisam de uma conta conectada em “Pagamento online”. O dinheiro cai direto na sua conta.',
              action: 'Conectar uma conta',
          }
        : {
              title: onlineBroken ? 'O Pagamento online não está ativo' : 'Pix online e cartão online são do PRO',
              body: onlineBroken
                  ? 'O Pix online e o cartão online estão ligados, mas a loja não oferece essas formas enquanto o Pagamento online do DROPE Delivery PRO não estiver ativo. Os clientes continuam pagando na entrega e pelo Pix da sua chave.'
                  : 'Com o Pagamento online do DROPE Delivery PRO, o cliente paga pelo site e o pedido é confirmado sozinho. Sem ele, a loja recebe na entrega e pelo Pix da sua chave.',
              action: 'Ver o Pagamento online',
          };

    const pixKeySaved = secretSet(secrets, 'pix_key') && !data.remove_pix_key;
    const pixKeyMissing = has('pix_on_delivery') && !pixKeySaved && !data.pix_key.trim();
    const cardsOn = has('card_on_delivery') || has('credit_card');
    const methodsError = fieldError(errors, 'payment_methods');
    const surcharge = (['none', 'fixed', 'percent'].includes(data.card_surcharge_type) ? data.card_surcharge_type : 'none') as SurchargeType;

    function toggleBrand(brand: string) {
        const current = data.card_brands;
        setField('card_brands', current.includes(brand) ? current.filter((b) => b !== brand) : [...current, brand]);
    }

    return (
        <div className="space-y-5">
            <SectionIntro icon={Wallet} title="Formas de pagamento" description="Escolha como o cliente pode pagar pelos pedidos." />

            {reviewPending && !sectionDirty && (
                <Callout
                    tone="info"
                    icon={CircleCheck}
                    title="Confira as formas de pagamento"
                    action={
                        <Button type="button" size="sm" onClick={onConfirmReview} disabled={busy || methods.length === 0}>
                            {busy ? <Loader2 className="animate-spin" /> : <CircleCheck />}
                            Está tudo certo
                        </Button>
                    }
                >
                    Ligue o que a sua loja aceita e desligue o resto. Se já estiver certo, confirme para concluir este passo dos Primeiros passos.
                </Callout>
            )}

            <Section title="Pagamento na entrega ou retirada" description="O cliente paga quando recebe ou busca o pedido." icon={HandCoins}>
                <div className="space-y-3">
                    {ON_DELIVERY_METHODS.map((m) => (
                        <SettingSwitch
                            key={m.value}
                            id={`pay-${m.value}`}
                            icon={m.icon}
                            title={m.label}
                            description={m.description}
                            checked={has(m.value)}
                            onCheckedChange={(v) => toggle(m.value, v)}
                        />
                    ))}
                    {methodsError && <p className="text-xs font-medium text-danger-text">{methodsError}</p>}
                </div>
            </Section>

            <Section title="Pagamento pela internet" description="O cliente paga na hora em que faz o pedido, direto no site." icon={Globe}>
                <div className="space-y-3">
                    {ONLINE_METHODS.map((m) => (
                        <SettingSwitch
                            key={m.value}
                            id={`pay-${m.value}`}
                            icon={m.icon}
                            title={m.label}
                            description={m.description}
                            checked={has(m.value)}
                            disabled={!has(m.value) && !ready(m.value)}
                            onCheckedChange={(v) => toggle(m.value, v)}
                        />
                    ))}
                    {(!anyReady || onlineBroken) && (
                        <Callout
                            tone={onlineBroken ? 'warning' : 'info'}
                            icon={onlineBroken ? TriangleAlert : PlugZap}
                            title={onlineHelp.title}
                            action={
                                <Button type="button" size="sm" variant="outline" onClick={() => goTo('online')}>
                                    <PlugZap />
                                    {onlineHelp.action}
                                </Button>
                            }
                        >
                            {onlineHelp.body}
                        </Callout>
                    )}
                    <OnlineOrphansNotice />
                </div>
            </Section>

            {cardsOn && (
                <Section
                    title="Bandeiras aceitas"
                    description="O cliente vê na finalização quais cartões a loja aceita."
                    icon={CreditCard}
                    className="animate-fade-in"
                >
                    <div className="flex flex-wrap gap-2" role="group" aria-label="Bandeiras aceitas">
                        {options.card_brands.map((brand) => {
                            const on = data.card_brands.includes(brand);
                            return (
                                <button
                                    key={brand}
                                    type="button"
                                    aria-pressed={on}
                                    onClick={() => toggleBrand(brand)}
                                    className={cn(
                                        'inline-flex h-9 items-center gap-1.5 rounded-full border px-3.5 text-sm font-semibold transition-colors outline-none focus-visible:ring-4 focus-visible:ring-brand/20',
                                        on
                                            ? 'border-brand bg-brand-soft text-brand-text'
                                            : 'border-border bg-card text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {on && <Check className="size-3.5" strokeWidth={3} />}
                                    {brand}
                                </button>
                            );
                        })}
                    </div>
                    {fieldError(errors, 'card_brands') && (
                        <p className="mt-3 text-xs font-medium text-danger-text">{fieldError(errors, 'card_brands')}</p>
                    )}
                </Section>
            )}

            <Section title="Sua chave Pix" description="Usada no “Pix na entrega”: o cliente vê o QR Code e a chave para pagar." icon={QrCode}>
                <div className="space-y-5">
                    {pixKeyMissing && (
                        <Callout tone="warning" icon={TriangleAlert}>
                            “Pix na entrega” está ligado, mas falta a chave Pix. Preencha abaixo.
                        </Callout>
                    )}
                    <div className="grid gap-5 sm:grid-cols-[12rem_minmax(0,1fr)]">
                        <Field label="Tipo da chave" htmlFor="pix-key-type" error={errors.pix_key_type}>
                            <SimpleSelect
                                id="pix-key-type"
                                value={data.pix_key_type}
                                options={PIX_KEY_TYPES}
                                onChange={(v) => setField('pix_key_type', v)}
                                invalid={!!errors.pix_key_type}
                            />
                        </Field>
                        <Field
                            label="Chave Pix"
                            htmlFor="pix-key"
                            error={errors.pix_key}
                            hint={pixKeySaved ? undefined : 'Copie a chave do app do seu banco.'}
                        >
                            <SecretInput
                                id="pix-key"
                                plain
                                value={data.pix_key}
                                onChange={(v) => setField('pix_key', v)}
                                saved={secretSet(secrets, 'pix_key')}
                                hint={secrets.pix_key?.hint}
                                placeholder={PIX_PLACEHOLDER[data.pix_key_type] ?? 'Sua chave Pix'}
                                removing={data.remove_pix_key}
                                onRemove={() => setField('remove_pix_key', true)}
                                onUndoRemove={() => setField('remove_pix_key', false)}
                                invalid={!!errors.pix_key}
                            />
                        </Field>
                    </div>
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field
                            label="Nome do recebedor"
                            htmlFor="pix-beneficiary"
                            error={errors.pix_beneficiary}
                            hint="Como aparece para o cliente na hora de pagar."
                        >
                            <Input
                                id="pix-beneficiary"
                                value={data.pix_beneficiary}
                                onChange={(e) => setField('pix_beneficiary', e.target.value)}
                                placeholder="Ex.: Lanchonete do João"
                                maxLength={120}
                                aria-invalid={!!errors.pix_beneficiary || undefined}
                            />
                        </Field>
                        <Field
                            label="Cidade do recebedor"
                            htmlFor="pix-city"
                            error={errors.pix_city}
                            hint="Vai no QR Code do Pix. Sem preencher, usamos a cidade da loja."
                        >
                            <Input
                                id="pix-city"
                                value={data.pix_city}
                                onChange={(e) => setField('pix_city', e.target.value)}
                                placeholder={data.city || 'Ex.: São Paulo'}
                                maxLength={60}
                                aria-invalid={!!errors.pix_city || undefined}
                            />
                        </Field>
                    </div>
                </div>
            </Section>

            <Section
                title="Taxa extra no cartão"
                description="Valor somado ao pedido quando o cliente paga com cartão (online ou na maquininha)."
                icon={Percent}
            >
                <div className="space-y-5">
                    <Segmented<SurchargeType>
                        value={surcharge}
                        onChange={(v) => setField('card_surcharge_type', v)}
                        options={[
                            { value: 'none', label: 'Sem taxa' },
                            { value: 'fixed', label: 'Valor fixo' },
                            { value: 'percent', label: 'Porcentagem' },
                        ]}
                    />
                    {surcharge === 'fixed' && (
                        <Field
                            label="Valor da taxa"
                            htmlFor="card-surcharge"
                            error={errors.card_surcharge_value}
                            hint="Somado ao total quando o pagamento é no cartão."
                            className="animate-fade-in"
                        >
                            <CentsInput
                                id="card-surcharge"
                                prefix="R$"
                                value={data.card_surcharge_value}
                                onChange={(v) => setField('card_surcharge_value', v)}
                                invalid={!!errors.card_surcharge_value}
                                className="max-w-48"
                            />
                        </Field>
                    )}
                    {surcharge === 'percent' && (
                        <Field
                            label="Porcentagem da taxa"
                            htmlFor="card-surcharge"
                            error={errors.card_surcharge_value}
                            hint="Calculada sobre o valor do pedido. Ex.: 3,50%."
                            className="animate-fade-in"
                        >
                            <CentsInput
                                id="card-surcharge"
                                suffix="%"
                                value={data.card_surcharge_value}
                                onChange={(v) => setField('card_surcharge_value', Math.min(v, 10000))}
                                invalid={!!errors.card_surcharge_value}
                                className="max-w-40"
                            />
                        </Field>
                    )}
                    {errors.card_surcharge_type && <p className="text-xs font-medium text-danger-text">{errors.card_surcharge_type}</p>}
                </div>
            </Section>
        </div>
    );
}
