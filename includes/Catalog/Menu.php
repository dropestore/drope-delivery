<?php
/**
 * Cardápio público da loja (porte do StorefrontController::index +
 * StorefrontCatalog + CatalogBadges + ProductDetails do SaaS).
 *
 * Contrato e regras: no bloco da classe, logo abaixo (a guarda de acesso direto fica no começo do arquivo).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

use DropeDelivery\Core\Cache;
use DropeDelivery\Core\Hook;
use DropeDelivery\Database\DB;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

/**
 * CONTRATO (docs/contratos.md §6) — não mude o formato sem atualizar o documento:
 *
 *   Menu::get( ?\DateTimeInterface $at = null ): array
 *
 *   {
 *     categories: list<categoria>,   // só ativas, na ordem do painel, sem categoria vazia
 *     featured: list<int>,           // ids com is_featured, na ordem do cardápio ("Em destaque")
 *     most_ordered: list<int>,       // até 10: mais vendidos de verdade primeiro (Badges),
 *                                    // depois a ordem de sempre ("Os mais pedidos")
 *     generated_at: string           // ISO 8601: quando o cache foi montado
 *   }
 *
 *   categoria = {id, name, slug, description:?string, image_url:?string, image_id:?int,
 *                image:?string (= image_url), display_mode:?string ('cards'|'list'|'grid'|'carousel'),
 *                schedule_note:?string ("Disponível de seg a sex, 7h às 10h30"),
 *                products: list<produto>}
 *
 *   produto = {
 *     id, category_id, name, slug, description:?string,
 *     price: int, compare_at_price: ?int,            // centavos; riscado só se discount_percent
 *     image_url:?string, image_id:?int, image:?string (= image_url),
 *     pricing_display_mode: 'show'|'hide'|'from'|'consultation',
 *     is_available: true, is_featured: bool,
 *     manage_stock: bool, stock_quantity: int,       // o núcleo manda false; o PRO liga (drope_delivery_menu_product)
 *     sold_out: bool,                                 // esgotado (o PRO marca: manage_stock && stock_quantity <= 0)
 *     schedule_note: ?string,      // "Disponível de seg a sex, 7h às 10h30" (do produto ou da categoria)
 *     off_hours: bool,             // fora do horário de venda AGORA (card cinza; não adiciona)
 *     badge: ?string,              // 'best_seller' | 'new' | 'featured' (um só por card)
 *     badge_label: ?string,        // "Mais vendido" | "Novo" | "Destaque"
 *     discount_percent: ?int,      // 13 = "-13%" (só com preço mostrado normalmente)
 *     details: ?string,            // "Serve 2 pessoas · 500 g"
 *     diets: list<string>,         // ["Vegano", "Sem lactose"]
 *     extra_groups: list<grupo>,   // formato de Extras::forProducts, SEM as opções "hidden";
 *                                  // grupo opcional que fica sem opção visível sai;
 *                                  // opção "unavailable" vem (cinza, não pode escolher)
 *     ext?: array<string, mixed>   // dados públicos de extensões, por id (filtro
 *                                  // drope_delivery_menu_product; ex.: ext.pro do PRO)
 *   }
 *
 * Só entram produtos à venda (is_available) e não excluídos, de categorias
 * ativas. Produto fora do horário ou esgotado entra (aparece apagado).
 *
 * Cache: o que não depende do relógio fica em Cache::remember('catalog', 'menu')
 * (10 min, derrubado por Cache::bump('catalog') em toda escrita do cardápio).
 * off_hours, badge e most_ordered são calculados a cada chamada, depois de ler
 * o cache, para o cache nunca "congelar" o horário. Preço e regras valem só
 * para mostrar: o pedido é sempre recalculado no servidor (Orders\Placement).
 *
 * Extras: Menu::product( $id ) (um produto já decorado) e Menu::jsonLd( $url )
 * (schema.org Menu para o JSON-LD da loja).
 */
final class Menu {

	/** Validade do cardápio em cache (segundos). */
	public const CACHE_TTL = 600;

