/**
 * API pública do painel para o PRO, os addons e extensões de terceiros.
 *
 *   window.DropeDelivery.require('@/components/ui/button')   módulos compartilhados
 *   window.DropeDelivery.extend({ pages, icons, slots })      telas, ícones do menu e encaixes
 *
 * Os builds do PRO e dos addons já trocam os imports ("react",
 * "@/components/ui/button", "@inertiajs/react"...) por require() (ver
 * build/shared.ts). Uma extensão sem build pode usar o require direto:
 *
 *   const { createElement: h } = DropeDelivery.require('react');
 *   const { Section } = DropeDelivery.require('@/components/panel');
 *   DropeDelivery.extend({ pages: { 'Minha/Tela': () => Promise.resolve({ default: MinhaTela }) } });
 */
import * as React from 'react';
import * as ReactDOM from 'react-dom';
import * as ReactDOMClient from 'react-dom/client';
import * as JSXRuntime from 'react/jsx-runtime';
import * as Clsx from 'clsx';
import * as TailwindMerge from 'tailwind-merge';
import * as Cva from 'class-variance-authority';
import * as DndCore from '@dnd-kit/core';
import * as DndSortable from '@dnd-kit/sortable';
import * as DndUtilities from '@dnd-kit/utilities';
import * as BaseButton from '@base-ui/react/button';
import * as BaseDialog from '@base-ui/react/dialog';
import * as BaseInput from '@base-ui/react/input';
import * as BaseMenu from '@base-ui/react/menu';
import * as BaseMergeProps from '@base-ui/react/merge-props';
import * as BasePopover from '@base-ui/react/popover';
import * as BaseSelect from '@base-ui/react/select';
import * as BaseSeparator from '@base-ui/react/separator';
import * as BaseSwitch from '@base-ui/react/switch';
import * as BaseTabs from '@base-ui/react/tabs';
import * as BaseTooltip from '@base-ui/react/tooltip';
import * as BaseUseRender from '@base-ui/react/use-render';
import * as Inertia from './lib/inertia';
import { registerPages, type PageLoader } from './app/pages';
import { registerIcons } from './app/icons';
import type { LucideIcon } from 'lucide-react';
import { registerSlot, type SlotComponent } from './app/slots';

type ModuleMap = Record<string, unknown>;

const modules: ModuleMap = {
    react: React,
    'react-dom': ReactDOM,
    'react-dom/client': ReactDOMClient,
    'react/jsx-runtime': JSXRuntime,
    clsx: Clsx,
    'tailwind-merge': TailwindMerge,
    'class-variance-authority': Cva,
    '@dnd-kit/core': DndCore,
    '@dnd-kit/sortable': DndSortable,
    '@dnd-kit/utilities': DndUtilities,
    '@base-ui/react/button': BaseButton,
    '@base-ui/react/dialog': BaseDialog,
    '@base-ui/react/input': BaseInput,
    '@base-ui/react/menu': BaseMenu,
    '@base-ui/react/merge-props': BaseMergeProps,
    '@base-ui/react/popover': BasePopover,
    '@base-ui/react/select': BaseSelect,
    '@base-ui/react/separator': BaseSeparator,
    '@base-ui/react/switch': BaseSwitch,
    '@base-ui/react/tabs': BaseTabs,
    '@base-ui/react/tooltip': BaseTooltip,
    '@base-ui/react/use-render': BaseUseRender,
    '@inertiajs/react': Inertia,
};

// Módulos compartilhados do núcleo ("@/components/...", "@/lib/..."): o design
// system, os layouts e as bibliotecas. Ficam de fora os pesados (gráficos) e as
// peças de telas específicas: quem precisa embute a própria cópia.
const local = import.meta.glob(
    [
        './components/**/*.{ts,tsx}',
        './layouts/**/*.{ts,tsx}',
        './lib/**/*.{ts,tsx}',
        './hooks/**/*.{ts,tsx}',
        './types/**/*.ts',
        '!./components/panel/charts.tsx',
        '!./components/ui/chart.tsx',
        // Peças de telas do núcleo (PDV, início, cardápio...): ficam nos pedaços
        // das próprias telas. Extensões que usarem embutem uma cópia.
        '!./components/pos/**',
        '!./components/dashboard/**',
        '!./components/owner/**',
        '!./components/audit/**',
        '!./**/*.d.ts',
    ],
    { eager: true },
);

for (const [file, mod] of Object.entries(local)) {
    const key = '@/' + file.replace(/^\.\//, '').replace(/\.(tsx?|jsx?)$/, '');
    modules[key] = mod;
    if (key.endsWith('/index')) modules[key.slice(0, -'/index'.length)] = mod;
}

export interface ExtensionDefinition {
    /** Identificador da extensão (ex.: "drope-delivery-pro"). */
    id?: string;
    /** Telas: nome do componente → import(). O servidor responde { component: nome }. */
    pages?: Record<string, PageLoader>;
    /** Ícones usados pelos itens de menu da extensão (o menu vem do PHP: filtro drope_delivery_admin_nav). */
    icons?: Record<string, LucideIcon>;
    /** Encaixes em telas do núcleo (ex.: 'order.detail.after'). */
    slots?: Record<string, SlotComponent | SlotComponent[]>;
}

export interface DropeDeliveryApi {
    version: string;
    modules: ModuleMap;
    require<T = any>(name: string): T;
    extend(def: ExtensionDefinition): void;
    extensions: string[];
}

export function exposeModules(version: string): DropeDeliveryApi {
    const api: DropeDeliveryApi = {
        version,
        modules,
        extensions: [],
        require(name: string) {
            const mod = modules[name];
            if (mod === undefined) {
                throw new Error(`DROPE Delivery: o módulo "${name}" não está disponível nesta versão do painel. Atualize o DROPE Delivery.`);
            }
            return mod as any;
        },
        extend(def: ExtensionDefinition) {
            if (def.id) api.extensions.push(def.id);
            if (def.pages) registerPages(def.pages);
            if (def.icons) registerIcons(def.icons);
            if (def.slots) {
                for (const [name, comp] of Object.entries(def.slots)) {
                    (Array.isArray(comp) ? comp : [comp]).forEach((c) => registerSlot(name, c));
                }
            }
        },
    };

    (window as unknown as { DropeDelivery: DropeDeliveryApi }).DropeDelivery = api;
    return api;
}
