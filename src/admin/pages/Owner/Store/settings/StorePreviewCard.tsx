import type { CSSProperties } from 'react';
import { Copy, ExternalLink } from 'lucide-react';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast-notification';
import { copyText } from '@/lib/clipboard';
import { useSettings } from './context';
import { CoverArt } from './ProfileCoverSection';
import { isHexColor } from './ui';

/** "https://minhaloja.com.br/cardapio/" → "minhaloja.com.br/cardapio" */
export function displayUrl(url: string): string {
    return url
        .replace(/^https?:\/\//, '')
        .replace(/^www\./, '')
        .replace(/\/$/, '');
}

export async function copyStoreLink(url: string) {
    try {
        await copyText(url);
        toast.success('Link da loja copiado.');
    } catch {
        toast.error('Não foi possível copiar. Selecione o link e copie manualmente.');
    }
}

/** Cartão "Sua loja online": prévia ao vivo (nome, logo, cores, capa) + abrir/copiar o link. */
export function StorePreviewCard({ logoPreview, coverPreview }: { logoPreview: string | null; coverPreview: string | null }) {
    const { data, store, storeUrl } = useSettings();

    const primary = isHexColor(data.primary_color) ? data.primary_color : 'var(--brand)';
    const secondary = isHexColor(data.secondary_color) ? data.secondary_color : 'var(--primary)';
    // Cores escolhidas pela loja (dados), aplicadas só nesta prévia.
    const gradient: CSSProperties = { backgroundImage: `linear-gradient(135deg, ${primary} 0%, ${primary} 45%, ${secondary} 130%)` };
    const buttonStyle: CSSProperties = { backgroundColor: primary };
    // Capa do perfil escolhida em Aparência (modelo ou foto); sem ela, o degradê das cores.
    const cover = data.profile_cover;
    const hasCover = (cover.type === 'template' && !!cover.template) || (cover.type === 'photo' && !!coverPreview);

    const name = data.name.trim() || store.name || 'Sua loja';

    return (
        <div className="overflow-hidden rounded-2xl border border-border bg-card shadow-card">
            <div className="relative h-20" style={hasCover ? undefined : gradient}>
                {hasCover && (
                    <CoverArt
                        className="absolute inset-0"
                        type={cover.type}
                        template={cover.template || null}
                        photo={coverPreview}
                        position={cover.position}
                        primary={isHexColor(data.primary_color) ? data.primary_color : null}
                        secondary={isHexColor(data.secondary_color) ? data.secondary_color : null}
                    />
                )}
                <span className="absolute top-3 left-3 rounded-full bg-card/90 px-2.5 py-1 text-[10px] font-semibold tracking-wider text-foreground uppercase shadow-card backdrop-blur">
                    Sua loja online
                </span>
            </div>
            <div className="px-4 pb-4">
                {/* relative + z-10: o logo fica por cima da capa. */}
                <div className="relative z-10 -mt-6 flex items-end justify-between gap-3">
                    {logoPreview ? (
                        <img src={logoPreview} alt="" className="size-14 shrink-0 rounded-2xl bg-card object-cover ring-4 ring-card" />
                    ) : (
                        <Avatar name={name} size="lg" className="ring-4 ring-card" />
                    )}
                    <span
                        className="inline-flex h-6 shrink-0 items-center rounded-full px-2.5 text-[11px] font-semibold text-brand-foreground"
                        style={buttonStyle}
                    >
                        Pedir agora
                    </span>
                </div>
                <p className="mt-2.5 truncate font-semibold text-foreground">{name}</p>
                <p className="truncate text-xs text-muted-foreground" title={storeUrl}>
                    {displayUrl(storeUrl)}
                </p>
                <div className="mt-3.5 grid grid-cols-2 gap-2">
                    <Button type="button" variant="outline" size="sm" onClick={() => copyStoreLink(storeUrl)}>
                        <Copy />
                        Copiar link
                    </Button>
                    <Button variant="default" size="sm" render={<a href={storeUrl} target="_blank" rel="noopener noreferrer" />} nativeButton={false}>
                        <ExternalLink />
                        Abrir loja
                    </Button>
                </div>
                <p className="mt-2.5 text-[11px] leading-relaxed text-muted-foreground">
                    A prévia muda enquanto você edita. Salve para valer na loja.
                </p>
            </div>
        </div>
    );
}