	/** Tamanho da lista "Os mais pedidos". */
	public const MOST_ORDERED = 10;

	/** Máximo de itens no JSON-LD do cardápio (página leve no celular). */
	public const JSONLD_MAX_ITEMS = 120;

	/** Cardápio pronto para a vitrine (ver o formato no topo do arquivo). */
	public static function get( ?\DateTimeInterface $at = null ): array {
		$base = Cache::remember( 'catalog', 'menu', self::CACHE_TTL, array( self::class, 'build' ) );
		return self::decorate( is_array( $base ) ? $base : self::build(), $at ?? Date::now() );
	}

	/** Um produto do cardápio (decorado), ou null se não está à venda. */
	public static function product( int $id, ?\DateTimeInterface $at = null ): ?array {
		foreach ( self::get( $at )['categories'] as $category ) {
			foreach ( $category['products'] as $product ) {
				if ( $product['id'] === $id ) {
					return $product;
				}
			}
		}
		return null;
	}

	/**
	 * schema.org Menu para o JSON-LD da loja (hasMenu do FoodEstablishment):
	 * seções, itens, preço (offers) e dietas (suitableForDiet).
	 */
	public static function jsonLd( string $url, ?array $menu = null ): ?array {
		$menu     = $menu ?? self::get();
		$sections = array();
		$count    = 0;
		foreach ( $menu['categories'] as $category ) {
			$items = array();
			foreach ( $category['products'] as $product ) {
				if ( $count >= self::JSONLD_MAX_ITEMS ) {
					break;
				}
				$items[] = self::menuItem( $product );
				++$count;
			}
			if ( ! empty( $items ) ) {
				$sections[] = array(
					'@type'       => 'MenuSection',
					'name'        => (string) $category['name'],
					'hasMenuItem' => $items,
				);
			}
			if ( $count >= self::JSONLD_MAX_ITEMS ) {
				break;
			}
		}

		return ! empty( $sections ) ? array(
			'@type'          => 'Menu',
			'url'            => $url,
			'hasMenuSection' => $sections,
		) : null;
	}

	/**
	 * Monta a parte do cardápio que não depende do relógio (vai para o cache).
	 * Campos que começam com "_" são internos e saem em decorate().
	 */
	public static function build(): array {
		$categories = DB::query( 'categories' )
			->where( 'is_active', 1 )
			->orderBy( 'sort_order' )
			->orderBy( 'id' )
			->get();

		$categoryIds = array_map( 'intval', array_column( $categories, 'id' ) );
		$products    = empty( $categoryIds ) ? array() : DB::query( 'products' )
			->whereIn( 'category_id', $categoryIds )
			->where( 'is_available', 1 )
			->whereNull( 'deleted_at' )
			->orderBy( 'sort_order' )
			->orderBy( 'id' )
			->get();

		$extras = Extras::forProducts( array_map( 'intval', array_column( $products, 'id' ) ) );

		$byCategory = array();
		foreach ( $products as $p ) {
			$byCategory[ (int) $p['category_id'] ][] = $p;
		}

		$out      = array();
		$featured = array();
		$all      = array();
		foreach ( $categories as $c ) {
			$cid  = (int) $c['id'];
			$list = array();
			foreach ( $byCategory[ $cid ] ?? array() as $p ) {
				$product = self::baseProduct( $p, $c, $extras[ (int) $p['id'] ] ?? array() );
				$list[]  = $product;
				$all[]   = $product;
				if ( $product['is_featured'] ) {
					$featured[] = $product['id'];
				}
			}
			if ( empty( $list ) ) {
				continue;
			}
			$image = ! empty( $c['image_url'] ) ? (string) $c['image_url'] : null;
			$out[] = array(
				'id'            => $cid,
				'name'          => (string) $c['name'],
				'slug'          => (string) $c['slug'],
				'description'   => isset( $c['description'] ) && '' !== $c['description'] ? (string) $c['description'] : null,
				'image_url'     => $image,
				'image_id'      => ! empty( $c['image_id'] ) ? (int) $c['image_id'] : null,
				'image'         => $image,
				'display_mode'  => ! empty( $c['display_mode'] ) ? (string) $c['display_mode'] : null,
				'schedule_note' => Availability::categoryWindowText( $c ),
				'products'      => $list,
			);
		}

		// "Os mais pedidos" (base): os 10 primeiros pela posição na categoria,
		// como no SaaS. Os mais vendidos de verdade sobem na decoração.
		$positions = $all;
		usort( $positions, static fn ( array $a, array $b ): int => $a['_sort'] <=> $b['_sort'] );
		$mostOrdered = array_map( static fn ( array $p ): int => $p['id'], array_slice( $positions, 0, self::MOST_ORDERED ) );

		return array(
			'categories'   => $out,
			'featured'     => $featured,
			'most_ordered' => $mostOrdered,
			'generated_at' => gmdate( 'c' ),
		);
	}

