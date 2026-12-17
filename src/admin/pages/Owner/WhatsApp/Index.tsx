/**
 * WhatsApp e Drope CRM (versão grátis).
 *
 * Passo 1: conectar a conta do Drope CRM (token da API).
 * Passo 2: conectar o WhatsApp da loja (QR Code ou código, pelo CRM).
 * Depois: aviso de pedido novo para a loja, confirmação para o cliente,
 * clientes salvos como contatos e os avisos das extensões (cashback, selo do
 * cartão fidelidade...). Mensagens por etapa, modelos, respostas automáticas,
 * campanhas e atendente com IA são do PRO (LockedFeature); com o WhatsApp
 * automático do PRO, os avisos das extensões passam para a parte do PRO.
 */
import { useEffect, useRef, useState, type ComponentProps, type ElementType, type FormEvent, type ReactNode } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    BellRing,
    CheckCheck,
    ChevronDown,
    ExternalLink,
    FlaskConical,
    Info,
    KeyRound,
    Loader2,
    PlugZap,
    RefreshCw,
    RotateCcw,
    Send,
    Smartphone,
    Sparkles,
    Square,
    Store,
    TriangleAlert,
    Unplug,
    UserRound,
    Users,
} from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { Field, HelpTip, LockedFeature, PageHeader, Section, toneChip, useModuleActive, type Tone } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { toast } from '@/components/ui/toast-notification';
import { useCrmName } from '@/lib/brand';
import { number, timeAgo } from '@/lib/format';
import { panelJson } from '@/lib/panel';
import { cn } from '@/lib/utils';
import WhatsAppConnection, { type DeviceProfile, type DeviceStatus, type ProviderInfo } from '@/components/owner/WhatsAppConnection';
import { ChatPreview } from '@/components/owner/WhatsAppMessageParts';
import WhatsAppExtensionNotices, { type ExtensionNotices } from '@/components/owner/WhatsAppExtensionNotices';
import type { PageProps } from '@/types';

/* ------------------------------------------------------------------ */
/* Tipos (iguais ao WhatsAppController do plugin)                       */
/* ------------------------------------------------------------------ */

type MessageStatus = 'pending' | 'sending' | 'retrying' | 'sent' | 'failed' | 'unknown' | 'skipped';
type MessageKind = 'store_alert' | 'customer_confirmation' | 'test' | 'automation';

interface Account {
    name: string;
    hint: string;
    invalid: boolean;
    checked_at: string | null;
}

interface StoreWhatsapp {
    set: boolean;
    valid: boolean;
    formatted: string;
}

interface Backfill {
    running: boolean;
    total: number;
    done: number;
    sent: number;
    skipped: number;
    failed: number;
    error: string | null;
    started_at: string | null;
    finished_at: string | null;
}

interface HistoryItem {
    id: number;
    kind: MessageKind;
    /** Nome do aviso da extensão (kind automation). */
    label?: string | null;
    order_id: number | null;
    order_number: number | null;
    recipient: string;
    status: MessageStatus;
    attempts: number;
    error: string | null;
    can_resend: boolean;
    created_at: string | null;
    sent_at: string | null;
}

interface Stats {
    messages_sent: number;
    messages_failed: number;
    contacts_saved: number;
}

interface WebhookDelivery {
    event: string | null;
    status: string | null;
    status_label: string | null;
    http_status: number | null;
    error: string | null;
    at: string | null;
}

interface WebhookHealth {
    active: boolean;
    url: string | null;
    events: string[];
    last_success_at: string | null;
    last_failure_at: string | null;
    last_error: string | null;
    url_matches: boolean;
    deliveries: WebhookDelivery[];
    reachable: boolean;
    unavailable: boolean;
}

interface DeviceState {
    hasDevice: boolean;
    deviceStatus: DeviceStatus;
    deviceProfile: DeviceProfile | null;
    qrCode: string | null;
    pairCode: string | null;
    provider: ProviderInfo;
}

interface Props extends PageProps, DeviceState {
    crmConfigured: boolean;
    account: Account | null;
    crmUrl: string;
    webhookConfigured: boolean;
    webhookReachable: boolean;
    whatsappEnabled: boolean;
    contactSync: boolean;
    notifyStore: boolean;
    notifyCustomer: boolean;
    storeWhatsapp: StoreWhatsapp;
    previews: { store: string | null; customer: string | null };
    contactsPausedUntil: string | null;
    backfill: Backfill | null;
    customersCount: number;
    /** Avisos das extensões; null = nenhum ou o PRO cuida deles. */
    automations?: ExtensionNotices | null;
    /** Adiadas: chegam logo depois da tela. */
    webhook?: WebhookHealth | null;
    history?: HistoryItem[];
    stats?: Stats;
}

type BadgeVariant = ComponentProps<typeof Badge>['variant'];

const STATUS: Record<MessageStatus, { label: string; variant: BadgeVariant }> = {
    pending: { label: 'Na fila', variant: 'secondary' },
    sending: { label: 'Enviando', variant: 'info' },
    retrying: { label: 'Tentando de novo', variant: 'warning' },
    sent: { label: 'Enviada', variant: 'success' },
    failed: { label: 'Falhou', variant: 'danger' },
    unknown: { label: 'Não confirmada', variant: 'warning' },
    skipped: { label: 'Não enviada', variant: 'secondary' },
};

const KIND: Record<MessageKind, { label: string; icon: ElementType }> = {
    store_alert: { label: 'Pedido novo para a loja', icon: Store },
    customer_confirmation: { label: 'Confirmação para o cliente', icon: UserRound },
    test: { label: 'Mensagem de teste', icon: FlaskConical },
    automation: { label: 'Aviso de extensão', icon: Sparkles },
};

const IN_PROGRESS: MessageStatus[] = ['pending', 'sending', 'retrying'];

