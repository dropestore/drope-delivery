import { useDeferredValue, useRef, useState, type PointerEvent as ReactPointerEvent, type ReactNode } from 'react';
import {
    Check,
    ChevronLeft,
    Image as ImageIcon,
    ImagePlus,
    Loader2,
    Monitor,
    Move,
    Ruler,
    Shapes,
    Smartphone,
    SquareDashed,
    TriangleAlert,
    Upload,
} from 'lucide-react';
import { Section } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { toast } from '@/components/ui/toast-notification';
import { COVER_TEMPLATES, useCoverImage, type CoverTemplate, type ProfileCoverType } from '@/lib/profile-cover';
import { cn } from '@/lib/utils';
import { useSettings } from './context';
import type { ProfileCoverForm } from './types';
import { Callout, isHexColor } from './ui';

/** Maior lado da foto enviada: o servidor guarda no máximo isso. */
const MAX_PHOTO_SIDE = 1920;
/** Abaixo disso a foto perde nitidez nas telas grandes. */
const MIN_PHOTO_WIDTH = 1200;
/** Capa no computador (1440 × 288 na vitrine): a faixa mais recortada da foto. */
const DESKTOP_RATIO = 5;

const TYPE_OPTIONS: { value: ProfileCoverType; label: string; icon: typeof Shapes }[] = [
    { value: 'template', label: 'Modelos', icon: Shapes },
    { value: 'photo', label: 'Sua foto', icon: ImageIcon },
    { value: 'none', label: 'Sem capa', icon: SquareDashed },
];

function clampPosition(value: number): number {
    return Math.max(0, Math.min(100, Math.round(value)));
}

function positionLabel(value: number): string {
    if (value <= 33) return 'Parte de cima';
    if (value >= 67) return 'Parte de baixo';
    return 'Meio da foto';
}

/**
 * Reduz a foto no navegador antes do envio (no máximo 1920 px, JPEG): o envio fica rápido no
 * celular e o servidor recebe sempre uma imagem leve. Fundo branco onde a imagem for transparente.
 */
async function prepareCoverPhoto(file: File): Promise<File> {
    const url = URL.createObjectURL(file);
    try {
        const img = new Image();
        img.decoding = 'async';
        img.src = url;
        await img.decode();
        const width = img.naturalWidth;
        const height = img.naturalHeight;
        if (!width || !height) throw new Error('imagem vazia');

        const scale = Math.min(1, MAX_PHOTO_SIDE / Math.max(width, height));
        const light = file.size <= 3 * 1024 * 1024 && (file.type === 'image/jpeg' || file.type === 'image/webp');
        if (scale === 1 && light) return file;

        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        const ctx = canvas.getContext('2d');
        if (!ctx) return file;
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.88));
        if (!blob) return file;
        const base = file.name.replace(/\.[^.]+$/, '') || 'capa';
        return new File([blob], `${base}.jpg`, { type: 'image/jpeg', lastModified: Date.now() });
    } finally {
        URL.revokeObjectURL(url);
    }
}

// ─── Peças reaproveitadas (prévia do cartão "Sua loja online" também usa) ──────

/** A capa desenhada: modelo pronto (SVG com as cores da loja) ou foto. Nada quando não há capa. */
export function CoverArt({
    type,
    template,
    photo,
    position,
    primary,
    secondary,
    className,
}: {
    type: ProfileCoverType;
    template: string | null;
    photo: string | null;
    position: number;
    primary: string | null;
    secondary: string | null;
    className?: string;
}) {
    const art = useCoverImage(type === 'template' ? template : null, primary, secondary);

    if (art) {
        return (
            <div aria-hidden className={cn('relative overflow-hidden bg-white', className)}>
                <img src={art} alt="" draggable={false} className="absolute inset-0 size-full object-cover object-bottom" />
            </div>
        );
    }
    if (type === 'template' && template) {
        // Desenho ainda chegando: guarda o mesmo espaço, sem a tela pular.
        return <div aria-hidden className={cn('relative overflow-hidden bg-muted', className)} />;
    }
    if (type === 'photo' && photo) {
        return (
            <div aria-hidden className={cn('relative overflow-hidden bg-muted', className)}>
                <img
                    src={photo}
                    alt=""
                    draggable={false}
                    className="absolute inset-0 size-full object-cover"
                    style={{ objectPosition: `50% ${position}%` }}
                />
            </div>
        );
    }
    return null;
}

