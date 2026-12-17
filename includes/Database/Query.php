<?php
/**
 * Construtor de consultas enxuto e seguro sobre o $wpdb.
 *
 * - Nomes de coluna passam por validação (DB::identifier) e vão com crases.
 * - Valores sempre escapados (DB::literal); nada de concatenação crua.
 * - whereRaw/selectRaw/orderByRaw aceitam SQL fixo do código, com "?" para
 *   os valores: nunca coloque entrada do usuário no texto do SQL.
 *
 * Exemplo:
 *   DB::query('orders', 'o')
 *     ->leftJoin('customers', 'c', 'c.id', '=', 'o.customer_id')
 *     ->where('o.status', 'novo')
 *     ->whereIn('o.type', ['delivery', 'pickup'])
 *     ->orderBy('o.created_at', 'desc')
 *     ->paginate(20, 1);
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Database;

defined( 'ABSPATH' ) || exit;

final class Query {

	private const OPERATORS = array( '=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE' );

	private string $table;
	private string $alias;

	/** @var string[] */
	private array $columns = array();

	/** @var array<int, array{bool, string}> [é OR?, sql] */
	private array $wheres = array();

	/** @var string[] */
	private array $joins = array();

	/** @var string[] */
	private array $orders = array();

	/** @var string[] */
	private array $groups = array();

	private ?string $having = null;
	private ?int $limit = null;
	private ?int $offset = null;
	private bool $lock = false;

	public function __construct( string $table, string $alias = '' ) {
		$this->table = DB::table( $table );
		if ( '' !== $alias && ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $alias ) ) {
			throw new DatabaseException( 'Alias inválido.' );
		}
		$this->alias = $alias;
	}

	// ── Seleção ─────────────────────────────────────────────────────────────

	public function select( string ...$columns ): self {
		foreach ( $columns as $column ) {
			if ( preg_match( '/^(.+?)\s+as\s+([A-Za-z_][A-Za-z0-9_]*)$/i', trim( $column ), $m ) ) {
				$this->columns[] = DB::identifier( $m[1] ) . ' AS `' . $m[2] . '`';
			} else {
				$this->columns[] = DB::identifier( $column );
			}
		}
		return $this;
	}

	/** SQL fixo do código, com "?" para valores. */
	public function selectRaw( string $sql, array $bindings = array() ): self {
		$this->columns[] = $this->bind( $sql, $bindings );
		return $this;
	}

	// ── Filtros ─────────────────────────────────────────────────────────────

	/**
	 * where('status', 'novo') | where('total', '>=', 1000) | where(fn($q) => ...)
	 *
	 * @param string|\Closure $column
	 */
	public function where( $column, $operator = null, $value = null, bool $or = false ): self {
		if ( $column instanceof \Closure ) {
			$nested = new self( 'counters' ); // tabela qualquer: só usamos os filtros.
			$column( $nested );
			$sql = $nested->compileWheres();
			if ( '' !== $sql ) {
				$this->wheres[] = array( $or, '(' . $sql . ')' );
			}
			return $this;
		}

		if ( func_num_args() === 2 || ( null === $value && ! in_array( strtoupper( (string) $operator ), self::OPERATORS, true ) ) ) {
			$value    = $operator;
			$operator = '=';
		}

		$operator = strtoupper( (string) $operator );
		if ( ! in_array( $operator, self::OPERATORS, true ) ) {
			throw new DatabaseException( 'Operador inválido.' );
		}

		$col = DB::identifier( $column );

		if ( null === $value ) {
			$sql = in_array( $operator, array( '!=', '<>' ), true ) ? "$col IS NOT NULL" : "$col IS NULL";
		} else {
			$sql = "$col $operator " . DB::literal( $value );
		}

		$this->wheres[] = array( $or, $sql );
		return $this;
	}

	public function orWhere( $column, $operator = null, $value = null ): self {
		if ( $column instanceof \Closure ) {
			return $this->where( $column, null, null, true );
		}
		if ( func_num_args() === 2 ) {
			return $this->where( $column, '=', $operator, true );
		}
		return $this->where( $column, $operator, $value, true );
	}

	public function whereIn( string $column, array $values, bool $not = false ): self {
		$values = array_values( array_unique( array_filter( $values, static fn( $v ) => null !== $v ), SORT_REGULAR ) );

		if ( empty( $values ) ) {
			$this->wheres[] = array( false, $not ? '1 = 1' : '1 = 0' );
			return $this;
		}

		$list = implode( ', ', array_map( array( DB::class, 'literal' ), $values ) );
		$this->wheres[] = array( false, DB::identifier( $column ) . ( $not ? ' NOT IN (' : ' IN (' ) . $list . ')' );
		return $this;
	}

	public function whereNotIn( string $column, array $values ): self {
		return $this->whereIn( $column, $values, true );
	}

	public function whereNull( string $column ): self {
		$this->wheres[] = array( false, DB::identifier( $column ) . ' IS NULL' );
		return $this;
	}

	public function whereNotNull( string $column ): self {
		$this->wheres[] = array( false, DB::identifier( $column ) . ' IS NOT NULL' );
		return $this;
	}

	public function whereBetween( string $column, $from, $to ): self {
		$this->wheres[] = array( false, DB::identifier( $column ) . ' BETWEEN ' . DB::literal( $from ) . ' AND ' . DB::literal( $to ) );
		return $this;
	}

	/**
	 * Busca "contém": o método põe os % e escapa o termo. Passe só o texto
	 * ("ana", não "ana%"); % e _ do termo viram letras comuns.
	 */
	public function whereLike( string $column, string $term, bool $or = false ): self {
		$like = '%' . DB::wpdb()->esc_like( $term ) . '%';
		$this->wheres[] = array( $or, DB::identifier( $column ) . ' LIKE ' . DB::literal( $like ) );
		return $this;
	}

	/**
	 * Busca "começa com" (usa o índice da coluna, ao contrário de whereLike).
	 * Mesmo cuidado: passe só o texto, o método escapa e põe o %.
	 */
	public function whereStartsWith( string $column, string $term, bool $or = false ): self {
		$like = DB::wpdb()->esc_like( $term ) . '%';
		$this->wheres[] = array( $or, DB::identifier( $column ) . ' LIKE ' . DB::literal( $like ) );
		return $this;
	}

	/** Busca o mesmo termo em várias colunas (OR entre elas). */
	public function search( array $columns, string $term ): self {
		$term = trim( $term );
		if ( '' === $term || empty( $columns ) ) {
			return $this;
		}
		return $this->where(
			static function ( Query $q ) use ( $columns, $term ) {
				foreach ( array_values( $columns ) as $i => $column ) {
					$q->whereLike( $column, $term, $i > 0 );
				}
			}
		);
	}

	/** SQL fixo do código, com "?" para valores. */
	public function whereRaw( string $sql, array $bindings = array(), bool $or = false ): self {
		$this->wheres[] = array( $or, '(' . $this->bind( $sql, $bindings ) . ')' );
		return $this;
	}

	// ── Junções, ordem, agrupamento ─────────────────────────────────────────

	public function join( string $table, string $alias, string $first, string $operator, string $second, string $type = 'INNER' ): self {
		$type = strtoupper( $type );
		if ( ! in_array( $type, array( 'INNER', 'LEFT', 'RIGHT' ), true ) || ! in_array( $operator, array( '=', '!=', '<', '>', '<=', '>=' ), true ) ) {
			throw new DatabaseException( 'Junção inválida.' );
		}
		if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $alias ) ) {
			throw new DatabaseException( 'Alias inválido.' );
		}
		$this->joins[] = sprintf(
			'%s JOIN `%s` AS `%s` ON %s %s %s',
			$type,
			DB::table( $table ),
			$alias,
			DB::identifier( $first ),
			$operator,
			DB::identifier( $second )
		);
		return $this;
	}

	public function leftJoin( string $table, string $alias, string $first, string $operator, string $second ): self {
		return $this->join( $table, $alias, $first, $operator, $second, 'LEFT' );
	}

	public function orderBy( string $column, string $direction = 'asc' ): self {
		$direction       = 'desc' === strtolower( $direction ) ? 'DESC' : 'ASC';
		$this->orders[] = DB::identifier( $column ) . ' ' . $direction;
		return $this;
	}

	public function latest( string $column = 'created_at' ): self {
		return $this->orderBy( $column, 'desc' );
	}

	public function orderByRaw( string $sql, array $bindings = array() ): self {
		$this->orders[] = $this->bind( $sql, $bindings );
		return $this;
	}

	public function groupBy( string ...$columns ): self {
		foreach ( $columns as $column ) {
			$this->groups[] = DB::identifier( $column );
		}
		return $this;
	}

	public function groupByRaw( string $sql ): self {
		$this->groups[] = $sql;
		return $this;
	}

	public function havingRaw( string $sql, array $bindings = array() ): self {
		$this->having = $this->bind( $sql, $bindings );
		return $this;
	}

	public function limit( int $limit ): self {
		$this->limit = max( 0, $limit );
		return $this;
	}

	public function offset( int $offset ): self {
		$this->offset = max( 0, $offset );
		return $this;
	}

	public function forPage( int $page, int $perPage ): self {
		$page = max( 1, $page );
		return $this->limit( $perPage )->offset( ( $page - 1 ) * $perPage );
	}

	/** SELECT ... FOR UPDATE (use dentro de DB::transaction). */
	public function lockForUpdate(): self {
		$this->lock = true;
		return $this;
	}

	// ── Leitura ─────────────────────────────────────────────────────────────

	/** @return array<int, array<string, mixed>> */
	public function get(): array {
		return DB::select( $this->toSql() );
	}

	public function first(): ?array {
		$rows = ( clone $this )->limit( 1 )->get();
		return $rows[0] ?? null;
	}

	public function find( int $id, string $column = 'id' ): ?array {
		return ( clone $this )->where( '' !== $this->alias ? $this->alias . '.' . $column : $column, $id )->first();
	}

	public function value( string $column ) {
		$row = ( clone $this )->resetColumns()->select( $column )->first();
		if ( null === $row ) {
			return null;
		}
		return reset( $row );
	}

	/** @return array<int|string, mixed> */
	public function pluck( string $column, ?string $key = null ): array {
		$q = ( clone $this )->resetColumns();
		$q->select( $column . ' as v' );
		if ( null !== $key ) {
			$q->select( $key . ' as k' );
		}
		$out = array();
		foreach ( $q->get() as $row ) {
			if ( null !== $key ) {
				$out[ $row['k'] ] = $row['v'];
			} else {
				$out[] = $row['v'];
			}
		}
		return $out;
	}

	public function count( string $column = '*' ): int {
		$expr = '*' === $column ? 'COUNT(*)' : 'COUNT(' . DB::identifier( $column ) . ')';
		$q    = clone $this;
		$q->columns = array( $expr . ' AS aggregate' );
		$q->orders  = array();
		$q->limit   = null;
		$q->offset  = null;

		if ( ! empty( $q->groups ) ) {
			// Contagem de grupos: subconsulta.
			$sql  = 'SELECT COUNT(*) AS aggregate FROM (' . $q->toSql() . ') AS t';
			$rows = DB::select( $sql );
		} else {
			$rows = DB::select( $q->toSql() );
		}

		return (int) ( $rows[0]['aggregate'] ?? 0 );
	}

	public function sum( string $column ) {
		return $this->aggregate( 'SUM', $column );
	}

	/**
	 * Maior valor da coluna, como o banco guarda: número em coluna numérica
	 * ("12" → 12, "12.50" → 12.5), texto nas outras (data "2026-12-16 10:00:00",
	 * código "007"). Sem linhas (ou só NULL): null.
	 *
	 * @return int|float|string|null
	 */
	public function max( string $column ) {
		return $this->aggregate( 'MAX', $column );
	}

	/**
	 * Menor valor da coluna (mesmas regras de max()).
	 *
	 * @return int|float|string|null
	 */
	public function min( string $column ) {
		return $this->aggregate( 'MIN', $column );
	}

	public function avg( string $column ) {
		return $this->aggregate( 'AVG', $column );
	}

	public function exists(): bool {
		$q          = clone $this;
		$q->columns = array( '1' );
		$q->orders  = array();
		return null !== $q->first();
	}

	/**
	 * Paginação no formato do Laravel (o painel já sabe ler):
	 * data, current_page, last_page, per_page, total, from, to.
	 */
	public function paginate( int $perPage = 20, int $page = 1, ?callable $map = null ): array {
		$perPage = max( 1, min( 200, $perPage ) );
		$total   = $this->count();
		$last    = max( 1, (int) ceil( $total / $perPage ) );
		$page    = max( 1, min( $page, $last ) );
		$rows    = ( clone $this )->forPage( $page, $perPage )->get();

		if ( null !== $map ) {
			$rows = array_map( $map, $rows );
		}

		$from = $total > 0 ? ( $page - 1 ) * $perPage + 1 : null;

		return array(
			'data'         => array_values( $rows ),
			'current_page' => $page,
			'last_page'    => $last,
			'per_page'     => $perPage,
			'total'        => $total,
			'from'         => $from,
			'to'           => null === $from ? null : $from + count( $rows ) - 1,
		);
	}

	/**
	 * Percorre a tabela em blocos por id (sem OFFSET: rápido em tabelas grandes).
	 *
	 * @param callable(array<int, array<string, mixed>>):(bool|void) $callback devolva false para parar.
	 */
	public function chunkById( int $size, callable $callback, string $column = 'id' ): void {
		$lastId = 0;
		do {
			$q = clone $this;
			$q->orders = array();
			$rows = $q->where( $column, '>', $lastId )->orderBy( $column, 'asc' )->limit( $size )->get();
			if ( empty( $rows ) ) {
				break;
			}
			if ( false === $callback( $rows ) ) {
				break;
			}
			$lastId = (int) end( $rows )[ str_contains( $column, '.' ) ? substr( $column, strrpos( $column, '.' ) + 1 ) : $column ];
		} while ( count( $rows ) === $size );
	}

	// ── Escrita ─────────────────────────────────────────────────────────────

	/** Insere uma linha e devolve o id. */
	public function insert( array $data ): int {
		if ( empty( $data ) ) {
			throw new DatabaseException( 'Nada para inserir.' );
		}
		$cols = array();
		$vals = array();
		foreach ( $data as $column => $value ) {
			$cols[] = DB::identifier( (string) $column );
			$vals[] = DB::literal( $value );
		}
		DB::statement( sprintf( 'INSERT INTO `%s` (%s) VALUES (%s)', $this->table, implode( ', ', $cols ), implode( ', ', $vals ) ) );
		return (int) DB::wpdb()->insert_id;
	}

	/**
	 * Insere várias linhas de uma vez (mesmas colunas em todas).
	 *
	 * @param array<int, array<string, mixed>> $rows
	 */
	public function insertMany( array $rows ): int {
		$rows = array_values( $rows );
		if ( empty( $rows ) ) {
			return 0;
		}
		$columns = array_keys( $rows[0] );
		$cols    = implode( ', ', array_map( array( DB::class, 'identifier' ), $columns ) );
		$values  = array();
		foreach ( $rows as $row ) {
			$line = array();
			foreach ( $columns as $column ) {
				$line[] = DB::literal( $row[ $column ] ?? null );
			}
			$values[] = '(' . implode( ', ', $line ) . ')';
		}
		return DB::statement( sprintf( 'INSERT INTO `%s` (%s) VALUES %s', $this->table, $cols, implode( ', ', $values ) ) );
	}

	/**
	 * INSERT ... ON DUPLICATE KEY UPDATE (atualiza as colunas de $update).
	 */
	public function upsert( array $data, array $update ): int {
		$cols = array();
		$vals = array();
		foreach ( $data as $column => $value ) {
			$cols[] = DB::identifier( (string) $column );
			$vals[] = DB::literal( $value );
		}
		$sets = array();
		foreach ( $update as $column => $value ) {
			if ( is_int( $column ) ) {
				$c      = DB::identifier( (string) $value );
				$sets[] = "$c = VALUES($c)";
			} else {
				$sets[] = DB::identifier( $column ) . ' = ' . DB::literal( $value );
			}
		}
		return DB::statement(
			sprintf(
				'INSERT INTO `%s` (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
				$this->table,
				implode( ', ', $cols ),
				implode( ', ', $vals ),
				implode( ', ', $sets )
			)
		);
	}

	/** Atualiza as linhas filtradas. Sem filtro, recusa (proteção). */
	public function update( array $data ): int {
		if ( empty( $this->wheres ) ) {
			throw new DatabaseException( 'Update sem filtro recusado.' );
		}
		$sets = array();
		foreach ( $data as $column => $value ) {
			$sets[] = DB::identifier( (string) $column ) . ' = ' . DB::literal( $value );
		}
		return DB::statement( sprintf( 'UPDATE `%s`%s SET %s WHERE %s', $this->table, $this->aliasSql(), implode( ', ', $sets ), $this->compileWheres() ) );
	}

	/** Soma (ou subtrai, com valor negativo) numa coluna de forma atômica. */
	public function increment( string $column, $amount = 1, array $extra = array() ): int {
		$col  = DB::identifier( $column );
		$sets = array( "$col = $col + " . DB::literal( is_float( $amount ) ? $amount : (int) $amount ) );
		foreach ( $extra as $c => $value ) {
			$sets[] = DB::identifier( (string) $c ) . ' = ' . DB::literal( $value );
		}
		if ( empty( $this->wheres ) ) {
			throw new DatabaseException( 'Update sem filtro recusado.' );
		}
		return DB::statement( sprintf( 'UPDATE `%s`%s SET %s WHERE %s', $this->table, $this->aliasSql(), implode( ', ', $sets ), $this->compileWheres() ) );
	}

	public function decrement( string $column, $amount = 1, array $extra = array() ): int {
		return $this->increment( $column, -$amount, $extra );
	}

	/** Apaga as linhas filtradas. Sem filtro, recusa (proteção). */
	public function delete(): int {
		if ( empty( $this->wheres ) ) {
			throw new DatabaseException( 'Delete sem filtro recusado.' );
		}
		$limit = null !== $this->limit && empty( $this->joins ) ? ' LIMIT ' . $this->limit : '';
		return DB::statement( sprintf( 'DELETE FROM `%s` WHERE %s%s', $this->table, $this->compileWheres(), $limit ) );
	}

	// ── SQL ─────────────────────────────────────────────────────────────────

	public function toSql(): string {
		$sql = 'SELECT ' . ( empty( $this->columns ) ? ( '' !== $this->alias ? '`' . $this->alias . '`.*' : '*' ) : implode( ', ', $this->columns ) )
			. ' FROM `' . $this->table . '`' . $this->aliasSql();

		if ( ! empty( $this->joins ) ) {
			$sql .= ' ' . implode( ' ', $this->joins );
		}

		$where = $this->compileWheres();
		if ( '' !== $where ) {
			$sql .= ' WHERE ' . $where;
		}
		if ( ! empty( $this->groups ) ) {
			$sql .= ' GROUP BY ' . implode( ', ', $this->groups );
		}
		if ( null !== $this->having ) {
			$sql .= ' HAVING ' . $this->having;
		}
		if ( ! empty( $this->orders ) ) {
			$sql .= ' ORDER BY ' . implode( ', ', $this->orders );
		}
		if ( null !== $this->limit ) {
			$sql .= ' LIMIT ' . $this->limit;
			if ( null !== $this->offset ) {
				$sql .= ' OFFSET ' . $this->offset;
			}
		}
		if ( $this->lock ) {
			$sql .= ' FOR UPDATE';
		}

		return $sql;
	}

	public function compileWheres(): string {
		$sql = '';
		foreach ( $this->wheres as $i => [ $or, $clause ] ) {
			$sql .= ( 0 === $i ? '' : ( $or ? ' OR ' : ' AND ' ) ) . $clause;
		}
		return $sql;
	}

	private function aliasSql(): string {
		return '' !== $this->alias ? ' AS `' . $this->alias . '`' : '';
	}

	private function resetColumns(): self {
		$this->columns = array();
		return $this;
	}

	/**
	 * SUM e AVG: sempre número (int, ou float com casas), 0 sem linhas.
	 * MIN e MAX: o valor da coluna (stored()), null sem linhas: em coluna de
	 * data ou texto, converter para número estragava o valor ("2026-12-16" → 2026).
	 */
	private function aggregate( string $fn, string $column ) {
		$q          = clone $this;
		$q->columns = array( $fn . '(' . DB::identifier( $column ) . ') AS aggregate' );
		$q->orders  = array();
		$q->limit   = null;
		$q->offset  = null;
		$rows       = DB::select( $q->toSql() );
		$value      = $rows[0]['aggregate'] ?? null;
		if ( 'MIN' === $fn || 'MAX' === $fn ) {
			return null === $value ? null : self::stored( (string) $value );
		}
		if ( null === $value ) {
			return 0;
		}
		return str_contains( (string) $value, '.' ) ? (float) $value : (int) $value;
	}

	/**
	 * Valor lido do banco: número quando o texto é um número como o MySQL
	 * escreve os das colunas numéricas ("12", "-3", "12.50", "1e+20"); o resto
	 * fica como veio (datas, horas, "007", textos, inteiro além do int do PHP).
	 *
	 * @return int|float|string
	 */
	private static function stored( string $value ) {
		if ( 1 === preg_match( '/^-?(?:0|[1-9]\d*)$/', $value ) ) {
			$int = (int) $value;
			return (string) $int === $value ? $int : $value;
		}
		if ( 1 === preg_match( '/^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][-+]?\d+)?$/', $value ) ) {
			return (float) $value;
		}
		return $value;
	}

	/** Troca cada "?" por um valor escapado, na ordem. */
	private function bind( string $sql, array $bindings ): string {
		if ( empty( $bindings ) ) {
			return $sql;
		}
		$bindings = array_values( $bindings );
		$i        = 0;
		$out      = preg_replace_callback(
			'/\?/',
			static function () use ( &$i, $bindings ) {
				if ( ! array_key_exists( $i, $bindings ) ) {
					throw new DatabaseException( 'Faltam valores para a consulta.' );
				}
				return DB::literal( $bindings[ $i++ ] );
			},
			$sql
		);
		return (string) $out;
	}
}