function formatDate(value: string | null | undefined): string {
    if (!value) return '-';
    const d = new Date(value);
    return isNaN(d.getTime()) ? value : d.toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
}

function visible(): boolean {
    return typeof document === 'undefined' || document.visibilityState === 'visible';
}

/* ------------------------------------------------------------------ */
/* Tela                                                                 */
/* ------------------------------------------------------------------ */

export default function WhatsAppIndex(props: Props) {
    const {
        crmConfigured,
        account,
        crmUrl,
        webhookConfigured,
        webhookReachable,
        whatsappEnabled,
        contactSync,
        notifyStore,
        notifyCustomer,
        storeWhatsapp,
        previews,
        contactsPausedUntil,
        backfill,
        customersCount,
        automations,
        webhook,
        history,
        stats,
    } = props;
    const crmName = useCrmName();
    const storeName = usePage<{ tenant?: { name?: string } }>().props.tenant?.name || 'Sua loja';
    const device = useLiveDevice(props);
    const hasDevice = crmConfigured && device.hasDevice;
    const connected = hasDevice && device.deviceStatus === 'connected';
    const [busy, setBusy] = useState<string | null>(null);

    // Props adiadas: pedidas logo depois da tela e de novo depois de cada ação (a recarga volta sem elas).
    const deferredKeys = hasDevice ? (webhookReachable ? ['history', 'stats', 'webhook'] : ['history', 'stats']) : [];
    useDeferredProps(
        deferredKeys,
        deferredKeys.some((k) => props[k] === undefined),
    );

    // Mensagens na fila: o histórico se atualiza sozinho até saírem.
    const hasQueued = (history ?? []).some((h) => IN_PROGRESS.includes(h.status));
    useInterval(hasDevice && hasQueued ? 10000 : null, () => router.reload({ only: ['history', 'stats'], preserveScroll: true }));

    // Clientes antigos sendo enviados: acompanha o andamento.
    useInterval(hasDevice && backfill?.running ? 15000 : null, () => router.reload({ only: ['backfill', 'stats'], preserveScroll: true }));

    function act(key: string, method: 'post' | 'patch' | 'delete', url: string, data: Record<string, unknown> = {}) {
        if (busy) return;
        setBusy(key);
        const options = { preserveScroll: true, onFinish: () => setBusy(null) };
        if (method === 'delete') router.delete(url, options);
        else router[method](url, data, options);
    }

    function resend(item: HistoryItem) {
        const go = () => act(`resend:${item.id}`, 'post', `/dashboard/whatsapp/messages/${item.id}/resend`);
        if (item.status === 'unknown') {
            toast.confirm(
                `O ${crmName} não confirmou se esta mensagem saiu. Confira no WhatsApp antes: se ela chegou, reenviar manda uma cópia repetida. Reenviar mesmo assim?`,
                go,
            );
            return;
        }
        go();
    }

    const canTest = connected && storeWhatsapp.valid;
    const testHint = canTest
        ? `Os testes vão só para o WhatsApp da loja, ${storeWhatsapp.formatted}, nunca para clientes.`
        : !connected
          ? 'Para enviar um teste, o WhatsApp da loja precisa estar conectado.'
          : 'Para enviar um teste, cadastre o WhatsApp da loja em Dados da loja.';
    const proWhatsapp = useModuleActive('whatsapp');
    const proCampaigns = useModuleActive('campaigns');
    const proAiAgent = useModuleActive('ai_agent');
    const showPro = !(proWhatsapp && proCampaigns && proAiAgent);

    return (
        <OwnerLayout title="WhatsApp">
            <PageHeader
                title="WhatsApp e CRM"
                description={`Conecte a loja ao ${crmName} para receber cada pedido novo no WhatsApp, mandar a confirmação para o cliente e guardar os clientes como contatos.`}
            />

            <div className="space-y-5">
                <AccountCard account={account} crmUrl={crmUrl} crmName={crmName} hasDevice={hasDevice} />

                {crmConfigured && account?.invalid ? (
                    <NextStep
                        icon={TriangleAlert}
                        title="WhatsApp da loja em espera"
                        text={`Sem um token válido não dá para consultar o ${crmName}. Depois de salvar o token novo, o status do WhatsApp volta a aparecer aqui.`}
                    />
                ) : crmConfigured ? (
                    <WhatsAppConnection
                        crmConfigured={crmConfigured}
                        hasDevice={device.hasDevice}
                        deviceStatus={device.deviceStatus}
                        deviceProfile={device.deviceProfile}
                        qrCode={device.qrCode}
                        pairCode={device.pairCode}
                        provider={device.provider}
                        paused={!whatsappEnabled}
                    />
                ) : (
                    <NextStep
                        icon={Smartphone}
                        title="Passo 2: conectar o WhatsApp da loja"
                        text={`Fica liberado assim que a conta do ${crmName} estiver conectada. Você escaneia um QR Code com o celular da loja e pronto.`}
                    />
                )}

                {hasDevice && !webhookReachable && (
                    <Callout tone="info" icon={Info}>
                        Este site não pode ser acessado pela internet (por exemplo, um site local), então o {crmName} não consegue avisar quando o
                        WhatsApp conecta ou cai. O status é conferido sempre que você abre esta tela.
                    </Callout>
                )}

                {hasDevice && (
                    <>
                        <div className="grid items-start gap-5 xl:grid-cols-2">
                            {/* Mensagens dos pedidos */}
                            <Section
                                title="Envio de mensagens"
                                description="Ligue ou desligue os envios e escolha quem recebe mensagem a cada pedido."
                                contentClassName="pt-2"
                                className="animate-fade-up"
                            >
                                <div className="divide-y divide-border">
                                    <SettingRow
                                        icon={BellRing}
                                        tone={whatsappEnabled ? 'success' : 'neutral'}
                                        title="Mensagens automáticas"
                                        description={
                                            whatsappEnabled
                                                ? 'Ligado: as mensagens dos pedidos saem sozinhas pelo WhatsApp da loja.'
                                                : 'Desligado: nenhuma mensagem é enviada.'
                                        }
                                    >
                                        <Switch
                                            checked={whatsappEnabled}
                                            onCheckedChange={() => act('enabled', 'post', '/dashboard/whatsapp/toggle')}
                                            disabled={busy === 'enabled'}
                                            aria-label={whatsappEnabled ? 'Desligar mensagens automáticas' : 'Ligar mensagens automáticas'}
                                        />
                                    </SettingRow>

                                    <SettingRow
                                        icon={Store}
                                        tone={whatsappEnabled && notifyStore ? 'success' : 'neutral'}
                                        title="Pedido novo para a loja"
                                        description="Cada pedido novo chega no WhatsApp da loja com os itens, o total, o pagamento e a entrega."
                                        extra={<StorePhoneNote storeWhatsapp={storeWhatsapp} />}
                                    >
                                        <Switch
                                            checked={notifyStore}
                                            onCheckedChange={(v) => act('store', 'patch', '/dashboard/whatsapp/notifications', { notify_store: v })}
                                            disabled={busy === 'store'}
                                            aria-label={
                                                notifyStore ? 'Desligar aviso de pedido novo para a loja' : 'Ligar aviso de pedido novo para a loja'
                                            }
                                        />
                                    </SettingRow>

                                    <SettingRow
                                        icon={CheckCheck}
                                        tone={whatsappEnabled && notifyCustomer ? 'success' : 'neutral'}
                                        title="Confirmação para o cliente"
                                        description="Assim que o pedido entra, o cliente recebe o resumo no WhatsApp com o link para acompanhar o pedido."
                                    >
                                        <Switch
                                            checked={notifyCustomer}
                                            onCheckedChange={(v) =>
                                                act('customer', 'patch', '/dashboard/whatsapp/notifications', { notify_customer: v })
                                            }
                                            disabled={busy === 'customer'}
                                            aria-label={notifyCustomer ? 'Desligar confirmação para o cliente' : 'Ligar confirmação para o cliente'}
                                        />
                                    </SettingRow>
                                </div>
                                <p className="mt-4 rounded-xl bg-subtle px-3.5 py-2.5 text-xs leading-relaxed text-muted-foreground">
                                    Pedidos com pagamento online só geram mensagem depois que o pagamento é aprovado. Cada mensagem sai uma vez só por
                                    pedido.
                                </p>
                            </Section>

                            {/* Contatos no CRM */}
                            <Section
                                title={`Clientes no ${crmName}`}
                                description="Os clientes da loja viram contatos no CRM, prontos para atendimento e campanhas."
                                contentClassName="pt-2"
                                className="animate-fade-up"
                            >
                                <SettingRow
                                    icon={Users}
                                    tone={contactSync ? 'success' : 'neutral'}
                                    title={`Salvar clientes no ${crmName}`}
                                    description="Cada cliente que faz pedido vira contato no CRM (nome e telefone)."
                                >
                                    <Switch
                                        checked={contactSync}
                                        onCheckedChange={() => act('contacts', 'post', '/dashboard/whatsapp/contact-sync')}
                                        disabled={busy === 'contacts'}
                                        aria-label={contactSync ? 'Desligar salvar clientes no CRM' : 'Ligar salvar clientes no CRM'}
                                    />
                                </SettingRow>

                                {contactsPausedUntil && (
                                    <Callout tone="warning" icon={TriangleAlert} className="mt-3">
                                        O {crmName} não aceitou salvar contatos: o plano da conta não inclui este recurso. Vamos tentar de novo{' '}
                                        {timeAgo(contactsPausedUntil)}.
                                    </Callout>
                                )}

                                {contactSync && (
                                    <BackfillPanel
                                        backfill={backfill}
                                        customersCount={customersCount}
                                        busy={busy}
                                        onStart={() => act('backfill', 'post', '/dashboard/whatsapp/contacts/backfill')}
                                        onStop={() => act('backfill', 'delete', '/dashboard/whatsapp/contacts/backfill')}
                                    />
                                )}
                            </Section>
                        </div>

                        {/* Como as mensagens chegam */}
                        <Section
                            title="Como as mensagens chegam"
                            description="Os textos seguem o padrão do DROPE Delivery, com os dados de cada pedido. Veja um exemplo:"
                            className="animate-fade-up"
                        >
                            <div className="grid gap-5 md:grid-cols-2">
                                <PreviewColumn
                                    title="Pedido novo, para a loja"
                                    off={!notifyStore}
                                    text={previews.store}
                                    storeName={storeName}
                                    canTest={canTest}
                                    testing={busy === 'test:store'}
                                    onTest={() => act('test:store', 'post', '/dashboard/whatsapp/test-message', { kind: 'store' })}
                                />
                                <PreviewColumn
                                    title="Confirmação, para o cliente"
                                    off={!notifyCustomer}
                                    text={previews.customer}
                                    storeName={storeName}
                                    canTest={canTest}
                                    testing={busy === 'test:customer'}
                                    onTest={() => act('test:customer', 'post', '/dashboard/whatsapp/test-message', { kind: 'customer' })}
                                />
                            </div>
                            <p className="mt-4 text-xs leading-relaxed text-muted-foreground">{testHint}</p>
                        </Section>

                        {automations && automations.items.length > 0 && (
                            <Section
                                title="Avisos das extensões"
                                description="Mensagens que as extensões instaladas mandam sozinhas pelo WhatsApp da loja. Ligue, desligue e escreva cada uma do seu jeito."
                                className="animate-fade-up"
                            >
                                <WhatsAppExtensionNotices
                                    notices={automations}
                                    storeName={storeName}
                                    whatsappEnabled={whatsappEnabled}
                                    canTest={canTest}
                                    testHint={`${testHint} Os avisos usam dados de exemplo.`}
                                    busy={busy}
                                    act={act}
                                />
                            </Section>
                        )}

                        {proWhatsapp && <LockedFeature module="whatsapp" slot="whatsapp.pro" title="WhatsApp automático" />}

                        {/* Últimos envios */}
                        <Section
                            title="Últimos envios"
                            description="As mensagens dos últimos pedidos e o que aconteceu com cada uma."
                            action={
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => router.reload({ only: ['history', 'stats'], preserveScroll: true })}
                                >
                                    <RefreshCw /> Atualizar
                                </Button>
                            }
                            className="animate-fade-up"
                        >
                            <StatsRow stats={stats} />
                            <HistoryList history={history} busy={busy} onResend={resend} />
                        </Section>

                        {webhookReachable && (
                            <WebhookSection
                                webhook={webhook}
                                webhookConfigured={webhookConfigured}
                                crmName={crmName}
                                busy={busy}
                                onTest={() => act('webhook:test', 'post', '/dashboard/whatsapp/webhook/test')}
                                onReconfigure={() => act('webhook:reconfigure', 'post', '/dashboard/whatsapp/webhook/reconfigure')}
                            />
                        )}
                    </>
                )}

                {showPro && (
                    <Section
                        title="Mais recursos de WhatsApp"
                        description="Para conversar com os clientes em cada etapa e vender mais pelo WhatsApp."
                        className="animate-fade-up"
                    >
                        <div className="space-y-3">
                            <LockedFeature
                                module="whatsapp"
                                title="Mensagens em cada etapa do pedido"
                                description="Avise o cliente sozinho quando o pedido for aceito, sair para entrega ou ficar pronto, com textos do seu jeito, Pix com botão de copiar e respostas automáticas."
                            />
                            <LockedFeature
                                module="campaigns"
                                title="Campanhas no WhatsApp"
                                description="Envie promoções para os seus clientes pelo WhatsApp, com público filtrado (quem sumiu, quem mais compra, aniversariantes)."
                            />
                            <LockedFeature
                                module="ai_agent"
                                title="Atendente com IA"
                                description="Um robô que responde os clientes no WhatsApp, tira dúvidas do cardápio e manda o link da loja."
                            />
                        </div>
                    </Section>
                )}
            </div>
        </OwnerLayout>
    );
}

