import { Fragment, type CSSProperties, type ElementType, type ReactNode } from 'react';
import { CheckCheck, Copy, ExternalLink, MousePointerClick, Phone, Plus, Reply, Shuffle, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { toneChip, type Tone } from '@/components/panel';
import { cn } from '@/lib/utils';

/* ------------------------------------------------------------------ */
/* Cores do WhatsApp — usadas SÓ nas pré-visualizações de conversa.     */
/* Claro e escuro via light-dark(): o tema já define `color-scheme`.    */
/* ------------------------------------------------------------------ */

export const WA_THEME = {
    '--wa-wallpaper': 'light-dark(#efeae2, #0b141a)',
    '--wa-header': 'light-dark(#f0f2f5, #202c33)',
    '--wa-bubble-in': 'light-dark(#ffffff, #202c33)',
    '--wa-bubble-out': 'light-dark(#d9fdd3, #005c4b)',
    '--wa-text': 'light-dark(#111b21, #e9edef)',
    '--wa-meta': 'light-dark(#667781, #8696a0)',
    '--wa-link': 'light-dark(#027eb5, #53bdeb)',
} as CSSProperties;

/** Fundo do QR Code: precisa ser claro nos dois temas para a câmera do celular conseguir ler. */
export const QR_PAPER = '#ffffff';

/* ------------------------------------------------------------------ */
/* Botões das mensagens                                                 */
/* ------------------------------------------------------------------ */

export type WaButtonType = 'reply' | 'url' | 'call' | 'copy';

export const BUTTON_TYPES: Record<WaButtonType, { label: string; icon: ElementType; tone: Tone; desc: string; placeholder: string }> = {
    reply: { label: 'Resposta', icon: Reply, tone: 'info', desc: 'O cliente toca e o texto do botão é enviado como resposta.', placeholder: '' },
    url: { label: 'Link', icon: ExternalLink, tone: 'success', desc: 'Abre um link no navegador (aceita variáveis como {tracking_url}).', placeholder: 'https://sualoja.com ou {tracking_url}' },
    call: { label: 'Ligar', icon: Phone, tone: 'brand', desc: 'Faz uma ligação para o número informado.', placeholder: '+5582999999999' },
    copy: { label: 'Copiar', icon: Copy, tone: 'violet', desc: 'Copia o texto para o cliente colar onde quiser (ex.: código PIX).', placeholder: 'Texto para copiar (ex.: código PIX)' },
};

const TYPE_ITEMS = (Object.keys(BUTTON_TYPES) as WaButtonType[]).map((value) => ({ value, label: BUTTON_TYPES[value].label }));

export function inferButtonType(action: string): WaButtonType {
    if (action.startsWith('http') || /^\{[^}]+\}/.test(action)) return 'url';
    if (action.startsWith('call:')) return 'call';
    if (action.startsWith('copy:')) return 'copy';
    return 'reply';
}

