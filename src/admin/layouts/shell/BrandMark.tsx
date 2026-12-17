import { useId } from 'react';
import { metaAppName, useBrand } from '@/lib/brand';
import { cn } from '@/lib/utils';

/** Boca da marca (o recorte da língua usa o mesmo desenho). */
const MOUTH = 'M440 716H584Q582 812 512 812Q442 812 440 716Z';

/**
 * Marca: a bag laranja com rosto (mesmo desenho de assets/brand/icon.svg, o favicon).
 * SVG leve e nítido em qualquer tamanho. Os recortes têm id próprio em cada cópia:
 * a barra lateral escondida no celular não pode levar o recorte das outras junto.
 * White label: com um ícone enviado no admin (Configurações > Identidade), ele entra no lugar da bag.
 */
export function BrandMark({ className }: { className?: string }) {
    const { favicon_url: icon } = useBrand();
    const uid = 'dd-mark-' + useId().replace(/[^a-zA-Z0-9_-]/g, '');

    if (icon) {
        return <img src={icon} alt="" aria-hidden className={cn('size-8 object-contain', className)} />;
    }

    return (
        <svg viewBox="0 0 1024 1024" className={cn('size-8', className)} aria-hidden>
            <clipPath id={`${uid}-r`}>
                <rect width="1024" height="1024" rx="230" />
            </clipPath>
            <clipPath id={`${uid}-m`}>
                <path d={MOUTH} />
            </clipPath>
            <g clipPath={`url(#${uid}-r)`}>
                <rect width="1024" height="1024" fill="#F86A00" />
                <rect width="1024" height="318" fill="#FF9445" />
                <rect y="306" width="1024" height="30" fill="#CF4E00" />
                <rect x="372" y="150" width="280" height="64" rx="32" fill="#FBF7F2" />
                <circle cx="378" cy="600" r="78" fill="#FBF7F2" />
                <circle cx="646" cy="600" r="78" fill="#FBF7F2" />
                <circle cx="392" cy="592" r="46" fill="#1C1916" />
                <circle cx="660" cy="592" r="46" fill="#1C1916" />
                <circle cx="408" cy="574" r="15" fill="#FBF7F2" />
                <circle cx="676" cy="574" r="15" fill="#FBF7F2" />
                <circle cx="268" cy="736" r="48" fill="#E2451A" />
                <circle cx="756" cy="736" r="48" fill="#E2451A" />
                <path d={MOUTH} fill="#1C1916" />
                <ellipse cx="512" cy="800" rx="44" ry="26" fill="#FF7D6E" clipPath={`url(#${uid}-m)`} />
            </g>
        </svg>
    );
}

export function BrandWordmark({ className, subtitle }: { className?: string; subtitle?: string }) {
    const brand = useBrand();
    const name = metaAppName() || brand.name;
    const [first, ...rest] = name.split(' ');
    return (
        <div className={cn('flex min-w-0 flex-col leading-none', className)}>
            <span className="truncate text-[0.95rem] font-extrabold tracking-tight text-foreground">
                {first}
                {rest.length > 0 && <span className="font-semibold text-muted-foreground"> {rest.join(' ')}</span>}
            </span>
            {subtitle && <span className="mt-1 text-[11px] font-medium text-muted-foreground">{subtitle}</span>}
        </div>
    );
}

/**
 * Marca completa do painel: a logo enviada no admin (Configurações > Identidade) ou,
 * sem ela, a bag com rosto e o nome da plataforma. Fica dentro de um flex com gap.
 */
export function BrandLockup({ markClassName = 'size-9', subtitle }: { markClassName?: string; subtitle?: string }) {
    const { logo_url: logo, name } = useBrand();

    if (logo) {
        return (
            <span className="flex min-w-0 flex-col justify-center leading-none">
                <img src={logo} alt={name} className={cn('w-auto max-w-[180px] object-contain object-left', subtitle ? 'h-7' : 'h-9')} />
                {subtitle && <span className="mt-1 text-[11px] font-medium text-muted-foreground">{subtitle}</span>}
            </span>
        );
    }

    return (
        <>
            <BrandMark className={markClassName} />
            <BrandWordmark subtitle={subtitle} />
        </>
    );
}
