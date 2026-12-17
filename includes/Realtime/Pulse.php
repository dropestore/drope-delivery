<?php
/**
 * Tempo real sem servidor de WebSocket: o "pulso" da loja.
 *
 * A cada pedido novo ou mudança, o plugin regrava um JSON pequeno em
 * uploads/drope-delivery/pulse/:
 *
 *   <segredo>.json        { rev, at, orders }   para o painel (equipe)
 *   o-<segredo>.json      { rev, at, status }   para a página de um pedido
 *
 * O servidor web entrega esses arquivos direto, sem carregar o WordPress.
 * Painel e cliente conferem a cada poucos segundos quase sem custo e só
 * pedem os dados de verdade quando o número muda. Por isso milhares de
 * clientes acompanhando pedidos não viram milhares de PHPs rodando.
 *
 * Sem permissão de escrita (ou com uploads em CDN), o painel usa a rota
 * leve /drope-delivery/v1/pulse.
 *
 * Os nomes dos arquivos são assinaturas HMAC: não dá para adivinhar, e eles
 * não têm dados de clientes.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Realtime;

use DropeDelivery\Database\Counter;
use DropeDelivery\Support\Crypto;

defined( 'ABSPATH' ) || exit;

final class Pulse {

	private const DIR = 'drope-delivery/pulse';

	/** Mudanças desta requisição (gravadas uma vez, no fim). */
	private static bool $dirty = false;

	private static int $newOrders = 0;

	/** @var array<string, array> token do pedido → dados */
	private static array $orders = array();

	private static bool $hooked = false;

	public static function hooks(): void {
		add_action( 'drope_delivery_daily', array( self::class, 'cleanup' ) );
	}

	/**
	 * Algo mudou na loja (pedido novo, etapa, pagamento, abriu/fechou).
	 *
	 * @param bool $newOrder é um pedido novo? (o painel toca o alerta)
	 */
	public static function touch( bool $newOrder = false ): void {
		self::$dirty = true;
		if ( $newOrder ) {
			++self::$newOrders;
		}
		self::deferFlush();
	}

	/**
	 * Mudou um pedido: atualiza o arquivo que a página dele confere.
	 *
	 * @param string $token  token público do pedido
	 * @param array  $data   ex.: ['status' => 'em-entrega'] (nada pessoal)
	 */
	public static function order( string $token, array $data = array() ): void {
		if ( '' === $token ) {
			return;
		}
		self::$orders[ $token ] = $data;
		self::deferFlush();
	}

	private static function deferFlush(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		// Depois do COMMIT e da resposta montada: uma gravação por requisição.
		add_action( 'shutdown', array( self::class, 'flush' ), 5 );
	}

	public static function flush(): void {
		self::$hooked = false;

		if ( self::$dirty ) {
			self::$dirty = false;
			$rev         = self::increment( 'pulse' );
			$orders      = self::$newOrders > 0 ? self::increment( 'pulse_orders', self::$newOrders ) : self::counter( 'pulse_orders' );
			self::$newOrders = 0;

			self::write(
				self::storeFile(),
				array(
					'rev'    => $rev,
					'at'     => time(),
					'orders' => $orders,
				)
			);
		}

		foreach ( self::$orders as $token => $data ) {
			$rev = self::increment( 'pulse_o' );
			self::write(
				self::orderFile( $token ),
				array_merge(
					array(
						'rev' => $rev,
						'at'  => time(),
					),
					$data
				)
			);
		}
		self::$orders = array();
	}

	/** Estado atual (rota da REST, quando o arquivo não está acessível). */
	public static function current(): array {
		return array(
			'rev'    => self::counter( 'pulse' ),
			'at'     => time(),
			'orders' => self::counter( 'pulse_orders' ),
		);
	}

	/** URL pública do pulso da loja (para o painel). Null se a pasta não tem escrita. */
	public static function storeUrl(): ?string {
		$file = self::storeFile();
		if ( ! file_exists( $file['path'] ) ) {
			// Primeiro acesso: cria com o estado atual.
			if ( ! self::write( $file, self::current() ) ) {
				return null;
			}
		}
		return $file['url'];
	}

	/**
	 * URL pública do pulso de um pedido (para a página de acompanhamento).
	 * Vale também para o arquivo que esta requisição ainda vai gravar (no fim dela).
	 */
	public static function orderUrl( string $token ): ?string {
		$file = self::orderFile( $token );
		if ( '' === $token || null === self::base() ) {
			return null;
		}
		return isset( self::$orders[ $token ] ) || file_exists( $file['path'] ) ? $file['url'] : null;
	}

	// ── Arquivos ────────────────────────────────────────────────────────────

	/** @return array{path:string, url:string}|null */
	private static function base(): ?array {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}
		return array(
			'path' => trailingslashit( $uploads['basedir'] ) . self::DIR,
			'url'  => trailingslashit( $uploads['baseurl'] ) . self::DIR,
		);
	}

	/** @return array{path:string, url:string} */
	private static function storeFile(): array {
		$base = self::base();
		$name = substr( Crypto::sign( 'store:' . get_current_blog_id(), 'pulse' ), 0, 32 ) . '.json';
		return array(
			'path' => ( $base['path'] ?? '' ) . '/' . $name,
			'url'  => ( $base['url'] ?? '' ) . '/' . $name,
		);
	}

	/** @return array{path:string, url:string} */
	private static function orderFile( string $token ): array {
		$base = self::base();
		$name = 'o-' . substr( Crypto::sign( 'order:' . $token, 'pulse' ), 0, 32 ) . '.json';
		return array(
			'path' => ( $base['path'] ?? '' ) . '/' . $name,
			'url'  => ( $base['url'] ?? '' ) . '/' . $name,
		);
	}

	/** Grava de forma atômica (arquivo temporário + rename): leitor nunca vê meio JSON. */
	private static function write( array $file, array $data ): bool {
		$base = self::base();
		if ( null === $base || '' === $file['path'] ) {
			return false;
		}
		if ( ! is_dir( $base['path'] ) && ! wp_mkdir_p( $base['path'] ) ) {
			return false;
		}
		if ( ! file_exists( $base['path'] . '/index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $base['path'] . '/index.php', "<?php\n// Silêncio.\n" );
		}

		$tmp = $file['path'] . '.' . wp_generate_password( 8, false ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $tmp, (string) wp_json_encode( $data ), LOCK_EX ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp, $file['path'] ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}

	/** Apaga pulsos de pedidos parados há mais de 3 dias. */
	public static function cleanup(): void {
		$base = self::base();
		if ( null === $base || ! is_dir( $base['path'] ) ) {
			return;
		}
		$limit = time() - 3 * DAY_IN_SECONDS;
		foreach ( (array) glob( $base['path'] . '/o-*.json' ) as $path ) {
			if ( is_string( $path ) && filemtime( $path ) < $limit ) {
				wp_delete_file( $path );
			}
		}
		foreach ( (array) glob( $base['path'] . '/*.tmp' ) as $path ) {
			if ( is_string( $path ) && filemtime( $path ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $path );
			}
		}
	}

	public static function increment( string $name, int $by = 1 ): int {
		return Counter::next( $name, $by );
	}

	public static function counter( string $name ): int {
		return Counter::get( $name );
	}
}