export function ButtonRowEditor({
    index, label, type, value, disabled, onLabelChange, onTypeChange, onValueChange, onRemove,
}: {
    index: number;
    label: string;
    type: WaButtonType;
    /** Valor sem o prefixo (call:/copy:). */
    value: string;
    disabled?: boolean;
    onLabelChange: (v: string) => void;
    onTypeChange: (t: WaButtonType) => void;
    onValueChange: (v: string) => void;
    onRemove: () => void;
}) {
    const meta = BUTTON_TYPES[type];
    const Icon = meta.icon;
    return (
        <div className="space-y-2 rounded-xl border border-border bg-subtle p-2.5 animate-fade-in">
            <div className="flex items-center gap-2">
                <span className={cn('hidden size-9 shrink-0 items-center justify-center rounded-lg sm:flex', toneChip[meta.tone])}>
                    <Icon className="size-4" />
                </span>
                <Input
                    value={label}
                    onChange={(e) => onLabelChange(e.target.value)}
                    placeholder="Texto do botão"
                    aria-label={`Texto do botão ${index + 1}`}
                    className="h-9 min-w-0 flex-1"
                    disabled={disabled}
                />
                <Select items={TYPE_ITEMS} value={type} onValueChange={(v) => v && onTypeChange(v as WaButtonType)} disabled={disabled}>
                    <SelectTrigger size="sm" className="h-9 w-[6.5rem] shrink-0" aria-label={`Tipo do botão ${index + 1}`}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {TYPE_ITEMS.map((it) => (
                            <SelectItem key={it.value} value={it.value}>{it.label}</SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <Button type="button" variant="ghost" size="icon-sm" onClick={onRemove} disabled={disabled} aria-label={`Remover botão ${index + 1}`} className="shrink-0 hover:text-danger-text">
                    <Trash2 />
                </Button>
            </div>
            {type !== 'reply' && (
                <Input
                    value={value}
                    onChange={(e) => onValueChange(e.target.value)}
                    placeholder={meta.placeholder}
                    aria-label={`Destino do botão ${index + 1}`}
                    className="h-9 font-mono text-xs md:text-xs"
                    disabled={disabled}
                />
            )}
            <p className="px-0.5 text-xs text-muted-foreground">{meta.desc}</p>
        </div>
    );
}

/** Bloco "Botões (até 3)" com lista e botão de adicionar. */
export function ButtonsBlock({ count, disabled, onAdd, children }: { count: number; disabled?: boolean; onAdd: () => void; children: ReactNode }) {
    return (
        <div className="space-y-2">
            <div className="flex items-center justify-between gap-2">
                <p className="text-xs font-semibold text-foreground">
                    Botões <span className="font-normal text-muted-foreground">(opcional, até 3)</span>
                </p>
                {count < 3 && (
                    <Button type="button" variant="ghost" size="xs" onClick={onAdd} disabled={disabled}>
                        <Plus /> Adicionar botão
                    </Button>
                )}
            </div>
            {count === 0 ? (
                <p className="rounded-xl border border-dashed border-border px-3 py-2.5 text-xs text-muted-foreground">
                    Sem botões: a mensagem vai como texto simples.
                </p>
            ) : (
                <div className="space-y-2">{children}</div>
            )}
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Variáveis                                                            */
/* ------------------------------------------------------------------ */

export interface VariableChip {
    key: string;
    label: string;
    tone?: Tone;
}

export function VariableChips({
    groups, onInsert, disabled,
}: {
    groups: { label?: string; vars: VariableChip[] }[];
    onInsert: (key: string) => void;
    disabled?: boolean;
}) {
    return (
        <div className="space-y-2.5">
            <p className="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                <MousePointerClick className="size-3.5 text-muted-foreground" />
                Toque para colocar uma informação no texto
            </p>
            {groups.map((g, gi) => (
                <div key={g.label ?? gi} className="space-y-1.5">
                    {g.label && <p className="text-[11px] font-semibold tracking-wider text-muted-foreground/80 uppercase">{g.label}</p>}
                    <div className="flex flex-wrap gap-1.5">
                        {g.vars.map((v) => (
                            <button
                                key={v.key}
                                type="button"
                                onClick={() => onInsert(v.key)}
                                disabled={disabled}
                                title={`Insere ${v.key}`}
                                className={cn(
                                    'inline-flex h-7 items-center gap-1 rounded-full px-2.5 text-xs font-semibold transition-[transform,opacity] outline-none hover:opacity-80 focus-visible:ring-3 focus-visible:ring-ring active:scale-95 disabled:cursor-not-allowed disabled:opacity-50',
                                    toneChip[v.tone ?? 'neutral'],
                                )}
                            >
                                <Plus className="size-3" strokeWidth={2.5} />
                                {v.label}
                            </button>
                        ))}
                    </div>
                </div>
            ))}
        </div>
    );
}

export function SpintaxHint() {
    return (
        <p className="flex items-start gap-2 rounded-xl bg-violet-soft px-3 py-2 text-xs leading-relaxed text-violet-text">
            <Shuffle className="mt-0.5 size-3.5 shrink-0" />
            <span>
                <strong>Dica:</strong> escreva {'{Olá|Oi|E aí}'} e cada cliente recebe uma das opções. A mensagem fica mais natural e evita bloqueios.
            </span>
        </p>
    );
}

/* ------------------------------------------------------------------ */
/* Pré-visualização estilo WhatsApp                                     */
/* ------------------------------------------------------------------ */

/** Aplica *negrito*, _itálico_ e ~riscado~ como no WhatsApp (só elementos React, sem HTML). */
export function WaFormatted({ text }: { text: string }) {
    const parts = text.split(/(\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~)/g);
    return (
        <>
            {parts.map((p, i) => {
                if (p.length > 2 && p.startsWith('*') && p.endsWith('*')) return <strong key={i}>{p.slice(1, -1)}</strong>;
                if (p.length > 2 && p.startsWith('_') && p.endsWith('_')) return <em key={i}>{p.slice(1, -1)}</em>;
                if (p.length > 2 && p.startsWith('~') && p.endsWith('~')) return <s key={i}>{p.slice(1, -1)}</s>;
                return <Fragment key={i}>{p}</Fragment>;
            })}
        </>
    );
}

/** Como a mensagem aparece no celular do cliente. */
export function ChatPreview({
    text, buttons = [], className, storeName = 'Sua loja',
}: {
    text: string;
    buttons?: { label: string; type: WaButtonType }[];
    className?: string;
    storeName?: string;
}) {
    return (
        <div style={WA_THEME} className={cn('overflow-hidden rounded-2xl border border-border shadow-card', className)}>
            <div className="flex items-center gap-2.5 bg-(--wa-header) px-3 py-2">
                <span className="flex size-7 items-center justify-center rounded-full bg-success text-[11px] font-bold text-success-foreground">
                    {storeName.charAt(0).toUpperCase()}
                </span>
                <div className="min-w-0 leading-tight">
                    <p className="truncate text-xs font-semibold text-(--wa-text)">{storeName}</p>
                    <p className="text-[10px] text-(--wa-meta)">online</p>
                </div>
            </div>
            <div className="bg-(--wa-wallpaper) p-3 sm:p-4">
                <div className="max-w-[290px]">
                    <div className="rounded-xl rounded-tl-sm bg-(--wa-bubble-in) px-3 pt-2 pb-1.5 shadow-[0_1px_0.5px_rgb(0_0_0/0.13)]">
                        <p className="text-[0.84rem] leading-relaxed break-words whitespace-pre-wrap text-(--wa-text)">
                            {text.trim() ? <WaFormatted text={text} /> : <span className="text-(--wa-meta) italic">Mensagem vazia</span>}
                        </p>
                        <p className="mt-0.5 flex items-center justify-end gap-1 text-[10px] text-(--wa-meta)">
                            12:34 <CheckCheck className="size-3.5" />
                        </p>
                    </div>
                    {buttons.length > 0 && (
                        <div className="mt-1 space-y-1">
                            {buttons.map((b, i) => {
                                const Icon = BUTTON_TYPES[b.type].icon;
                                return (
                                    <div
                                        key={i}
                                        className="flex items-center justify-center gap-1.5 rounded-xl bg-(--wa-bubble-in) py-2 text-[0.84rem] font-medium text-(--wa-link) shadow-[0_1px_0.5px_rgb(0_0_0/0.13)]"
                                    >
                                        <Icon className="size-3.5" />
                                        {b.label || 'Botão'}
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
