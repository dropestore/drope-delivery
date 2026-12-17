import { copyText } from '@/lib/clipboard';
import { useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { renderSVG } from 'uqr';
import {
    BadgeCheck,
    BellRing,
    CheckCheck,
    ChevronRight,
    Copy,
    EllipsisVertical,
    KeyRound,
    Loader2,
    QrCode,
    RefreshCw,
    Smartphone,
    Trash2,
    TriangleAlert,
    Unplug,
    Users,
    WifiOff,
} from 'lucide-react';
import { Field, toneChip } from '@/components/panel';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { toast } from '@/components/ui/toast-notification';
import { useCrmName } from '@/lib/brand';
import { cn } from '@/lib/utils';
import { QR_PAPER } from '@/components/owner/WhatsAppMessageParts';

export type DeviceStatus = 'not_connected' | 'waiting_scan' | 'connected' | 'disconnected' | 'missing' | 'error';

export interface DeviceProfile {
    profileName: string | null;
    profilePicUrl: string | null;
    owner: string | null;
}

export interface ProviderInfo {
    type: 'official' | 'own' | null;
    label: string;
    features: string[];
    origin: 'created' | 'linked' | null;
}

interface Props {
    crmConfigured: boolean;
    hasDevice: boolean;
    deviceStatus: DeviceStatus;
    deviceProfile: DeviceProfile | null;
    qrCode: string | null;
    pairCode: string | null;
    provider: ProviderInfo;
    /** Texto abaixo do título enquanto não há WhatsApp conectado (o PRO pode trocar). */
    intro?: ReactNode;
    /** Selos ao lado do título enquanto não há WhatsApp conectado (use <WhatsAppBenefit>). */
    benefits?: ReactNode;
    /** Conectado, mas com os envios automáticos desligados. */
    paused?: boolean;
}

export function formatPhone(digits: string | null | undefined): string {
    if (!digits) return '';
    return '+' + digits.replace(/(\d{2})(\d{2})(\d{4,5})(\d{4})/, '$1 ($2) $3-$4');
}

/** Cartão-herói da conexão: mostra o estado e o próximo passo (conectar, escanear, tudo certo ou corrigir). */
export default function WhatsAppConnection({ crmConfigured, hasDevice, deviceStatus, deviceProfile, qrCode, pairCode, provider, intro, benefits, paused = false }: Props) {
    const isOfficial = provider?.type === 'official';
    const crmName = useCrmName();
    const [loading, setLoading] = useState(false);
    const [pairPhone, setPairPhone] = useState('');
    const [connecting, setConnecting] = useState(false);
    const [showLink, setShowLink] = useState(false);
    const [linkToken, setLinkToken] = useState('');
    const [linking, setLinking] = useState(false);
    const [refreshing, setRefreshing] = useState(false);

    function handleCreate() {
        setLoading(true);
        router.post('/dashboard/whatsapp/create', { phone: pairPhone.trim() || null }, { onFinish: () => setLoading(false) });
    }

    function handleConnect(withPhone: boolean) {
        setConnecting(true);
        router.post(
            '/dashboard/whatsapp/connect',
            { phone: withPhone ? pairPhone.trim() || null : null },
            {
                preserveScroll: true,
                onFinish: () => setConnecting(false),
            },
        );
    }

    function handleLink() {
        if (!linkToken.trim()) return;
        setLinking(true);
        router.post(
            '/dashboard/whatsapp/link',
            { device_token: linkToken.trim() },
            {
                onFinish: () => setLinking(false),
                onSuccess: () => {
                    setShowLink(false);
                    setLinkToken('');
                },
            },
        );
    }

    function handleDisconnect() {
        toast.confirm('Deseja desconectar e remover o WhatsApp desta loja?', () => {
            setLoading(true);
            router.delete('/dashboard/whatsapp', { onFinish: () => setLoading(false) });
        });
    }

    function handleRefresh() {
        setRefreshing(true);
        router.post('/dashboard/whatsapp/refresh', {}, { preserveScroll: true, onFinish: () => setRefreshing(false) });
    }

    const refreshButton = (
        <Button type="button" variant="outline" onClick={handleRefresh} disabled={refreshing}>
            <RefreshCw className={cn(refreshing && 'animate-spin')} />
            Atualizar status
        </Button>
    );

    /* ── Sem dispositivo: escolher como conectar ─────────────────────── */
    if (deviceStatus === 'not_connected') {
        return (
            <Hero glow="brand">
                <div className="flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="flex items-start gap-4">
                        <span className="flex size-14 shrink-0 items-center justify-center rounded-2xl bg-muted text-muted-foreground">
                            <WifiOff className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <Badge variant="secondary">Desconectado</Badge>
                            <h2 className="mt-2 text-xl font-bold tracking-tight text-foreground sm:text-2xl">Conecte o WhatsApp da sua loja</h2>
                            <p className="mt-1 max-w-xl text-sm leading-relaxed text-muted-foreground">
                                {intro ?? 'Leva 1 minuto. Depois disso, a loja recebe cada pedido novo no WhatsApp e o cliente recebe a confirmação, sem você precisar digitar nada.'}
                            </p>
                        </div>
                    </div>
                    <ul className="flex flex-wrap gap-2 lg:max-w-sm lg:justify-end">
                        {benefits ?? (
                            <>
                                <WhatsAppBenefit icon={BellRing}>Avisa a loja de cada pedido</WhatsAppBenefit>
                                <WhatsAppBenefit icon={CheckCheck}>Confirma o pedido para o cliente</WhatsAppBenefit>
                                <WhatsAppBenefit icon={Users}>Salva os clientes no {crmName}</WhatsAppBenefit>
                            </>
                        )}
                    </ul>
                </div>

                <div className="mt-6 grid gap-4 lg:grid-cols-2">
                    {/* Opção 1: QR Code (recomendada) */}
                    <form
                        onSubmit={(e: FormEvent) => {
                            e.preventDefault();
                            handleCreate();
                        }}
                        className="flex flex-col gap-4 rounded-2xl border border-brand/35 bg-card p-5 shadow-card ring-4 ring-brand/8"
                    >
                        <div className="flex items-start gap-3">
                            <span className={cn('flex size-10 shrink-0 items-center justify-center rounded-xl', toneChip.brand)}>
                                <QrCode className="size-5" />
                            </span>
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="font-semibold text-foreground">Conectar com QR Code</p>
                                    <Badge variant="brand">Recomendado</Badge>
                                </div>
                                <p className="mt-1 text-xs leading-relaxed text-muted-foreground sm:text-[0.8rem]">
                                    Use o WhatsApp do celular da loja. Você escaneia um código com a câmera e pronto.
                                </p>
                            </div>
                        </div>
                        <Field
                            label="Número do WhatsApp"
                            htmlFor="wa-pair-phone"
                            optional
                            hint="Preencha só se quiser conectar digitando um código no celular, sem usar a câmera."
                        >
                            <Input
                                id="wa-pair-phone"
                                type="tel"
                                inputMode="tel"
                                autoComplete="tel"
                                value={pairPhone}
                                onChange={(e) => setPairPhone(e.target.value)}
                                placeholder="(82) 99999-0000"
                            />
                        </Field>
                        <Button type="submit" variant="brand" size="lg" disabled={loading || !crmConfigured} className="mt-auto w-full">
                            {loading ? <Loader2 className="animate-spin" /> : <QrCode />}
                            {loading ? 'Criando…' : 'Conectar WhatsApp'}
                        </Button>
                    </form>

                    {/* Opção 2: vincular pelo token (API Oficial ou dispositivo existente) */}
                    <div className="flex flex-col gap-4 rounded-2xl border border-border bg-subtle p-5">
                        <div className="flex items-start gap-3">
                            <span className={cn('flex size-10 shrink-0 items-center justify-center rounded-xl', toneChip.info)}>
                                <BadgeCheck className="size-5" />
                            </span>
                            <div className="min-w-0">
                                <p className="font-semibold text-foreground">API Oficial (Meta) ou número já cadastrado</p>
                                <p className="mt-1 text-xs leading-relaxed text-muted-foreground sm:text-[0.8rem]">
                                    Para a API Oficial, cadastre o número no painel do {crmName} e cole aqui o{' '}
                                    <strong className="text-foreground">token do dispositivo</strong>. O sistema descobre sozinho se é API Oficial ou não.
                                </p>
                            </div>
                        </div>

                        {showLink ? (
                            <form
                                onSubmit={(e: FormEvent) => {
                                    e.preventDefault();
                                    handleLink();
                                }}
                                className="space-y-3 animate-fade-in"
                            >
                                <Field label="Token do dispositivo" htmlFor="wa-device-token" hint={`No ${crmName}: Dispositivos → token do número.`}>
                                    <Input
                                        id="wa-device-token"
                                        type="text"
                                        value={linkToken}
                                        onChange={(e) => setLinkToken(e.target.value)}
                                        placeholder="Ex.: d478ea8a-a5e6-466b-84c1-54d8e3481aa5"
                                        autoComplete="off"
                                        spellCheck={false}
                                        className="font-mono"
                                        autoFocus
                                    />
                                </Field>
                                <div className="flex flex-col-reverse gap-2 sm:flex-row">
                                    <Button type="button" variant="ghost" onClick={() => setShowLink(false)}>
                                        Cancelar
                                    </Button>
                                    <Button type="submit" disabled={linking || !linkToken.trim()} className="sm:flex-1">
                                        {linking ? <Loader2 className="animate-spin" /> : <KeyRound />}
                                        {linking ? 'Vinculando…' : 'Vincular'}
                                    </Button>
                                </div>
                            </form>
                        ) : (
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                onClick={() => setShowLink(!showLink)}
                                disabled={!crmConfigured}
                                aria-expanded={showLink}
                                className="mt-auto w-full"
                            >
                                <KeyRound />
                                Vincular pelo token
                            </Button>
                        )}
                    </div>
                </div>
            </Hero>
        );
    }

    /* ── Aguardando leitura do QR / reconexão ────────────────────────── */
    if ((deviceStatus === 'waiting_scan' || deviceStatus === 'disconnected') && hasDevice) {
        return (
            <Hero glow="warning">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div className="flex items-start gap-4">
                        <span className={cn('flex size-14 shrink-0 items-center justify-center rounded-2xl', toneChip.warning)}>
                            <QrCode className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <Badge variant="warning">
                                <span className="live-dot" aria-hidden />
                                Aguardando conexão
                            </Badge>
                            <h2 className="mt-2 text-xl font-bold tracking-tight text-foreground sm:text-2xl">
                                {isOfficial ? 'O número da API Oficial está desconectado' : 'Falta pouco: conecte pelo celular'}
                            </h2>
                            <p className="mt-1 max-w-xl text-sm leading-relaxed text-muted-foreground">
                                {isOfficial
                                    ? `Verifique o número no painel do ${crmName}. Esta tela atualiza sozinha quando ele voltar.`
                                    : 'Siga os passos abaixo. Esta tela atualiza sozinha assim que o WhatsApp conectar.'}
                            </p>
                        </div>
                    </div>
                </div>

                {(!isOfficial || qrCode || pairCode) && (
                    <div className="mt-6 grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_auto] lg:gap-10">
                        {/* QR / código */}
                        <div className="order-first flex flex-col items-center gap-3 lg:order-last">
                            {qrCode ? (
                                <QrFrame src={qrCode} />
                            ) : pairCode ? (
                                <div className="w-full rounded-2xl border border-border bg-subtle px-4 py-6 text-center">
                                    <p className="mb-3 text-xs font-medium text-muted-foreground">Digite este código no celular</p>
                                    <PairCode code={pairCode} />
                                </div>
                            ) : isOfficial ? null : (
                                <div className="flex flex-col items-center gap-3">
                                    <Skeleton className="size-[15.5rem] rounded-3xl sm:size-[17.5rem]" />
                                    <p className="max-w-64 text-center text-xs text-muted-foreground">
                                        Gerando o QR Code… Se não aparecer em alguns segundos, toque em “Gerar novo QR Code”.
                                    </p>
                                </div>
                            )}
                            {qrCode && (
                                <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                    <span className="live-dot text-success" aria-hidden />O código vale por cerca de 40 segundos
                                </p>
                            )}
                        </div>

                        {/* Passo a passo */}
                        <div className="min-w-0 space-y-5">
                            <ol className="space-y-3">
                                <Step n={1}>
                                    Abra o <strong>WhatsApp</strong> no celular da loja.
                                </Step>
                                <Step n={2}>
                                    Toque em <EllipsisVertical className="inline size-4 align-text-bottom" aria-label="Mais opções" /> (Android) ou em{' '}
                                    <strong>Configurações</strong> (iPhone) e entre em <strong>Aparelhos conectados</strong>.
                                </Step>
                                <Step n={3}>
                                    Toque em <strong>Conectar um aparelho</strong>.
                                </Step>
                                <Step n={4}>
                                    {qrCode ? 'Aponte a câmera para o código ao lado.' : 'Escolha “Conectar com número de telefone” e digite o código.'}
                                </Step>
                            </ol>

                            <p className="flex flex-wrap items-center gap-1 text-xs text-muted-foreground">
                                <Crumb>WhatsApp</Crumb>
                                <ChevronRight className="size-3.5" />
                                <Crumb>Aparelhos conectados</Crumb>
                                <ChevronRight className="size-3.5" />
                                <Crumb>Conectar</Crumb>
                            </p>

                            {qrCode && pairCode && (
                                <div className="rounded-2xl border border-border bg-subtle p-4">
                                    <p className="text-sm font-medium text-foreground">Prefere digitar? Use este código:</p>
                                    <div className="mt-3">
                                        <PairCode code={pairCode} />
                                    </div>
                                    <p className="mt-3 text-xs text-muted-foreground">
                                        WhatsApp → Aparelhos conectados → Conectar um aparelho → Conectar com número de telefone.
                                    </p>
                                </div>
                            )}

                            {!isOfficial && (
                                <form
                                    onSubmit={(e: FormEvent) => {
                                        e.preventDefault();
                                        if (pairPhone.trim()) handleConnect(true);
                                    }}
                                    className="rounded-2xl border border-dashed border-border p-4"
                                >
                                    <label htmlFor="wa-pair-phone-2" className="flex items-center gap-2 text-sm font-medium text-foreground">
                                        <Smartphone className="size-4 text-muted-foreground" />
                                        Sem câmera por perto? Conecte por código
                                    </label>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        Informe o número do WhatsApp da loja e digite no celular o código que vai aparecer aqui.
                                    </p>
                                    <div className="mt-3 flex flex-col gap-2 sm:flex-row">
                                        <Input
                                            id="wa-pair-phone-2"
                                            type="tel"
                                            inputMode="tel"
                                            autoComplete="tel"
                                            value={pairPhone}
                                            onChange={(e) => setPairPhone(e.target.value)}
                                            placeholder="(82) 99999-0000"
                                            className="sm:flex-1"
                                        />
                                        <Button type="submit" disabled={connecting || !pairPhone.trim()}>
                                            {connecting ? <Loader2 className="animate-spin" /> : <Smartphone />}
                                            Gerar código
                                        </Button>
                                    </div>
                                </form>
                            )}
                        </div>
                    </div>
                )}

                <HeroActions>
                    {!isOfficial && (
                        <Button type="button" variant="outline" onClick={() => handleConnect(false)} disabled={connecting}>
                            {connecting ? <Loader2 className="animate-spin" /> : <QrCode />}
                            Gerar novo QR Code
                        </Button>
                    )}
                    {refreshButton}
                    <Button type="button" variant="destructive" onClick={handleDisconnect} disabled={loading} className="sm:ml-auto">
                        {loading ? <Loader2 className="animate-spin" /> : <Trash2 />}
                        Remover dispositivo
                    </Button>
                </HeroActions>
            </Hero>
        );
    }

    /* ── Conectado ───────────────────────────────────────────────────── */
    if (deviceStatus === 'connected') {
        return (
            <Hero glow="success">
                <div className="flex flex-col gap-5 md:flex-row md:items-center">
                    <div className="relative w-fit shrink-0">
                        <Avatar
                            name={deviceProfile?.profileName || 'WhatsApp'}
                            src={deviceProfile?.profilePicUrl}
                            size="lg"
                            className="size-16 rounded-2xl text-xl"
                        />
                        <span className="absolute -right-1 -bottom-1 flex size-5 items-center justify-center rounded-full bg-card">
                            <span className="live-dot text-success" aria-hidden />
                        </span>
                    </div>
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge variant="success">Conectado</Badge>
                            {provider?.type && (
                                <Badge variant={isOfficial ? 'info' : 'secondary'}>
                                    {isOfficial ? <BadgeCheck /> : <QrCode />}
                                    {provider.label}
                                </Badge>
                            )}
                        </div>
                        <h2 className="mt-2 truncate text-xl font-bold tracking-tight text-foreground sm:text-2xl">
                            {deviceProfile?.profileName || 'WhatsApp da loja'}
                        </h2>
                        {deviceProfile?.owner && <p className="text-sm font-medium text-muted-foreground tabular">{formatPhone(deviceProfile.owner)}</p>}
                        <p className="mt-1.5 max-w-xl text-sm leading-relaxed text-muted-foreground">
                            {paused
                                ? 'Conectado, mas os envios automáticos estão desligados. Nenhuma mensagem sai por este número até você ligar de novo.'
                                : 'Tudo certo! Os avisos de pedidos estão sendo enviados automaticamente por este número.'}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2 md:flex-col md:items-stretch">
                        {refreshButton}
                        <Button type="button" variant="destructive" onClick={handleDisconnect} disabled={loading}>
                            {loading ? <Loader2 className="animate-spin" /> : <Unplug />}
                            {provider?.origin === 'linked' ? 'Desvincular' : 'Desconectar'}
                        </Button>
                    </div>
                </div>
            </Hero>
        );
    }

    /* ── Dispositivo sumiu do CRM ou CRM fora do ar ──────────────────── */
    if ((deviceStatus === 'missing' || deviceStatus === 'error') && hasDevice) {
        const missing = deviceStatus === 'missing';
        return (
            <Hero glow={missing ? 'danger' : 'warning'}>
                <div className="flex items-start gap-4">
                    <span className={cn('flex size-14 shrink-0 items-center justify-center rounded-2xl', missing ? toneChip.danger : toneChip.warning)}>
                        <TriangleAlert className="size-6" />
                    </span>
                    <div className="min-w-0">
                        <Badge variant={missing ? 'danger' : 'warning'}>{missing ? 'Dispositivo não encontrado' : 'Sem resposta'}</Badge>
                        <h2 className="mt-2 text-xl font-bold tracking-tight text-foreground sm:text-2xl">
                            {missing ? 'Este WhatsApp precisa ser conectado de novo' : 'Não conseguimos verificar o WhatsApp agora'}
                        </h2>
                        <p className="mt-1 max-w-xl text-sm leading-relaxed text-muted-foreground">
                            {missing
                                ? `Este dispositivo não existe mais no ${crmName}. Remova-o e conecte de novo.`
                                : `Não foi possível consultar o ${crmName} agora. Tente atualizar em instantes.`}
                        </p>
                    </div>
                </div>
                <HeroActions>
                    {refreshButton}
                    <Button type="button" variant="destructive" onClick={handleDisconnect} disabled={loading}>
                        {loading ? <Loader2 className="animate-spin" /> : <Trash2 />}
                        Remover desta loja
                    </Button>
                </HeroActions>
            </Hero>
        );
    }

    return null;
}

/* ------------------------------------------------------------------ */

const GLOW: Record<'brand' | 'success' | 'warning' | 'danger', string> = {
    brand: 'bg-brand/15',
    success: 'bg-success/15',
    warning: 'bg-warning/15',
    danger: 'bg-danger/12',
};

// `glow` mantido na assinatura por compatibilidade; o visual plano não desenha brilho.
function Hero({ children }: { glow: keyof typeof GLOW; children: ReactNode }) {
    return (
        <section className="relative overflow-hidden rounded-3xl border border-border bg-card shadow-card animate-fade-up">
            <div className="relative p-5 sm:p-7">{children}</div>
        </section>
    );
}

function HeroActions({ children }: { children: ReactNode }) {
    return <div className="mt-6 flex flex-col gap-2 border-t border-border pt-5 sm:flex-row sm:flex-wrap">{children}</div>;
}

/** Selo de benefício do cartão "Conecte o WhatsApp" (o PRO usa para trocar a lista). */
export function WhatsAppBenefit({ icon: Icon, children }: { icon: typeof BellRing; children: ReactNode }) {
    return (
        <li className="inline-flex items-center gap-1.5 rounded-full border border-border bg-card px-3 py-1.5 text-xs font-medium text-foreground shadow-card">
            <Icon className="size-3.5 text-brand" />
            {children}
        </li>
    );
}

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

function Crumb({ children }: { children: ReactNode }) {
    return <span className="rounded-full bg-muted px-2.5 py-1 font-medium text-foreground">{children}</span>;
}

/**
 * O CRM manda o QR como imagem (data:image/… ou https://) ou, em alguns
 * provedores, como o texto cru do código: aí desenhamos aqui mesmo.
 */
function qrImageSrc(value: string): string | null {
    if (/^(data:image\/|https:\/\/)/i.test(value)) return value;
    try {
        const svg = renderSVG(value, { border: 1, ecc: 'L' });
        return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    } catch {
        return null;
    }
}

function QrFrame({ src: value }: { src: string }) {
    const src = useMemo(() => qrImageSrc(value), [value]);
    const corner = 'pointer-events-none absolute size-9 border-brand';
    if (!src) {
        return (
            <p className="max-w-64 rounded-2xl bg-subtle px-4 py-6 text-center text-xs text-muted-foreground">
                Não foi possível mostrar o QR Code. Toque em “Gerar novo QR Code”.
            </p>
        );
    }
    return (
        <div className="relative p-2.5">
            <span aria-hidden className={cn(corner, 'top-0 left-0 rounded-tl-[1.6rem] border-t-[3px] border-l-[3px]')} />
            <span aria-hidden className={cn(corner, 'top-0 right-0 rounded-tr-[1.6rem] border-t-[3px] border-r-[3px]')} />
            <span aria-hidden className={cn(corner, 'bottom-0 left-0 rounded-bl-[1.6rem] border-b-[3px] border-l-[3px]')} />
            <span aria-hidden className={cn(corner, 'right-0 bottom-0 rounded-br-[1.6rem] border-r-[3px] border-b-[3px]')} />
            <div className="rounded-3xl p-3 shadow-elevated ring-1 ring-border animate-scale-in" style={{ background: QR_PAPER }}>
                <img src={src} alt="QR Code para conectar o WhatsApp da loja" className="size-56 sm:size-64" />
            </div>
        </div>
    );
}

function PairCode({ code }: { code: string }) {
    function copy() {
        copyText(code).then(
            () => toast.success('Código copiado.'),
            () => toast.error('Não foi possível copiar. Selecione o código e copie manualmente.'),
        );
    }
    return (
        <div className="flex flex-col items-center gap-3">
            <div className="flex flex-wrap items-center justify-center gap-1 sm:gap-1.5" aria-label={`Código de pareamento: ${code}`}>
                {code.split('').map((ch, i) =>
                    ch === '-' ? (
                        <span key={i} aria-hidden className="px-0.5 text-xl font-bold text-muted-foreground">
                            -
                        </span>
                    ) : (
                        <span
                            key={i}
                            aria-hidden
                            className="flex h-11 w-7 items-center justify-center rounded-lg border border-border bg-card font-mono text-xl font-bold text-foreground shadow-card sm:h-12 sm:w-9 sm:text-2xl"
                        >
                            {ch}
                        </span>
                    ),
                )}
            </div>
            <Button type="button" variant="ghost" size="sm" onClick={copy}>
                <Copy /> Copiar código
            </Button>
        </div>
    );
}
