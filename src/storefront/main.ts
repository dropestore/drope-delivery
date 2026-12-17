/**
 * Loja online do DROPE Delivery (plugin grátis).
 *
 * O HTML do cardápio vem pronto do servidor (rápido, indexável e com cache
 * de página). Este script dá vida a ele com Alpine (prefixo dd-, instância
 * própria: não conflita com outro Alpine do tema) e liga a camada global
 * (#dd-layer): produto, busca, sacola, checkout, pedido, meus pedidos,
 * promoções e perfil. Dados iniciais em <script id="dd-boot">.
 *
 * PRO e extensões entram pela fila window.ddStore (extensions.ts e sdk.ts):
 * rodam antes do Alpine.start() e recebem a api da loja.
 */
import Alpine from 'alpinejs';
import './styles/index.css';
import type { Boot } from './types';
import { setApiBase } from './lib/api';
import { registerDialog } from './lib/dialog';
import { emit } from './lib/events';
import { setSite } from './lib/storage';
import { isUuid } from './lib/uuid';
import { createApi, drainQueue, markStarted, waitForExtensions, watchExtensionScripts } from './extensions';
import { createCartStore, type CartStore } from './stores/cart';
import { createCheckoutStore } from './stores/checkout';
import { createDdStore, type DdStore } from './stores/dd';
import { createOrdersStore } from './stores/orders';
import { ddApp } from './components/app';
import { ddCheckout } from './components/checkout';
import { captureInstallPrompt, ddInstall } from './components/install';
import { ddMyOrders, ddProfile, ddPromos } from './components/pages';
import { ddProduct } from './components/product';
import { ddSearch } from './components/search';
import { ddTracking } from './components/tracking';
import { ddWelcome } from './components/welcome';
import type { CheckoutStore } from './stores/checkout';
import type { StoreApi } from './sdk';

// O navegador pode oferecer a instalação antes da loja terminar de montar.
captureInstallPrompt();

function readBoot(): Boot | null {
    const el = document.getElementById('dd-boot');
    if (!el?.textContent) return null;
    try {
        return JSON.parse(el.textContent) as Boot;
    } catch {
        return null;
    }
}

// Os scripts das extensões vêm logo depois deste: anota quando cada um termina.
const early = readBoot();
if (early?.extensions?.length) watchExtensionScripts(early.extensions);

/** ?pedido=<token> na página da loja: abre o acompanhamento por cima. */
function openTrackingFromQuery(): void {
    const params = new URLSearchParams(window.location.search);
    const token = (params.get('pedido') ?? '').toLowerCase();
    if (!isUuid(token) || document.querySelector('[data-dd-view="tracking"]')) return;
    params.delete('pedido');
    const qs = params.toString();
    history.replaceState({ dd: 0 }, '', `${window.location.pathname}${qs ? `?${qs}` : ''}#/acompanhar/${token}`);
}

function start(): void {
    const boot = readBoot();
    if (!boot) return;

    setApiBase(boot.api);
    setSite(boot.site);
    openTrackingFromQuery();

    Alpine.prefix('dd-');
    registerDialog(Alpine);

    const dd = (): DdStore => Alpine.store('dd');
    Alpine.store('dd', createDdStore(boot));
    Alpine.store('cart', createCartStore(dd));
    Alpine.store('orders', createOrdersStore());
    Alpine.store(
        'checkout',
        createCheckoutStore(
            dd,
            () => Alpine.store('cart'),
            () => Alpine.store('orders'),
        ),
    );

    Alpine.data('ddApp', ddApp);
    Alpine.data('ddLayer', () => ({}));
    Alpine.data('ddProduct', ddProduct);
    Alpine.data('ddSearch', ddSearch);
    Alpine.data('ddCheckout', ddCheckout);
    Alpine.data('ddTracking', ddTracking);
    Alpine.data('ddMyOrders', ddMyOrders);
    Alpine.data('ddPromos', ddPromos);
    Alpine.data('ddProfile', ddProfile);
    Alpine.data('ddInstall', ddInstall);
    Alpine.data('ddWelcome', ddWelcome);

    // Endereços das telas: Voltar/Avançar do navegador e links "#/...".
    window.addEventListener('popstate', () => dd().sync());
    window.addEventListener('hashchange', () => dd().sync());
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = (event.target as Element | null)?.closest?.('a[href^="#/"]');
        if (!link) return;
        event.preventDefault();
        dd().go(link.getAttribute('href') ?? '#/');
    });

    // PRO e extensões: rodam agora (antes do Alpine.start) com a api da loja.
    const api = createApi(Alpine, boot);
    drainQueue();

    void waitForExtensions(boot.extensions ?? []).then(() => launch(boot, api));
}

