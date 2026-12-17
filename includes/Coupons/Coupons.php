<?php
/**
 * Cupons: leitura, formato do painel e cadastro.
 *
 * O código é único e fica em maiúsculas. Excluir é "soft delete": a linha
 * continua (os pedidos apontam para ela) e o código ganha "~id" no fim, para
 * o mesmo código poder ser usado num cupom novo.
 *
 * Cupons de prêmios (roleta, raspadinha, fidelidade, indicação) são criados
 * pelo PRO (coluna source) e não aparecem na lista do núcleo, mas valem no
 * pedido com as mesmas regras (CouponService).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Coupons;

use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class Coupons {

	/** Origens dos cupons de prêmio gerados pelo PRO (vip: prêmio ao subir de nível, extensão VIP). */
	public const REWARD_SOURCES = array( 'wheel', 'scratch', 'loyalty', 'referral', 'vip' );

	public const TYPES   = array( 'order', 'delivery', 'total' );
	public const FORMATS = array( 'value', 'percentage' );
	public const SCOPES  = array( 'products', 'delivery', 'total' );

	/** Tamanho máximo do código que o lojista digita (a coluna tem 60: sobra para o "~id"). */
	public const CODE_MAX = 50;

	/** A lista do painel não é paginada: uma loja tem dezenas de cupons, não milhares. */
	private const LIST_LIMIT = 1000;

	/** Produtos fora da promoção: no máximo isso por cupom. */
	public const EXCLUDED_MAX = 5000;

	// ── Código ──────────────────────────────────────────────────────────────

	/** " pizza10 " → "PIZZA10". */
	public static function normalizeCode( string $code ): string {
		return mb_strtoupper( trim( $code ) );
	}

	/** Só letras sem acento, números, - e _ (o cliente digita no celular). */
	public static function isValidCode( string $code ): bool {
		return '' !== $code && strlen( $code ) <= self::CODE_MAX && (bool) preg_match( '/^[A-Z0-9_-]+$/', $code );
	}

	/**
	 * O código já é de outro cupom? Um cupom excluído que ainda segura o
	 * código (dados antigos) é renomeado na hora e libera o código.
	 */
	public static function codeTaken( string $code, int $ignoreId = 0 ): bool {
		$q = DB::query( 'coupons' )->where( 'code', $code );
		if ( $ignoreId > 0 ) {
			$q->where( 'id', '!=', $ignoreId );
		}
		foreach ( $q->limit( 5 )->get() as $row ) {
			if ( null === $row['deleted_at'] ) {
				return true;
			}
			self::renameDeleted( $row );
		}
		return false;
	}

	// ── Leitura ─────────────────────────────────────────────────────────────

	public static function find( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		return DB::query( 'coupons' )->where( 'id', $id )->whereNull( 'deleted_at' )->first();
	}

	public static function findOrFail( int $id ): array {
		$row = self::find( $id );
		if ( null === $row ) {
			throw HttpException::notFound( 'Cupom não encontrado. Ele pode ter sido excluído.' );
		}
		return $row;
	}

	/** Cupom ligado (e não excluído) com este código. */
	public static function findActiveByCode( string $code ): ?array {
		$code = self::normalizeCode( $code );
		if ( '' === $code || mb_strlen( $code ) > 60 || str_contains( $code, '~' ) ) {
			return null;
		}
		return DB::query( 'coupons' )->where( 'code', $code )->where( 'is_active', 1 )->whereNull( 'deleted_at' )->first();
	}

	public static function isReward( array $row ): bool {
		return in_array( (string) ( $row['source'] ?? '' ), self::REWARD_SOURCES, true );
	}

	/** Cupons criados pelo lojista (sem os prêmios do PRO), do mais novo ao mais antigo. */
	public static function manualList(): array {
		$rows = DB::query( 'coupons', 'c' )
			->leftJoin( 'categories', 'cat', 'cat.id', '=', 'c.category_id' )
			->select( 'c.*' )
			->selectRaw( 'cat.name AS category_name' )
			->whereNull( 'c.deleted_at' )
			->whereRaw( 'c.source IS NULL OR c.source NOT IN (' . implode( ', ', array_fill( 0, count( self::REWARD_SOURCES ), '?' ) ) . ')', self::REWARD_SOURCES )
			->orderBy( 'c.created_at', 'desc' )
			->orderBy( 'c.id', 'desc' )
			->limit( self::LIST_LIMIT )
			->get();

		return array_map(
			static fn ( array $row ): array => self::format( $row, isset( $row['category_name'] ) ? (string) $row['category_name'] : null ),
			$rows
		);
	}

	/** Prêmios ativos (roleta, raspadinha, fidelidade, indicação, VIP): só a contagem. */
	public static function rewardCount(): int {
		return DB::query( 'coupons' )
			->whereNull( 'deleted_at' )
			->where( 'is_active', 1 )
			->whereIn( 'source', self::REWARD_SOURCES )
			->count();
	}

	// ── Formato ─────────────────────────────────────────────────────────────

	/** Linha do banco → formato do painel (o mesmo do SaaS). */
	public static function format( array $row, ?string $categoryName = null ): array {
		$categoryId = ! empty( $row['category_id'] ) ? (int) $row['category_id'] : null;

		return array(
			'id'                       => (int) $row['id'],
			'code'                     => (string) $row['code'],
			'type'                     => self::type( $row ),
			'format'                   => self::formatOf( $row ),
			'amount'                   => (int) $row['amount'],
			'description'              => isset( $row['description'] ) && '' !== $row['description'] ? (string) $row['description'] : null,
			'valid_from'               => self::date( $row['valid_from'] ?? null ),
			'valid_until'              => self::date( $row['valid_until'] ?? null ),
			'category_id'              => $categoryId,
			'category'                 => null !== $categoryId && null !== $categoryName ? array(
				'id'   => $categoryId,
				'name' => $categoryName,
			) : null,
			'usage_limit'              => self::intOrNull( $row['usage_limit'] ?? null ),
			'usage_count'              => (int) $row['usage_count'],
			'usage_limit_per_customer' => self::intOrNull( $row['usage_limit_per_customer'] ?? null ),
			'min_order_value'          => max( 0, (int) ( $row['min_order_value'] ?? 0 ) ),
			'min_order_scope'          => self::scope( $row ),
			'excluded_product_ids'     => self::excludedIds( $row['excluded_product_ids'] ?? null ),
			'is_public'                => (bool) (int) $row['is_public'],
			'is_active'                => (bool) (int) $row['is_active'],
			'first_order_only'         => (bool) (int) $row['first_order_only'],
			'source'                   => isset( $row['source'] ) && '' !== $row['source'] ? (string) $row['source'] : null,
			'created_at'               => Date::iso( $row['created_at'] ?? null ),
			'updated_at'               => Date::iso( $row['updated_at'] ?? null ),
		);
	}

	public static function type( array $row ): string {
		return in_array( $row['type'] ?? '', self::TYPES, true ) ? (string) $row['type'] : 'order';
	}

	public static function formatOf( array $row ): string {
		return 'percentage' === ( $row['format'] ?? '' ) ? 'percentage' : 'value';
	}

	public static function scope( array $row ): string {
		return in_array( $row['min_order_scope'] ?? '', self::SCOPES, true ) ? (string) $row['min_order_scope'] : 'products';
	}

	/** excluded_product_ids (JSON) → lista de ids sem repetição. */
	public static function excludedIds( $value ): array {
		$ids = array();
		foreach ( (array) DB::json( $value, array() ) as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$ids[ (int) $id ] = (int) $id;
			}
		}
		return array_values( $ids );
	}

	/** Coluna DATE → "Y-m-d" (ou null). */
	public static function date( $value ): ?string {
		$value = null === $value ? '' : substr( (string) $value, 0, 10 );
		return ( '' === $value || str_starts_with( $value, '0000' ) ) ? null : $value;
	}

	private static function intOrNull( $value ): ?int {
		return null === $value || '' === $value ? null : (int) $value;
	}

	// ── Escrita ─────────────────────────────────────────────────────────────

	/** Exclui (soft delete) e libera o código. */
	public static function softDelete( array $row ): void {
		$now = DB::now();
		DB::query( 'coupons' )
			->where( 'id', (int) $row['id'] )
			->whereNull( 'deleted_at' )
			->update(
				array(
					'code'       => self::deletedCode( $row ),
					'deleted_at' => $now,
					'updated_at' => $now,
				)
			);
	}

	/** Cupom excluído que ainda tem o código original: renomeia. */
	private static function renameDeleted( array $row ): void {
		DB::query( 'coupons' )->where( 'id', (int) $row['id'] )->update( array( 'code' => self::deletedCode( $row ) ) );
	}

	/** "PIZZA10" (id 15) → "PIZZA10~15". "~" nunca aparece num código válido. */
	private static function deletedCode( array $row ): string {
		$suffix = '~' . (int) $row['id'];
		$code   = (string) $row['code'];
		if ( str_ends_with( $code, $suffix ) ) {
			return $code;
		}
		return mb_substr( $code, 0, 60 - strlen( $suffix ) ) . $suffix;
	}
}
