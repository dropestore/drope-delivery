<?php
/**
 * Modelos (templates) PHP da loja, que o tema pode substituir.
 *
 * Ordem de busca para "views/app.php":
 *   1. <tema filho>/drope-delivery/views/app.php
 *   2. <tema>/drope-delivery/views/app.php
 *   3. drope-delivery/templates/views/app.php (o do plugin)
 *
 * Filtro drope_delivery_template (caminho, nome) para trocar por outro.
 * Ao substituir, copie o arquivo do plugin e mantenha as classes dd-* e os
 * atributos dd-* (são eles que ligam o JavaScript da loja).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

defined( 'ABSPATH' ) || exit;

final class Templates {

	/** @var array<string, string> */
	private static array $located = array();

	public static function locate( string $name ): string {
		$name = ltrim( str_replace( '\\', '/', $name ), '/' );
		if ( str_contains( $name, '..' ) ) {
			return '';
		}
		if ( ! isset( self::$located[ $name ] ) ) {
			$file = locate_template( array( 'drope-delivery/' . $name ), false, false );
			if ( ! $file ) {
				$file = DROPE_DELIVERY_DIR . 'templates/' . $name;
			}
			/**
			 * Arquivo de um modelo da loja.
			 *
			 * @param string $file caminho completo
			 * @param string $name nome relativo (ex.: views/app.php)
			 */
			self::$located[ $name ] = (string) apply_filters( 'drope_delivery_template', $file, $name );
		}
		return self::$located[ $name ];
	}

	/** Desenha o modelo e devolve o HTML. */
	public static function render( string $name, array $vars = array() ): string {
		ob_start();
		self::part( $name, $vars );
		return (string) ob_get_clean();
	}

	/** Desenha o modelo direto na saída. */
	public static function part( string $name, array $vars = array() ): void {
		$file = self::locate( $name );
		if ( '' === $file || ! is_readable( $file ) ) {
			return;
		}
		( static function ( string $__file, array $__vars ): void {
			extract( $__vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
			include $__file;
		} )( $file, $vars );
	}
}
