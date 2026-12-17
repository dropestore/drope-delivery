/**
 * Avisos das extensões (versão grátis): cashback ganho, selo do cartão
 * fidelidade, prêmio da roleta... Cada extensão registra o seu aviso no
 * servidor (filtro drope_delivery_whatsapp_automations) e aqui a loja liga,
 * desliga, muda o texto, o atraso e manda um teste.
 *
 * Com o WhatsApp automático do PRO ligado, o PRO cuida destes avisos e esta
 * parte não aparece (a prop chega null).
 */
import { useEffect, useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { ChevronDown, Clock, Loader2, RotateCcw, Save, Send, Shuffle, Store, TriangleAlert, UserRound } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { toast } from '@/components/ui/toast-notification';
import { plural } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    ButtonRowEditor,
    ButtonsBlock,
    ChatPreview,
    SpintaxHint,
    VariableChips,
    inferButtonType,
    type VariableChip,
    type WaButtonType,
} from '@/components/owner/WhatsAppMessageParts';

/* ------------------------------------------------------------------ */
/* Tipos (iguais a Crm\Automations::panel)                              */
/* ------------------------------------------------------------------ */

export interface ExtensionNotice {
    key: string;
    label: string;
    description: string;
    enabled: boolean;
    /** Texto em uso (o da loja ou o padrão da extensão). */
    template: string;
    default_template: string;
    /** A loja escreveu o próprio texto. */
    customized: boolean;
    /** Minutos de espera antes de mandar (null = sai na hora, sem escolha). */
    delay: { value: number; min: number; max: number } | null;
    recipient: 'customer' | 'store';
    /** Quem pediu SAIR não recebe. */
    marketing: boolean;
    variables: { key: string; label: string; sample: string }[];
}

export interface ExtensionNotices {
    items: ExtensionNotice[];
    /** Valores do pedido de exemplo ({customer_first_name} => Maria...). */
    samples: Record<string, string>;
}

type Act = (key: string, method: 'post' | 'patch', url: string, data?: Record<string, unknown>) => void;

const ENDPOINT = '/dashboard/whatsapp/extension-notices';
const TEMPLATE_MAX = 1000;

/** Variáveis do pedido que fazem sentido nos avisos (as da extensão vêm à parte). */
const ORDER_GROUPS: { label: string; vars: VariableChip[] }[] = [
    {
        label: 'Cliente',
        vars: [
            { key: '{customer_first_name}', label: 'Primeiro nome', tone: 'success' },
            { key: '{customer_name}', label: 'Nome', tone: 'success' },
        ],
    },
    {
        label: 'Pedido',
        vars: [
            { key: '{order_number}', label: 'Nº do pedido', tone: 'info' },
            { key: '{total}', label: 'Total', tone: 'info' },
            { key: '{tracking_url}', label: 'Link do pedido', tone: 'info' },
        ],
    },
    {
        label: 'Loja',
        vars: [
            { key: '{store_name}', label: 'Nome da loja', tone: 'brand' },
            { key: '{store_url}', label: 'Link da loja', tone: 'brand' },
            { key: '{store_phone}', label: 'Telefone da loja', tone: 'brand' },
        ],
    },
];

/* ------------------------------------------------------------------ */
/* Texto: mesmo formato e mesmas regras do servidor (Crm\Templates)      */
/* ------------------------------------------------------------------ */

const BUTTONS_MARK = '---BUTTONS---';

/** Linha com um destes links some inteira quando o link vem vazio. */
const LINK_VARS = ['{tracking_url}', '{payment_url}', '{review_url}', '{store_url}', '{pix_code}'];

interface ButtonConfig {
    label: string;
    action: string;
}

function parseTemplate(full: string): { text: string; buttons: ButtonConfig[] } {
    const at = full.indexOf(BUTTONS_MARK);
    if (at < 0) return { text: full, buttons: [] };
    const buttons = full
        .slice(at + BUTTONS_MARK.length)
        .split('\n')
        .map((l) => l.trim())
        .filter(Boolean)
        .slice(0, 3)
        .map((l) => {
            const bar = l.indexOf('|');
            return bar < 0 ? { label: l, action: '' } : { label: l.slice(0, bar).trim(), action: l.slice(bar + 1).trim() };
        });
    return { text: full.slice(0, at).trim(), buttons };
}

