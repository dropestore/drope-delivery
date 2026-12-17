<?php
/**
 * Slugs únicos para categorias e produtos ("pizzas", "pizzas-1"...).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

use DropeDelivery\Database\DB;
use DropeDelivery\Support\Str;

defined( 'ABSPATH' ) || exit;

final class Slugs {

	/**
	 * @param string $table    tabela sem prefixo (categories, products)
	 * @param int    $ignoreId linha que está sendo editada
	 */
	public static function unique( string $table, string $text, int $ignoreId = 0, string $fallback = 'item' ): string {
		$base = Str::slug( $text );
		if ( '' === $base || str_contains( $base, '%' ) ) {
			$base = $fallback;
		}
		$base = rtrim( substr( $base, 0, 120 ), '-' );

		$slug = $base;
		for ( $n = 1; $n < 500; $n++ ) {
			$query = DB::query( $table )->where( 'slug', $slug );
			if ( $ignoreId > 0 ) {
				$query->where( 'id', '!=', $ignoreId );
			}
			if ( ! $query->exists() ) {
				return $slug;
			}
			$slug = $base . '-' . $n;
		}

		return $base . '-' . strtolower( Str::random( 6 ) );
	}
}
