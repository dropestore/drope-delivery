<?php
/**
 * Produtos do cardápio: leitura e formato enviado ao painel.
 *
 * Linha do banco (tabela products) → formato do painel, o mesmo do modelo
 * Product do SaaS (os mesmos nomes e tipos das props das telas):
 *
 *   {id, category_id, name, slug, description, price, compare_at_price,
 *    image (URL), image_id, image_url, sort_order, is_available, is_featured,
 *    show_new_badge, pricing_display_mode, manage_stock, stock_quantity,
 *    dietary_tags: list<string>|null, serves, portion_quantity, portion_unit,
 *    availability_windows: list<janela>|null, created_at, updated_at}
 *
 * Extensões acrescentam os seus campos pelo filtro drope_delivery_product_panel
 * (o PRO: atacado, pack e etiquetas, com os nomes do SaaS). Na lista, a linha só
 * traz LIST_COLUMNS e as colunas de drope_delivery_product_list_columns.
 *
 * Dinheiro em centavos. Excluir é "soft delete" (deleted_at): o produto some
 * do painel, do cardápio e dos pedidos novos, mas os pedidos antigos continuam
 * apontando para ele.
 *
 * Estoque: o núcleo só guarda as colunas manage_stock e stock_quantity e manda
 * todo produto sem controle de estoque (manage_stock false). Quem liga o
 * controle, confere e calcula é o PRO, pelos filtros drope_delivery_product_validate,
 * drope_delivery_product_panel e drope_delivery_menu_product.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

use DropeDelivery\Core\Cache;
use DropeDelivery\Core\Modules;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class Products {

	/** Modos de mostrar o preço (pricing_display_mode). */
	public const PRICING_MODES = array( 'show', 'hide', 'from', 'consultation' );

	/** Colunas que a lista do painel usa (lista leve, mesmo com muitos produtos). */
	private const LIST_COLUMNS = array(
		'id', 'category_id', 'name', 'slug', 'description', 'price', 'compare_at_price', 'image_id', 'image_url',
		'sort_order', 'is_available', 'is_featured', 'pricing_display_mode', 'manage_stock', 'stock_quantity',
		'dietary_tags', 'availability_windows',
	);

	/** Produto não excluído, ou null. */
	public static function find( int $id ): ?array {
		return $id > 0 ? DB::query( 'products' )->whereNull( 'deleted_at' )->find( $id ) : null;
	}

	/** @throws HttpException 404 */
	public static function findOrFail( int $id ): array {
		$row = self::find( $id );
		if ( null === $row ) {
			throw HttpException::notFound( 'Produto não encontrado. Ele pode ter sido excluído.' );
		}
		return $row;
	}

	/**
	 * Lista da tela "Produtos": todos os produtos não excluídos, na ordem do
	 * cardápio, cada um com a categoria (id, nome e horários).
	 *
	 * @return list<array>
	 */
	public static function forPanelList(): array {
		/**
		 * Colunas a mais que a lista do painel lê (de extensões, para drope_delivery_product_panel).
		 *
		 * @param string[] $columns
		 */
		$extra   = array_filter( (array) apply_filters( 'drope_delivery_product_list_columns', array() ), static fn ( $c ): bool => is_string( $c ) && 1 === preg_match( '/^[a-z_][a-z0-9_]*$/', $c ) );
		$columns = array_values( array_unique( array_merge( self::LIST_COLUMNS, $extra ) ) );

		$rows = DB::query( 'products' )
			->select( ...$columns )
			->whereNull( 'deleted_at' )
			->orderBy( 'category_id' )
			->orderBy( 'sort_order' )
			->orderBy( 'id' )
			->get();

		$categories = array();
		foreach ( self::categoryOptions() as $c ) {
			$categories[ $c['id'] ] = $c;
		}

		return array_map(
			static function ( array $row ) use ( $categories ): array {
				$out      = self::format( $row );
				$category = $categories[ (int) $row['category_id'] ] ?? null;

				$out['category'] = null !== $category ? array(
					'id'                   => $category['id'],
					'name'                 => $category['name'],
					'availability_windows' => $category['availability_windows'],
				) : null;

				return $out;
			},
			$rows
		);
	}

	/**
	 * Categorias para os selects e abas das telas, na ordem do cardápio:
	 * {id, name, is_active, availability_windows}.
	 */
	public static function categoryOptions(): array {
		$rows = DB::query( 'categories' )
			->select( 'id', 'name', 'is_active', 'availability_windows' )
			->orderBy( 'sort_order' )
			->orderBy( 'id' )
			->get();

		return array_map(
			static fn ( array $c ): array => array(
				'id'                   => (int) $c['id'],
				'name'                 => (string) $c['name'],
				'is_active'            => (bool) $c['is_active'],
				'availability_windows' => Availability::normalizeWindows( $c['availability_windows'] ?? null ),
			),
			$rows
		);
	}

	/** Linha do banco → formato do painel (o mesmo do SaaS). */
	public static function format( array $row ): array {
		$image = ! empty( $row['image_url'] ) ? (string) $row['image_url'] : null;

		$out = array(
			'id'                     => (int) $row['id'],
			'category_id'            => isset( $row['category_id'] ) && null !== $row['category_id'] ? (int) $row['category_id'] : null,
			'name'                   => (string) $row['name'],
			'slug'                   => (string) ( $row['slug'] ?? '' ),
			'description'            => isset( $row['description'] ) && '' !== $row['description'] ? (string) $row['description'] : null,
			'price'                  => (int) ( $row['price'] ?? 0 ),
			'compare_at_price'       => isset( $row['compare_at_price'] ) && null !== $row['compare_at_price'] ? (int) $row['compare_at_price'] : null,
			'image'                  => $image,
			'image_id'               => ! empty( $row['image_id'] ) ? (int) $row['image_id'] : null,
			'image_url'              => $image,
			'sort_order'             => (int) ( $row['sort_order'] ?? 0 ),
			'is_available'           => ! empty( $row['is_available'] ),
			'is_featured'            => ! empty( $row['is_featured'] ),
			'pricing_display_mode'   => self::pricingMode( $row['pricing_display_mode'] ?? 'show' ),
			'manage_stock'           => false, // O PRO liga (drope_delivery_product_panel).
			'stock_quantity'         => (int) ( $row['stock_quantity'] ?? 0 ),
			'dietary_tags'           => self::dietary( $row['dietary_tags'] ?? null ),
			'availability_windows'   => Availability::normalizeWindows( $row['availability_windows'] ?? null ),
		);

		// Colunas que só a tela de edição usa (a lista não lê).
		if ( array_key_exists( 'created_at', $row ) ) {
			$out += array(
				'show_new_badge'         => ! array_key_exists( 'show_new_badge', $row ) || ! empty( $row['show_new_badge'] ),
				'serves'                 => self::intOrNull( $row['serves'] ?? null ),
				'portion_quantity'       => isset( $row['portion_quantity'] ) && null !== $row['portion_quantity'] ? (float) $row['portion_quantity'] : null,
				'portion_unit'           => ! empty( $row['portion_unit'] ) ? (string) $row['portion_unit'] : null,
				'created_at'             => Date::iso( $row['created_at'] ?? null ),
				'updated_at'             => Date::iso( $row['updated_at'] ?? null ),
			);
		}

		/**
		 * Produto no painel (lista e edição): extensões acrescentam os seus campos.
		 *
		 * @param array $out formato do painel
		 * @param array $row linha do banco (na lista, só as colunas da lista)
		 */
		return (array) apply_filters( 'drope_delivery_product_panel', $out, $row );
	}

	/** Atalho para o PRO e as extensões: o estoque do PRO está ligado? (o núcleo não usa). */
	public static function stockActive(): bool {
		return Modules::active( 'stock' );
	}

	/**
	 * Etiquetas guardadas → [{text, color}] (aceita o formato antigo: lista de textos).
	 * Só lê o que está gravado: quem mostra e edita é o PRO; extensões (webhooks) leem aqui.
	 * As automáticas do PRO ({auto, ...}) ficam de fora: dependem do momento.
	 */
	public static function tags( $raw ): array {
		$tags = is_array( $raw ) ? $raw : DB::json( $raw, array() );
		$out  = array();
		foreach ( (array) $tags as $t ) {
			if ( is_string( $t ) && '' !== trim( $t ) ) {
				$out[] = array(
					'text'  => $t,
					'color' => '#3b82f6',
				);
			} elseif ( is_array( $t ) && empty( $t['auto'] ) && isset( $t['text'] ) && is_string( $t['text'] ) && '' !== trim( $t['text'] ) ) {
				$out[] = array(
					'text'  => (string) $t['text'],
					'color' => self::color( $t['color'] ?? null ),
				);
			}
		}
		return $out;
	}

	/** Cor de etiqueta segura (#rgb ou #rrggbb); outra coisa vira o azul padrão. */
	public static function color( $color ): string {
		return is_string( $color ) && preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', trim( $color ) ) ? strtolower( trim( $color ) ) : '#3b82f6';
	}

	/** @return list<string>|null */
	public static function dietary( $raw ): ?array {
		$tags = ProductDetails::cleanDietary( $raw );
		return array() !== $tags ? $tags : null;
	}

	public static function pricingMode( $mode ): string {
		return in_array( $mode, self::PRICING_MODES, true ) ? (string) $mode : 'show';
	}

	/** Maior posição dentro de uma categoria (para colocar o novo no fim). */
	public static function lastPosition( ?int $categoryId ): int {
		$q = DB::query( 'products' )->whereNull( 'deleted_at' );
		if ( null === $categoryId ) {
			$q->whereNull( 'category_id' );
		} else {
			$q->where( 'category_id', $categoryId );
		}
		return (int) $q->max( 'sort_order' );
	}

	/**
	 * Depois de qualquer escrita no cardápio: o cardápio público em cache e as
	 * regras de horário voltam a ler do banco.
	 */
	public static function changed(): void {
		Availability::flush();
		Cache::bump( 'catalog' );
	}

	private static function intOrNull( $value ): ?int {
		return null === $value || '' === $value ? null : (int) $value;
	}
}
