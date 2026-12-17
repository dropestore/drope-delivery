<?php
/**
 * Extensões do DROPE Delivery: o PRO, os addons oficiais e addons de terceiros.
 *
 * Uma extensão é um plugin comum do WordPress que, no gancho
 * "drope_delivery_loaded", se apresenta ao núcleo:
 *
 *   add_action( 'drope_delivery_loaded', function () {
 *       \DropeDelivery\Core\Extensions::register( 'minha-extensao', array(
 *           'name'     => 'Minha extensão',
 *           'version'  => '1.0.0',
 *           'file'     => __FILE__,
 *           'requires' => '3.0.0',                   // versão mínima do DROPE Delivery
 *           'modules'  => array( 'meu_recurso' ),    // recursos que ela libera
 *           'licensed' => fn () => true,             // libera os recursos?
 *           'script'   => plugins_url( 'assets/admin/addon.js', __FILE__ ),  // telas no painel
 *           'style'    => null,
 *           'migrations' => array( 1 => fn () => ... ),  // banco próprio (versões em ordem)
 *       ) );
 *   } );
 *
 * Veja docs/extensoes.md para o guia completo.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

use DropeDelivery\Database\Migrator;

defined( 'ABSPATH' ) || exit;

final class Extensions {

	/** @var array<string, array<string, mixed>> */
	private static array $items = array();

	/** @var array<string, string> extensões recusadas → motivo (aviso no painel) */
	private static array $rejected = array();

	private static bool $booted = false;

	/** @var array<string, bool> licença já conferida nesta requisição ("site:id" → liberada?) */
	private static array $licensedMemo = array();

	/**
	 * Registra uma extensão. Devolve false se ela pede uma versão mais nova do núcleo.
	 */
	public static function register( string $id, array $args ): bool {
		$id = sanitize_key( $id );
		if ( '' === $id ) {
			return false;
		}

		$ext = array_merge(
			array(
				'id'         => $id,
				'name'       => $id,
				'version'    => '0.0.0',
				'file'       => '',
				'requires'   => '0.0.0',
				'author'     => '',
				'url'        => '',
				'modules'    => array(),
				'licensed'   => true,
				'script'     => null,
				'style'      => null,
				'migrations' => array(),
				'tables'     => '',
				'official'   => false,
			),
			$args
		);
		$ext['tables'] = self::tablePrefix( $ext['tables'], (string) $ext['name'] );

		if ( version_compare( DROPE_DELIVERY_VERSION, (string) $ext['requires'], '<' ) ) {
			self::$rejected[ $id ] = sprintf(
				'%1$s precisa do DROPE Delivery %2$s ou mais novo (este site tem o %3$s). Atualize o DROPE Delivery.',
				$ext['name'],
				$ext['requires'],
				DROPE_DELIVERY_VERSION
			);
			return false;
		}

		self::$items[ $id ] = $ext;
		self::forgetLicenses( $id );

		if ( self::$booted ) {
			self::activate( $ext );
		}
		return true;
	}

	/** Liga os recursos licenciados e prepara o banco de cada extensão. */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		foreach ( self::$items as $ext ) {
			self::activate( $ext );
		}

		// O cache muda de marca quando uma extensão liga, desliga ou a licença muda.
		// A licença salva vale na hora: a memória de licensed() esquece antes do cache.
		add_action( 'drope_licensing_changed', array( self::class, 'forgetLicenses' ), 5, 0 );
		Cache::hooks();

		if ( ! empty( self::$rejected ) ) {
			add_action( 'admin_notices', array( self::class, 'rejectedNotice' ) );
		}
	}

	private static function activate( array $ext ): void {
		if ( ! empty( $ext['migrations'] ) && is_array( $ext['migrations'] ) ) {
			Migrator::run( $ext['id'], $ext['migrations'] );
		}

		if ( self::licensed( $ext['id'] ) && ! empty( $ext['modules'] ) ) {
			Modules::enable( (array) $ext['modules'] );
		}
	}

	/**
	 * A extensão está registrada e com a licença válida? A resposta fica para a
	 * requisição (por site): o cache, os recursos e as telas perguntam muitas
	 * vezes. Esquece quando a extensão se registra de novo e quando uma licença
	 * é salva (drope_licensing_changed).
	 */
	public static function licensed( string $id ): bool {
		$ext = self::$items[ $id ] ?? null;
		if ( ! $ext ) {
			return false;
		}
		$key = get_current_blog_id() . ':' . $id;
		if ( ! array_key_exists( $key, self::$licensedMemo ) ) {
			$licensed = $ext['licensed'];
			if ( is_callable( $licensed ) ) {
				try {
					$licensed = (bool) call_user_func( $licensed );
				} catch ( \Throwable $e ) {
					$licensed = false;
				}
			}
			self::$licensedMemo[ $key ] = (bool) $licensed;
		}
		return self::$licensedMemo[ $key ];
	}

	/**
	 * Esquece as licenças já conferidas (de uma extensão ou de todas): a próxima
	 * pergunta confere de novo.
	 *
	 * @param mixed $id id da extensão; vazio = todas
	 */
	public static function forgetLicenses( $id = '' ): void {
		if ( ! is_string( $id ) || '' === $id ) {
			self::$licensedMemo = array();
			return;
		}
		foreach ( array_keys( self::$licensedMemo ) as $key ) {
			if ( str_ends_with( (string) $key, ':' . $id ) ) {
				unset( self::$licensedMemo[ $key ] );
			}
		}
	}

	/**
	 * Tabela de uma extensão pelo nome sem o prefixo do site
	 * ("minha_ext_visitas" → "wp_minha_ext_visitas"), quando o nome começa pelo
	 * "tables" que alguma extensão registrou. null: não é tabela de extensão.
	 * É o que deixa as regras exists e unique do Validator usarem as tabelas
	 * da extensão (as do núcleo continuam pelo DB::table, com "drope_").
	 */
	public static function table( string $name ): ?string {
		if ( ! preg_match( '/^[a-z0-9_]{1,64}$/', $name ) ) {
			return null;
		}
		foreach ( self::$items as $ext ) {
			$prefix = (string) ( $ext['tables'] ?? '' );
			if ( '' !== $prefix && strlen( $name ) > strlen( $prefix ) && str_starts_with( $name, $prefix ) ) {
				global $wpdb;
				return $wpdb->prefix . $name;
			}
		}
		return null;
	}

	/**
	 * Começo do nome das tabelas de uma extensão ('tables' do registro, sem o
	 * prefixo do site): letra minúscula no início, letras, números e "_", e "_"
	 * no fim ("minha_ext_"). Recusado (fica sem): o começo das tabelas do DROPE
	 * Delivery ("drope") e o que pegaria uma tabela do WordPress ("term_" pegaria
	 * term_taxonomy). Começar por letra impede chegar nas tabelas de outro site
	 * da rede (wp_2_...).
	 *
	 * @param mixed $prefix
	 */
	private static function tablePrefix( $prefix, string $name ): string {
		if ( null === $prefix || '' === $prefix ) {
			return '';
		}
		$prefix = is_string( $prefix ) ? $prefix : '';
		$ok     = 1 === preg_match( '/^[a-z][a-z0-9_]{1,38}_$/', $prefix ) && ! str_starts_with( $prefix, 'drope' );
		if ( $ok ) {
			global $wpdb;
			// As do site e as da rede (mesmo num site sem rede: ele pode virar uma).
			foreach ( array_merge( (array) $wpdb->tables( 'all', false ), (array) $wpdb->ms_global_tables, (array) $wpdb->old_tables ) as $table ) {
				if ( str_starts_with( (string) $table, $prefix ) ) {
					$ok = false;
					break;
				}
			}
		}
		if ( ! $ok ) {
			_doing_it_wrong(
				__CLASS__ . '::register',
				esc_html( sprintf( '%s: "tables" precisa ser o começo do nome das tabelas da extensão, como "minha_ext_" (letra no início, "_" no fim; sem "drope" e sem pegar tabela do WordPress). Ficou sem.', $name ) ),
				'3.0.0'
			);
			return '';
		}
		return $prefix;
	}

	/** As extensões já subiram (recursos ligados)? */
	public static function booted(): bool {
		return self::$booted;
	}

	public static function has( string $id ): bool {
		return isset( self::$items[ $id ] );
	}

	public static function get( string $id ): ?array {
		return self::$items[ $id ] ?? null;
	}

	/** @return array<string, array<string, mixed>> */
	public static function all(): array {
		return self::$items;
	}

	/** Scripts e estilos das extensões para o painel (na ordem do registro). */
	public static function panelAssets(): array {
		$out = array();
		foreach ( self::$items as $ext ) {
			if ( empty( $ext['script'] ) && empty( $ext['style'] ) ) {
				continue;
			}
			$out[] = array(
				'id'      => $ext['id'],
				'version' => (string) $ext['version'],
				'script'  => $ext['script'] ? esc_url_raw( (string) $ext['script'] ) : null,
				'style'   => $ext['style'] ? esc_url_raw( (string) $ext['style'] ) : null,
			);
		}

		/**
		 * Scripts e estilos extras no painel.
		 *
		 * @param array $out lista de { id, version, script, style }
		 */
		return (array) apply_filters( 'drope_delivery_panel_assets', $out );
	}

	public static function rejected(): array {
		return self::$rejected;
	}

	public static function rejectedNotice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		foreach ( self::$rejected as $message ) {
			echo '<div class="notice notice-warning"><p><strong>DROPE Delivery</strong>: ' . esc_html( $message ) . '</p></div>';
		}
	}
}
