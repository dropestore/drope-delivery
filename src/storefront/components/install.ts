/**
 * "Instale nosso aplicativo": Android/Chrome usam o pedido do navegador
 * (beforeinstallprompt, guardado logo que a página abre); no iPhone mostra o
 * passo a passo (Compartilhar → Adicionar à Tela de Início).
 */
import { post } from '../lib/api';
import { load, save } from '../lib/storage';
import { component } from './magic';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
let deferred: any = null;
const listeners = new Set<() => void>();

export function captureInstallPrompt(): void {
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferred = e;
        listeners.forEach((fn) => fn());
    });
    window.addEventListener('appinstalled', () => {
        deferred = null;
        save('pwa_installed', Date.now());
        countInstall();
        listeners.forEach((fn) => fn());
    });
    // Aberta pela tela de início (o iPhone não avisa a instalação): conta também.
    if (isStandalone()) window.setTimeout(countInstall, 4000);
}

/**
 * Contagem anônima de instalações (Configurações › Aplicativo: "seu app já está em N
 * celulares"): uma vez por aparelho e só um número; nada do aparelho vai junto.
 */
function countInstall(): void {
    if (load<number>('pwa_counted', 0)) return;
    save('pwa_counted', Date.now());
    post('store/app-installed', {}).catch(() => undefined);
}

export function isStandalone(): boolean {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    return window.matchMedia?.('(display-mode: standalone)').matches || (navigator as any).standalone === true;
}

export function isIos(): boolean {
    const ua = navigator.userAgent;
    const iPadOs = navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1;
    return (/iPhone|iPad|iPod/.test(ua) || iPadOs) && /Safari/.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS/.test(ua);
}

const QUIET_DAYS = 14;

export function ddInstall() {
    return component({
        ready: false,
        dismissedAt: 0,

        init() {
            this.dismissedAt = Number(load<number>('pwa_dismiss', 0)) || 0;
            const update = () => {
                this.ready = !!deferred;
            };
            listeners.add(update);
            update();
        },

        get show(): boolean {
            if (isStandalone() || load<number>('pwa_installed', 0)) return false;
            if (this.dismissedAt && Date.now() - this.dismissedAt < QUIET_DAYS * 86400000) return false;
            return this.ready || isIos();
        },

        async install() {
            if (deferred) {
                const prompt = deferred;
                deferred = null;
                this.ready = false;
                try {
                    prompt.prompt();
                    const choice = await prompt.userChoice;
                    if (choice?.outcome !== 'accepted') this.dismiss();
                } catch {
                    this.dismiss();
                }
                return;
            }
            if (isIos()) this.$store.dd.iosSheet = true;
        },

        dismiss() {
            this.dismissedAt = Date.now();
            save('pwa_dismiss', this.dismissedAt);
        },
    });
}
