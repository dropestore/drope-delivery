<?php
/**
 * Aplicativo da loja (PWA grátis): manifesto + service worker.
 *
 *  - Manifesto: GET /wp-json/drope-delivery/v1/store/manifest (Configurações › Aplicativo).
 *  - Service worker: <home>/?drope_delivery_sw=1, com escopo só na página da loja.
 *    Guarda o cardápio já visto (página, cardápio, fotos e arquivos da loja) para
 *    abrir sem internet. Nunca guarda pedidos, cotação, pagamento, CEP, frete,
 *    acompanhamento nem nada com token de pedido. Extensões somam código pelo
 *    filtro drope_delivery_storefront_sw_code (ex.: os avisos da extensão App).
 *  - Instalações: POST /wp-json/drope-delivery/v1/store/app-installed soma um
 *    número anônimo (Configurações › Aplicativo: "seu app já está em N celulares").
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Pwa {

	public const QUERY = 'drope_delivery_sw';

	public static function enabled(): bool {
		return Settings::bool( 'pwa_enabled' ) && Assets::built();
	}

	/** O que o navegador precisa para registrar o service worker. */
	public static function client(): ?array {
		if ( ! self::enabled() ) {
			return null;
		}
		return array(
			'sw'    => self::workerUrl(),
			'scope' => Urls::path( Urls::store() ),
		);
	}

	public static function workerUrl(): string {
		return add_query_arg( self::QUERY, '1', home_url( '/' ) );
	}

	public static function manifestUrl(): string {
		return Urls::rest( 'store/manifest' );
	}

	/** Manifesto (null se o aplicativo está desligado). */
	public static function manifest(): ?array {
		if ( ! Settings::bool( 'pwa_enabled' ) ) {
			return null;
		}
		$name  = Settings::string( 'pwa_name' ) ?: Settings::storeName();
		$short = Settings::string( 'pwa_short_name' ) ?: mb_substr( $name, 0, 12 );
		$url   = Urls::store();

		$display = Settings::string( 'pwa_display', 'standalone' );
		$orient  = Settings::string( 'pwa_orientation', 'any' );

		$manifest = array(
			'id'               => Urls::path( $url ),
			'name'             => $name,
			'short_name'       => $short,
			'description'      => Settings::string( 'pwa_description' ) ?: ( Settings::string( 'description' ) ?: $name ),
			'lang'             => 'pt-BR',
			'dir'              => 'ltr',
			'start_url'        => $url,
			'scope'            => Urls::path( $url ),
			'display'          => in_array( $display, array( 'standalone', 'fullscreen', 'minimal-ui', 'browser' ), true ) ? $display : 'standalone',
			'orientation'      => in_array( $orient, array( 'any', 'portrait', 'landscape' ), true ) ? $orient : 'any',
			'background_color' => Color::hex( Settings::string( 'pwa_background_color' ), '#ffffff' ),
			'theme_color'      => Color::hex( Settings::string( 'pwa_theme_color' ) ?: Settings::string( 'primary_color' ), '#FF7E01' ),
			'categories'       => array_values( array_filter( array_map( 'trim', explode( ',', Settings::string( 'pwa_categories', 'food,delivery' ) ) ) ) ),
			'icons'            => self::icons(),
		);

		/**
		 * Manifesto do aplicativo da loja.
		 *
		 * @param array $manifest
		 */
		return (array) apply_filters( 'drope_delivery_pwa_manifest', $manifest );
	}

	/** Ícones: os do painel; sem eles, o ícone do site; sem ele, o logo; sem ele, o da DROPE. */
	public static function icons(): array {
		$icons = array();
		foreach ( array( 192, 512 ) as $size ) {
			$url = Settings::string( 'pwa_icon_' . $size . '_url' );
			if ( '' === $url && function_exists( 'get_site_icon_url' ) ) {
				$url = (string) get_site_icon_url( $size );
			}
			if ( '' !== $url ) {
				$icons[] = array(
					'src'     => $url,
					'sizes'   => $size . 'x' . $size,
					'type'    => self::mime( $url ),
					'purpose' => 'any',
				);
			}
		}
		if ( array() === $icons ) {
			$logo = StoreConfig::logo();
			if ( null !== $logo ) {
				$icons[] = array(
					'src'   => $logo,
					'sizes' => '150x150',
					'type'  => self::mime( $logo ),
				);
			}
			$icons[] = array(
				'src'     => DROPE_DELIVERY_URL . 'assets/brand/icon.svg',
				'sizes'   => 'any',
				'type'    => 'image/svg+xml',
				'purpose' => 'any',
			);
		}
		return $icons;
	}

	/** Ícone para o "Adicionar à tela inicial" do iPhone. */
	public static function appleIcon(): string {
		$url = Settings::string( 'pwa_icon_192_url' );
		if ( '' === $url && function_exists( 'get_site_icon_url' ) ) {
			$url = (string) get_site_icon_url( 180 );
		}
		return '' !== $url ? $url : ( StoreConfig::logo() ?? '' );
	}

	private static function mime( string $url ): string {
		$ext = strtolower( (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		$map = array(
			'png'  => 'image/png',
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'webp' => 'image/webp',
			'svg'  => 'image/svg+xml',
			'gif'  => 'image/gif',
		);
		return $map[ $ext ] ?? 'image/png';
	}

	/** wp_head nas páginas da loja: manifesto, cor do tema e ícone do iPhone. */
	public static function head(): void {
		if ( ! Page::isApp() || ! self::enabled() ) {
			return;
		}
		printf( '<link rel="manifest" href="%s">' . "\n", esc_url( self::manifestUrl() ) );
		printf( '<meta name="theme-color" content="%s">' . "\n", esc_attr( Color::hex( Settings::string( 'pwa_theme_color' ) ?: Settings::string( 'primary_color' ), '#FF7E01' ) ) );
		echo '<meta name="mobile-web-app-capable" content="yes">' . "\n";
		echo '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n";
		printf( '<meta name="apple-mobile-web-app-title" content="%s">' . "\n", esc_attr( Settings::string( 'pwa_short_name' ) ?: Settings::storeName() ) );
		$icon = self::appleIcon();
		if ( '' !== $icon ) {
			printf( '<link rel="apple-touch-icon" href="%s">' . "\n", esc_url( $icon ) );
		}
	}

	/** init: entrega o service worker em ?drope_delivery_sw=1. */
	public static function maybeServeWorker(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- arquivo público.
		if ( ! isset( $_GET[ self::QUERY ] ) || is_admin() ) {
			return;
		}
		if ( ! self::enabled() ) {
			status_header( 404 );
			exit;
		}

		$scope = Urls::path( Urls::store() );
		$api   = (string) wp_parse_url( rest_url( 'drope-delivery/v1/' ), PHP_URL_PATH );
		$entry = Assets::entry();

		/**
		 * Código a mais no service worker da loja, depois do código do núcleo (ex.: a
		 * extensão App soma os avisos: push e notificationclick). Entra na versão do
		 * service worker: mudou o código, o navegador instala o novo. Sem extensão (ou
		 * com a licença vencida) o service worker é só o do núcleo.
		 *
		 * Regras: JavaScript sem dependências; nada de "fetch" (quem cuida do cache é o
		 * núcleo); a constante DD (version, scope, api, assets, uploads) já existe.
		 *
		 * @param string $code
		 */
		$extra = trim( (string) apply_filters( 'drope_delivery_storefront_sw_code', '' ) );

		$config = array(
			'version' => substr( md5( ( $entry['js'] ?? '' ) . ( $entry['css'] ?? '' ) . $scope . DROPE_DELIVERY_VERSION . $extra ), 0, 10 ),
			'scope'   => $scope,
			'api'     => $api,
			'assets'  => (string) wp_parse_url( DROPE_DELIVERY_URL . 'assets/', PHP_URL_PATH ),
			'uploads' => (string) wp_parse_url( (string) ( wp_upload_dir( null, false )['baseurl'] ?? '' ), PHP_URL_PATH ),
		);

		nocache_headers();
		header( 'Content-Type: application/javascript; charset=UTF-8' );
		header( 'Service-Worker-Allowed: ' . $scope );
		header( 'X-Content-Type-Options: nosniff' );
		echo 'const DD=' . Html::json( $config ) . ";\n" . self::workerScript() . ( '' !== $extra ? "\n" . $extra . "\n" : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JavaScript gerado aqui e pelas extensões.
		exit;
	}

	// ── Instalações (contagem anônima) ──────────────────────────────────────

	/** Contador (tabela counters) de aparelhos que instalaram a loja. */
	public const INSTALLS = 'pwa_installs';

	/** Contagens aceitas por IP por dia (o navegador já conta uma vez só por aparelho). */
	private const INSTALLS_PER_IP = 3;

	/** drope_delivery_rest_init: POST /store/app-installed. */
	public static function routes(): void {
		register_rest_route(
			\DropeDelivery\Http\Rest\RestApi::NS,
			'/store/app-installed',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'installed' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * A loja foi instalada num aparelho (o navegador avisa uma vez: appinstalled ou a
	 * primeira abertura pela tela de início). Só soma um número: nada do aparelho é guardado.
	 */
	public static function installed(): \WP_REST_Response {
		if ( self::enabled() && \DropeDelivery\Support\RateLimiter::hit( 'storefront:pwa-installed:' . \DropeDelivery\Support\RateLimiter::ip(), self::INSTALLS_PER_IP, DAY_IN_SECONDS ) ) {
			\DropeDelivery\Database\Counter::next( self::INSTALLS );
		}
		return new \WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/** Quantos aparelhos instalaram a loja (aproximado: o cliente pode limpar os dados do navegador). */
	public static function installs(): int {
		return \DropeDelivery\Database\Counter::get( self::INSTALLS );
	}

	/** drope_delivery_store_settings_props: o número vai para Configurações › Aplicativo. */
	public static function settingsProps( $store ): array {
		$store                 = is_array( $store ) ? $store : array();
		$store['pwa_installs'] = self::installs();
		return $store;
	}

	/** O código do service worker (sem dependências). */
	private static function workerScript(): string {
		return <<<'JS'
/* DROPE Delivery: service worker da loja (cardápio sem internet). */
const CACHE = 'dd-store-' + DD.version;
const NEVER = /\/store\/(orders|quote|cep|delivery|coupons|customer)|\/webhooks\/|\/pulse\/|drope-delivery\/pulse|wp-admin|wp-login|[?&](pedido|hash)=|preview=|customize_changeset/;
const MENU = /drope-delivery\/v1\/store\/(menu|config|manifest)/;
const IMG = /\.(png|jpe?g|webp|avif|gif|svg)(\?|$)/i;

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => {
    e.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k.startsWith('dd-store-') && k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

async function put(req, res) {
    if (!res || !res.ok || res.type !== 'basic') return;
    const cache = await caches.open(CACHE);
    await cache.put(req, res);
    const keys = await cache.keys();
    if (keys.length > 220) await Promise.all(keys.slice(0, keys.length - 200).map((k) => cache.delete(k)));
}

async function networkFirst(req, fallbackUrl) {
    try {
        const res = await fetch(req);
        put(req, res.clone());
        return res;
    } catch (err) {
        const hit = (await caches.match(req)) || (fallbackUrl ? await caches.match(fallbackUrl) : undefined);
        if (hit) return hit;
        throw err;
    }
}

async function staleWhileRevalidate(event, req) {
    const hit = await caches.match(req);
    const net = fetch(req).then((res) => { put(req, res.clone()); return res; }).catch(() => hit);
    if (hit) { event.waitUntil(net); return hit; }
    return net;
}

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;
    const full = url.pathname + url.search;
    if (NEVER.test(full)) return;

    if (req.mode === 'navigate') {
        // Só a própria página da loja (nunca outras páginas do site, que podem ser privadas).
        if (url.pathname === DD.scope || url.pathname + '/' === DD.scope) event.respondWith(networkFirst(req, DD.scope));
        return;
    }
    if (MENU.test(full)) {
        event.respondWith(networkFirst(req));
        return;
    }
    if (url.pathname.startsWith(DD.assets) || (DD.uploads && url.pathname.startsWith(DD.uploads) && IMG.test(url.pathname))) {
        event.respondWith(staleWhileRevalidate(event, req));
    }
});
JS;
	}
}
