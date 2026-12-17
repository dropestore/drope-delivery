<?php
/**
 * Autoloader PSR-4 do núcleo: DropeDelivery\Foo\Bar → includes/Foo/Bar.php.
 *
 * Sem Composer em tempo de execução: nada de conflito de versão com outros
 * plugins que também trazem um vendor/ próprio.
 *
 * @package DropeDelivery
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'DropeDelivery\\';

		if ( strncmp( $class, $prefix, 13 ) !== 0 ) {
			return;
		}

		$relative = substr( $class, 13 );

		// Só letras, números, _ e \ (nada de ../ vindo de um nome de classe montado).
		if ( ! preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) ) {
			return;
		}

		$file = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);
