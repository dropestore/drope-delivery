<?php
/**
 * Atualização automática do DROPE Delivery grátis, pelo site da DROPE.
 *
 * O grátis é baixado em dropestore.com (ele não vai para o wordpress.org). No
 * cabeçalho do plugin, "Update URI: https://dropestore.com/updates/drope-delivery"
 * faz o WordPress perguntar pela versão nova ao filtro
 * update_plugins_dropestore.com, que esta classe responde com o arquivo de
 * versão gerado pelo build (build/zip.mjs):
 *
 *   https://dropestore.com/updates/drope-delivery/info.json
 *
 * Proteções (como no atualizador dos plugins pagos):
 *  - só HTTPS, com o certificado conferido, e o pacote só do mesmo domínio;
 *  - a resposta só passa por json_decode, e a versão, os endereços e os textos
 *    são conferidos e limpos antes de usar;
 *  - cache de 6 h (1 h depois de uma falha), espera curta e nunca dentro de uma
 *    transação do banco;
 *  - a pergunta e o download do zip levam só a versão do plugin e a do WordPress,
 *    sem o endereço do site;
 *  - o zip precisa trazer a pasta drope-delivery/ com o drope-delivery.php da
 *    versão oferecida: um arquivo errado no servidor nunca troca a pasta, e o
 *    plugin continua ligado;
 *  - o DROPE Delivery sai da lista de plugins que o WordPress manda ao
 *    wordpress.org: um plugin de mesmo nome publicado lá nunca vira "atualização".
 *
 * Como lançar uma versão: docs/atualizacoes.md.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class Updater {

	/** Arquivo de versão. Outro endereço (testes, homologação): filtro drope_delivery_update_info_url. */
	public const INFO_URL = 'https://dropestore.com/updates/drope-delivery/info.json';

	/** Host do "Update URI" do drope-delivery.php: o WordPress chama update_plugins_{host}. */
	public const HOST = 'dropestore.com';

	public const SLUG = 'drope-delivery';

	/** Página do plugin, se o arquivo de versão não trouxer outra. */
	private const HOMEPAGE = 'https://dropestore.com/downloads/drope-delivery';

	/** Mudou o formato guardado? Troque o nome. */
	private const CACHE = 'drope_delivery_update_v1';

	private const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	private const RETRY_TTL = HOUR_IN_SECONDS;

	/** O arquivo tem uns 10 KB; uma resposta maior que isto é cortada e recusada. */
	private const MAX_BYTES = 512 * KB_IN_BYTES;

	/** Dados já lidos neste pedido (null = ainda não leu). */
	private static ?array $memo = null;

	/** @var array{site:bool, network:bool}|null O plugin estava ligado antes da troca? */
	private static ?array $active = null;

	/** Zip que o WordPress está baixando para atualizar este plugin. */
	private static string $download = '';

	public static function hooks(): void {
		add_filter( 'update_plugins_' . self::HOST, array( self::class, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( self::class, 'info' ), 20, 3 );
		add_filter( 'http_request_args', array( self::class, 'leaveWpOrg' ), 10, 2 );
		add_filter( 'upgrader_pre_download', array( self::class, 'rememberDownload' ), 10, 4 );
		add_filter( 'http_request_args', array( self::class, 'anonymousDownload' ), 10, 2 );
		// Antes do WordPress, que desliga o plugin na prioridade 10.
		add_filter( 'upgrader_pre_install', array( self::class, 'rememberActive' ), 1, 2 );
		add_filter( 'upgrader_source_selection', array( self::class, 'guard' ), 10, 4 );
		add_filter( 'upgrader_install_package_result', array( self::class, 'reactivateOnFailure' ), 10, 2 );
	}

	// ── Oferta da versão nova ───────────────────────────────────────────────

	/**
	 * Filtro update_plugins_dropestore.com. O WordPress compara com a versão
	 * instalada: maior vira atualização; igual ou menor só libera os "Detalhes"
	 * e o botão de atualizações automáticas.
	 *
	 * @param array|false $update
	 * @return array|false
	 */
	public static function check( $update, $data, $file ) {
		if ( self::file() !== $file ) {
			return $update;
		}

		$info = self::remote();
		if ( array() === $info ) {
			return $update;
		}

		return array(
			'slug'         => self::SLUG,
			'version'      => $info['version'],
			'url'          => $info['homepage'],
			'package'      => $info['package'],
			'tested'       => $info['tested'],
			'requires'     => $info['requires'],
			'requires_php' => $info['requires_php'],
			'icons'        => self::icons(),
		);
	}

	/**
	 * Janela "Ver detalhes" (plugins_api) e os dados do grátis que o WordPress
	 * busca quando o PRO ou uma extensão pede "Requires Plugins: drope-delivery".
	 */
	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$info = self::remote();
		if ( array() === $info ) {
			// Sem uma resposta, o WordPress perguntaria ao wordpress.org pelo mesmo
			// nome, que lá pode ser de outro plugin.
			return new \WP_Error( 'drope_delivery_update_unavailable', 'Não foi possível ler os detalhes do DROPE Delivery em dropestore.com agora. Tente de novo mais tarde.' );
		}

		return (object) array(
			'name'              => 'DROPE Delivery',
			'slug'              => self::SLUG,
			'version'           => $info['version'],
			'author'            => '<a href="https://dropestore.com">DROPE</a>',
			'homepage'          => $info['homepage'],
			'requires'          => $info['requires'],
			'tested'            => $info['tested'],
			'requires_php'      => $info['requires_php'],
			'last_updated'      => $info['last_updated'],
			'short_description' => $info['short_description'],
			'sections'          => $info['sections'],
			'icons'             => self::icons(),
			'download_link'     => $info['package'],
			'external'          => true,
		);
	}

	/**
	 * Tira o DROPE Delivery da lista de plugins que o WordPress manda ao
	 * wordpress.org ao procurar atualizações. O wordpress.org já respeita o
	 * "Update URI"; assim ele nem recebe o nome, e o que responder nunca vira
	 * uma oferta para este plugin.
	 */
	public static function leaveWpOrg( $args, $url ) {
		if ( ! is_array( $args ) || ! is_string( $url ) || ! str_contains( $url, '://api.wordpress.org/plugins/update-check/' ) ) {
			return $args;
		}

		$sent = is_array( $args['body'] ?? null ) ? ( $args['body']['plugins'] ?? null ) : null;
		$sent = is_string( $sent ) ? json_decode( $sent, true ) : null;
		if ( ! is_array( $sent ) || ! is_array( $sent['plugins'] ?? null ) ) {
			return $args; // Formato novo do WordPress: não mexe (o "Update URI" continua valendo).
		}

		$file = self::file();
		unset( $sent['plugins'][ $file ] );
		if ( is_array( $sent['active'] ?? null ) ) {
			$sent['active'] = array_values( array_filter( $sent['active'], static fn ( $plugin ): bool => $plugin !== $file ) );
		}

		$body = wp_json_encode( $sent );
		if ( is_string( $body ) ) {
			$args['body']['plugins'] = $body;
		}
		return $args;
	}

	// ── Instalação ──────────────────────────────────────────────────────────

	/** Guarda o endereço do zip que o WordPress vai baixar para atualizar este plugin. */
	public static function rememberDownload( $reply, $package, $upgrader = null, $extra = array() ) {
		if ( self::isOurs( $extra ) && is_string( $package ) ) {
			self::$download = $package;
		}
		return $reply;
	}

	/** Quem baixa o zip é o WordPress, e o User-Agent padrão dele leva o endereço do site. Aqui não leva. */
	public static function anonymousDownload( $args, $url ) {
		if ( '' !== self::$download && self::$download === $url && is_array( $args ) ) {
			$args['user-agent'] = self::userAgent();
		}
		return $args;
	}

	/** O plugin estava ligado? (para religar se a atualização não for feita) */
	public static function rememberActive( $response, $extra ) {
		if ( self::isOurs( $extra ) ) {
			$network      = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
			self::$active = array(
				'site'    => in_array( self::file(), (array) get_option( 'active_plugins', array() ), true ),
				'network' => isset( $network[ self::file() ] ),
			);
		}
		return $response;
	}

	/**
	 * Confere o pacote antes de a pasta ser trocada. Só em atualização deste
	 * plugin: enviar um zip à mão (Plugins › Adicionar novo › Enviar) é escolha
	 * de quem envia.
	 *
	 * @param string|\WP_Error $source
	 * @return string|\WP_Error
	 */
	public static function guard( $source, $remote, $upgrader, $extra = array() ) {
		if ( is_wp_error( $source ) || ! self::isOurs( $extra ) ) {
			return $source;
		}

		$problem = self::packageProblem( (string) $source );
		if ( '' !== $problem ) {
			return new \WP_Error( 'drope_delivery_wrong_package', $problem . ' Nada foi trocado: o DROPE Delivery continua como estava.' );
		}

		// Plugin instalado numa pasta com outro nome: a versão nova entra nela.
		// Senão o WordPress criaria a drope-delivery e apagaria a antiga, e o
		// plugin sairia da lista de ligados.
		$folder = dirname( self::file() );
		if ( '.' !== $folder && self::SLUG !== $folder ) {
			global $wp_filesystem;
			$target = trailingslashit( (string) $remote ) . $folder;
			$same   = untrailingslashit( (string) $source ) === untrailingslashit( (string) $remote );
			if ( $same || ! $wp_filesystem->move( untrailingslashit( (string) $source ), $target, true ) ) {
				return new \WP_Error( 'drope_delivery_package_folder', 'Não foi possível preparar a pasta da atualização. Nada foi trocado: o DROPE Delivery continua como estava.' );
			}
			return trailingslashit( $target );
		}

		return $source;
	}

	/** A atualização não foi feita: religa o plugin que o WordPress desligou antes dela. */
	public static function reactivateOnFailure( $result, $extra ) {
		if ( ! self::isOurs( $extra ) ) {
			return $result;
		}

		$active       = self::$active;
		self::$active = null;
		if ( null === $active || ! is_wp_error( $result ) ) {
			return $result;
		}

		// Direto nas opções, em silêncio, como o WordPress tirou (deactivate_plugins( ..., true )).
		$file = self::file();
		if ( $active['site'] ) {
			$plugins = (array) get_option( 'active_plugins', array() );
			if ( ! in_array( $file, $plugins, true ) ) {
				$plugins[] = $file;
				sort( $plugins );
				update_option( 'active_plugins', $plugins );
			}
		}
		if ( $active['network'] ) {
			$plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
			if ( ! isset( $plugins[ $file ] ) ) {
				$plugins[ $file ] = time();
				update_site_option( 'active_sitewide_plugins', $plugins );
			}
		}
		return $result;
	}

	/** Por que este pacote (já descompactado) não pode entrar ('' = pode). */
	private static function packageProblem( string $source ): string {
		global $wp_filesystem;

		$header = array();
		$main   = trailingslashit( $source ) . self::SLUG . '.php';
		if ( basename( untrailingslashit( $source ) ) === self::SLUG && is_object( $wp_filesystem ) && $wp_filesystem->exists( $main ) ) {
			$header = self::headers( (string) $wp_filesystem->get_contents( $main ) );
		}
		if ( '' === ( $header['Name'] ?? '' ) || ! self::isVersion( $header['Version'] ) ) {
			return 'O pacote baixado não é do DROPE Delivery.';
		}

		$offer = self::offered();
		if ( '' !== $offer && $offer !== $header['Version'] ) {
			return sprintf( 'O pacote baixado é do DROPE Delivery %1$s, e não da versão %2$s.', $header['Version'], $offer );
		}
		if ( version_compare( $header['Version'], DROPE_DELIVERY_VERSION, '<' ) ) {
			return sprintf( 'O pacote baixado é do DROPE Delivery %1$s, mais antigo que o instalado (%2$s).', $header['Version'], DROPE_DELIVERY_VERSION );
		}
		if ( ! is_php_version_compatible( $header['RequiresPHP'] ) ) {
			return sprintf( 'O DROPE Delivery %1$s precisa do PHP %2$s ou mais novo (este servidor usa o %3$s).', $header['Version'], $header['RequiresPHP'], PHP_VERSION );
		}
		if ( ! is_wp_version_compatible( $header['RequiresWP'] ) ) {
			return sprintf( 'O DROPE Delivery %1$s precisa do WordPress %2$s ou mais novo.', $header['Version'], $header['RequiresWP'] );
		}
		return '';
	}

	/** Versão que o WordPress está instalando (a da oferta guardada por ele). */
	private static function offered(): string {
		$updates = get_site_transient( 'update_plugins' );
		$offer   = is_object( $updates ) && is_array( $updates->response ?? null ) ? ( $updates->response[ self::file() ] ?? null ) : null;
		$version = is_object( $offer ) ? ( $offer->new_version ?? '' ) : '';
		return self::isVersion( $version ) ? $version : '';
	}

	/** Cabeçalho do arquivo principal, lido pelo WP_Filesystem (com FTP, o caminho não abre direto). */
	private static function headers( string $code ): array {
		$code  = str_replace( "\r", "\n", substr( $code, 0, 8 * KB_IN_BYTES ) );
		$names = array(
			'Name'        => 'Plugin Name',
			'Version'     => 'Version',
			'RequiresWP'  => 'Requires at least',
			'RequiresPHP' => 'Requires PHP',
		);
		return array_map(
			static fn ( string $name ): string => preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $code, $match ) ? _cleanup_header_comment( $match[1] ) : '',
			$names
		);
	}

	/** É atualização deste plugin? (instalar por zip não traz "plugin" no hook_extra) */
	private static function isOurs( $extra ): bool {
		return is_array( $extra ) && self::file() === ( $extra['plugin'] ?? '' );
	}

	/** Arquivo do plugin como o WordPress conhece ("drope-delivery/drope-delivery.php"). */
	private static function file(): string {
		return plugin_basename( DROPE_DELIVERY_FILE );
	}

	/** Ícone das telas de atualização: o do próprio plugin, sem carregar nada de fora. */
	private static function icons(): array {
		return array( 'svg' => DROPE_DELIVERY_URL . 'assets/brand/icon.svg' );
	}

	// ── Arquivo de versão ───────────────────────────────────────────────────

	/** Dados da versão mais nova (vazio = sem um arquivo de versão válido agora). */
	private static function remote(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		// "Verificar novamente" na tela Atualizações ignora o cache.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só pergunta de novo, uma vez por pedido.
		$force  = is_admin() && isset( $_GET['force-check'] ) && current_user_can( 'update_plugins' );
		$cached = $force ? false : get_site_transient( self::CACHE );
		if ( is_array( $cached ) && is_array( $cached['info'] ?? null ) ) {
			self::$memo = $cached['info'];
			return self::$memo;
		}

		// Nunca segura uma transação do banco esperando a internet: fica para a próxima.
		if ( DB::inTransaction() ) {
			return array();
		}

		$info = self::fetch();
		set_site_transient( self::CACHE, array( 'info' => $info ), array() === $info ? self::RETRY_TTL : self::CACHE_TTL );
		self::$memo = $info;
		return $info;
	}

	private static function fetch(): array {
		/**
		 * Endereço do arquivo de versão do grátis. Só HTTPS, e o zip (download_url)
		 * precisa vir do mesmo domínio. Serve para testes e para uma homologação.
		 *
		 * @param string $url
		 */
		$url  = self::https( apply_filters( 'drope_delivery_update_info_url', self::INFO_URL ) );
		$host = self::host( $url );
		if ( '' === $host ) {
			return array();
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => wp_doing_cron() ? 10 : 5,
				'redirection'         => 2,
				'sslverify'           => true,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => self::userAgent(),
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		// Redirecionou? Só vale se terminou em HTTPS e no mesmo domínio.
		$final = self::finalUrl( $response );
		if ( '' !== $final && ! self::sameDomain( self::https( $final ), $host ) ) {
			return array();
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? self::normalize( $data, $host ) : array();
	}

	/** Só as versões. O padrão do WordPress leva também o endereço do site. */
	private static function userAgent(): string {
		return 'DROPE Delivery/' . DROPE_DELIVERY_VERSION . '; WordPress/' . get_bloginfo( 'version' );
	}

	/** Só o que o WordPress precisa, limpo. Qualquer coisa errada no essencial = vazio. */
	private static function normalize( array $data, string $host ): array {
		$version = is_string( $data['version'] ?? null ) ? trim( $data['version'] ) : '';
		$package = self::https( $data['download_url'] ?? '' );
		if ( self::SLUG !== ( $data['slug'] ?? '' ) || ! self::isVersion( $version ) || ! self::sameDomain( $package, $host ) ) {
			return array();
		}

		$sections = array();
		foreach ( (array) ( $data['sections'] ?? array() ) as $name => $html ) {
			$name = sanitize_key( (string) $name );
			if ( '' !== $name && is_string( $html ) && '' !== trim( $html ) && count( $sections ) < 10 ) {
				$sections[ $name ] = wp_kses_post( $html );
			}
		}

		$short   = self::text( $data['short_description'] ?? '' );
		$home    = self::https( $data['homepage'] ?? '' );
		$updated = strtotime( self::text( $data['last_updated'] ?? '' ) );

		return array(
			'version'           => $version,
			'package'           => $package,
			'homepage'          => '' !== $home ? $home : self::HOMEPAGE,
			'tested'            => self::number( $data['tested'] ?? '' ),
			'requires'          => self::number( $data['requires'] ?? '' ),
			'requires_php'      => self::number( $data['requires_php'] ?? '' ),
			'last_updated'      => false !== $updated ? gmdate( 'Y-m-d H:i:s', $updated ) . ' GMT' : '',
			'short_description' => $short,
			'sections'          => $sections ? $sections : array( 'description' => '<p>' . esc_html( '' !== $short ? $short : 'DROPE Delivery' ) . '</p>' ),
		);
	}

	/** Número de versão: "3.0.1", "3.1.0-beta1" (o build/zip.mjs recusa lançar outro formato). */
	private static function isVersion( $value ): bool {
		return is_string( $value ) && strlen( $value ) <= 40 && 1 === preg_match( '/^\d+(\.\d+){1,3}([+-][0-9A-Za-z][0-9A-Za-z.+-]*)?$/D', $value );
	}

	/** Versão mínima ("8.1", "6.4"); qualquer outra coisa vira ''. */
	private static function number( $value ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		return 1 === preg_match( '/^\d+(\.\d+){0,3}$/D', $value ) ? $value : '';
	}

	private static function text( $value ): string {
		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/** Endereço limpo, só HTTPS (o resto vira ''). */
	private static function https( $url ): string {
		$url = is_string( $url ) ? esc_url_raw( trim( $url ), array( 'https' ) ) : '';
		return str_starts_with( strtolower( $url ), 'https://' ) ? $url : '';
	}

	private static function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/** Mesmo domínio ou subdomínio (www.dropestore.com e downloads.dropestore.com valem para dropestore.com). */
	private static function sameDomain( string $url, string $host ): bool {
		$own  = self::host( $url );
		$base = preg_replace( '/^www\./', '', $host );
		return '' !== $own && ( $own === $base || str_ends_with( $own, '.' . $base ) );
	}

	/** Endereço final depois dos redirecionamentos ('' numa resposta imitada). */
	private static function finalUrl( array $response ): string {
		$http = $response['http_response'] ?? null;
		$raw  = $http instanceof \WP_HTTP_Requests_Response ? $http->get_response_object() : null;
		return is_object( $raw ) && is_string( $raw->url ?? null ) ? $raw->url : '';
	}
}