function StoreLogo({ src, name, color, className }: { src: string | null; name: string; color: string; className?: string }) {
    if (src) return <img src={src} alt="" draggable={false} className={cn('shrink-0 bg-white object-cover', className)} />;
    return (
        <span className={cn('flex shrink-0 items-center justify-center font-black text-white', className)} style={{ backgroundColor: color }}>
            {name.trim().charAt(0).toUpperCase() || 'L'}
        </span>
    );
}

// ─── Seção ─────────────────────────────────────────────────────────────────

export function ProfileCoverSection({
    logoPreview,
    photoPreview,
    photoPending,
    onPhoto,
}: {
    logoPreview: string | null;
    /** Foto salva ou a escolhida agora (ainda não salva). */
    photoPreview: string | null;
    photoPending: boolean;
    onPhoto: (file: File) => void;
}) {
    const { data, setField, errors, store } = useSettings();
    const cover = data.profile_cover;
    // As miniaturas redesenham com a cor: adiar deixa o seletor de cor fluido.
    const primary = useDeferredValue(isHexColor(data.primary_color) ? data.primary_color : null);
    const secondary = useDeferredValue(isHexColor(data.secondary_color) ? data.secondary_color : null);
    const accent = primary ?? '#FF7E01';
    const name = data.name.trim() || store.name || 'Sua loja';

    const fileRef = useRef<HTMLInputElement>(null);
    const [preparing, setPreparing] = useState(false);
    /** Enquadramento enquanto a foto é arrastada (vai para o formulário ao soltar). */
    const [livePosition, setLivePosition] = useState<number | null>(null);
    const position = livePosition ?? cover.position;

    const update = (patch: Partial<ProfileCoverForm>) => setField('profile_cover', { ...cover, ...patch });

    function chooseType(type: ProfileCoverType) {
        if (type === cover.type) return;
        update({ type, template: type === 'template' && !cover.template ? (COVER_TEMPLATES[0]?.key ?? '') : cover.template });
    }

    async function handleFile(file: File | undefined) {
        if (!file) return;
        if (!file.type.startsWith('image/')) {
            toast.error('Escolha uma imagem JPG, PNG ou WebP.');
            return;
        }
        setPreparing(true);
        try {
            const ready = await prepareCoverPhoto(file);
            onPhoto(ready);
            update({ type: 'photo', position: 50 });
        } catch {
            toast.error('Não foi possível abrir esta imagem. Use uma foto JPG, PNG ou WebP.');
        } finally {
            setPreparing(false);
        }
    }

    const openPicker = () => fileRef.current?.click();

    return (
        <Section
            title="Capa do perfil"
            description="A imagem no topo do perfil da loja, atrás da logo. Use um modelo pronto nas cores da sua marca ou uma foto da sua loja."
        >
            <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_16.5rem] lg:items-start">
                <div className="min-w-0 space-y-5">
                    <Tabs value={cover.type} onValueChange={(v) => chooseType(v as ProfileCoverType)} className="gap-0">
                        <TabsList className="w-full sm:w-fit" aria-label="Tipo de capa">
                            {TYPE_OPTIONS.map(({ value, label, icon: Icon }) => (
                                <TabsTrigger
                                    key={value}
                                    value={value}
                                    // No celular as três abas cabem na largura: menos respiro e, nas telas mais estreitas, sem ícone.
                                    className="flex-1 gap-1 group-data-[variant=pill]/tabs:px-2 max-[379px]:[&_svg]:hidden sm:flex-none sm:gap-1.5 sm:group-data-[variant=pill]/tabs:px-3"
                                >
                                    <Icon />
                                    {label}
                                </TabsTrigger>
                            ))}
                        </TabsList>
                    </Tabs>
                    {errors['profile_cover.type'] && <p className="text-xs font-medium text-danger-text">{errors['profile_cover.type']}</p>}

                    {cover.type === 'template' && (
                        <div className="space-y-3 animate-fade-in">
                            <div>
                                <p className="text-[0.8125rem] font-semibold text-foreground">Escolha o modelo do seu tipo de loja</p>
                                <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                                    O fundo usa a cor principal da sua marca e muda junto com ela.
                                </p>
                            </div>
                            <div role="radiogroup" aria-label="Modelos de capa" className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-2">
                                {COVER_TEMPLATES.map((t) => (
                                    <TemplateOption
                                        key={t.key}
                                        template={t}
                                        checked={cover.template === t.key}
                                        onSelect={() => update({ template: t.key })}
                                        primary={primary}
                                        secondary={secondary}
                                        logo={logoPreview}
                                        name={name}
                                        accent={accent}
                                    />
                                ))}
                            </div>
                            {errors['profile_cover.template'] && (
                                <p className="text-xs font-medium text-danger-text">{errors['profile_cover.template']}</p>
                            )}
                        </div>
                    )}

                    {cover.type === 'photo' && (
                        <div className="space-y-4 animate-fade-in">
                            {photoPreview ? (
                                <>
                                    <CoverPhotoEditor
                                        key={photoPreview}
                                        src={photoPreview}
                                        position={position}
                                        onLive={setLivePosition}
                                        onCommit={(p) => {
                                            setLivePosition(null);
                                            if (p !== cover.position) update({ position: p });
                                        }}
                                    />
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Button type="button" variant="outline" size="sm" onClick={openPicker} disabled={preparing}>
                                            {preparing ? <Loader2 className="animate-spin" /> : <Upload />}
                                            {preparing ? 'Preparando a foto…' : 'Trocar foto'}
                                        </Button>
                                        {photoPending && (
                                            <Badge variant="brand" className="animate-fade-in">
                                                Nova: salve para aplicar
                                            </Badge>
                                        )}
                                    </div>
                                </>
                            ) : (
                                <Dropzone busy={preparing} onPick={openPicker} onFile={handleFile} />
                            )}
                            {errors.profile_cover_photo && <p className="text-xs font-medium text-danger-text">{errors.profile_cover_photo}</p>}
                            <PhotoTips />
                            <input
                                ref={fileRef}
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                tabIndex={-1}
                                className="sr-only"
                                aria-label="Foto da capa"
                                onChange={(e) => {
                                    const input = e.currentTarget;
                                    void handleFile(input.files?.[0]);
                                    input.value = '';
                                }}
                            />
                        </div>
                    )}

                    {cover.type === 'none' && (
                        <div className="flex items-start gap-3 rounded-2xl bg-muted px-4 py-3.5 animate-fade-in">
                            <SquareDashed className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                            <p className="text-xs leading-relaxed text-muted-foreground">
                                Sem capa, o perfil começa direto pela logo e pelo nome da loja, sobre o fundo branco.
                            </p>
                        </div>
                    )}
                </div>

                <PhonePreview
                    className="order-first lg:sticky lg:top-24 lg:order-none"
                    type={cover.type}
                    template={cover.template || null}
                    photo={photoPreview}
                    position={position}
                    primary={primary}
                    secondary={secondary}
                    logo={logoPreview}
                    name={name}
                    accent={accent}
                />
            </div>
        </Section>
    );
}

