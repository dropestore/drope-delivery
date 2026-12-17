<?php
/**
 * Arquivos gerados pelo build (Vite): acha a entrada pelo manifest.json.
 *
 * Os nomes têm hash (app-3f9a1c.js), então o navegador nunca usa cópia velha
 * depois de uma atualização. Extensões usam o mesmo helper:
 *
 *   $assets = \DropeDelivery\Admin\Assets::entry( __DIR__ . '/assets/admin', plugins_url( 'assets/admin', __FILE__ ) );
 *   Extensions::register( 'meu-addon', array( 'script' => $assets['js'], 'style' => $assets['css'], ... ) );
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin;

defined( 'ABSPATH' ) || exit;

final class Assets {

	/** @var array<string, array> */
	private static array $cache = array();

	/**
	 * Entrada do build em $dir.
	 *
	 * @param string      $dir  pasta com o manifest.json
	 * @param string      $url  URL da mesma pasta
	 * @param string|null $name nome da entrada (padrão: a primeira com isEntry)
	 * @return array{js:?string, css:?string, preload:string[]}
	 */
	public static function entry( string $dir, string $url, ?string $name = null ): array {
		$dir = untrailingslashit( $dir );
		$url = untrailingslashit( $url );
		$key = $dir . '|' . $name;
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}

		$out      = array(
			'js'      => null,
			'css'     => null,
			'preload' => array(),
		);
		$manifest = self::manifest( $dir );

		$entry = null;
		foreach ( $manifest as $src => $chunk ) {
			if ( empty( $chunk['isEntry'] ) ) {
				continue;
			}
			if ( null === $name || ( $chunk['name'] ?? '' ) === $name || $src === $name ) {
				$entry = $chunk;
				break;
			}
		}

		if ( null === $entry ) {
			// Build antigo sem manifest: nomes fixos.
			if ( file_exists( $dir . '/app.js' ) ) {
				$out['js']  = $url . '/app.js';
				$out['css'] = file_exists( $dir . '/app.css' ) ? $url . '/app.css' : null;
			}
			return self::$cache[ $key ] = $out;
		}

		$out['js'] = $url . '/' . ltrim( (string) $entry['file'], '/' );
		if ( ! empty( $entry['css'][0] ) ) {
			$out['css'] = $url . '/' . ltrim( (string) $entry['css'][0], '/' );
		} elseif ( ! empty( $manifest['style.css']['file'] ) ) {
			// cssCodeSplit: false → um CSS só, registrado à parte.
			$out['css'] = $url . '/' . ltrim( (string) $manifest['style.css']['file'], '/' );
		}
		foreach ( (array) ( $entry['imports'] ?? array() ) as $import ) {
			if ( ! empty( $manifest[ $import ]['file'] ) ) {
				$out['preload'][] = $url . '/' . ltrim( (string) $manifest[ $import ]['file'], '/' );
			}
		}

		return self::$cache[ $key ] = $out;
	}

	private static function manifest( string $dir ): array {
		foreach ( array( $dir . '/manifest.json', $dir . '/.vite/manifest.json' ) as $file ) {
			if ( is_readable( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$data = json_decode( (string) file_get_contents( $file ), true );
				return is_array( $data ) ? $data : array();
			}
		}
		return array();
	}
}
