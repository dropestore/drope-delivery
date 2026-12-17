<?php
/**
 * Categorias do cardápio: leitura e formato enviado ao painel e à loja.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class Categories {

	/** Todas, na ordem do cardápio, com a contagem de produtos. */
	public static function all(): array {
		$rows   = DB::query( 'categories' )->orderBy( 'sort_order' )->orderBy( 'id' )->get();
		$counts = self::productCounts();

		return array_map(
			static fn ( array $row ): array => self::format( $row, $counts[ (int) $row['id'] ] ?? 0 ),
			$rows
		);
	}

	/** Lista curta para selects (id, nome, ativa). */
	public static function options(): array {
		$rows = DB::query( 'categories' )->select( 'id', 'name', 'is_active' )->orderBy( 'sort_order' )->orderBy( 'id' )->get();
		return array_map(
			static fn ( array $row ): array => array(
				'id'        => (int) $row['id'],
				'name'      => (string) $row['name'],
				'is_active' => (bool) $row['is_active'],
			),
			$rows
		);
	}

	public static function find( int $id ): ?array {
		return $id > 0 ? DB::query( 'categories' )->find( $id ) : null;
	}

	/** @throws HttpException 404 */
	public static function findOrFail( int $id ): array {
		$row = self::find( $id );
		if ( null === $row ) {
			throw HttpException::notFound( 'Categoria não encontrada. Ela pode ter sido excluída.' );
		}
		return $row;
	}

	/** Produtos (não excluídos) por categoria: [category_id => total]. */
	public static function productCounts(): array {
		$rows = DB::query( 'products' )
			->selectRaw( 'category_id, COUNT(*) AS total' )
			->whereNull( 'deleted_at' )
			->whereNotNull( 'category_id' )
			->groupBy( 'category_id' )
			->get();

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row['category_id'] ] = (int) $row['total'];
		}
		return $counts;
	}

	public static function hasProducts( int $id ): bool {
		return DB::query( 'products' )->where( 'category_id', $id )->whereNull( 'deleted_at' )->exists();
	}

	/** Linha do banco → formato do painel (o mesmo do SaaS). */
	public static function format( array $row, ?int $productsCount = null ): array {
		$out = array(
			'id'                   => (int) $row['id'],
			'name'                 => (string) $row['name'],
			'slug'                 => (string) $row['slug'],
			'description'          => isset( $row['description'] ) && '' !== $row['description'] ? (string) $row['description'] : null,
			'image_id'             => ! empty( $row['image_id'] ) ? (int) $row['image_id'] : null,
			'image_url'            => ! empty( $row['image_url'] ) ? (string) $row['image_url'] : null,
			'image'                => ! empty( $row['image_url'] ) ? (string) $row['image_url'] : null,
			'sort_order'           => (int) $row['sort_order'],
			'is_active'            => (bool) $row['is_active'],
			'display_mode'         => ! empty( $row['display_mode'] ) ? (string) $row['display_mode'] : null,
			'availability_windows' => Availability::normalizeWindows( $row['availability_windows'] ?? null ),
			'created_at'           => Date::iso( $row['created_at'] ?? null ),
			'updated_at'           => Date::iso( $row['updated_at'] ?? null ),
		);
		if ( null !== $productsCount ) {
			$out['products_count'] = $productsCount;
		}
		return $out;
	}

	/** Depois de qualquer mudança: cardápio público e regras de horário voltam a ler do banco. */
	public static function changed(): void {
		Availability::flush();
		\DropeDelivery\Core\Cache::bump( 'catalog' );
	}
}
