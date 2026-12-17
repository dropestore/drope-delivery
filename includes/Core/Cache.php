<?php
/**
 * Cache com versões por grupo (cardápio, loja, relatórios...).
 *
 * Em vez de apagar chave por chave, cada grupo tem um número de versão:
 * Cache::bump('catalog') muda a versão e tudo do grupo fica velho na hora.
 * As entradas antigas somem sozinhas pela validade.
 *
 * Cada grupo guarda a versão numa opção própria (drope_delivery_cache_v_{grupo})
 * e o bump grava um número aleatório novo, nunca "+1": dois processos mudando
 * grupos diferentes ao mesmo tempo não desfazem um o bump do outro (antes o
 * vetor inteiro era regravado com o que o processo leu no começo), e um
 * processo que leu a versão há muito tempo nunca volta a um número que outro
 * processo já usou para guardar uma leitura velha. Sem cache de objetos
 * persistente a opção vem com o site (autoload, sem consulta a mais); com ele,
 * cada grupo tem a sua chave no cache (o alloptions, um vetor só, teria a
 * mesma corrida).
 *
 * Usa o cache de objetos persistente (Redis/Memcached) quando existe; sem
 * ele, transients (banco). Dentro da mesma requisição, memória.
 *
 * A chave também leva a marca do que está ligado (extensões, versões,
 * licenças e recursos): ligar, desligar ou atualizar o PRO ou uma extensão, ou
 * a licença mudar, já usa um cache novo, sem esperar a validade. Ligar e
 * desligar plugins do DROPE e a licença mudar também limpam as páginas da loja
 * nos plugins de cache de página (bump do cardápio).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

defined( 'ABSPATH' ) || exit;

final class Cache {

	/** Prefixo da opção com a versão de cada grupo (até a 3.0 era um vetor só, drope_delivery_cache_versions). */
	public const VERSION_PREFIX = 'drope_delivery_cache_v_';

	private const GROUP = 'drope_delivery';

	/** Última situação vista de cada licença (só limpa as páginas quando muda). */
	private const LICENSES = 'drope_delivery_license_seen';

	/** @var array<int, string> marca do que está ligado, por site */
	private static array $stamps = array();

	private static bool $stamping = false;

	/** @var array<string, mixed> */
	private static array $memo = array();

	/** @var array<int, array<string, int>> versão de cada grupo já lida, por site */
	private static array $versions = array();

	/**
	 * Devolve do cache ou calcula, guarda e devolve.
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function remember( string $group, string $key, int $ttl, callable $callback ) {
		$full = self::key( $group, $key );

		if ( array_key_exists( $full, self::$memo ) ) {
			return self::$memo[ $full ];
		}

		$found = false;
		$value = self::read( $full, $found );
		if ( ! $found ) {
			$value = $callback();
			self::write( $full, $value, $ttl );
		}

		self::$memo[ $full ] = $value;
		return $value;
	}

	public static function forget( string $group, string $key ): void {
		$full = self::key( $group, $key );
		unset( self::$memo[ $full ] );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $full, self::GROUP );
		} else {
			delete_transient( self::transientName( $full ) );
		}
	}

	/** Invalida o grupo inteiro (ex.: produto salvo → bump('catalog')). */
	public static function bump( string $group ): void {
		$blog    = get_current_blog_id();
		$current = self::version( $group );
		do {
			$next = random_int( 1, PHP_INT_MAX );
		} while ( $next === $current );

		self::$versions[ $blog ][ $group ] = $next;
		self::$memo                        = array();
		self::$stamps                      = array();

		// Só a linha deste grupo. Com cache de objetos persistente, sem autoload (veja o topo).
		update_option( self::optionName( $group ), $next, ! wp_using_ext_object_cache() );

		/**
		 * Um grupo do cache mudou (plugins de cache de página podem limpar aqui).
		 *
		 * @param string $group
		 */
		do_action( 'drope_delivery_cache_bumped', $group );
	}

	/** Versão atual do grupo (0 = nunca mudou; serve para montar chaves e ETags). */
	public static function version( string $group ): int {
		$blog = get_current_blog_id();
		if ( ! isset( self::$versions[ $blog ][ $group ] ) ) {
			self::$versions[ $blog ][ $group ] = (int) get_option( self::optionName( $group ), 0 );
		}
		return self::$versions[ $blog ][ $group ];
	}

	/** Opção que guarda a versão do grupo (o nome do grupo vira chave; nome estranho vira hash). */
	public static function optionName( string $group ): string {
		$slug = sanitize_key( $group );
		if ( '' === $slug || $slug !== $group || strlen( $slug ) > 64 ) {
			$slug = md5( $group );
		}
		return self::VERSION_PREFIX . $slug;
	}

	private static function key( string $group, string $key ): string {
		// "@" antes da versão: nenhuma chave de agora coincide com uma do formato antigo ("grupo:versão").
		return get_current_blog_id() . ':' . $group . '@' . self::version( $group ) . ':' . self::stamp() . ':' . $key;
	}

	/**
	 * Marca curta do que está ligado neste site: extensões registradas (versão e
	 * licença) e recursos ativos. Só fica guardada depois que as extensões
	 * subiram (antes disso a lista ainda está mudando).
	 */
	private static function stamp(): string {
		$blog = get_current_blog_id();
		if ( isset( self::$stamps[ $blog ] ) ) {
			return self::$stamps[ $blog ];
		}
		// Um filtro de recurso que use o cache não pode voltar aqui sem fim.
		if ( self::$stamping ) {
			return '-';
		}
		self::$stamping = true;
		try {
			$parts = array();
			foreach ( Extensions::all() as $id => $ext ) {
				$parts[] = $id . '@' . ( $ext['version'] ?? '' ) . ( Extensions::licensed( (string) $id ) ? '+' : '-' );
			}
			$parts[] = implode( ',', array_keys( array_filter( Modules::map() ) ) );
			$stamp   = substr( md5( implode( '|', $parts ) ), 0, 8 );
		} finally {
			self::$stamping = false;
		}

		if ( Extensions::booted() ) {
			self::$stamps[ $blog ] = $stamp;
		}
		return $stamp;
	}

	// ── Plugins e licenças ──────────────────────────────────────────────────

	public static function hooks(): void {
		add_action( 'activated_plugin', array( self::class, 'pluginToggled' ) );
		add_action( 'deactivated_plugin', array( self::class, 'pluginToggled' ) );
		add_action( 'drope_licensing_changed', array( self::class, 'licenseChanged' ), 10, 2 );
	}

	/**
	 * O PRO ou uma extensão foi ligado ou desligado: as páginas da loja em cache
	 * mostram outra coisa agora.
	 *
	 * @param mixed $plugin pasta/arquivo.php
	 */
	public static function pluginToggled( $plugin ): void {
		if ( ! is_string( $plugin ) || '' === $plugin ) {
			return;
		}
		// O PRO e as extensões da DROPE (pasta drope-delivery*) e as de outros
		// desenvolvedores, que pedem o núcleo no cabeçalho ("Requires Plugins: drope-delivery").
		$ours = str_starts_with( $plugin, 'drope-delivery' );
		if ( ! $ours && ! str_contains( $plugin, '..' ) && function_exists( 'get_file_data' ) && is_readable( WP_PLUGIN_DIR . '/' . $plugin ) ) {
			$header = get_file_data( WP_PLUGIN_DIR . '/' . $plugin, array( 'requires' => 'Requires Plugins' ) );
			$ours   = in_array( 'drope-delivery', array_map( 'trim', explode( ',', strtolower( (string) ( $header['requires'] ?? '' ) ) ) ), true );
		}
		if ( $ours ) {
			self::bump( 'catalog' );
		}
	}

	/**
	 * A licença de um plugin pago foi salva: só limpa quando a situação mudou
	 * (a conferência diária salva a mesma situação).
	 *
	 * @param mixed $slug
	 * @param mixed $status
	 */
	public static function licenseChanged( $slug, $status ): void {
		$slug = sanitize_key( (string) $slug );
		$seen = get_option( self::LICENSES, array() );
		$seen = is_array( $seen ) ? $seen : array();
		if ( '' === $slug || ( $seen[ $slug ] ?? null ) === (string) $status ) {
			return;
		}
		$seen[ $slug ] = (string) $status;
		update_option( self::LICENSES, $seen, false );
		self::bump( 'catalog' );
	}

	private static function read( string $full, bool &$found ) {
		if ( wp_using_ext_object_cache() ) {
			$value = wp_cache_get( $full, self::GROUP, false, $found );
			return $found ? $value : null;
		}
		$value = get_transient( self::transientName( $full ) );
		if ( false === $value ) {
			$found = false;
			return null;
		}
		$found = true;
		// Guardamos embrulhado para diferenciar "false" de "não achou".
		return is_array( $value ) && array_key_exists( 'v', $value ) ? $value['v'] : $value;
	}

	private static function write( string $full, $value, int $ttl ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $full, $value, self::GROUP, $ttl );
			return;
		}
		set_transient( self::transientName( $full ), array( 'v' => $value ), $ttl );
	}

	private static function transientName( string $full ): string {
		return 'drope_c_' . md5( $full );
	}
}
