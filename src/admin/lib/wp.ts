/**
 * Ligações com o WordPress: perfil, sair, painel do WP. O painel do DROPE
 * Delivery usa a conta do WordPress (mesmo login, mesma senha, mesmo 2FA).
 */
import { boot } from './panel';

export function wpAdminUrl(path = ''): string {
    return boot().adminUrl.replace(/\/?$/, '/') + path.replace(/^\//, '');
}

/** Perfil do usuário no WordPress (nome, e-mail, senha). */
export function wpProfileUrl(): string {
    return (boot().profileUrl as string | undefined) ?? wpAdminUrl('profile.php');
}

export function wpLogout() {
    window.location.href = boot().logoutUrl;
}

export function openWpProfile() {
    window.location.href = wpProfileUrl();
}
