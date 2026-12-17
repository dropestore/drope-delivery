/**
 * Entrada do painel do DROPE Delivery.
 *
 * Ordem: este módulo expõe a API (window.DropeDelivery) e registra as telas
 * do núcleo; os scripts do PRO e dos addons (módulos carregados depois deste)
 * chamam DropeDelivery.extend(); só então, no DOMContentLoaded, o painel
 * desenha a primeira tela.
 */
import './styles/app.css';
import { createRoot } from 'react-dom/client';
import { exposeModules } from './shared';
import { registerPages, type PageLoader } from './app/pages';
import { App } from './app/App';
import { setHomePath, startRouter } from './lib/inertia';
import { installCompat } from './app/compat';
import './lib/theme'; // aplica claro/escuro antes do primeiro desenho

const cfg = window.DropeDeliveryBoot;

exposeModules(cfg?.version ?? '0.0.0');
installCompat();
registerPages(import.meta.glob('./pages/**/*.tsx') as Record<string, PageLoader>, './pages/');

let started = false;

function start() {
    if (started) return;
    started = true;

    const el = document.getElementById('drope-app');
    if (!el || !cfg) return;

    setHomePath(cfg.homePath || '/dashboard');
    createRoot(el).render(<App />);
    startRouter();
}

// Scripts de módulo rodam em ordem antes do DOMContentLoaded: esperar por ele
// garante que as extensões já se registraram.
if (document.readyState === 'complete') {
    start();
} else {
    document.addEventListener('DOMContentLoaded', start, { once: true });
    window.addEventListener('load', start, { once: true });
}
