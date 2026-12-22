<?php
/**
 * O painel do DROPE Delivery dentro do wp-admin.
 *
 * A tela é um app (React) em documento próprio, sem o cabeçalho e o menu do
 * WordPress: abre rápido, ocupa a tela toda (gestor de pedidos, PDV) e tem o
 * mesmo visual do DROPE Delivery SaaS. O botão "Painel do WordPress" volta
 * para o wp-admin.
 *
 * Endereços: admin.php?page=drope-delivery#/dashboard/coupons (o que vem
 * depois do # é a tela; o servidor não precisa saber).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Core\Extensions;
use DropeDelivery\Core\Settings;
use DropeDelivery\Realtime\Pulse;

defined( 'ABSPATH' ) || exit;

final class AppPage {

	public const SLUG = 'drope-delivery';

	private static string $nonce = '';

	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 9 );
		add_action( 'wp_ajax_drope_delivery_nonce', array( self::class, 'refreshNonce' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DROPE_DELIVERY_FILE ), array( self::class, 'actionLinks' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'menuStyle' ) );
	}

	/** A capacidade que abre o menu para este usuário (a primeira que ele tiver). */
	private static function menuCapability(): ?string {
		foreach ( array( Capabilities::MANAGE, Capabilities::ORDERS, Capabilities::CATALOG, Capabilities::REPORTS, Capabilities::KITCHEN, Capabilities::DRIVER ) as $cap ) {
			if ( current_user_can( $cap ) ) {
				return $cap;
			}
		}
		return null;
	}

	public static function menu(): void {
		$cap = self::menuCapability();
		if ( null === $cap ) {
			return;
		}

		$hook = add_menu_page(
			'DROPE Delivery',
			'DROPE Delivery',
			$cap,
			self::SLUG,
			'__return_null',
			self::menuIcon(),
			3
		);
		add_action( 'load-' . $hook, array( self::class, 'render' ) );

		// Atalhos no menu do WordPress (abrem a tela certa do painel).
		$links = array(
			array( 'Início', Capabilities::ORDERS, '/dashboard' ),
			array( 'Pedidos', Capabilities::ORDERS, '/dashboard/gerenciar-pedidos' ),
			array( 'PDV (Balcão)', Capabilities::ORDERS, '/dashboard/pos' ),
			array( 'Cardápio', Capabilities::CATALOG, '/dashboard/products' ),
			array( 'Cupons', Capabilities::MANAGE, '/dashboard/coupons' ),
			array( 'Configurações', Capabilities::MANAGE, '/dashboard/store' ),
			array( 'Extensões', 'manage_options', '/dashboard/extensoes' ),
		);

		global $submenu;
		$first = true;
		foreach ( $links as $link ) {
			if ( ! current_user_can( $link[1] ) ) {
				continue;
			}
			if ( $first ) {
				// O primeiro item repete o principal (mesma página), com outro nome.
				add_submenu_page( self::SLUG, 'DROPE Delivery', $link[0], $cap, self::SLUG, '__return_null' );
				$first = false;
				continue;
			}
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$submenu[ self::SLUG ][] = array( $link[0], $link[1], 'admin.php?page=' . self::SLUG . '#' . $link[2] );
		}
	}

	/**
	 * A bag com rosto de assets/brand/icon.svg em uma cor (o WordPress pinta conforme o esquema de cores):
	 * alça, tampa, olhos e boca são vazados.
	 */
	private static function menuIcon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="'
			. 'M5.04 1H14.96A4.04 4.04 0 0 1 19 5.04V14.96A4.04 4.04 0 0 1 14.96 19H5.04A4.04 4.04 0 0 1 1 14.96V5.04A4.04 4.04 0 0 1 5.04 1Z'
			. 'M8.1 3.64H11.9A.56.56 0 0 1 11.9 4.76H8.1A.56.56 0 0 1 8.1 3.64ZM1 6.2H19V7H1Z'
			. 'M6.2 11.55a1.45 1.45 0 1 0 2.9 0a1.45 1.45 0 1 0-2.9 0ZM10.9 11.55a1.45 1.45 0 1 0 2.9 0a1.45 1.45 0 1 0-2.9 0Z'
			. 'M8.73 13.59H11.27Q11.23 15.27 10 15.27Q8.77 15.27 8.73 13.59Z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public static function menuStyle(): void {
		// Os atalhos abrem o painel (documento próprio), então destacam o item principal.
		// Pelo wp_add_inline_style (o wordpress.org não aceita <style> impresso direto).
		wp_register_style( 'drope-delivery-menu', false, array(), DROPE_DELIVERY_VERSION );
		wp_enqueue_style( 'drope-delivery-menu' );
		wp_add_inline_style( 'drope-delivery-menu', '#toplevel_page_drope-delivery .wp-menu-image img{width:20px;height:20px;padding-top:7px;opacity:1}' );
	}

	/** @param string[] $links */
	public static function actionLinks( $links ) {
		if ( current_user_can( Capabilities::MANAGE ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">Abrir painel</a>' );
		}
		if ( ! \DropeDelivery\Core\Modules::isPro() ) {
			$links[] = '<a href="' . esc_url( SharedProps::utm( 'https://dropestore.com/drope-delivery/#pro', 'plugins' ) ) . '" target="_blank" rel="noopener" style="color:#E8650A;font-weight:600">Conhecer o PRO</a>';
		}
		return $links;
	}

	/** Renova o nonce da REST (aba do gestor aberta por mais de um dia). */
	public static function refreshNonce(): void {
		if ( ! is_user_logged_in() || ! Capabilities::canAccessPanel() ) {
			wp_send_json_error( array( 'message' => 'Sessão encerrada.' ), 401 );
		}
		nocache_headers();
		wp_send_json_success( array( 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
	}

	// ── O documento do painel ───────────────────────────────────────────────

	public static function render(): void {
		if ( ! Capabilities::canAccessPanel() ) {
			wp_die( esc_html__( 'Você não tem permissão para acessar esta página.', 'drope-delivery' ), 403 );
		}

		self::$nonce = wp_create_nonce( 'wp_rest' );
		$cspNonce    = base64_encode( random_bytes( 18 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$assets = self::assets();
		$boot   = self::bootConfig();

		self::headers( $cspNonce );

		$title     = 'DROPE Delivery · ' . Settings::storeName();
		$lang      = str_replace( '_', '-', get_user_locale() );
		$json      = wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$favicon   = Settings::string( 'favicon_url' ) ?: Settings::string( 'logo_url' );
		$themeInit = 'try{var t=localStorage.getItem("drope-theme");var d=t==="dark"||(t!=="light"&&matchMedia("(prefers-color-scheme: dark)").matches);var r=document.documentElement;if(d){r.classList.add("dark");r.style.colorScheme="dark"}if(localStorage.getItem("drope-sidebar-collapsed")==="1")r.dataset.sidebar="collapsed"}catch(e){}';

		// Transição entre páginas do WordPress 7.2 (o wp-admin liga a de todas as telas): o painel aceita a de entrada
		// (@view-transition no <style> abaixo). Sem isso, o Chrome cancela a que vem do wp-admin e mostra
		// "InvalidStateError: Transition was aborted because of invalid state. ViewTransition opt-in disabled".
		// Na saída o painel não começa nenhuma, como antes: a loja, o login e a página do pedido não aceitam, e o
		// Chrome mostraria o mesmo erro do lado de lá.
		$leaveNoTransition = 'addEventListener("pageswap",function(e){var v=e.viewTransition;if(v){v.ready.catch(function(){});v.skipTransition()}});';

		// Busca a primeira tela enquanto o JavaScript ainda carrega. A query do endereço (depois do #) vem de qualquer
		// link: vai fechada em screen_query (como em src/admin/lib/panel.ts), nunca solta na URL da REST, onde
		// "rest_route" e "_method" fariam o WordPress atender outra rota com o nonce de quem abriu.
		$prefetch = '(function(){try{var b=window.DropeDeliveryBoot,h=location.hash.replace(/^#/,""),u=h.charAt(0)==="/"?h:b.homePath,i=u.indexOf("?"),p=i<0?u:u.slice(0,i),q=i<0?"":u.slice(i+1),r=b.rest.root,x=r.replace(/\/?$/,"/")+"panel"+(r.indexOf("?")>-1?"&":"?")+"path="+encodeURIComponent(p)+(q?"&screen_query="+encodeURIComponent(q):"");window.DropeDeliveryInitial={url:u,promise:fetch(x,{credentials:"same-origin",headers:{"X-WP-Nonce":b.rest.nonce,Accept:"application/json"}}).then(function(res){return res.json().then(function(body){return{status:res.status,body:body}})}).catch(function(){return null})}}catch(e){}})();';

		// O documento é próprio (sem o wp_head), mas as tags de script e de estilo saem pelas funções do
		// WordPress (wp_print_inline_script_tag, wp_print_script_tag, wp_print_styles), como pede o wordpress.org.
		$styles = self::registerStyles( $assets );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( $lang ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="strict-origin-when-cross-origin">
<meta name="theme-color" content="#f6f5f3" data-dynamic>
<meta name="application-name" content="DROPE Delivery">
<title><?php echo esc_html( $title ); ?></title>
<?php if ( $favicon ) : ?>
<link rel="icon" href="<?php echo esc_url( $favicon ); ?>">
<?php else : ?>
<link rel="icon" href="<?php echo esc_url( DROPE_DELIVERY_URL . 'assets/brand/icon.svg' ); ?>" type="image/svg+xml">
<?php endif; ?>
<?php
wp_print_inline_script_tag( $themeInit . $leaveNoTransition, array( 'nonce' => $cspNonce ) );
// JSON já seguro para dentro do <script> (JSON_HEX_TAG e os outros JSON_HEX_*).
wp_print_inline_script_tag( 'window.DropeDeliveryBoot=' . $json . ';' . $prefetch, array( 'nonce' => $cspNonce ) );
// CSS do app e das extensões e, depois deles, o CSS do carregamento (dependências do handle "boot").
wp_print_styles( $styles );
?>
<link rel="modulepreload" href="<?php echo esc_url( $assets['js'] ); ?>">
<?php foreach ( $assets['preload'] as $preload ) : ?>
<link rel="modulepreload" href="<?php echo esc_url( $preload ); ?>">
<?php endforeach; ?>
</head>
<body>
<div id="drope-app"><div id="drope-boot" role="status" aria-label="Carregando o painel"><span></span></div></div>
<noscript><p style="font:16px system-ui;padding:24px">O painel do DROPE Delivery precisa do JavaScript ligado no navegador.</p></noscript>
<?php
wp_print_script_tag(
	array(
		'type'  => 'module',
		'src'   => esc_url( (string) $assets['js'] ),
		'nonce' => $cspNonce,
	)
);
foreach ( Extensions::panelAssets() as $ext ) {
	if ( ! empty( $ext['script'] ) ) {
		wp_print_script_tag(
			array(
				'type'  => 'module',
				'src'   => esc_url( (string) $ext['script'] ),
				'nonce' => $cspNonce,
			)
		);
	}
}
?>
</body>
</html>
		<?php
		exit;
	}

	/** CSS do carregamento: o fundo e o círculo girando até o app abrir. */
	private const BOOT_CSS = 'html,body{margin:0;min-height:100%;background:#f6f5f3}'
		. 'html.dark,html.dark body{background:#110f0d}'
		. '#drope-boot{position:fixed;inset:0;display:flex;align-items:center;justify-content:center}'
		. '#drope-boot span{width:28px;height:28px;border-radius:999px;border:3px solid rgba(232,101,10,.25);border-top-color:#e8650a;animation:dd-spin .7s linear infinite}'
		. '@keyframes dd-spin{to{transform:rotate(360deg)}}'
		. '@media (prefers-reduced-motion:reduce){#drope-boot span{animation-duration:2s}}'
		. '@media (prefers-reduced-motion:no-preference){@view-transition{navigation:auto}}';

	/**
	 * Registra os estilos do documento do painel: o CSS do app, o de cada extensão
	 * e o do carregamento, que depende dos outros (sai depois deles, como antes).
	 *
	 * @return string[] handles para o wp_print_styles
	 */
	private static function registerStyles( array $assets ): array {
		$deps = array();
		if ( ! empty( $assets['css'] ) ) {
			// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- nome com hash (manifest do build).
			wp_register_style( 'drope-delivery-panel', (string) $assets['css'], array(), null );
			$deps[] = 'drope-delivery-panel';
		}
		foreach ( Extensions::panelAssets() as $i => $ext ) {
			if ( empty( $ext['style'] ) ) {
				continue;
			}
			$handle = 'drope-delivery-panel-ext-' . sanitize_key( (string) $i );
			// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- nome com hash (build da extensão).
			wp_register_style( $handle, (string) $ext['style'], array(), null );
			$deps[] = $handle;
		}
		wp_register_style( 'drope-delivery-panel-boot', false, $deps, DROPE_DELIVERY_VERSION );
		wp_add_inline_style( 'drope-delivery-panel-boot', self::BOOT_CSS );
		return array( 'drope-delivery-panel-boot' );
	}

	/** Arquivos do painel (nomes com hash, achados pelo manifest do build). */
	private static function assets(): array {
		$assets = Assets::entry( DROPE_DELIVERY_DIR . 'assets/admin', DROPE_DELIVERY_URL . 'assets/admin' );
		if ( null === $assets['js'] ) {
			wp_die( esc_html__( 'O painel do DROPE Delivery não foi encontrado (assets/admin). Reinstale o plugin.', 'drope-delivery' ) );
		}
		return $assets;
	}

	/** Configuração que o app lê ao abrir (window.DropeDeliveryBoot). */
	public static function bootConfig(): array {
		$boot = array(
			'rest'        => array(
				'root'   => esc_url_raw( rest_url( 'drope-delivery/v1/' ) ),
				'nonce'  => self::$nonce ?: wp_create_nonce( 'wp_rest' ),
				'wpRoot' => esc_url_raw( rest_url() ),
			),
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'adminUrl'    => admin_url(),
			'siteUrl'     => home_url( '/' ),
			'storeUrl'    => Settings::storeUrl(),
			'logoutUrl'   => wp_specialchars_decode( wp_logout_url( admin_url() ) ),
			'profileUrl'  => get_edit_profile_url(),
			'pluginUrl'   => DROPE_DELIVERY_URL,
			'version'     => DROPE_DELIVERY_VERSION,
			'pulse'       => array(
				'url'  => Pulse::storeUrl(),
				'rest' => 'pulse',
			),
			'initialPath' => '',
			'homePath'    => Navigation::homePath(),
			'appMode'     => 'admin',
			'extensions'  => Extensions::panelAssets(),
			'locale'      => get_user_locale(),
			'multisite'   => is_multisite(),
			'timezone'    => wp_timezone_string(),
			'currency'    => 'BRL',
			'maxUpload'   => (int) wp_max_upload_size(),
		);

		/**
		 * Configuração inicial do painel (window.DropeDeliveryBoot).
		 *
		 * @param array $boot
		 */
		return (array) apply_filters( 'drope_delivery_panel_boot', $boot );
	}

	/** Cabeçalhos de segurança do documento do painel. */
	private static function headers( string $cspNonce ): void {
		if ( headers_sent() ) {
			return;
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(self), payment=()' );

		$uploads = wp_upload_dir( null, false );
		$connect = array( "'self'" );
		$origin  = self::origin( (string) ( $uploads['baseurl'] ?? '' ) );
		if ( $origin && self::origin( home_url() ) !== $origin ) {
			$connect[] = $origin;
		}
		$rest = self::origin( rest_url() );
		if ( $rest && ! in_array( $rest, $connect, true ) && self::origin( admin_url() ) !== $rest ) {
			$connect[] = $rest;
		}

		$csp = implode(
			'; ',
			array(
				"default-src 'self'",
				"script-src 'self' 'nonce-" . $cspNonce . "'",
				"style-src 'self' 'unsafe-inline'",
				'img-src * data: blob:',
				'media-src * data: blob:',
				"font-src 'self' data:",
				'connect-src ' . implode( ' ', $connect ),
				"frame-src 'self' https:",
				"worker-src 'self' blob:",
				"object-src 'none'",
				"base-uri 'self'",
				"form-action 'self'",
				"frame-ancestors 'self'",
			)
		);

		/**
		 * Content-Security-Policy do painel. Devolva '' para desligar.
		 *
		 * @param string $csp
		 * @param string $cspNonce nonce dos scripts
		 */
		$csp = (string) apply_filters( 'drope_delivery_panel_csp', $csp, $cspNonce );
		if ( '' !== $csp ) {
			header( 'Content-Security-Policy: ' . $csp );
		}
	}

	private static function origin( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}
}
