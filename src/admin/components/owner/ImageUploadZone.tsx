import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { CircleAlert, ImagePlus, RefreshCw, Undo2, X } from 'lucide-react';
import { cn } from '@/lib/utils';

interface Props {
    value: File | null;
    preview: string | null;
    onChange: (file: File | null) => void;
    accept?: string;
    maxMb?: number;
}

function formatSize(bytes: number): string {
    if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1).replace('.', ',')} MB`;
}

/** Área de envio de foto: clique ou arraste. Mostra a prévia e valida tipo e tamanho. */
export default function ImageUploadZone({
    value,
    preview,
    onChange,
    accept = 'image/jpeg,image/png,image/webp',
    maxMb = 2,
}: Props) {
    const inputRef = useRef<HTMLInputElement>(null);
    const [isDragging, setIsDragging] = useState(false);
    const [error, setError] = useState<string | null>(null);

    // Cria a URL temporária só quando o arquivo muda e libera a memória depois.
    const objectUrl = useMemo(() => (value ? URL.createObjectURL(value) : null), [value]);
    useEffect(() => {
        return () => {
            if (objectUrl) URL.revokeObjectURL(objectUrl);
        };
    }, [objectUrl]);

    const displayPreview = objectUrl ?? preview;
    const hasImage = !!displayPreview;

    const validate = useCallback(
        (file: File): string | null => {
            if (file.size > maxMb * 1024 * 1024) {
                return `Arquivo muito grande (máximo ${maxMb} MB).`;
            }
            const acceptedTypes = accept.split(',').map((t) => t.trim());
            if (!acceptedTypes.includes(file.type)) {
                return 'Formato não suportado. Use JPG, PNG ou WebP.';
            }
            return null;
        },
        [accept, maxMb],
    );

    const handleFile = useCallback(
        (file: File) => {
            const err = validate(file);
            if (err) {
                setError(err);
                return;
            }
            setError(null);
            onChange(file);
        },
        [validate, onChange],
    );

    const handleInputChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) handleFile(file);
        // Permite escolher o mesmo arquivo de novo
        e.target.value = '';
    };

    const handleDrop = (e: React.DragEvent<HTMLDivElement>) => {
        e.preventDefault();
        setIsDragging(false);
        const file = e.dataTransfer.files[0];
        if (file) handleFile(file);
    };

    const handleDragOver = (e: React.DragEvent<HTMLDivElement>) => {
        e.preventDefault();
        setIsDragging(true);
    };

    const handleDragLeave = () => setIsDragging(false);

    const handleRemove = (e: React.MouseEvent) => {
        e.stopPropagation();
        setError(null);
        onChange(null);
        if (inputRef.current) inputRef.current.value = '';
    };

    const handleClick = () => {
        inputRef.current?.click();
    };

    const handleKeyDown = (e: React.KeyboardEvent<HTMLDivElement>) => {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            handleClick();
        }
    };

    return (
        <div className="space-y-2.5">
            <div
                role="button"
                tabIndex={0}
                aria-label={hasImage ? 'Trocar a foto do produto' : 'Escolher uma foto para o produto'}
                onClick={handleClick}
                onKeyDown={handleKeyDown}
                onDrop={handleDrop}
                onDragOver={handleDragOver}
                onDragLeave={handleDragLeave}
                className={cn(
                    'group relative cursor-pointer overflow-hidden rounded-2xl border-2 border-dashed transition-[border-color,background-color,box-shadow] duration-200 outline-none focus-visible:ring-4 focus-visible:ring-brand/20',
                    isDragging
                        ? 'border-brand bg-brand-soft'
                        : error
                          ? 'border-danger/60 bg-danger-soft'
                          : hasImage
                            ? 'border-transparent hover:border-brand/60'
                            : 'border-input bg-subtle hover:border-brand/60 hover:bg-brand-soft/40',
                )}
            >
                {hasImage ? (
                    <>
                        <img src={displayPreview!} alt="Foto do produto" className="aspect-[4/3] w-full object-cover sm:aspect-[16/9]" />
                        {/* Camada ao passar o mouse */}
                        <div className="absolute inset-0 flex items-center justify-center bg-black/45 opacity-0 transition-opacity duration-200 group-hover:opacity-100 group-focus-visible:opacity-100">
                            <span className="inline-flex items-center gap-2 rounded-full bg-card px-4 py-2 text-sm font-semibold text-foreground shadow-float">
                                <RefreshCw className="size-4" />
                                Trocar foto
                            </span>
                        </div>
                        {isDragging && (
                            <div className="absolute inset-0 flex items-center justify-center bg-black/45">
                                <span className="rounded-full bg-card px-4 py-2 text-sm font-semibold text-foreground shadow-float">Solte para usar esta foto</span>
                            </div>
                        )}
                        {/* Só dá para desfazer uma foto recém-escolhida (a foto já salva é trocada, não apagada). */}
                        {value && (
                            <button
                                type="button"
                                onClick={handleRemove}
                                aria-label={preview ? 'Desfazer troca de foto' : 'Remover foto escolhida'}
                                className="absolute top-2.5 right-2.5 z-10 inline-flex h-8 items-center gap-1.5 rounded-full bg-card/95 px-3 text-xs font-semibold text-foreground shadow-float backdrop-blur transition-colors hover:bg-card"
                            >
                                {preview ? <Undo2 className="size-3.5" /> : <X className="size-3.5" />}
                                {preview ? 'Desfazer' : 'Remover'}
                            </button>
                        )}
                    </>
                ) : (
                    <div className="flex flex-col items-center justify-center gap-3 px-6 py-10 text-center">
                        <span
                            className={cn(
                                'flex size-12 items-center justify-center rounded-2xl shadow-card transition-transform duration-300 group-hover:-translate-y-0.5',
                                isDragging ? 'bg-brand text-brand-foreground' : 'bg-card text-brand',
                            )}
                        >
                            <ImagePlus className="size-5.5" />
                        </span>
                        <div>
                            <p className="text-sm font-semibold text-foreground">
                                {isDragging ? 'Solte a foto aqui' : 'Arraste a foto aqui ou clique para escolher'}
                            </p>
                            <p className="mt-1 text-xs text-muted-foreground">JPG, PNG ou WebP · até {maxMb} MB</p>
                        </div>
                    </div>
                )}
            </div>

            {value && !error && (
                <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                    <span className="size-1.5 rounded-full bg-brand" />
                    <span className="truncate">
                        {value.name} · {formatSize(value.size)}. A foto será enviada quando você salvar.
                    </span>
                </p>
            )}

            {error && (
                <p className="flex items-center gap-1.5 text-xs font-medium text-danger-text animate-fade-in">
                    <CircleAlert className="size-3.5 shrink-0" />
                    {error}
                </p>
            )}

            <input ref={inputRef} type="file" accept={accept} onChange={handleInputChange} className="hidden" />
        </div>
    );
}
