/**
 * Edição de uma opção de adicional, nos grupos do produto e nos
 * compartilhados: nome, preço, situação, descrição e foto.
 *
 * Com foto nova, vai em FormData (POST); sem foto, em JSON (PATCH).
 */
import { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Check, ImagePlus, Loader2, Undo2, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { toast } from '@/components/ui/toast-notification';
import { MoneyInput, formatBrlInput, imageUrl, maxUploadMb, parseBrlToCents } from '@/pages/Owner/Product/form-kit';
import { cn } from '@/lib/utils';

export type OptionAvailability = 'available' | 'hidden' | 'unavailable';

export const AVAILABILITY_LABEL: Record<OptionAvailability, string> = {
    available: 'Disponível',
    hidden: 'Oculto',
    unavailable: 'Indisponível',
};

const AVAILABILITY_ORDER: OptionAvailability[] = ['available', 'hidden', 'unavailable'];

const ACCEPT = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];

export interface EditableOption {
    id: number;
    name: string;
    price: number;
    description?: string | null;
    availability: string;
    image?: string | null;
}

function asAvailability(value: string): OptionAvailability {
    return (AVAILABILITY_ORDER as string[]).includes(value) ? (value as OptionAvailability) : 'available';
}

/** Miniatura da opção (lista de opções). */
export function OptionThumb({ src, className }: { src: string | null | undefined; className?: string }) {
    const url = imageUrl(src);
    if (!url) return null;
    return <img src={url} alt="" loading="lazy" className={cn('size-9 shrink-0 rounded-lg object-cover ring-1 ring-border/60', className)} />;
}

export default function ExtraOptionEditor({ option, isFlavor = false, onDone }: { option: EditableOption; isFlavor?: boolean; onDone: () => void }) {
    const [name, setName] = useState(option.name);
    const [price, setPrice] = useState(option.price > 0 ? formatBrlInput(String(option.price)) : '');
    const [description, setDescription] = useState(option.description ?? '');
    const [availability, setAvailability] = useState<OptionAvailability>(asAvailability(option.availability));
    const [file, setFile] = useState<File | null>(null);
    const [removeImage, setRemoveImage] = useState(false);
    const [saving, setSaving] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);
    const maxMb = maxUploadMb();

    const objectUrl = useMemo(() => (file ? URL.createObjectURL(file) : null), [file]);
    useEffect(() => {
        return () => {
            if (objectUrl) URL.revokeObjectURL(objectUrl);
        };
    }, [objectUrl]);

    const saved = removeImage ? null : imageUrl(option.image);
    const preview = objectUrl ?? saved;

    const pick = (picked: File | undefined) => {
        if (!picked) return;
        if (!ACCEPT.includes(picked.type)) {
            toast.error('Formato não suportado. Use JPG, PNG, WebP, AVIF ou GIF.');
            return;
        }
        if (picked.size > maxMb * 1024 * 1024) {
            toast.error(`Foto muito grande (máximo ${maxMb} MB).`);
            return;
        }
        setFile(picked);
        setRemoveImage(false);
    };

    const clearPhoto = () => {
        if (file) {
            setFile(null);
            return;
        }
        setRemoveImage(true);
    };

    const save = () => {
        if (!name.trim()) {
            toast.error('Preencha o nome da opção.');
            return;
        }
        const fields = {
            name: name.trim(),
            price: parseBrlToCents(price),
            description: description.trim(),
            availability,
        };
        const options = {
            preserveScroll: true,
            onSuccess: () => onDone(),
            onError: (errors: Record<string, string>) => toast.error(Object.values(errors)[0] ?? 'Não foi possível salvar a opção.'),
            onFinish: () => setSaving(false),
        };
        setSaving(true);

        if (file) {
            const form = new FormData();
            Object.entries(fields).forEach(([key, value]) => form.append(key, String(value)));
            form.append('image', file);
            router.post(`/dashboard/extra-options/${option.id}`, form, options);
            return;
        }
        router.patch(`/dashboard/extra-options/${option.id}`, { ...fields, ...(removeImage ? { remove_image: true } : {}) }, options);
    };

    const onKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            save();
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            onDone();
        }
    };

    return (
        <div className="animate-fade-in space-y-2">
            <div className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_8rem_9.5rem]">
                <Input
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    onKeyDown={onKeyDown}
                    placeholder={isFlavor ? 'Nome do sabor' : 'Nome da opção'}
                    aria-label={isFlavor ? 'Nome do sabor' : 'Nome da opção'}
                    className="h-9"
                    maxLength={80}
                    autoFocus
                />
                <MoneyInput value={price} onChange={setPrice} onKeyDown={onKeyDown} aria-label="Preço da opção" className="[&_input]:h-9" />
                <Select
                    items={AVAILABILITY_ORDER.map((a) => ({ value: a, label: AVAILABILITY_LABEL[a] }))}
                    value={availability}
                    onValueChange={(v) => v && setAvailability(v as OptionAvailability)}
                >
                    <SelectTrigger className="h-9! w-full" aria-label="Situação da opção">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {AVAILABILITY_ORDER.map((a) => (
                            <SelectItem key={a} value={a}>
                                {AVAILABILITY_LABEL[a]}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>

            <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                <Input
                    value={description}
                    onChange={(e) => setDescription(e.target.value)}
                    onKeyDown={onKeyDown}
                    placeholder={isFlavor ? 'Descrição (opcional). Ex.: molho de tomate, muçarela e calabresa' : 'Descrição (opcional). Ex.: 100 g de cheddar cremoso'}
                    aria-label="Descrição da opção"
                    className="h-9 flex-1"
                    maxLength={200}
                />

                <div className="flex items-center gap-1.5">
                    <input
                        ref={inputRef}
                        type="file"
                        accept={ACCEPT.join(',')}
                        className="sr-only"
                        tabIndex={-1}
                        aria-hidden
                        onChange={(e) => {
                            pick(e.target.files?.[0]);
                            e.target.value = '';
                        }}
                    />
                    <button
                        type="button"
                        onClick={() => inputRef.current?.click()}
                        title={preview ? 'Trocar a foto' : `Adicionar foto (JPG, PNG ou WebP, até ${maxMb} MB)`}
                        aria-label={preview ? 'Trocar a foto da opção' : 'Adicionar foto à opção'}
                        className={cn(
                            'relative flex h-9 shrink-0 items-center gap-2 overflow-hidden rounded-lg border bg-card pr-3 text-xs font-medium text-foreground transition-colors outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring',
                            preview ? 'border-border pl-0.5' : 'border-dashed border-border pl-2.5',
                        )}
                    >
                        {preview ? (
                            <img src={preview} alt="" className="size-8 rounded-md object-cover" />
                        ) : (
                            <ImagePlus className="size-4 text-muted-foreground" />
                        )}
                        {preview ? 'Trocar foto' : 'Foto'}
                    </button>
                    {preview && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            className="size-9"
                            onClick={clearPhoto}
                            aria-label={file ? 'Desfazer a troca da foto' : 'Tirar a foto'}
                            title={file ? 'Desfazer a troca da foto' : 'Tirar a foto'}
                        >
                            {file ? <Undo2 /> : <X />}
                        </Button>
                    )}

                    <span className="flex-1 sm:hidden" />
                    <Button type="button" size="sm" className="h-9" onClick={save} disabled={saving}>
                        {saving ? <Loader2 className="animate-spin" /> : <Check />}
                        Salvar
                    </Button>
                    <Button type="button" variant="ghost" size="sm" className="h-9" onClick={onDone} disabled={saving}>
                        Cancelar
                    </Button>
                </div>
            </div>
        </div>
    );
}