/* ------------------------------------------------------------------ */
/* Ganchos                                                              */
/* ------------------------------------------------------------------ */

/**
 * Estado do aparelho que se atualiza sozinho enquanto espera a leitura do QR
 * (consulta /dashboard/whatsapp/status a cada 5 s). Quando conecta, recarrega
 * a tela inteira.
 */
function useLiveDevice(p: DeviceState): DeviceState {
    const [polled, setPolled] = useState<DeviceState | null>(null);

    // Props novas (depois de uma ação ou recarga) valem mais que a última consulta.
    useEffect(() => {
        setPolled(null);
    }, [p.hasDevice, p.deviceStatus, p.deviceProfile, p.qrCode, p.pairCode, p.provider]);

    const live: DeviceState = polled ?? {
        hasDevice: p.hasDevice,
        deviceStatus: p.deviceStatus,
        deviceProfile: p.deviceProfile,
        qrCode: p.qrCode,
        pairCode: p.pairCode,
        provider: p.provider,
    };
    const waiting = live.hasDevice && (live.deviceStatus === 'waiting_scan' || live.deviceStatus === 'disconnected');

    useEffect(() => {
        if (!waiting) return;
        let alive = true;
        let inFlight = false;
        const id = window.setInterval(async () => {
            if (inFlight || !visible()) return;
            inFlight = true;
            try {
                const next = await panelJson<DeviceState>('GET', '/dashboard/whatsapp/status');
                if (!alive) return;
                if (next.deviceStatus === 'connected' || !next.hasDevice) {
                    router.reload({ preserveScroll: true });
                    return;
                }
                setPolled(next);
            } catch {
                // Sem resposta agora: tenta de novo na próxima volta.
            } finally {
                inFlight = false;
            }
        }, 5000);
        return () => {
            alive = false;
            window.clearInterval(id);
        };
    }, [waiting]);

    return live;
}

