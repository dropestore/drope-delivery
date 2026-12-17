<?php
/**
 * Contadores atômicos (número do pedido, pulso do tempo real...).
 *
 * Um UPDATE com LAST_INSERT_ID() soma e devolve o novo valor numa operação
 * só: dois pedidos chegando no mesmo milissegundo nunca recebem o mesmo
 * número.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Database;

defined( 'ABSPATH' ) || exit;

final class Counter {

	/** Soma $by e devolve o novo valor. */
	public static function next( string $name, int $by = 1 ): int {
		$wpdb  = DB::wpdb();
		$table = DB::table( 'counters' );
		$ok    = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `$table` (`name`, `value`) VALUES (%s, LAST_INSERT_ID(%d))
				ON DUPLICATE KEY UPDATE `value` = LAST_INSERT_ID(`value` + %d)",
				$name,
				$by,
				$by
			)
		);
		if ( false === $ok ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new DatabaseException( 'Erro no contador: ' . $wpdb->last_error );
		}
		return (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
	}

	public static function get( string $name ): int {
		return (int) DB::query( 'counters' )->where( 'name', $name )->value( 'value' );
	}

	/** Ajusta para no mínimo $value (nunca volta para trás). */
	public static function atLeast( string $name, int $value ): void {
		$wpdb  = DB::wpdb();
		$table = DB::table( 'counters' );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `$table` (`name`, `value`) VALUES (%s, %d)
				ON DUPLICATE KEY UPDATE `value` = GREATEST(`value`, %d)",
				$name,
				$value,
				$value
			)
		);
	}
}
