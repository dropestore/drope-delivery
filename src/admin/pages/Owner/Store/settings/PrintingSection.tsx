import { Hand, Printer, Receipt, Zap } from 'lucide-react';
import { Slot, useSlotFilled } from '@/app/slots';
import { Field, LockedFeature, Section, Segmented, useModuleActive } from '@/components/panel';
import { useSettings } from './context';
import { NumberInput, SectionIntro, SettingSwitch } from './ui';

type PaperWidth = '56' | '76' | '80';

export function PrintingSection() {
    const settings = useSettings();
    const { data, setField, errors } = settings;
    const printer = data.printer_settings;
    const paperWidth = String(printer.paper_width ?? 80) as PaperWidth;
    // Impressão automática (PRO): o encaixe traz "Quando imprimir", as vias, o cupom e a impressora.
    const proPrinting = useModuleActive('printing');
    const proSlot = useSlotFilled('store.settings.printing');

    return (
        <div className="space-y-5">
            <SectionIntro icon={Printer} title="Impressão" description="Ajuste o cupom do pedido para a sua impressora térmica." />

            <Section title="Impressora" description="Ajuste conforme o modelo da sua impressora térmica." icon={Printer}>
                <div className="space-y-5">
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field
                            label="Largura do papel"
                            error={errors['printer_settings.paper_width']}
                            hint="Veja a largura do rolo. A mais comum é 80 mm; para o rolo de 57 ou 58 mm, escolha 56 mm."
                        >
                            <Segmented<PaperWidth>
                                value={paperWidth}
                                onChange={(v) => setField('printer_settings', { ...printer, paper_width: parseInt(v, 10) })}
                                options={[
                                    { value: '56', label: '56 mm' },
                                    { value: '76', label: '76 mm' },
                                    { value: '80', label: '80 mm' },
                                ]}
                            />
                        </Field>
                        <Field
                            label="Tamanho da letra"
                            htmlFor="print-font-size"
                            error={errors['printer_settings.font_size']}
                            hint="Entre 8 e 48. O padrão é 12."
                        >
                            <NumberInput
                                id="print-font-size"
                                min={8}
                                max={48}
                                fallback={12}
                                value={printer.font_size ?? 12}
                                onChange={(v) => setField('printer_settings', { ...printer, font_size: v })}
                                invalid={!!errors['printer_settings.font_size']}
                                className="max-w-32"
                            />
                        </Field>
                    </div>

                    <SettingSwitch
                        id="print-service-fee"
                        icon={Receipt}
                        title="Mostrar taxa de serviço de 10%"
                        description="Quando ligado, o cupom impresso mostra a taxa de serviço opcional de 10%."
                        checked={printer.show_service_fee}
                        onCheckedChange={(v) => setField('printer_settings', { ...printer, show_service_fee: v })}
                    />
                </div>
            </Section>

            {proPrinting && proSlot ? (
                <Slot name="store.settings.printing" {...settings} />
            ) : (
                <Section title="Quando imprimir" description="Escolha se o cupom sai sozinho ou só quando você pedir." icon={Zap}>
                    <div className="space-y-4">
                        <div className="flex items-start gap-3 rounded-xl border border-brand/25 bg-brand-soft/35 p-4">
                            <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-brand text-brand-foreground">
                                <Hand className="size-4" />
                            </span>
                            <div className="min-w-0">
                                <p className="text-sm font-semibold text-foreground">Quando você mandar</p>
                                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                                    Abra o pedido no Gestor de pedidos e toque em <strong className="font-semibold text-foreground">Imprimir</strong>.
                                    O cupom sai na impressora padrão do computador, com as medidas acima.
                                </p>
                            </div>
                        </div>
                        <LockedFeature
                            module="printing"
                            slot="store.settings.printing"
                            slotProps={{ ...settings }}
                            title="Impressão automática"
                            description="O cupom sai sozinho quando o pedido chega ou muda de etapa, com vias para a cozinha e para o balcão."
                        />
                    </div>
                </Section>
            )}
        </div>
    );
}