	/**
	 * Parte que depende do relógio e das vendas: fora do horário, selo e a
	 * ordem dos mais pedidos. Tira os campos internos.
	 */
	private static function decorate( array $menu, \DateTimeInterface $at ): array {
		$signals = Badges::signals();
		$tz      = wp_timezone();
		$ids     = array();

		foreach ( $menu['categories'] as $ci => $category ) {
			foreach ( $category['products'] as $pi => $product ) {
				$windows = $product['_windows'] ?? array();
				$badge   = Badges::statusFor(
					array(
						'id'             => $product['id'],
						'is_featured'    => $product['is_featured'],
						'show_new_badge' => $product['_show_new_badge'] ?? true,
						'created_at'     => $product['_created_at'] ?? null,
						'tags'           => $product['_legacy_tags'] ?? null,
					),
					$signals,
					$at
				);

				$product['off_hours']   = ! empty( $windows ) && ! Availability::windowsMatch( $windows, $at, $tz );
				$product['badge']       = $badge;
				$product['badge_label'] = null !== $badge ? Badges::LABELS[ $badge ] : null;

				foreach ( array_keys( $product ) as $key ) {
					if ( '_' === $key[0] ) {
						unset( $product[ $key ] );
					}
				}

				$menu['categories'][ $ci ]['products'][ $pi ] = $product;
				$ids[ $product['id'] ]                        = true;
			}
		}

		$menu['most_ordered'] = self::rankMostOrdered( $signals['best_sellers'], $menu['most_ordered'] ?? array(), $ids );

		return $menu;
	}

	/**
	 * "Os mais pedidos": os mais vendidos de verdade primeiro (ordem de venda),
	 * depois a lista de sempre. Mesmo tamanho da lista original.
	 *
	 * @param list<int>        $best
	 * @param list<int>        $base
	 * @param array<int, bool> $inMenu
	 * @return list<int>
	 */
	private static function rankMostOrdered( array $best, array $base, array $inMenu ): array {
		if ( empty( $best ) || empty( $base ) ) {
			return array_values( $base );
		}
		$top = array_values( array_filter( $best, static fn ( int $id ): bool => isset( $inMenu[ $id ] ) ) );
		$out = $top;
		foreach ( $base as $id ) {
			if ( ! in_array( $id, $top, true ) ) {
				$out[] = $id;
			}
		}
		return array_slice( $out, 0, count( $base ) );
	}