/** Pede as props adiadas sempre que faltarem (inclusive depois de cada ação na tela). */
function useDeferredProps(keys: string[], missing: boolean) {
    const loading = useRef(false);
    const signature = keys.join(',');
    useEffect(() => {
        if (!missing || !signature || loading.current) return;
        loading.current = true;
        router.reload({
            only: signature.split(','),
            preserveScroll: true,
            onFinish: () => {
                loading.current = false;
            },
        });
    }, [missing, signature]);
}

/** setInterval que só roda com a aba visível; `ms` null = parado. */
function useInterval(ms: number | null, fn: () => void) {
    const ref = useRef(fn);
    ref.current = fn;
    useEffect(() => {
        if (ms === null) return;
        const id = window.setInterval(() => {
            if (visible()) ref.current();
        }, ms);
        return () => window.clearInterval(id);
    }, [ms]);
}

/* ------------------------------------------------------------------ */
/* Conta do Drope CRM                                                    */
/* ------------------------------------------------------------------ */

function AccountCard({ account, crmUrl, crmName, hasDevice }: { account: Account | null; crmUrl: string; crmName: string; hasDevice: boolean }) {
    const [editing, setEditing] = useState(false);
    const [removing, setRemoving] = useState(false);
    const docsUrl = `${crmUrl.replace(/\/+$/, '')}/client/api-docs`;

    function disconnect() {
        toast.confirm(
            hasDevice
                ? `Desconectar a conta do ${crmName}? O WhatsApp da loja também é desconectado e nenhuma mensagem é enviada até você conectar de novo.`
                : `Desconectar a conta do ${crmName} desta loja?`,
            () => {
                setRemoving(true);
                router.delete('/dashboard/whatsapp/account', { preserveScroll: true, onFinish: () => setRemoving(false) });
            },
        );
    }

    /* Sem conta: passo a passo para pegar o token. */
    if (!account) {
        return (
            <section className="rounded-3xl border border-border bg-card shadow-card animate-fade-up">
                <div className="p-5 sm:p-7">
                    <div className="flex items-start gap-4">
                        <span className={cn('flex size-14 shrink-0 items-center justify-center rounded-2xl', toneChip.brand)}>
                            <PlugZap className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <Badge variant="secondary">Passo 1</Badge>
                            <h2 className="mt-2 text-xl font-bold tracking-tight text-foreground sm:text-2xl">Conecte a conta do {crmName}</h2>
                            <p className="mt-1 max-w-xl text-sm leading-relaxed text-muted-foreground">
                                O WhatsApp da loja funciona pelo {crmName}. Conecte a sua conta com um token da API: leva 1 minuto.
                            </p>
                        </div>
                    </div>

                    <div className="mt-6 grid items-start gap-6 lg:grid-cols-2 lg:gap-10">
                        <ol className="space-y-3">
                            <Step n={1}>
                                Entre na sua conta do {crmName} (ou crie uma).{' '}
                                <a
                                    href={crmUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1 font-semibold text-brand-text underline-offset-2 hover:underline"
                                >
                                    Abrir o {crmName}
                                    <ExternalLink className="size-3.5" />
                                </a>
                            </Step>
                            <Step n={2}>
                                No menu, abra <strong>Chaves de API</strong> e crie uma chave nova.
                            </Step>
                            <Step n={3}>Copie o token e cole aqui.</Step>
                        </ol>

                        <TokenForm crmName={crmName} submitLabel="Conectar conta" />
                    </div>
                </div>
                <p className="border-t border-border px-5 py-3.5 text-xs leading-relaxed text-muted-foreground sm:px-7">
                    Ao conectar, esta loja passa a enviar ao {crmName} os dados necessários para as mensagens e os contatos.{' '}
                    <a
                        href={docsUrl}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="font-medium text-brand-text underline-offset-2 hover:underline"
                    >
                        Documentação da API
                    </a>
                </p>
            </section>
        );
    }

    /* Conta conectada (ou com o token recusado). */
    const invalid = account.invalid;
    return (
        <section className="rounded-2xl border border-border bg-card p-4 animate-fade-up sm:p-5">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-center">
                <div className="flex min-w-0 flex-1 items-center gap-3">
                    <span
                        className={cn('flex size-10 shrink-0 items-center justify-center rounded-xl', invalid ? toneChip.danger : toneChip.success)}
                    >
                        {invalid ? <TriangleAlert className="size-5" /> : <PlugZap className="size-5" />}
                    </span>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <p className="text-sm font-semibold text-foreground">Conta do {crmName}</p>
                            {invalid ? <Badge variant="danger">Token recusado</Badge> : <Badge variant="success">Conectada</Badge>}
                        </div>
                        <p className="mt-0.5 truncate text-xs text-muted-foreground sm:text-[0.8rem]">
                            {account.name ? <span className="font-medium text-foreground">{account.name}</span> : 'Conta conectada'}
                            {account.hint && (
                                <>
                                    {' · '}token <span className="font-mono">{account.hint}</span>
                                </>
                            )}
                            {account.checked_at && !invalid && <> · conferida {timeAgo(account.checked_at)}</>}
                        </p>
                    </div>
                </div>
                <div className="flex flex-wrap gap-2">
                    {!invalid && (
                        <Button type="button" variant="outline" size="sm" onClick={() => setEditing((v) => !v)} aria-expanded={editing}>
                            <KeyRound />
                            Trocar token
                        </Button>
                    )}
                    <Button type="button" variant="ghost" size="sm" onClick={disconnect} disabled={removing}>
                        {removing ? <Loader2 className="animate-spin" /> : <Unplug />}
                        Desconectar
                    </Button>
                </div>
            </div>

            {invalid && (
                <Callout tone="danger" icon={TriangleAlert} className="mt-4">
                    O {crmName} recusou o token desta conta (ele pode ter sido apagado ou trocado). Enquanto isso, nenhuma mensagem é enviada. Crie
                    uma chave nova em <strong>Chaves de API</strong> no {crmName} e cole abaixo.
                </Callout>
            )}

            {(invalid || editing) && (
                <div className="mt-4 border-t border-border pt-4 animate-fade-in">
                    <TokenForm
                        crmName={crmName}
                        submitLabel={invalid ? 'Salvar token novo' : 'Trocar token'}
                        previousCheck={account.checked_at}
                        onCancel={invalid ? undefined : () => setEditing(false)}
                        onSaved={() => setEditing(false)}
                    />
                </div>
            )}
        </section>
    );
}

function TokenForm({
    crmName,
    submitLabel,
    previousCheck,
    onCancel,
    onSaved,
}: {
    crmName: string;
    submitLabel: string;
    previousCheck?: string | null;
    onCancel?: () => void;
    onSaved?: () => void;
}) {
    const [token, setToken] = useState('');
    const [saving, setSaving] = useState(false);
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};

    function submit(e: FormEvent) {
        e.preventDefault();
        if (!token.trim() || saving) return;
        setSaving(true);
        router.post(
            '/dashboard/whatsapp/account',
            { token: token.trim() },
            {
                preserveScroll: true,
                onFinish: () => setSaving(false),
                onSuccess: (page) => {
                    // Só limpa o campo se o token foi aceito (a conta foi conferida agora).
                    const next = (page?.props as { account?: Account | null } | undefined)?.account;
                    if (next && !next.invalid && next.checked_at !== previousCheck) {
                        setToken('');
                        onSaved?.();
                    }
                },
            },
        );
    }

    return (
        <form onSubmit={submit} className="space-y-3">
            <Field
                label="Token da API"
                htmlFor="crm-api-token"
                error={errors.token}
                hint={`Fica guardado com criptografia neste site e só é usado para falar com o ${crmName}.`}
            >
                <Input
                    id="crm-api-token"
                    type="password"
                    value={token}
                    onChange={(e) => setToken(e.target.value)}
                    placeholder="Cole aqui o token"
                    autoComplete="off"
                    spellCheck={false}
                    className="font-mono"
                    aria-invalid={!!errors.token}
                />
            </Field>
            <div className="flex flex-col-reverse gap-2 sm:flex-row">
                {onCancel && (
                    <Button type="button" variant="ghost" onClick={onCancel}>
                        Cancelar
                    </Button>
                )}
                <Button type="submit" variant="brand" disabled={saving || !token.trim()} className="sm:flex-1">
                    {saving ? <Loader2 className="animate-spin" /> : <KeyRound />}
                    {saving ? 'Conferindo…' : submitLabel}
                </Button>
            </div>
        </form>
    );
}

