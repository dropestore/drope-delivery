<?php
/**
 * Importador do 2.x › mapa de origem (tabela import_map).
 *
 * Cada registro do 2.x que passou pelo importador ganha uma linha: o id
 * antigo, o id novo e se o importador criou o registro (created = 1) ou só
 * o ligou a um que já existia no 3.0 (created = 0). É o que deixa:
 *
 *  - rodar de novo sem duplicar (quem já está no mapa é pulado);
 *  - retomar de onde parou (o registro e a linha do mapa entram juntos,
 *    na mesma transação);
 *  - desfazer só o que veio do 2.x (só created = 1 é apagado).
 *
 * O que não deu para importar fica com status "skipped" e o motivo em note.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Database\DB;
use DropeDelivery\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Map {

	public const SOURCE  = '2x';
	public const DONE    = 'done';
	public const SKIPPED = 'skipped';

	private static bool $ready = false;

	/**
	 * A tabela existe? Site que já estava na versão atual do banco antes do
	 * importador ganha a tabela aqui (dbDelta só acrescenta). Nunca chame
	 * dentro de uma transação: CREATE TABLE confirma a transação aberta.
	 */
	public static function ensure(): void {
		if ( self::$ready ) {
			return;
		}
		$wpdb  = DB::wpdb();
		$table = DB::table( 'import_map' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			Schema::install();
		}
		self::$ready = true;
	}

	/** Linha do mapa (feita ou deixada de fora) ou null. */
	public static function get( string $kind, string $legacyId ): ?array {
		$row = DB::query( 'import_map' )
			->where( 'source', self::SOURCE )
			->where( 'kind', $kind )
			->where( 'legacy_id', self::key( $legacyId ) )
			->first();
		return $row ? $row : null;
	}

	/** Id novo de um registro já importado (ou ligado), ou null. */
	public static function newId( string $kind, string $legacyId ): ?int {
		$row = self::get( $kind, $legacyId );
		if ( null === $row || self::DONE !== $row['status'] || null === $row['new_id'] ) {
			return null;
		}
		return (int) $row['new_id'];
	}

	/** Id antigo de um registro novo (ex.: pedido 3.0 → post do 2.x). */
	public static function legacyId( string $kind, int $newId ): ?string {
		$value = DB::query( 'import_map' )
			->where( 'source', self::SOURCE )
			->where( 'kind', $kind )
			->where( 'new_id', $newId )
			->where( 'status', self::DONE )
			->value( 'legacy_id' );
		return null !== $value ? (string) $value : null;
	}

	/**
	 * Registra um registro importado (created = true) ou ligado a um que já
	 * existia (created = false). Uma nota opcional vira aviso no resultado.
	 */
	public static function put( string $kind, string $legacyId, ?int $newId, bool $created, ?string $note = null, ?array $data = null, string $runId = '' ): void {
		DB::query( 'import_map' )->upsert(
			array(
				'source'     => self::SOURCE,
				'kind'       => $kind,
				'legacy_id'  => self::key( $legacyId ),
				'new_id'     => $newId,
				'created'    => $created ? 1 : 0,
				'status'     => self::DONE,
				'note'       => self::note( $note ),
				'data'       => null !== $data ? wp_json_encode( $data ) : null,
				'run_id'     => '' !== $runId ? $runId : null,
				'created_at' => DB::now(),
			),
			array( 'new_id', 'created', 'status', 'note', 'data', 'run_id' )
		);
	}

	/** O registro não entrou: guarda o motivo (aparece no resultado). */
	public static function skip( string $kind, string $legacyId, string $reason, string $runId = '' ): void {
		DB::query( 'import_map' )->upsert(
			array(
				'source'     => self::SOURCE,
				'kind'       => $kind,
				'legacy_id'  => self::key( $legacyId ),
				'new_id'     => null,
				'created'    => 0,
				'status'     => self::SKIPPED,
				'note'       => self::note( $reason ),
				'run_id'     => '' !== $runId ? $runId : null,
				'created_at' => DB::now(),
			),
			array( 'new_id', 'created', 'status', 'note', 'run_id' )
		);
	}

	/** Uma nova importação tenta de novo o que ficou de fora na anterior. */
	public static function forgetSkipped(): int {
		return DB::query( 'import_map' )->where( 'source', self::SOURCE )->where( 'status', self::SKIPPED )->delete();
	}

	/** Linha saiu (desfeita). */
	public static function delete( int $id ): void {
		DB::query( 'import_map' )->where( 'id', $id )->delete();
	}

	/** Alguma coisa já foi importada (e não desfeita)? */
	public static function hasImported(): bool {
		return DB::query( 'import_map' )->where( 'source', self::SOURCE )->where( 'status', self::DONE )->exists();
	}

	/**
	 * Números por tipo: criados, ligados (já existiam) e deixados de fora.
	 *
	 * @return array<string, array{created:int, linked:int, skipped:int}>
	 */
	public static function counts(): array {
		$rows = DB::query( 'import_map' )
			->select( 'kind', 'status', 'created' )
			->selectRaw( 'COUNT(*) AS total' )
			->where( 'source', self::SOURCE )
			->groupBy( 'kind', 'status', 'created' )
			->get();

		$out = array();
		foreach ( $rows as $row ) {
			$kind = (string) $row['kind'];
			if ( ! isset( $out[ $kind ] ) ) {
				$out[ $kind ] = array(
					'created' => 0,
					'linked'  => 0,
					'skipped' => 0,
				);
			}
			if ( self::SKIPPED === $row['status'] ) {
				$out[ $kind ]['skipped'] += (int) $row['total'];
			} elseif ( (int) $row['created'] ) {
				$out[ $kind ]['created'] += (int) $row['total'];
			} else {
				$out[ $kind ]['linked'] += (int) $row['total'];
			}
		}
		return $out;
	}

	/**
	 * O que ficou de fora (skipped) ou entrou com ressalva (done com nota).
	 *
	 * @return array{rows: list<array>, total: int}
	 */
	public static function notes( string $status, int $limit = 200 ): array {
		$query = DB::query( 'import_map' )
			->where( 'source', self::SOURCE )
			->where( 'status', $status )
			->whereNotNull( 'note' );

		$total = ( clone $query )->count();
		$rows  = $query->select( 'id', 'kind', 'legacy_id', 'new_id', 'note' )->orderBy( 'id' )->limit( max( 1, $limit ) )->get();

		return array(
			'rows'  => $rows,
			'total' => (int) $total,
		);
	}

	/**
	 * Linhas para desfazer, da mais nova para a mais velha.
	 *
	 * @return list<array>
	 */
	public static function forUndo( string $kind, int $limit ): array {
		return DB::query( 'import_map' )
			->where( 'source', self::SOURCE )
			->where( 'kind', $kind )
			->orderBy( 'id', 'desc' )
			->limit( max( 1, $limit ) )
			->get();
	}

	/** Chave guardada (a coluna tem 120 caracteres). */
	private static function key( string $legacyId ): string {
		$legacyId = trim( $legacyId );
		return strlen( $legacyId ) > 120 ? 'md5:' . md5( $legacyId ) : $legacyId;
	}

	private static function note( ?string $note ): ?string {
		if ( null === $note || '' === trim( $note ) ) {
			return null;
		}
		return mb_substr( trim( $note ), 0, 255 );
	}
}