// ─── Modelos ───────────────────────────────────────────────────────────────

function TemplateOption({
    template,
    checked,
    onSelect,
    primary,
    secondary,
    logo,
    name,
    accent,
}: {
    template: CoverTemplate;
    checked: boolean;
    onSelect: () => void;
    primary: string | null;
    secondary: string | null;
    logo: string | null;
    name: string;
    accent: string;
}) {
    const art = useCoverImage(template.key, primary, secondary);

    return (
        <label
            className={cn(
                'group relative flex cursor-pointer flex-col overflow-hidden rounded-2xl border bg-card transition-[border-color,box-shadow] duration-200 has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-brand/20',
                checked ? 'border-brand ring-1 ring-brand' : 'border-border hover:border-foreground/25',
            )}
        >
            <input type="radio" name="profile_cover_template" value={template.key} checked={checked} onChange={onSelect} className="sr-only" />
            <span aria-hidden className="relative block aspect-[39/16] overflow-hidden bg-muted">
                {art && <img src={art} alt="" draggable={false} loading="lazy" className="absolute inset-0 size-full object-cover object-bottom" />}
            </span>
            <span className="flex flex-col items-center px-2 pb-3 text-center">
                <StoreLogo
                    src={logo}
                    name={name}
                    color={accent}
                    className="relative -mt-[1.125rem] size-9 rounded-[0.65rem] text-sm ring-[3px] ring-card"
                />
                <span className="mt-1.5 text-[0.8125rem] leading-tight font-semibold text-foreground">{template.name}</span>
                {template.hint && <span className="mt-0.5 text-[11px] leading-snug text-muted-foreground">{template.hint}</span>}
            </span>
            {checked && (
                <span
                    aria-hidden
                    className="absolute top-2 right-2 flex size-6 items-center justify-center rounded-full bg-brand text-white ring-2 ring-white"
                >
                    <Check className="size-3.5 animate-pop" strokeWidth={3} />
                </span>
            )}
        </label>
    );
}