/* ------------------------------------------------------------------ */
/* Partes                                                               */
/* ------------------------------------------------------------------ */

function StorePhoneNote({ storeWhatsapp }: { storeWhatsapp: StoreWhatsapp }) {
    const link = (
        <Link href="/dashboard/store#loja" className="font-semibold text-brand-text underline-offset-2 hover:underline">
            Dados da loja
        </Link>
    );
    if (storeWhatsapp.valid) {
        return (
            <p className="text-xs text-muted-foreground">
                Vai para <strong className="font-semibold text-foreground tabular">{storeWhatsapp.formatted}</strong>, o WhatsApp cadastrado em {link}
                .
            </p>
        );
    }
    return (
        <p className="flex items-start gap-1.5 rounded-lg bg-warning-soft px-2.5 py-2 text-xs text-warning-text">
            <TriangleAlert className="mt-px size-3.5 shrink-0" />
            <span>
                {storeWhatsapp.set ? (
                    <>O WhatsApp cadastrado em {link} está incompleto. Confira o número com DDD.</>
                ) : (
                    <>Cadastre o WhatsApp da loja em {link} para receber os pedidos.</>
                )}
            </span>
        </p>
    );
}

function BackfillPanel({
    backfill,
    customersCount,
    busy,
    onStart,
    onStop,
}: {
    backfill: Backfill | null;
    customersCount: number;
    busy: string | null;
    onStart: () => void;
    onStop: () => void;
}) {
    const running = !!backfill?.running;
    const pct = backfill && backfill.total > 0 ? Math.round((backfill.done / backfill.total) * 100) : 0;
    const finished = backfill && !running && backfill.finished_at;

    return (
        <div className="mt-4 rounded-2xl border border-border bg-subtle p-4">
            <p className="text-sm font-semibold text-foreground">Clientes antigos</p>
            {running && backfill ? (
                <div className="mt-2 space-y-2.5">
                    <p className="text-xs text-muted-foreground">
                        Enviando aos poucos (25 por minuto). Pode sair desta tela: o envio continua sozinho.
                    </p>
                    <Progress value={pct} aria-label="Andamento do envio dos clientes antigos" />
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="text-xs font-medium text-foreground tabular">
                            {number(backfill.done)} de {number(backfill.total)} clientes
                        </p>
                        <Button type="button" variant="ghost" size="xs" onClick={onStop} disabled={busy === 'backfill'}>
                            {busy === 'backfill' ? <Loader2 className="animate-spin" /> : <Square />}
                            Parar
                        </Button>
                    </div>
                </div>
            ) : (
                <div className="mt-1 space-y-3">
                    <p className="text-xs leading-relaxed text-muted-foreground">
                        {customersCount > 0
                            ? `Envie também ${customersCount === 1 ? 'o cliente que já comprou' : `os ${number(customersCount)} clientes que já compraram`} na loja. Quem já foi enviado nos últimos 30 dias fica de fora.`
                            : 'Quando a loja tiver clientes com telefone, você pode enviar todos de uma vez por aqui.'}
                    </p>
                    {finished && backfill && (
                        <p className={cn('rounded-lg px-2.5 py-2 text-xs', backfill.error ? toneChip.warning : toneChip.success)}>
                            {backfill.error
                                ? backfill.error
                                : `Pronto: ${number(backfill.sent)} ${backfill.sent === 1 ? 'cliente enviado' : 'clientes enviados'}${backfill.skipped ? `, ${number(backfill.skipped)} ${backfill.skipped === 1 ? 'já estava em dia' : 'já estavam em dia'}` : ''}${backfill.failed ? `, ${number(backfill.failed)} com erro` : ''}.`}
                            {backfill.finished_at && <span className="opacity-75"> ({timeAgo(backfill.finished_at)})</span>}
                        </p>
                    )}
                    {customersCount > 0 && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={onStart}
                            disabled={busy === 'backfill'}
                            className="w-full sm:w-auto"
                        >
                            {busy === 'backfill' ? <Loader2 className="animate-spin" /> : <Users />}
                            {finished ? 'Enviar de novo' : 'Enviar clientes antigos'}
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}

function PreviewColumn({
    title,
    off,
    text,
    storeName,
    canTest,
    testing,
    onTest,
}: {
    title: string;
    off: boolean;
    text: string | null;
    storeName: string;
    canTest: boolean;
    testing: boolean;
    onTest: () => void;
}) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <div className="flex items-center justify-between gap-2">
                <p className="text-sm font-semibold text-foreground">{title}</p>
                {off && <Badge variant="secondary">Desligada</Badge>}
            </div>
            {text ? (
                <ChatPreview text={text} storeName={storeName} className={cn('flex-1', off && 'opacity-60')} />
            ) : (
                <p className="flex-1 rounded-2xl border border-dashed border-border p-4 text-sm text-muted-foreground">
                    Esta mensagem está desligada.
                </p>
            )}
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={onTest}
                disabled={!canTest || testing || !text}
                className="w-full sm:w-auto sm:self-start"
            >
                {testing ? <Loader2 className="animate-spin" /> : <Send />}
                {testing ? 'Enviando…' : 'Enviar teste para a loja'}
            </Button>
        </div>
    );
}

function StatsRow({ stats }: { stats: Stats | undefined }) {
    if (!stats) {
        return (
            <div className="mb-4 grid gap-2 sm:grid-cols-3">
                {[0, 1, 2].map((i) => (
                    <Skeleton key={i} className="h-[3.75rem] rounded-xl" />
                ))}
            </div>
        );
    }
    return (
        <dl className="mb-4 grid gap-2 sm:grid-cols-3">
            <MiniStat label="Enviadas em 30 dias" value={number(stats.messages_sent)} tone={stats.messages_sent > 0 ? 'success' : 'neutral'} />
            <MiniStat label="Com problema em 30 dias" value={number(stats.messages_failed)} tone={stats.messages_failed > 0 ? 'danger' : 'neutral'} />
            <MiniStat
                label="Contatos salvos em 30 dias"
                value={number(stats.contacts_saved)}
                tone={stats.contacts_saved > 0 ? 'success' : 'neutral'}
            />
        </dl>
    );
}

function HistoryList({
    history,
    busy,
    onResend,
}: {
    history: HistoryItem[] | undefined;
    busy: string | null;
    onResend: (item: HistoryItem) => void;
}) {
    if (!history) {
        return (
            <div className="space-y-3">
                {[0, 1, 2].map((i) => (
                    <Skeleton key={i} className="h-12 rounded-xl" />
                ))}
            </div>
        );
    }
    if (history.length === 0) {
        return (
            <p className="rounded-xl border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground">
                Nenhuma mensagem ainda. As mensagens dos próximos pedidos aparecem aqui.
            </p>
        );
    }
    return (
        <ul className="divide-y divide-border">
            {history.map((item) => {
                const kind = KIND[item.kind] ?? KIND.test;
                const label = item.kind === 'automation' && item.label ? item.label : kind.label;
                const status = STATUS[item.status] ?? STATUS.pending;
                const Icon = kind.icon;
                const when = item.sent_at ?? item.created_at;
                return (
                    <li key={item.id} className="flex items-start gap-3 py-3 first:pt-0 last:pb-0">
                        <span className={cn('mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-lg', toneChip.neutral)}>
                            <Icon className="size-4" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <p className="text-sm font-medium text-foreground">{label}</p>
                                <Badge variant={status.variant}>{status.label}</Badge>
                            </div>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                {item.order_number ? `Pedido nº ${item.order_number} · ` : ''}
                                para <span className="font-mono">{item.recipient}</span>
                                {when && (
                                    <>
                                        {' · '}
                                        <time dateTime={when} title={formatDate(when)}>
                                            {timeAgo(when)}
                                        </time>
                                    </>
                                )}
                            </p>
                            {item.error && item.status !== 'sent' && (
                                <p
                                    className={cn(
                                        'mt-1 text-xs leading-relaxed',
                                        item.status === 'failed'
                                            ? 'text-danger-text'
                                            : item.status === 'unknown' || item.status === 'retrying'
                                              ? 'text-warning-text'
                                              : 'text-muted-foreground',
                                    )}
                                >
                                    {item.error}
                                </p>
                            )}
                        </div>
                        {item.can_resend && (
                            <Button
                                type="button"
                                variant="outline"
                                size="xs"
                                onClick={() => onResend(item)}
                                disabled={busy === `resend:${item.id}`}
                                className="shrink-0"
                            >
                                {busy === `resend:${item.id}` ? <Loader2 className="animate-spin" /> : <RotateCcw />}
                                Reenviar
                            </Button>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

function WebhookSection({
    webhook,
    webhookConfigured,
    crmName,
    busy,
    onTest,
    onReconfigure,
}: {
    webhook: WebhookHealth | null | undefined;
    webhookConfigured: boolean;
    crmName: string;
    busy: string | null;
    onTest: () => void;
    onReconfigure: () => void;
}) {
    if (webhook === null) return null;
    const ok = !!webhook && webhook.active && webhook.url_matches && webhookConfigured;

    return (
        <Section
            title={
                <span className="inline-flex items-center gap-1.5">
                    Aviso de conexão
                    <HelpTip>
                        É o canal pelo qual o {crmName} avisa esta loja, na hora, quando o WhatsApp conecta ou cai. Sem ele, o status só é conferido
                        quando você abre esta tela.
                    </HelpTip>
                </span>
            }
            description={`O ${crmName} avisa esta loja quando o WhatsApp conecta ou desconecta.`}
            action={
                webhook === undefined ? null : webhook.unavailable ? (
                    <Badge variant="secondary">Sem resposta</Badge>
                ) : ok ? (
                    <Badge variant="success">Funcionando</Badge>
                ) : (
                    <Badge variant="warning">Precisa de atenção</Badge>
                )
            }
            className="animate-fade-up"
        >
            {webhook === undefined ? (
                <div className="grid gap-2 sm:grid-cols-3">
                    {[0, 1, 2].map((i) => (
                        <Skeleton key={i} className="h-[3.75rem] rounded-xl" />
                    ))}
                </div>
            ) : webhook.unavailable ? (
                <p className="text-sm text-muted-foreground">Não foi possível consultar o {crmName} agora. Tente de novo em instantes.</p>
            ) : (
                <>
                    {!ok && (
                        <Callout tone="warning" icon={TriangleAlert} className="mb-4">
                            {!webhook.url && 'O aviso ainda não está cadastrado. '}
                            {webhook.url && !webhook.url_matches && 'O aviso aponta para outro endereço. '}
                            {webhook.url && !webhook.active && 'O aviso está desligado. '}
                            {!webhookConfigured && 'A chave de assinatura não está salva. '}
                            Toque em <strong>Reconfigurar</strong> para corrigir.
                        </Callout>
                    )}

                    <dl className="grid gap-2 sm:grid-cols-3">
                        <MiniStat
                            label="Último sucesso"
                            value={formatDate(webhook.last_success_at)}
                            tone={webhook.last_success_at ? 'success' : 'neutral'}
                        />
                        <MiniStat
                            label="Última falha"
                            value={formatDate(webhook.last_failure_at)}
                            tone={webhook.last_failure_at ? 'danger' : 'neutral'}
                        />
                        <MiniStat label="Último erro" value={webhook.last_error || '-'} title={webhook.last_error ?? ''} />
                    </dl>

                    {webhook.deliveries.length > 0 && (
                        <details className="group mt-4 rounded-xl border border-border">
                            <summary className="flex cursor-pointer list-none items-center justify-between gap-2 rounded-xl px-3.5 py-2.5 text-sm font-medium text-foreground outline-none hover:bg-muted/60 focus-visible:ring-3 focus-visible:ring-ring">
                                Últimas entregas ({webhook.deliveries.length})
                                <ChevronDown className="size-4 text-muted-foreground transition-transform group-open:rotate-180" />
                            </summary>
                            <ul className="divide-y divide-border border-t border-border text-xs">
                                {webhook.deliveries.map((d, i) => (
                                    <li key={i} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-3.5 py-2">
                                        <span className="font-mono text-foreground">{d.event}</span>
                                        <span className="flex items-center gap-2">
                                            <Badge variant={d.status === 'delivered' ? 'success' : d.status === 'failed' ? 'danger' : 'secondary'}>
                                                {d.status_label ?? d.status}
                                                {d.http_status ? ` (${d.http_status})` : ''}
                                            </Badge>
                                            <span className="text-muted-foreground tabular">{formatDate(d.at)}</span>
                                        </span>
                                        {d.error && <span className="w-full text-danger-text">{d.error}</span>}
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                </>
            )}

            <div className="mt-4 flex flex-wrap gap-2">
                <Button type="button" variant="outline" size="sm" onClick={onTest} disabled={busy === 'webhook:test'}>
                    {busy === 'webhook:test' ? <Loader2 className="animate-spin" /> : <Activity />}
                    Enviar teste
                </Button>
                <Button type="button" variant="outline" size="sm" onClick={onReconfigure} disabled={busy === 'webhook:reconfigure'}>
                    {busy === 'webhook:reconfigure' ? <Loader2 className="animate-spin" /> : <RefreshCw />}
                    Reconfigurar
                </Button>
            </div>
        </Section>
    );
}

/* ------------------------------------------------------------------ */
/* Peças pequenas                                                       */
/* ------------------------------------------------------------------ */

function Step({ n, children }: { n: number; children: ReactNode }) {
    return (
        <li className="flex items-start gap-3">
            <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-bold text-primary-foreground tabular">
                {n}
            </span>
            <p className="pt-0.5 text-sm leading-relaxed text-foreground">{children}</p>
        </li>
    );
}

function NextStep({ icon: Icon, title, text }: { icon: ElementType; title: string; text: string }) {
    return (
        <div className="flex items-start gap-4 rounded-2xl border border-dashed border-border bg-subtle/60 p-4 animate-fade-up sm:p-5">
            <span className={cn('flex size-10 shrink-0 items-center justify-center rounded-xl', toneChip.neutral)}>
                <Icon className="size-5" />
            </span>
            <div className="min-w-0">
                <p className="text-sm font-semibold text-foreground">{title}</p>
                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground sm:text-[0.8rem]">{text}</p>
            </div>
        </div>
    );
}

function Callout({ tone, icon: Icon, className, children }: { tone: Tone; icon: ElementType; className?: string; children: ReactNode }) {
    return (
        <div className={cn('flex items-start gap-2.5 rounded-xl px-3.5 py-3 text-sm leading-relaxed', toneChip[tone], className)}>
            <Icon className="mt-0.5 size-4 shrink-0" />
            <p>{children}</p>
        </div>
    );
}

function SettingRow({
    icon: Icon,
    tone,
    title,
    description,
    extra,
    children,
}: {
    icon: ElementType;
    tone: Tone;
    title: ReactNode;
    description: ReactNode;
    extra?: ReactNode;
    children?: ReactNode;
}) {
    return (
        <div className="flex items-start gap-3 py-4 first:pt-2 last:pb-0">
            <span className={cn('mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-xl transition-colors', toneChip[tone])}>
                <Icon className="size-4" />
            </span>
            <div className="min-w-0 flex-1">
                <p className="flex items-center gap-1.5 text-sm font-semibold text-foreground">{title}</p>
                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground sm:text-[0.8rem]">{description}</p>
                {extra && <div className="mt-2">{extra}</div>}
            </div>
            {children && <div className="shrink-0 pt-1">{children}</div>}
        </div>
    );
}

function MiniStat({ label, value, tone = 'neutral', title }: { label: string; value: string; tone?: Tone; title?: string }) {
    return (
        <div className="min-w-0 rounded-xl bg-subtle px-3 py-2.5" title={title}>
            <dt className="flex items-center gap-1.5 text-[11px] font-medium text-muted-foreground">
                <span
                    className={cn(
                        'size-1.5 rounded-full',
                        tone === 'success' ? 'bg-success' : tone === 'danger' ? 'bg-danger' : 'bg-muted-foreground/40',
                    )}
                />
                {label}
            </dt>
            <dd className="mt-0.5 truncate text-sm font-semibold text-foreground tabular">{value}</dd>
        </div>
    );
}
