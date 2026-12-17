<?php
/**
 * Limite de tentativas (checkout, cupom, login por telefone...).
 *
 * Com cache de objetos persistente (Redis/Memcached) usa o cache; sem ele,
 * usa a tabela drope_throttle com INSERT ... ON DUPLICATE KEY UPDATE (atômico,
 * nada de corrida entre requisições simultâneas).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class RateLimiter {

	/**
	 * Conta uma tentativa. Devolve true se ainda está dentro do limite.
	 *
	 * @param string $key     Ex.: "checkout:ip:1.2.3.4".
	 * @param int    $max     Tentativas permitidas na janela.
	 * @param int    $seconds Tamanho da janela.
	 */
	public static function hit( string $key, int $max, int $seconds ): bool {
		return self::tally( $key, $seconds ) <= $max;
	}

	/**
	 * Conta uma tentativa e devolve quantas já foram nesta janela, com esta
	 * (hit() compara esse número com o limite).
	 *
	 * @param string $key     a mesma chave do hit()
	 * @param int    $seconds tamanho da janela
	 */
	public static function tally( string $key, int $seconds ): int {
		$hash = substr( hash( 'sha256', $key ), 0, 40 );

		if ( wp_using_ext_object_cache() ) {
			$group = 'drope_throttle';
			$count = wp_cache_incr( $hash, 1, $group );
			if ( false === $count ) {
				wp_cache_add( $hash, 0, $group, $seconds );
				$count = (int) wp_cache_incr( $hash, 1, $group );
			}
			return (int) $count;
		}

		$now   = time();
		$reset = $now + $seconds;
		$table = DB::table( 'throttle' );
		$wpdb  = DB::wpdb();

		// Janela vencida recomeça do 1; senão soma. O LAST_INSERT_ID(expr) guarda, só
		// nesta conexão, o número que ESTA tentativa gravou (1 na linha nova, a soma
		// na linha que já existia), e o mysqli_insert_id ($wpdb->insert_id) devolve
		// esse número. Ler a linha depois (SELECT hits) pegaria também a soma de uma
		// tentativa simultânea: com limite 1, duas ao mesmo tempo seriam as duas
		// recusadas (ex.: o mesmo aviso do CRM entregue duas vezes se perderia).
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (`k`, `hits`, `reset_at`) VALUES (%s, LAST_INSERT_ID(1), %d)
				ON DUPLICATE KEY UPDATE
					`hits` = LAST_INSERT_ID(IF(`reset_at` < %d, 1, `hits` + 1)),
					`reset_at` = IF(`reset_at` < %d, %d, `reset_at`)',
				$table,
				$hash,
				$reset,
				$now,
				$now,
				$reset
			)
		);

		$hits = (int) $wpdb->insert_id;
		if ( $hits <= 0 ) {
			// Banco sem LAST_INSERT_ID(expr) (ex.: tradução para SQLite): lê a linha.
			$hits = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT `hits` FROM %i WHERE `k` = %s', $table, $hash ) );
		}

		return $hits;
	}

	/** Zera o contador (ex.: depois de um login certo). */
	public static function clear( string $key ): void {
		$hash = substr( hash( 'sha256', $key ), 0, 40 );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $hash, 'drope_throttle' );
			return;
		}
		DB::query( 'throttle' )->where( 'k', $hash )->delete();
	}

	/** Limpeza das janelas vencidas (cron diário). */
	public static function prune(): void {
		DB::query( 'throttle' )->where( 'reset_at', '<', time() - 3600 )->delete();
	}

	/** IP do cliente (só REMOTE_ADDR: cabeçalhos de proxy podem ser forjados). */
	public static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Sites atrás de proxy confiável (Cloudflare, balanceador) podem trocar o IP aqui.
		 *
		 * @param string $ip IP de REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'drope_delivery_client_ip', $ip );

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}
}
