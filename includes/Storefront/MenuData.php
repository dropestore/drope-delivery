<?php
/**
 * Cardápio da vitrine: lê Catalog\Menu::get() (contrato §6) uma vez por
 * requisição e prepara o que a página e o navegador usam.
 *
 *   MenuData::get()          o cardápio do contrato (categorias com produtos, featured, most_ordered)
 *   MenuData::product($id)   produto decorado (ou null)
 *   MenuData::category($ref) categoria por id ou slug (ou null)
 *   MenuData::client()       JSON enxuto para o navegador (+ hash para ETag)
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Cache;
use DropeDelivery\Core\Hook;

defined( 'ABSPATH' ) || exit;

final class MenuData {

	private static ?array $menu = null;

	/** @var array<int, array> */
	private static array $products = array();

	private static ?array $client = null;

	public static function get(): array {
		if ( null !== self::$menu ) {
			return self::$menu;
		}

		$menu = array();
		$api  = '\DropeDelivery\Catalog\Menu';
		if ( class_exists( $api ) ) {
			try {
				$menu = $api::get();
			} catch ( \Throwable $e ) {
				$menu = array();
			}
		}

		$menu = array(
			'categories'   => array_values( array_filter( (array) ( $menu['categories'] ?? array() ), 'is_array' ) ),
			'featured'     => array_map( 'intval', (array) ( $menu['featured'] ?? array() ) ),
			'most_ordered' => array_map( 'intval', (array) ( $menu['most_ordered'] ?? array() ) ),
			'generated_at' => (string) ( $menu['generated_at'] ?? '' ),
		);

		/**
		 * Cardápio da vitrine (formato de Catalog\Menu::get()).
		 *
		 * @param array $menu
		 */
		$menu = (array) Hook::filter( 'drope_delivery_storefront_menu', $menu );

		self::$products = array();
		foreach ( $menu['categories'] as $category ) {
			foreach ( (array) ( $category['products'] ?? array() ) as $product ) {
				if ( is_array( $product ) && isset( $product['id'] ) ) {
					self::$products[ (int) $product['id'] ] = $product;
				}
			}
		}

		return self::$menu = $menu;
	}

	/** Esquece o que foi lido nesta requisição. */
	public static function flush(): void {
		self::$menu     = null;
		self::$client   = null;
		self::$products = array();
	}

	public static function product( int $id ): ?array {
		self::get();
		return self::$products[ $id ] ?? null;
	}

	/** @return list<array> produtos pelos ids, na ordem dos ids (os que existem). */
	public static function products( array $ids ): array {
		self::get();
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( self::$products[ (int) $id ] ) ) {
				$out[] = self::$products[ (int) $id ];
			}
		}
		return $out;
	}

	/** Categoria por id ou slug. */
	public static function category( $ref ): ?array {
		$ref = is_string( $ref ) ? trim( $ref ) : $ref;
		if ( '' === $ref || null === $ref ) {
			return null;
		}
		foreach ( self::get()['categories'] as $category ) {
			if ( ( is_numeric( $ref ) && (int) $ref === (int) $category['id'] ) || ( is_string( $ref ) && $ref === (string) ( $category['slug'] ?? '' ) ) ) {
				return $category;
			}
		}
		return null;
	}

	/** Todos os produtos, na ordem do cardápio. */
	public static function all(): array {
		self::get();
		return array_values( self::$products );
	}

	/**
	 * O cardápio enxuto que vai para o navegador (busca, folha do produto,
	 * sacola). Os produtos vão uma vez só; categorias e listas levam ids.
	 *
	 * @return array{menu: array, hash: string}
	 */
	public static function client(): array {
		if ( null !== self::$client ) {
			return self::$client;
		}

		$menu   = self::get();
		$thumbs = self::thumbs();

		$products = array();
		foreach ( self::$products as $id => $p ) {
			$products[] = self::clientProduct( $p, $thumbs );
		}

		$categories = array();
		foreach ( $menu['categories'] as $c ) {
			$categories[] = array(
				'id'       => (int) $c['id'],
				'name'     => (string) $c['name'],
				'slug'     => (string) ( $c['slug'] ?? '' ),
				'products' => array_values(
					array_map(
						static fn ( $p ): int => (int) $p['id'],
						array_filter( (array) ( $c['products'] ?? array() ), 'is_array' )
					)
				),
			);
		}

		$data = array(
			'categories'   => $categories,
			'products'     => $products,
			'featured'     => $menu['featured'],
			'most_ordered' => $menu['most_ordered'],
		);

		return self::$client = array(
			'menu' => $data,
			'hash' => substr( md5( (string) wp_json_encode( $data ) ), 0, 16 ),
		);
	}

	/** Produto no formato do navegador. */
	private static function clientProduct( array $p, array $thumbs ): array {
		$imageId = isset( $p['image_id'] ) ? (int) $p['image_id'] : 0;
		$image   = (string) ( $p['image_url'] ?? ( $p['image'] ?? '' ) );

		$groups = array();
		foreach ( (array) ( $p['extra_groups'] ?? array() ) as $g ) {
			if ( ! is_array( $g ) ) {
				continue;
			}
			$options = array();
			foreach ( (array) ( $g['options'] ?? array() ) as $o ) {
				if ( ! is_array( $o ) || 'hidden' === ( $o['availability'] ?? '' ) ) {
					continue;
				}
				$options[] = array(
					'id'          => (int) $o['id'],
					'name'        => (string) $o['name'],
					'description' => (string) ( $o['description'] ?? '' ),
					'price'       => (int) ( $o['price'] ?? 0 ),
					'image'       => (string) ( $o['image_url'] ?? '' ),
					'available'   => 'unavailable' !== ( $o['availability'] ?? 'available' ),
				);
			}
			$groups[] = array(
				'id'           => (int) $g['id'],
				'title'        => (string) ( $g['title'] ?? '' ),
				'description'  => (string) ( $g['description'] ?? '' ),
				'type'         => (string) ( $g['type'] ?? 'addon' ),
				'pricing_mode' => (string) ( $g['pricing_mode'] ?? 'sum' ),
				'min'          => max( 0, (int) ( $g['min_selections'] ?? 0 ) ),
				'max'          => max( 0, (int) ( $g['max_selections'] ?? 0 ) ),
				'required'     => ! empty( $g['is_required'] ),
				'options'      => $options,
			);
		}

		$out = array(
			'id'               => (int) $p['id'],
			'category_id'      => isset( $p['category_id'] ) ? (int) $p['category_id'] : null,
			'name'             => (string) $p['name'],
			'description'      => (string) ( $p['description'] ?? '' ),
			'price'            => (int) ( $p['price'] ?? 0 ),
			'compare_at_price' => isset( $p['compare_at_price'] ) ? (int) $p['compare_at_price'] : null,
			'image'            => $image,
			'thumb'            => $thumbs[ $imageId ] ?? $image,
			'pricing'          => (string) ( $p['pricing_display_mode'] ?? 'show' ),
			'badge'            => $p['badge'] ?? null,
			'discount'         => isset( $p['discount_percent'] ) ? (int) $p['discount_percent'] : 0,
			'details'          => (string) ( $p['details'] ?? '' ),
			'diets'            => array_values( (array) ( $p['diets'] ?? array() ) ),
			'schedule'         => (string) ( $p['schedule_note'] ?? '' ),
			'off_hours'        => ! empty( $p['off_hours'] ),
			'stock'            => ! empty( $p['manage_stock'] ) ? (int) ( $p['stock_quantity'] ?? 0 ) : null,
			'sold_out'         => ! empty( $p['sold_out'] ),
			'groups'           => $groups,
		);

		// Dados de extensões no produto (filtros drope_delivery_menu_product e drope_delivery_storefront_menu):
		// product.ext.<id>. Só vai quando existe: cardápio sem extensão não cresce nada.
		if ( ! empty( $p['ext'] ) && is_array( $p['ext'] ) ) {
			$out['ext'] = $p['ext'];
		}

		return $out;
	}

	/**
	 * Miniaturas (150px) das fotos dos produtos, para a sacola e a busca.
	 * Em cache junto com o cardápio (derrubado a cada mudança nele).
	 *
	 * @return array<int,string> image_id => URL
	 */
	private static function thumbs(): array {
		$ids = array();
		foreach ( self::$products as $p ) {
			if ( ! empty( $p['image_id'] ) ) {
				$ids[] = (int) $p['image_id'];
			}
		}
		if ( array() === $ids ) {
			return array();
		}
		$ids = array_values( array_unique( $ids ) );

		$map = Cache::remember(
			'catalog',
			'storefront_thumbs_' . md5( implode( ',', $ids ) ),
			DAY_IN_SECONDS,
			static function () use ( $ids ): array {
				_prime_post_caches( $ids, false, true );
				$out = array();
				foreach ( $ids as $id ) {
					$url = wp_get_attachment_image_url( $id, 'thumbnail' );
					if ( $url ) {
						$out[ $id ] = (string) $url;
					}
				}
				return $out;
			}
		);
		return is_array( $map ) ? $map : array();
	}

	/** Carrega de uma vez os anexos das fotos que a página vai mostrar (evita N+1). */
	public static function primeImages( array $products ): void {
		$ids = array();
		foreach ( $products as $p ) {
			if ( ! empty( $p['image_id'] ) ) {
				$ids[] = (int) $p['image_id'];
			}
		}
		if ( array() !== $ids ) {
			_prime_post_caches( array_values( array_unique( $ids ) ), false, true );
		}
	}
}
