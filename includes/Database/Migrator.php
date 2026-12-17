<?php
/**
 * Atualiza o banco do DROPE Delivery (e das extensões) sem intervenção.
 *
 * Cada fonte ("core", "drope-delivery-pro", "meu-addon"...) tem a sua versão
 * de banco guardada na opção drope_delivery_schema. A conferência é uma
 * leitura de opção em cache, então roda em toda requisição sem custo.
 *
 * Multisite: as tabelas são por site, e cada site se atualiza na primeira
 * visita depois de uma atualização do plugin (sem varrer a rede inteira).
 *
 * Só uma requisição migra por vez (trava com validade).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Database;

use DropeDelivery\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

final class Migrator {

	public const OPTION = 'drope_delivery_schema';
	private const LOCK  = 'drope_delivery_migration_lock';

	/** Banco do núcleo atrasado? Atualiza. */
	public static function maybeUpgrade(): void {
		$state = self::state();
		if ( (int) ( $state['core'] ?? 0 ) >= Schema::VERSION ) {
			return;
		}
		self::upgrade();
	}

	/** Cria/atualiza as tabelas do núcleo e roda as migrações de dados pendentes. */
	public static function upgrade(): bool {
		if ( ! self::lock() ) {
			return false;
		}

		try {
			$from = (int) ( self::state()['core'] ?? 0 );

			Schema::install();

			foreach ( Schema::migrations() as $version => $migration ) {
				if ( $version > $from && $version <= Schema::VERSION ) {
					call_user_func( $migration );
				}
			}

			Capabilities::install();
			self::save( 'core', Schema::VERSION );

			/**
			 * O banco do núcleo foi criado ou atualizado.
			 *
			 * @param int $from versão anterior (0 = instalação nova)
			 * @param int $to
			 */
			do_action( 'drope_delivery_schema_upgraded', $from, Schema::VERSION );
			return true;
		} catch ( \Throwable $e ) {
			self::report( 'core', $e );
			return false;
		} finally {
			self::unlock();
		}
	}

	/**
	 * Migrações de uma extensão: array versão (int) => callable, aplicadas em ordem.
	 * Cada uma roda uma vez por site.
	 */
	public static function run( string $source, array $migrations ): void {
		$source = sanitize_key( $source );
		if ( '' === $source || empty( $migrations ) ) {
			return;
		}

		ksort( $migrations, SORT_NUMERIC );
		$target  = (int) array_key_last( $migrations );
		$current = (int) ( self::state()[ $source ] ?? 0 );
		if ( $current >= $target ) {
			return;
		}

		if ( ! self::lock() ) {
			return;
		}

		try {
			foreach ( $migrations as $version => $migration ) {
				$version = (int) $version;
				if ( $version <= $current ) {
					continue;
				}
				if ( is_callable( $migration ) ) {
					call_user_func( $migration );
				} elseif ( is_string( $migration ) || is_array( $migration ) ) {
					// SQL de CREATE TABLE para o dbDelta.
					Schema::delta( (array) $migration );
				}
				self::save( $source, $version );
				$current = $version;
			}
		} catch ( \Throwable $e ) {
			self::report( $source, $e );
		} finally {
			self::unlock();
		}
	}

	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	public static function version( string $source = 'core' ): int {
		return (int) ( self::state()[ $source ] ?? 0 );
	}

	private static function save( string $source, int $version ): void {
		$state            = self::state();
		$state[ $source ] = $version;
		update_option( self::OPTION, $state, true );
	}

	/** Esquece a versão de uma fonte (desinstalação de uma extensão). */
	public static function forget( string $source ): void {
		$state = self::state();
		unset( $state[ sanitize_key( $source ) ] );
		update_option( self::OPTION, $state, true );
	}

	private static function lock(): bool {
		if ( add_option( self::LOCK, (string) time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( self::LOCK, 0 );
		if ( $since && time() - $since > 600 ) {
			update_option( self::LOCK, (string) time(), false );
			return true;
		}
		return false;
	}

	private static function unlock(): void {
		delete_option( self::LOCK );
	}

	private static function report( string $source, \Throwable $e ): void {
		update_option(
			'drope_delivery_migration_error',
			array(
				'source'  => $source,
				'message' => $e->getMessage(),
				'at'      => time(),
			),
			false
		);
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DROPE Delivery] Falha ao atualizar o banco (' . $source . '): ' . $e->getMessage() );
		}
	}
}
