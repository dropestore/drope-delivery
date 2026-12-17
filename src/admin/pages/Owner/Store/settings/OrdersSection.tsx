import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    Bike,
    CalendarClock,
    ClipboardList,
    HandCoins,
    LayoutGrid,
    PiggyBank,
    ShoppingBag,
    TriangleAlert,
    UtensilsCrossed,
} from 'lucide-react';
import { Field, LockedFeature, Section } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { fieldError, useSettings } from './context';
import { Callout, CentsInput, ChoiceCard, SectionIntro, SettingSwitch } from './ui';

const OPERATION_MODES = [
    { value: 'delivery', label: 'Entrega', description: 'Levamos o pedido até o cliente.', icon: Bike },
    { value: 'pickup', label: 'Retirada', description: 'O cliente busca na loja.', icon: ShoppingBag },
    { value: 'dine_in', label: 'Consumo no local', description: 'O cliente come na loja.', icon: UtensilsCrossed },
];

export function OrdersSection() {
    const settings = useSettings();
    const { data, setField, errors } = settings;

    function toggleOperationMode(mode: string) {
        const current = data.operation_modes;
        setField('operation_modes', current.includes(mode) ? current.filter((m) => m !== mode) : [...current, mode]);
    }

    const noneSelected = !OPERATION_MODES.some((m) => data.operation_modes.includes(m.value));
    const operationError = fieldError(errors, 'operation_modes');

    return (
        <div className="space-y-5">
            <SectionIntro icon={ShoppingBag} title="Pedidos" description="Escolha como o cliente pode pedir e as regras de cada pedido." />

            <Section title="Como o cliente recebe o pedido" description="Marque todas as opções que a sua loja oferece." icon={ClipboardList}>
                <div className="grid gap-3 sm:grid-cols-3">
                    {OPERATION_MODES.map((mode) => (
                        <ChoiceCard
                            key={mode.value}
                            type="checkbox"
                            name="operation_modes"
                            value={mode.value}
                            checked={data.operation_modes.includes(mode.value)}
                            onChange={() => toggleOperationMode(mode.value)}
                            icon={mode.icon}
                            title={mode.label}
                            description={mode.description}
                        />
                    ))}
                </div>
                {operationError ? (
                    <p className="mt-3 text-xs font-medium text-danger-text">{operationError}</p>
                ) : (
                    noneSelected && (
                        <Callout tone="warning" icon={TriangleAlert} className="mt-4">
                            Marque pelo menos uma opção para os clientes conseguirem fazer pedidos.
                        </Callout>
                    )
                )}
            </Section>

            <Section title="Regras do pedido" description="Valor mínimo e perguntas extras na finalização." icon={HandCoins}>
                <div className="space-y-4">
                    <Field
                        label="Pedido mínimo"
                        htmlFor="minimum-order"
                        error={errors.minimum_order_value}
                        hint="Pedidos de entrega abaixo desse valor não são aceitos. Deixe 0,00 para não ter mínimo."
                    >
                        <CentsInput
                            id="minimum-order"
                            prefix="R$"
                            value={data.minimum_order_value}
                            onChange={(v) => setField('minimum_order_value', v)}
                            invalid={!!errors.minimum_order_value}
                            className="max-w-48"
                        />
                    </Field>

                    <SettingSwitch
                        id="disposable-items"
                        icon={UtensilsCrossed}
                        title="Perguntar sobre talheres e guardanapos"
                        description="Quando ligado, o cliente diz na finalização se quer talheres e guardanapos descartáveis."
                        checked={data.disposable_items_prompt}
                        onCheckedChange={(v) => setField('disposable_items_prompt', v)}
                    />

                    <LockedFeature
                        module="tables"
                        product="addon"
                        slot="store.settings.tables"
                        slotProps={{ ...settings }}
                        title="Atendimento nas mesas"
                        description="Cadastre as mesas, gere um QR Code para cada uma e controle as comandas abertas."
                    >
                        <SettingSwitch
                            id="uses-tables"
                            icon={LayoutGrid}
                            title="Atendimento nas mesas"
                            description="Quando ligado, você cadastra mesas, gera um QR Code para cada uma e controla as comandas abertas. O menu “Mesas” aparece depois de salvar."
                            checked={data.uses_tables}
                            onCheckedChange={(v) => setField('uses_tables', v)}
                        />
                    </LockedFeature>
                </div>
            </Section>

            <Section contentClassName="p-5">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-start gap-3">
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-info-soft text-info-text">
                            <CalendarClock className="size-5" />
                        </span>
                        <div>
                            <p className="text-sm font-semibold text-foreground">Horários de funcionamento</p>
                            <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                                Defina os dias e horários em que a loja recebe pedidos. Fora do horário, a loja aparece fechada.
                            </p>
                        </div>
                    </div>
                    <Button variant="outline" render={<Link href="/dashboard/store/hours" />} nativeButton={false} className="shrink-0">
                        Abrir horários
                        <ArrowRight />
                    </Button>
                </div>
            </Section>

            <Section
                title="Cashback"
                description="Devolva parte do valor do pedido como crédito para o cliente usar na próxima compra."
                icon={PiggyBank}
            >
                <LockedFeature
                    module="cashback"
                    product="addon"
                    slot="store.settings.cashback"
                    slotProps={{ ...settings }}
                    title="Cashback"
                    description="Parte de cada compra volta como saldo para o próximo pedido, com validade e uso automático no checkout."
                >
                    {/* Extensão ativa: as regras ficam na tela dela (sem isto o cartão ficava vazio). */}
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <p className="text-sm leading-relaxed text-muted-foreground">
                            A porcentagem, o pedido mínimo e a validade ficam na tela Cashback, em Fidelização.
                        </p>
                        <Button variant="outline" render={<Link href="/dashboard/fidelidade/cashback" />} nativeButton={false} className="shrink-0">
                            Abrir cashback
                            <ArrowRight />
                        </Button>
                    </div>
                </LockedFeature>
            </Section>
        </div>
    );
}