function joinTemplate(text: string, buttons: ButtonConfig[]): string {
    return buttons.length > 0 ? `${text}\n${BUTTONS_MARK}\n${buttons.map((b) => `${b.label}|${b.action}`).join('\n')}` : text;
}

/** Escolha do spintax que muda com o botão "Outra variação" (o envio sorteia por pedido). */
function pick(seed: number, index: number, size: number): number {
    let h = Math.imul(2166136261 ^ seed, 16777619);
    h = Math.imul(h ^ (index + 1), 16777619);
    h ^= h >>> 13;
    return Math.abs(h) % size;
}

function resolve(template: string, vars: Record<string, string>, seed: number): string {
    const lines = template
        .replace(/\{(?:payment_icon|order_type_icon)\}[ \t]?/g, '')
        .split('\n')
        .filter((line) => {
            const links = LINK_VARS.filter((v) => line.includes(v));
            return links.length === 0 || links.some((v) => (vars[v] ?? '') !== '');
        });
    let out = lines.join('\n');
    for (const [key, value] of Object.entries(vars)) out = out.split(key).join(value);
    let i = 0;
    out = out.replace(/\{([^{}]*\|[^{}]*)\}/g, (_, options: string) => {
        const parts = options.split('|');
        return parts[pick(seed, i++, parts.length)];
    });
    return out
        .replace(/[ \t]+\n/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

/* ------------------------------------------------------------------ */
/* Seção                                                                */
/* ------------------------------------------------------------------ */

export default function WhatsAppExtensionNotices({
    notices,
    storeName,
    whatsappEnabled,
    canTest,
    testHint,
    busy,
    act,
}: {
    notices: ExtensionNotices;
    storeName: string;
    whatsappEnabled: boolean;
    canTest: boolean;
    /** Por que o teste está bloqueado (ou para onde vai). */
    testHint: string;
    busy: string | null;
    act: Act;
}) {
    const [open, setOpen] = useState<string | null>(null);

    return (
        <div className="space-y-3">
            {!whatsappEnabled && (
                <p className="flex items-start gap-2 rounded-xl bg-warning-soft px-3.5 py-2.5 text-xs leading-relaxed text-warning-text">
                    <TriangleAlert className="mt-px size-3.5 shrink-0" />
                    <span>
                        As mensagens automáticas estão desligadas em <strong>Envio de mensagens</strong>: nenhum aviso sai até você ligar de novo.
                    </span>
                </p>
            )}
            <div className="space-y-2.5">
                {notices.items.map((item) => (
                    <NoticeCard
                        key={item.key}
                        item={item}
                        samples={notices.samples}
                        storeName={storeName}
                        isOpen={open === item.key}
                        onToggleOpen={() => setOpen((v) => (v === item.key ? null : item.key))}
                        canTest={canTest}
                        busy={busy}
                        act={act}
                    />
                ))}
            </div>
            <p className="text-xs leading-relaxed text-muted-foreground">{testHint}</p>
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Cartão de um aviso                                                   */
/* ------------------------------------------------------------------ */

function NoticeCard({
    item,
    samples,
    storeName,
    isOpen,
    onToggleOpen,
    canTest,
    busy,
    act,
}: {
    item: ExtensionNotice;
    samples: Record<string, string>;
    storeName: string;
    isOpen: boolean;
    onToggleOpen: () => void;
    canTest: boolean;
    busy: string | null;
    act: Act;
}) {
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const prefix = `automations.${item.key}`;
    const serverError = errors[`${prefix}.template`] ?? errors[`${prefix}.delay_minutes`] ?? errors[`${prefix}.enabled`] ?? errors[prefix];

    // Rascunho: volta ao salvo quando o servidor manda um texto/atraso novo.
    const savedDelay = item.delay ? String(item.delay.value) : '';
    const [draft, setDraft] = useState(item.template);
    const [delay, setDelay] = useState(savedDelay);
    // Tipo escolhido para cada botão (vale mais que o deduzido pela ação enquanto ela está vazia).
    const [forcedTypes, setForcedTypes] = useState<Record<number, WaButtonType>>({});
    useEffect(() => {
        setDraft(item.template);
        setForcedTypes({});
    }, [item.template]);
    useEffect(() => setDelay(savedDelay), [savedDelay]);
    const [seed, setSeed] = useState(0);
    const textareaRef = useRef<HTMLTextAreaElement | null>(null);

    const { text, buttons } = parseTemplate(draft);
    const vars = useMemo(() => ({ ...samples, ...Object.fromEntries(item.variables.map((v) => [v.key, v.sample])) }), [samples, item.variables]);
    const preview = useMemo(() => resolve(text, vars, seed), [text, vars, seed]);
    const previewButtons = buttons
        .map((b) => ({ label: resolve(b.label, vars, seed), type: inferButtonType(b.action) }))
        .filter((b) => b.label !== '');
    const hasSpintax = /\{[^{}]*\|[^{}]*\}/.test(text);

    const delayNumber = Number(delay);
    const delayError =
        item.delay && (delay.trim() === '' || !Number.isInteger(delayNumber) || delayNumber < item.delay.min || delayNumber > item.delay.max)
            ? `Use de ${item.delay.min} a ${item.delay.max} minutos.`
            : null;
    const tooLong = draft.length > TEMPLATE_MAX;
    const empty = text.trim() === '';
    const textDirty = draft !== item.template;
    const delayDirty = !!item.delay && delay !== String(item.delay.value);
    const dirty = textDirty || delayDirty;
    const atDefault = draft.trim() === item.default_template.trim();

    const saving = busy === `auto-save:${item.key}`;
    const toggling = busy === `auto:${item.key}`;
    const testing = busy === `auto-test:${item.key}`;
    const bodyId = `notice-body-${item.key}`;
    const textareaId = `notice-text-${item.key}`;
    const delayId = `notice-delay-${item.key}`;
    const forStore = item.recipient === 'store';

    function setText(next: string) {
        setDraft(joinTemplate(next, buttons));
    }

    function setButtons(next: ButtonConfig[]) {
        setDraft(joinTemplate(text, next));
    }

    function insertVariable(variable: string) {
        const ta = textareaRef.current;
        const start = ta?.selectionStart ?? text.length;
        const end = ta?.selectionEnd ?? text.length;
        setText(text.slice(0, start) + variable + text.slice(end));
        window.setTimeout(() => {
            if (!ta) return;
            ta.focus();
            const pos = start + variable.length;
            ta.setSelectionRange(pos, pos);
        }, 10);
    }

    function updateButton(index: number, field: keyof ButtonConfig, value: string) {
        setButtons(buttons.map((b, i) => (i === index ? { ...b, [field]: value } : b)));
    }

    function removeButton(index: number) {
        setButtons(buttons.filter((_, i) => i !== index));
        // Os tipos escolhidos andam junto com os botões que ficaram.
        setForcedTypes((prev) => {
            const next: Record<number, WaButtonType> = {};
            for (const [k, t] of Object.entries(prev)) {
                const i = Number(k);
                if (i < index) next[i] = t;
                else if (i > index) next[i - 1] = t;
            }
            return next;
        });
    }

    function save() {
        if (!dirty || empty || tooLong || delayError) return;
        const change: Record<string, unknown> = {};
        if (textDirty) change.template = draft;
        if (delayDirty) change.delay_minutes = delayNumber;
        act(`auto-save:${item.key}`, 'patch', ENDPOINT, { automations: { [item.key]: change } });
    }

    function discard() {
        setDraft(item.template);
        setDelay(savedDelay);
        setForcedTypes({});
    }

    function restoreDefault() {
        if (!item.customized) {
            setDraft(item.default_template);
            setForcedTypes({});
            return;
        }
        toast.confirm('Voltar ao texto padrão deste aviso? O texto que você escreveu é apagado.', () => {
            setForcedTypes({});
            act(`auto-save:${item.key}`, 'patch', ENDPOINT, { automations: { [item.key]: { template: null } } });
        });
    }

    function sendTest() {
        // Com o texto ainda não salvo, o teste usa o que está na tela.
        act(`auto-test:${item.key}`, 'post', `${ENDPOINT}/test`, textDirty ? { key: item.key, template: draft } : { key: item.key });
    }

    return (
        <div
            className={cn(
                'rounded-2xl border transition-[background-color,box-shadow,border-color]',
                item.enabled ? 'border-border bg-card' : 'border-dashed border-border bg-subtle',
                isOpen && item.enabled && 'shadow-card',
            )}
        >
            {/* Cabeçalho: liga/desliga + abre/fecha */}
            <div className="flex items-center gap-3 px-3.5 py-3 sm:px-4">
                <Switch
                    size="sm"
                    checked={item.enabled}
                    onCheckedChange={(v) => act(`auto:${item.key}`, 'patch', ENDPOINT, { automations: { [item.key]: { enabled: v } } })}
                    disabled={toggling}
                    aria-label={item.enabled ? `Desligar aviso: ${item.label}` : `Ligar aviso: ${item.label}`}
                />
                <button
                    type="button"
                    onClick={onToggleOpen}
                    aria-expanded={isOpen}
                    aria-controls={bodyId}
                    className="-my-1 flex min-w-0 flex-1 items-center justify-between gap-3 rounded-lg py-1 text-left outline-none focus-visible:ring-3 focus-visible:ring-ring"
                >
                    <div className={cn('min-w-0', !item.enabled && 'opacity-60')}>
                        <p className="text-sm font-semibold text-foreground">{item.label}</p>
                        {item.description && <p className={cn('mt-0.5 text-xs text-muted-foreground', !isOpen && 'truncate')}>{item.description}</p>}
                    </div>
                    <div className="flex shrink-0 items-center gap-1.5">
                        {serverError && <Badge variant="danger">Confira</Badge>}
                        {dirty && !serverError && <Badge variant="warning">Não salvo</Badge>}
                        {!item.enabled && <Badge variant="secondary">Desligado</Badge>}
                        {item.enabled && item.customized && !dirty && (
                            <Badge variant="info" className="hidden sm:inline-flex">
                                Texto seu
                            </Badge>
                        )}
                        <ChevronDown className={cn('size-4 text-muted-foreground transition-transform duration-300', isOpen && 'rotate-180')} />
                    </div>
                </button>
            </div>

            {isOpen && (
                <div id={bodyId} className="grid gap-5 border-t border-border p-4 animate-fade-in sm:p-5 lg:grid-cols-[minmax(0,1fr)_300px]">
                    <div className="min-w-0 space-y-4">
                        <div className="flex flex-wrap gap-1.5">
                            <Badge variant={forStore ? 'brand' : 'success'}>
                                {forStore ? <Store /> : <UserRound />}
                                {forStore ? 'Vai para o WhatsApp da loja' : 'Vai para o cliente'}
                            </Badge>
                            {item.marketing && !forStore && <Badge variant="secondary">Quem pediu SAIR não recebe</Badge>}
                        </div>

                        <VariableChips
                            groups={[
                                ...(item.variables.length > 0
                                    ? [
                                          {
                                              label: 'Deste aviso',
                                              vars: item.variables.map((v) => ({ key: v.key, label: v.label, tone: 'violet' as const })),
                                          },
                                      ]
                                    : []),
                                ...ORDER_GROUPS,
                            ]}
                            onInsert={insertVariable}
                        />

                        <div className="space-y-2">
                            <div className="flex items-center justify-between gap-2">
                                <label htmlFor={textareaId} className="text-xs font-semibold text-foreground">
                                    Mensagem
                                </label>
                                {draft.length > TEMPLATE_MAX - 150 && (
                                    <span className={cn('text-xs tabular', tooLong ? 'font-semibold text-danger-text' : 'text-muted-foreground')}>
                                        {draft.length}/{TEMPLATE_MAX}
                                    </span>
                                )}
                            </div>
                            <Textarea
                                id={textareaId}
                                ref={textareaRef}
                                value={text}
                                onChange={(e) => setText(e.target.value)}
                                rows={4}
                                className="min-h-28 resize-y leading-relaxed"
                                placeholder="Digite a mensagem..."
                                aria-invalid={serverError || empty || tooLong ? true : undefined}
                            />
                            {(serverError || empty || tooLong) && (
                                <p className="text-xs font-medium text-danger-text">
                                    {empty
                                        ? 'Escreva a mensagem ou volte ao texto padrão.'
                                        : tooLong
                                          ? `Use no máximo ${TEMPLATE_MAX} caracteres (contando os botões).`
                                          : serverError}
                                </p>
                            )}
                            <SpintaxHint />
                        </div>

                        <ButtonsBlock
                            count={buttons.length}
                            onAdd={() => buttons.length < 3 && setButtons([...buttons, { label: 'Botão', action: '' }])}
                        >
                            {buttons.map((btn, idx) => {
                                const type = forcedTypes[idx] ?? inferButtonType(btn.action);
                                const value =
                                    type === 'call'
                                        ? btn.action.replace(/^call:/, '')
                                        : type === 'copy'
                                          ? btn.action.replace(/^copy:/, '')
                                          : btn.action;
                                return (
                                    <ButtonRowEditor
                                        key={idx}
                                        index={idx}
                                        label={btn.label}
                                        type={type}
                                        value={value}
                                        onLabelChange={(v) => updateButton(idx, 'label', v)}
                                        onTypeChange={(next) => {
                                            setForcedTypes((prev) => ({ ...prev, [idx]: next }));
                                            updateButton(
                                                idx,
                                                'action',
                                                next === 'url' ? 'https://' : next === 'call' ? 'call:+55' : next === 'copy' ? 'copy:' : '',
                                            );
                                        }}
                                        onValueChange={(v) =>
                                            updateButton(idx, 'action', (type === 'call' ? 'call:' : type === 'copy' ? 'copy:' : '') + v)
                                        }
                                        onRemove={() => removeButton(idx)}
                                    />
                                );
                            })}
                        </ButtonsBlock>

                        {item.delay && (
                            <div className="space-y-1.5">
                                <label htmlFor={delayId} className="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                                    <Clock className="size-3.5 text-muted-foreground" />
                                    Esperar antes de mandar
                                </label>
                                <div className="flex items-center gap-2">
                                    <Input
                                        id={delayId}
                                        type="number"
                                        inputMode="numeric"
                                        min={item.delay.min}
                                        max={item.delay.max}
                                        step={1}
                                        value={delay}
                                        onChange={(e) => setDelay(e.target.value)}
                                        className="h-9 w-24 tabular"
                                        aria-invalid={delayError ? true : undefined}
                                        aria-describedby={`${delayId}-hint`}
                                    />
                                    <span className="text-sm text-muted-foreground">minutos</span>
                                </div>
                                <p
                                    id={`${delayId}-hint`}
                                    className={cn('text-xs', delayError ? 'font-medium text-danger-text' : 'text-muted-foreground')}
                                >
                                    {delayError ??
                                        (item.delay.min === 0
                                            ? `0 = na hora. Até ${plural(item.delay.max, 'minuto', 'minutos')}.`
                                            : `De ${item.delay.min} a ${item.delay.max} minutos.`)}
                                </p>
                            </div>
                        )}

                        <div className="flex flex-col-reverse gap-2 border-t border-border pt-4 sm:flex-row sm:items-center">
                            {(item.customized || !atDefault) && (
                                <Button type="button" variant="ghost" size="sm" onClick={restoreDefault} disabled={saving}>
                                    <RotateCcw /> Voltar ao texto padrão
                                </Button>
                            )}
                            <div className="flex flex-col-reverse gap-2 sm:ml-auto sm:flex-row">
                                {dirty && (
                                    <Button type="button" variant="ghost" size="sm" onClick={discard} disabled={saving}>
                                        Descartar
                                    </Button>
                                )}
                                <Button
                                    type="button"
                                    variant="brand"
                                    size="sm"
                                    onClick={save}
                                    disabled={!dirty || saving || empty || tooLong || !!delayError}
                                >
                                    {saving ? <Loader2 className="animate-spin" /> : <Save />}
                                    {saving ? 'Salvando…' : 'Salvar aviso'}
                                </Button>
                            </div>
                        </div>
                    </div>

                    <div className="space-y-3 lg:sticky lg:top-20 lg:self-start">
                        <p className="text-xs font-semibold text-foreground">{forStore ? 'Como a loja vê' : 'Como o cliente vê'}</p>
                        <ChatPreview text={preview} buttons={previewButtons} storeName={storeName} className={cn(!item.enabled && 'opacity-60')} />
                        <div className="flex flex-wrap gap-2">
                            {hasSpintax && (
                                <Button type="button" variant="ghost" size="sm" onClick={() => setSeed((s) => s + 1)}>
                                    <Shuffle /> Outra variação
                                </Button>
                            )}
                            <Button type="button" variant="outline" size="sm" onClick={sendTest} disabled={!canTest || testing || empty || tooLong}>
                                {testing ? <Loader2 className="animate-spin" /> : <Send />}
                                {testing ? 'Enviando…' : 'Enviar teste para a loja'}
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