// ─── Foto ──────────────────────────────────────────────────────────────────

function Dropzone({ busy, onPick, onFile }: { busy: boolean; onPick: () => void; onFile: (file: File | undefined) => void }) {
    const [over, setOver] = useState(false);
    return (
        <button
            type="button"
            onClick={onPick}
            disabled={busy}
            onDragOver={(e) => {
                e.preventDefault();
                setOver(true);
            }}
            onDragLeave={() => setOver(false)}
            onDrop={(e) => {
                e.preventDefault();
                setOver(false);
                onFile(e.dataTransfer.files?.[0]);
            }}
            className={cn(
                'flex w-full flex-col items-center justify-center gap-2.5 rounded-2xl border-2 border-dashed px-6 py-8 text-center transition-colors outline-none focus-visible:ring-4 focus-visible:ring-brand/20 disabled:cursor-wait',
                over ? 'border-brand bg-brand-soft' : 'border-input bg-subtle hover:border-brand/50 hover:bg-brand-soft/40',
            )}
        >
            <span className="flex size-12 items-center justify-center rounded-2xl bg-brand text-white">
                {busy ? <Loader2 className="size-5 animate-spin" /> : <ImagePlus className="size-5" />}
            </span>
            <span className="text-sm font-semibold text-foreground">{busy ? 'Preparando a foto…' : 'Escolher a foto da capa'}</span>
            <span className="text-xs text-muted-foreground">
                <span className="sm:hidden">Toque para escolher uma foto do celular</span>
                <span className="hidden sm:inline">Clique para escolher ou arraste a imagem até aqui</span>
            </span>
        </button>
    );
}

/**
 * A foto no recorte do computador (a faixa mais estreita): arrastar para cima ou para baixo
 * escolhe a parte que aparece. O celular mostra quase a foto toda (prévia ao lado).
 */