	/** Produto (linha do banco) → produto do cardápio, sem o que depende do relógio. */
	private static function baseProduct( array $p, array $category, array $groups ): array {
		$windows = Availability::windowsFor( $p, $category );
		$promo   = ProductDetails::promo( $p );
		$image   = ! empty( $p['image_url'] ) ? (string) $p['image_url'] : null;

		$visibleGroups = array();
		foreach ( $groups as $g ) {
			$options = array_values( array_filter( $g['options'], static fn ( array $o ): bool => 'hidden' !== $o['availability'] ) );
			if ( empty( $options ) && ! $g['is_required'] ) {
				continue;
			}
			$g['options']    = $options;
			$visibleGroups[] = $g;
		}

		$product = array(
			'id'                   => (int) $p['id'],
			'category_id'          => (int) $p['category_id'],
			'name'                 => (string) $p['name'],
			'slug'                 => (string) $p['slug'],
			'description'          => isset( $p['description'] ) && '' !== $p['description'] ? (string) $p['description'] : null,
			'price'                => (int) $p['price'],
			'compare_at_price'     => isset( $p['compare_at_price'] ) && null !== $p['compare_at_price'] ? (int) $p['compare_at_price'] : null,
			'image_url'            => $image,
			'image_id'             => ! empty( $p['image_id'] ) ? (int) $p['image_id'] : null,
			'image'                => $image,
			'pricing_display_mode' => Products::pricingMode( $p['pricing_display_mode'] ?? 'show' ),
			'is_available'         => true,
			'is_featured'          => ! empty( $p['is_featured'] ),
			// Estoque: o PRO liga o controle e marca o esgotado (filtro abaixo).
			'manage_stock'         => false,
			'stock_quantity'       => (int) ( $p['stock_quantity'] ?? 0 ),
			'sold_out'             => false,
			'schedule_note'        => ! empty( $windows ) ? 'Disponível ' . Availability::describeWindows( $windows ) : null,
			'off_hours'            => false,
			'badge'                => null,
			'badge_label'          => null,
			'discount_percent'     => null !== $promo ? $promo['percent'] : null,
			'details'              => ProductDetails::detailsLine( $p ),
			'diets'                => ProductDetails::dietaryLabels( $p['dietary_tags'] ?? null ),
			'extra_groups'         => $visibleGroups,
			// Internos (saem em decorate()).
			'_windows'             => $windows,
			'_show_new_badge'      => ! isset( $p['show_new_badge'] ) || ! empty( $p['show_new_badge'] ),
			'_created_at'          => $p['created_at'] ?? null,
			'_legacy_tags'         => $p['tags'] ?? null,
			'_sort'                => (int) $p['sort_order'],
		);

		/**
		 * Produto do cardápio, ao montar o cache: extensões põem os seus dados públicos em
		 * ext.<id> (chegam à loja em product.ext.<id> e ao PDV). Nada pessoal nem segredo.
		 * O estoque do PRO preenche aqui manage_stock, stock_quantity e sold_out (esgotado:
		 * o produto aparece apagado na loja e no PDV).
		 *
		 * @param array $product formato do contrato (com os campos internos "_")
		 * @param array $p       linha do banco (tabela products)
		 */
		return (array) Hook::filter( 'drope_delivery_menu_product', $product, $p );
	}

	/** @return array<string, mixed> */
	private static function menuItem( array $product ): array {
		$item = array(
			'@type' => 'MenuItem',
			'name'  => (string) $product['name'],
		);

		$description = trim( (string) ( $product['description'] ?? '' ) );
		if ( '' !== $description ) {
			$item['description'] = mb_strimwidth( $description, 0, 160, '...' );
		}
		if ( ! empty( $product['image_url'] ) ) {
			$item['image'] = (string) $product['image_url'];
		}

		$mode = (string) ( $product['pricing_display_mode'] ?? 'show' );
		if ( ! in_array( $mode, array( 'hide', 'hidden', 'consultation', 'on_request' ), true ) && (int) $product['price'] > 0 ) {
			$item['offers'] = array(
				'@type'         => 'Offer',
				'price'         => number_format( (int) $product['price'] / 100, 2, '.', '' ),
				'priceCurrency' => 'BRL',
			);
		}

		$keys  = array_keys( array_intersect( ProductDetails::DIETARY, (array) ( $product['diets'] ?? array() ) ) );
		$diets = array_values( array_intersect_key( ProductDetails::SCHEMA_DIETS, array_flip( $keys ) ) );
		if ( ! empty( $diets ) ) {
			$item['suitableForDiet'] = 1 === count( $diets ) ? $diets[0] : $diets;
		}

		return $item;
	}
}