function launch(boot: Boot, api: StoreApi): void {
    const dd = (): DdStore => Alpine.store('dd');

    Alpine.start();
    markStarted();
    document.documentElement.classList.add('dd-ready');

    // Cotação no servidor sempre que algo do pedido muda (com espera curta).
    let lastKey = '';
    Alpine.effect(() => {
        const co: CheckoutStore = Alpine.store('checkout');
        const key = co.quoteKey;
        if (!key) {
            lastKey = '';
            return;
        }
        if (key !== lastKey) {
            lastKey = key;
            queueMicrotask(() => co.scheduleQuote());
        }
    });

    announce();

    // A página pode ter vindo de um cache: confere status e cardápio.
    window.setTimeout(() => void dd().refresh(true), 400);
    let hiddenAt = 0;
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') hiddenAt = Date.now();
        else if (hiddenAt && Date.now() - hiddenAt > 60000) void dd().refresh(true);
    });
    window.setInterval(() => {
        if (document.visibilityState === 'visible') void dd().refresh();
    }, 5 * 60000);

    window.addEventListener('offline', () => {
        dd().online = false;
        dd().toast('Sem internet. Dá para ver o cardápio, mas para pedir precisa de conexão.', 'info', 5000);
    });
    window.addEventListener('online', () => {
        dd().online = true;
        void dd().refresh(true);
    });

    // Aplicativo (PWA): só na página da loja completa.
    if (boot.pwa && 'serviceWorker' in navigator && (window.isSecureContext || window.location.hostname === 'localhost')) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register(boot.pwa!.sw, { scope: boot.pwa!.scope }).catch(() => undefined);
        });
    }

    emit('ready', api);
}

/**
 * Eventos de estado para o PRO e as extensões (só mudanças, não o estado
 * inicial): dd:cart (sacola), dd:quote (cotação do servidor) e dd:route
 * (tela aberta). dd:order e dd:tracking saem do checkout e do acompanhamento.
 */
function announce(): void {
    let cartKey: string | null = null;
    Alpine.effect(() => {
        const cart: CartStore = Alpine.store('cart');
        const key = JSON.stringify(cart.items);
        if (cartKey !== null && key !== cartKey) {
            emit('cart', { items: JSON.parse(key), count: cart.count, subtotal: cart.subtotal });
        }
        cartKey = key;
    });

    let quoteSeen = false;
    Alpine.effect(() => {
        const quote = (Alpine.store('checkout') as CheckoutStore).quote;
        if (quoteSeen && quote) emit('quote', quote);
        quoteSeen = true;
    });

    let from: { name: string; param: string } | null = null;
    Alpine.effect(() => {
        const route = (Alpine.store('dd') as DdStore).route;
        const now = { name: route.name, param: route.param };
        if (from && (from.name !== now.name || from.param !== now.param)) emit('route', { ...now, from });
        from = now;
    });
}

/**
 * Liga depois do DOMContentLoaded: os scripts com defer (os das extensões
 * vêm depois deste) já rodaram e entraram na fila. Se o evento já passou
 * (script carregado tarde por um otimizador), liga na próxima volta do
 * navegador: quem veio no mesmo arquivo juntado roda antes.
 */
function domContentLoadedFired(): boolean {
    if (document.readyState === 'loading') return false;
    if (document.readyState === 'complete') return true;
    const nav = performance.getEntriesByType?.('navigation')?.[0] as PerformanceNavigationTiming | undefined;
    if (nav && typeof nav.domContentLoadedEventStart === 'number') return nav.domContentLoadedEventStart > 0;
    const legacy = (performance as unknown as { timing?: { domContentLoadedEventStart?: number } }).timing;
    return legacy?.domContentLoadedEventStart !== undefined ? legacy.domContentLoadedEventStart > 0 : true;
}

if (domContentLoadedFired()) {
    window.setTimeout(start, 0);
} else {
    document.addEventListener('DOMContentLoaded', start, { once: true });
}