function CoverPhotoEditor({
    src,
    position,
    onLive,
    onCommit,
}: {
    src: string;
    position: number;
    onLive: (value: number) => void;
    onCommit: (value: number) => void;
}) {
    const frameRef = useRef<HTMLDivElement>(null);
    const [natural, setNatural] = useState<{ w: number; h: number } | null>(null);
    const drag = useRef<{ startY: number; startPos: number; overflow: number; last: number } | null>(null);

    // Só dá para ajustar quando a foto é mais alta que a faixa.
    const canDrag = !!natural && natural.w / natural.h < DESKTOP_RATIO - 0.05;

    function onPointerDown(e: ReactPointerEvent<HTMLDivElement>) {
        const frame = frameRef.current;
        if (!canDrag || !natural || !frame || e.button !== 0) return;
        const rect = frame.getBoundingClientRect();
        const scale = Math.max(rect.width / natural.w, rect.height / natural.h);
        const overflow = natural.h * scale - rect.height;
        if (overflow < 1) return;
        e.currentTarget.setPointerCapture(e.pointerId);
        drag.current = { startY: e.clientY, startPos: position, overflow, last: position };
    }

    function onPointerMove(e: ReactPointerEvent<HTMLDivElement>) {
        const d = drag.current;
        if (!d) return;
        // Arrastar para baixo mostra mais da parte de cima.
        const next = clampPosition(d.startPos - ((e.clientY - d.startY) / d.overflow) * 100);
        if (next !== d.last) {
            d.last = next;
            onLive(next);
        }
    }

    function endDrag() {
        const d = drag.current;
        if (!d) return;
        drag.current = null;
        onCommit(d.last);
    }

    return (
        <div className="space-y-3">
            <div className="space-y-2">
                <div className="flex items-center justify-between gap-3 text-xs font-semibold text-muted-foreground">
                    <span className="inline-flex items-center gap-1.5">
                        <Monitor className="size-3.5" />
                        Como fica no computador
                    </span>
                    {canDrag && <span className="hidden sm:inline">Arraste a foto para ajustar</span>}
                </div>
                <div
                    ref={frameRef}
                    onPointerDown={onPointerDown}
                    onPointerMove={onPointerMove}
                    onPointerUp={endDrag}
                    onPointerCancel={endDrag}
                    className={cn(
                        'relative aspect-[5/1] overflow-hidden rounded-xl bg-muted select-none',
                        canDrag && 'cursor-grab touch-none active:cursor-grabbing',
                    )}
                >
                    <img
                        src={src}
                        alt=""
                        draggable={false}
                        onLoad={(e) => setNatural({ w: e.currentTarget.naturalWidth, h: e.currentTarget.naturalHeight })}
                        className="pointer-events-none absolute inset-0 size-full object-cover"
                        style={{ objectPosition: `50% ${position}%` }}
                    />
                    {canDrag && (
                        <span className="pointer-events-none absolute right-2 bottom-2 inline-flex items-center gap-1 rounded-full bg-black/60 px-2 py-0.5 text-[11px] font-semibold text-white">
                            <Move className="size-3" />
                            Arraste
                        </span>
                    )}
                </div>
            </div>

            {canDrag && (
                <label className="flex items-center gap-3">
                    <span className="shrink-0 text-xs font-semibold text-foreground">Enquadramento</span>
                    <input
                        type="range"
                        min={0}
                        max={100}
                        step={1}
                        value={position}
                        aria-valuetext={positionLabel(position)}
                        onChange={(e) => onCommit(Number(e.target.value))}
                        className="h-1.5 min-w-0 flex-1 cursor-pointer accent-brand"
                    />
                    <span className="w-24 shrink-0 text-right text-xs text-muted-foreground">{positionLabel(position)}</span>
                </label>
            )}

            {natural && natural.w < MIN_PHOTO_WIDTH && (
                <Callout tone="warning" icon={TriangleAlert} title="Foto pequena">
                    Ela tem {natural.w} px de largura e pode ficar sem nitidez em telas grandes. Se puder, envie uma com 1920 px.
                </Callout>
            )}
            {natural && natural.h > natural.w && (
                <Callout tone="info" title="Foto em pé">
                    Só uma faixa dela aparece na capa. Arraste para escolher a parte que aparece, ou envie uma foto deitada.
                </Callout>
            )}
        </div>
    );
}

function Tip({ children }: { children: ReactNode }) {
    return (
        <li className="flex gap-2.5">
            <Check className="mt-0.5 size-3.5 shrink-0 text-success" strokeWidth={3} />
            <span>{children}</span>
        </li>
    );
}

