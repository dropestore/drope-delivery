<?php
/**
 * Acesso ao banco: tabelas próprias (prefixo do site + "drope_"), transações
 * e gravação segura.
 *
 * Todas as tabelas do DROPE Delivery ficam no prefixo do site atual, então no
 * multisite cada loja tem as suas (wp_2_drope_orders, wp_3_drope_orders...).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Database;

defined( 'ABSPATH' ) || exit;

final class DB {

	/** Prefixo das tabelas do plugin, depois do prefixo do site. */
	public const PREFIX = 'drope_';

	/** Profundidade de transações abertas (aninhadas viram SAVEPOINT). */
	private static int $depth = 0;

	/** @var list<array{0:int, 1:callable}> tarefas para depois do commit (nível, tarefa) */
	private static array $afterCommit = array();

	public static function wpdb(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	/**
	 * Nome completo da tabela: "orders" → "wp_drope_orders".
	 * Aceita só nomes simples (letras, números e _).
	 */
	public static function table( string $name ): string {
		if ( ! preg_match( '/^[a-z0-9_]+$/', $name ) ) {
			throw new DatabaseException( 'Nome de tabela inválido.' );
		}
		return self::wpdb()->prefix . self::PREFIX . $name;
	}

	/** Começa uma consulta: DB::query('orders')->where('status', 'novo')->get(). */
	public static function query( string $table, string $alias = '' ): Query {
		return new Query( $table, $alias );
	}

	/** Data/hora atual em UTC no formato do MySQL. */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Roda $callback dentro de uma transação. Erro (exceção) desfaz tudo.
	 * Transação dentro de transação vira SAVEPOINT.
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function transaction( callable $callback ) {
		$wpdb = self::wpdb();
		$level = self::$depth;

		if ( 0 === $level ) {
			$wpdb->query( 'START TRANSACTION' );
		} else {
			$wpdb->query( 'SAVEPOINT drope_sp' . absint( $level ) ); // $level: contador interno de transações aninhadas (inteiro).
		}
		++self::$depth;

		try {
			$result = $callback();
			--self::$depth;

			if ( 0 === $level ) {
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					self::$afterCommit = array();
					throw new DatabaseException( 'Falha ao confirmar a transação: ' . $wpdb->last_error );
				}
				self::runAfterCommit();
			} else {
				$wpdb->query( 'RELEASE SAVEPOINT drope_sp' . absint( $level ) );
			}

			return $result;
		} catch ( \Throwable $e ) {
			--self::$depth;

			if ( 0 === $level ) {
				$wpdb->query( 'ROLLBACK' );
			} else {
				$wpdb->query( 'ROLLBACK TO SAVEPOINT drope_sp' . absint( $level ) );
			}
			// O que foi agendado dentro do trecho desfeito não acontece.
			self::$afterCommit = array_values(
				array_filter( self::$afterCommit, static fn ( array $job ): bool => $job[0] <= $level )
			);

			throw $e;
		}
	}

	/**
	 * Roda $callback depois que a transação atual for gravada (na hora, se não
	 * houver transação). Se a transação for desfeita, não roda. Use para
	 * ganchos, tempo real e filas: ninguém fica sabendo de um pedido que não existe.
	 */
	public static function afterCommit( callable $callback ): void {
		if ( 0 === self::$depth ) {
			$callback();
			return;
		}
		self::$afterCommit[] = array( self::$depth, $callback );
	}

	private static function runAfterCommit(): void {
		while ( ! empty( self::$afterCommit ) ) {
			$jobs              = self::$afterCommit;
			self::$afterCommit = array();
			foreach ( $jobs as $job ) {
				try {
					( $job[1] )();
				} catch ( \Throwable $e ) {
					// Uma tarefa com erro não impede as outras (o pedido já foi gravado).
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
						error_log( '[DROPE Delivery] Erro depois do commit: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() );
					}
					do_action( 'drope_delivery_after_commit_exception', $e );
				}
			}
		}
	}

	public static function inTransaction(): bool {
		return self::$depth > 0;
	}

	/**
	 * Executa SQL já preparado e lança exceção se o banco reclamar.
	 * Use sempre $wpdb->prepare() (ou o Query) para montar o SQL.
	 */
	public static function statement( string $sql ): int {
		$wpdb = self::wpdb();
		$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- recebe SQL já preparado.

		if ( false === $result || '' !== $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new DatabaseException( 'Erro no banco de dados: ' . $wpdb->last_error );
		}

		return (int) $result;
	}

	/** SELECT já preparado → lista de linhas (arrays associativos). */
	public static function select( string $sql ): array {
		$wpdb = self::wpdb();
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- recebe SQL já preparado.

		if ( '' !== $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new DatabaseException( 'Erro no banco de dados: ' . $wpdb->last_error );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Escapa um valor para SQL (usado pelo Query). Inteiros e floats vão sem
	 * aspas; null vira NULL; bool vira 0/1; o resto vira string escapada.
	 */
	public static function literal( $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) ) {
			// Ponto decimal sempre (independe do locale do servidor).
			return is_finite( $value ) ? rtrim( rtrim( sprintf( '%.10F', $value ), '0' ), '.' ) : '0';
		}
		if ( $value instanceof \DateTimeInterface ) {
			$value = ( new \DateTimeImmutable( '@' . $value->getTimestamp() ) )->format( 'Y-m-d H:i:s' );
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			$value = wp_json_encode( $value );
		}

		return "'" . esc_sql( (string) $value ) . "'";
	}

	/** Valida um identificador (coluna, alias.coluna) e devolve com crases. */
	public static function identifier( string $name ): string {
		$name = trim( $name );

		if ( '*' === $name ) {
			return '*';
		}

		if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(\.([A-Za-z_][A-Za-z0-9_]*|\*))?$/', $name ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new DatabaseException( 'Identificador inválido: ' . $name );
		}

		$parts = explode( '.', $name );

		return implode(
			'.',
			array_map(
				static fn( string $p ): string => '*' === $p ? '*' : '`' . $p . '`',
				$parts
			)
		);
	}

	/** Valores JSON guardados em colunas TEXT: decodifica com segurança. */
	public static function json( $value, $default = array() ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return $default;
		}
		$decoded = json_decode( $value, true );
		return ( JSON_ERROR_NONE === json_last_error() && null !== $decoded ) ? $decoded : $default;
	}
}