function PhotoTips() {
    return (
        <div className="overflow-hidden rounded-2xl border border-border">
            <div className="flex items-center gap-3 bg-info-soft px-4 py-3">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-card text-info-text">
                    <Ruler className="size-5" />
                </span>
                <div className="min-w-0">
                    <p className="text-[11px] font-semibold tracking-wide text-info-text uppercase">Tamanho ideal da foto</p>
                    <p className="text-lg leading-tight font-bold text-foreground tabular-nums">1920 × 800 px</p>
                </div>
                <span className="ml-auto hidden shrink-0 rounded-full bg-card px-2.5 py-1 text-[11px] font-semibold text-info-text sm:inline-flex">
                    Foto deitada
                </span>
            </div>
            <ul className="space-y-2.5 px-4 py-3.5 text-xs leading-relaxed text-muted-foreground [&_strong]:font-semibold [&_strong]:text-foreground">
                <Tip>
                    Use uma foto <strong>deitada</strong>, com pelo menos <strong>1200 px de largura</strong>, para não ficar borrada.
                </Tip>
                <Tip>
                    Deixe o mais importante <strong>no meio da foto</strong>: a logo da loja fica sobre a parte de baixo, no centro.
                </Tip>
                <Tip>Evite textos e preços na foto: o celular e o computador mostram recortes diferentes.</Tip>
                <Tip>Fotos claras da fachada, do salão ou dos pratos ficam ótimas.</Tip>
                <Tip>JPG, PNG ou WebP. Fotos grandes são reduzidas na hora do envio.</Tip>
            </ul>
        </div>
    );
}

// ─── Prévia no celular ─────────────────────────────────────────────────────

function PhonePreview({
    type,
    template,
    photo,
    position,
    primary,
    secondary,
    logo,
    name,
    accent,
    className,
}: {
    type: ProfileCoverType;
    template: string | null;
    photo: string | null;
    position: number;
    primary: string | null;
    secondary: string | null;
    logo: string | null;
    name: string;
    accent: string;
    className?: string;
}) {
    const hasCover = (type === 'template' && !!template) || (type === 'photo' && !!photo);

    return (
        <div className={cn('mx-auto w-full max-w-[17rem]', className)}>
            <p className="mb-2 flex items-center justify-center gap-1.5 text-xs font-semibold text-muted-foreground lg:justify-start">
                <Smartphone className="size-3.5" />
                Como o cliente vê no celular
            </p>
            <div className="overflow-hidden rounded-[1.6rem] border-[5px] border-foreground/90 bg-[#f3f4f6]">
                <div className="flex h-10 items-center gap-1.5 border-b border-black/5 bg-white px-2.5">
                    <ChevronLeft className="size-4 text-gray-500" strokeWidth={2.5} />
                    <span className="text-[13px] font-extrabold text-gray-900">Perfil da loja</span>
                </div>
                {hasCover && (
                    <CoverArt
                        className="aspect-[39/16]"
                        type={type}
                        template={template}
                        photo={photo}
                        position={position}
                        primary={primary}
                        secondary={secondary}
                    />
                )}
                <div className={cn('flex flex-col items-center bg-white px-4 pb-5 text-center', !hasCover && 'pt-5')}>
                    <StoreLogo
                        src={logo}
                        name={name}
                        color={accent}
                        className={cn('size-[4.5rem] rounded-xl text-3xl', hasCover && 'relative -mt-9 ring-4 ring-white')}
                    />
                    <p className="mt-3 w-full truncate text-lg leading-tight font-black text-gray-900">{name}</p>
                    <span className="mt-2 inline-flex items-center gap-1.5 rounded-full bg-green-50 px-2.5 py-0.5 text-[11px] font-bold text-green-700">
                        <span className="size-1.5 rounded-full bg-green-600" />
                        Aberta agora
                    </span>
                </div>
                <div className="mt-2 space-y-3 bg-white px-4 py-4" aria-hidden>
                    <span className="block h-1.5 w-12 rounded-full bg-gray-200" />
                    {[28, 20].map((w) => (
                        <span key={w} className="flex items-center gap-2.5">
                            <span className="size-6 shrink-0 rounded-lg opacity-20" style={{ backgroundColor: accent }} />
                            <span className="h-1.5 rounded-full bg-gray-200" style={{ width: `${w * 4}px` }} />
                        </span>
                    ))}
                </div>
            </div>
        </div>
    );
}
