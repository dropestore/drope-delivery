<?php
/**
 * Adicionais do cardápio: grupos (molhos, bordas, sabores...) e opções.
 *
 * Contrato e regras: no bloco da classe, logo abaixo (a guarda de acesso direto fica no começo do arquivo).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\HttpException;

defined( 'ABSPATH' ) || exit;

/**
 * Dois tipos de grupo (tabela extra_groups):
 *  - do produto: product_id preenchido; vale só para ele;
 *  - global (compartilhado): product_id NULL; vale para os produtos das
 *    categorias ligadas em extra_group_category (nenhuma categoria = todas),
 *    menos os produtos em extra_group_exclusions.
 *
 * CONTRATO (docs/contratos.md §6) — não mude o formato sem atualizar o documento:
 *
 *   Extras::forProducts( array $productIds ): array
 *
 *   [product_id => list<grupo>] com TODOS os ids pedidos (id que não existe
 *   ou produto excluído → lista vazia). Grupos do produto + globais que valem
 *   para ele, menos as exclusões, ordenados por sort_order (empate: os do
 *   produto primeiro). Lê sempre do banco (sem cache): é o que o motor de
 *   pedidos usa para conferir os adicionais escolhidos.
 *
 *   grupo = {
 *     id: int,
 *     title: string,
 *     description: string|null,
 *     type: 'addon'|'flavor',             // adicionais | sabores (pizza meio a meio)
 *     pricing_mode: 'sum'|'highest'|'average',
 *         // sum: cada opção soma o próprio preço;
 *         // highest/average (só em sabores): o sabor mais caro / a média dos sabores
 *         //   escolhidos SUBSTITUI o preço base do produto e as opções do grupo custam 0.
 *         // Grupo "addon" é sempre "sum".
 *     min_selections: int,                // 0 = pode pular
 *     max_selections: int,                // >= 1; soma das quantidades escolhidas no grupo
 *     is_required: bool,                  // obrigatório = pelo menos max(1, min_selections)
 *     sort_order: int,
 *     is_global: bool,                    // compartilhado (página Adicionais)
 *     options: list<{
 *       id: int,
 *       name: string,
 *       description: string|null,
 *       price: int,                       // centavos
 *       image_url: string|null,
 *       image_id: int|null,               // anexo da biblioteca de mídia (srcset)
 *       availability: 'available'|'hidden'|'unavailable',
 *           // só "available" pode ser pedida; "hidden" não aparece na loja;
 *           // "unavailable" aparece apagada ("Indisponível")
 *       sort_order: int
 *     }>                                  // todas as opções, na ordem (inclusive ocultas)
 *   }
 *
 * Regras do pedido (as mesmas do SaaS, aplicadas pelo motor de pedidos):
 * opção precisa ser do próprio produto ou de grupo global aplicável e estar
 * "available"; grupo obrigatório precisa de max(1, min) escolhas; a soma das
 * quantidades no grupo não passa de max_selections.
 */
final class Extras {

	public const TYPES         = array( 'addon', 'flavor' );
	public const PRICING_MODES = array( 'sum', 'highest', 'average' );
	public const AVAILABILITY  = array( 'available', 'hidden', 'unavailable' );

	/** Limites (proteção): grupos por produto, opções por grupo. */
	public const MAX_GROUPS_PER_PRODUCT = 30;
	public const MAX_OPTIONS_PER_GROUP  = 150;
	public const MAX_SELECTIONS         = 100;

	// ── Contrato ────────────────────────────────────────────────────────────

	/**
	 * Grupos de adicionais de cada produto (ver o formato no topo do arquivo).
	 *
	 * @param int[] $productIds
	 * @return array<int, list<array>>
	 */
	public static function forProducts( array $productIds ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $productIds ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$out = array_fill_keys( $ids, array() );

		$products = DB::query( 'products' )->select( 'id', 'category_id' )->whereIn( 'id', $ids )->whereNull( 'deleted_at' )->get();
		if ( empty( $products ) ) {
			return $out;
		}
		$found = array_map( 'intval', array_column( $products, 'id' ) );

		$own     = DB::query( 'extra_groups' )->whereIn( 'product_id', $found )->orderBy( 'sort_order' )->orderBy( 'id' )->get();
		$globals = self::globalRows();

		$globalIds  = array_map( 'intval', array_column( $globals, 'id' ) );
		$categories = self::pivotCategories( $globalIds );
		$excluded   = array();
		if ( ! empty( $globalIds ) ) {
			$rows = DB::query( 'extra_group_exclusions' )->whereIn( 'group_id', $globalIds )->whereIn( 'product_id', $found )->get();
			foreach ( $rows as $r ) {
				$excluded[ (int) $r['group_id'] ][ (int) $r['product_id'] ] = true;
			}
		}

		$options = self::optionsByGroup( array_merge( array_map( 'intval', array_column( $own, 'id' ) ), $globalIds ) );

		$ownByProduct = array();
		foreach ( $own as $g ) {
			$ownByProduct[ (int) $g['product_id'] ][] = $g;
		}

		foreach ( $products as $p ) {
			$pid  = (int) $p['id'];
			$cat  = null !== $p['category_id'] ? (int) $p['category_id'] : 0;
			$list = $ownByProduct[ $pid ] ?? array();

			foreach ( $globals as $g ) {
				$gid  = (int) $g['id'];
				$cats = $categories[ $gid ] ?? array();
				if ( ! empty( $cats ) && ! in_array( $cat, $cats, true ) ) {
					continue;
				}
				if ( isset( $excluded[ $gid ][ $pid ] ) ) {
					continue;
				}
				$list[] = $g;
			}

			// Estável: no empate, os do produto (que vieram antes) ficam primeiro.
			usort( $list, static fn ( array $a, array $b ): int => (int) $a['sort_order'] <=> (int) $b['sort_order'] );

			$out[ $pid ] = array_map(
				static fn ( array $g ): array => self::contractGroup( $g, $options[ (int) $g['id'] ] ?? array() ),
				$list
			);
		}

		return $out;
	}

	/** Grupo no formato do contrato. */
	public static function contractGroup( array $g, array $optionRows ): array {
		$type = self::type( $g['type'] ?? 'addon' );
		return array(
			'id'             => (int) $g['id'],
			'title'          => (string) $g['title'],
			'description'    => isset( $g['description'] ) && '' !== $g['description'] ? (string) $g['description'] : null,
			'type'           => $type,
			'pricing_mode'   => 'flavor' === $type ? self::pricingMode( $g['pricing_mode'] ?? 'sum' ) : 'sum',
			'min_selections' => max( 0, (int) $g['min_selections'] ),
			'max_selections' => max( 1, (int) $g['max_selections'] ),
			'is_required'    => ! empty( $g['is_required'] ),
			'sort_order'     => (int) $g['sort_order'],
			'is_global'      => null === $g['product_id'],
			'options'        => array_map(
				static fn ( array $o ): array => array(
					'id'           => (int) $o['id'],
					'name'         => (string) $o['name'],
					'description'  => isset( $o['description'] ) && '' !== $o['description'] ? (string) $o['description'] : null,
					'price'        => (int) $o['price'],
					'image_url'    => ! empty( $o['image_url'] ) ? (string) $o['image_url'] : null,
					'image_id'     => ! empty( $o['image_id'] ) ? (int) $o['image_id'] : null,
					'availability' => self::availability( $o['availability'] ?? 'available' ),
					'sort_order'   => (int) $o['sort_order'],
				),
				$optionRows
			),
		);
	}

	// ── Painel ──────────────────────────────────────────────────────────────

	/** Grupos do próprio produto, com as opções (formato do painel). */
	public static function ownGroups( int $productId ): array {
		$groups  = DB::query( 'extra_groups' )->where( 'product_id', $productId )->orderBy( 'sort_order' )->orderBy( 'id' )->get();
		$options = self::optionsByGroup( array_map( 'intval', array_column( $groups, 'id' ) ) );

		return array_map( static fn ( array $g ): array => self::panelGroup( $g, $options[ (int) $g['id'] ] ?? array() ), $groups );
	}

	/** Grupos globais que valem para o produto (formato do painel). */
	public static function globalGroupsFor( int $productId ): array {
		$groups = array_values( array_filter( self::forProducts( array( $productId ) )[ $productId ] ?? array(), static fn ( array $g ): bool => $g['is_global'] ) );
		if ( empty( $groups ) ) {
			return array();
		}
		$ids     = array_column( $groups, 'id' );
		$rows    = DB::query( 'extra_groups' )->whereIn( 'id', $ids )->get();
		$byId    = array_column( $rows, null, 'id' );
		$options = self::optionsByGroup( array_map( 'intval', $ids ) );

		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $byId[ $id ] ) ) {
				$out[] = self::panelGroup( $byId[ $id ], $options[ (int) $id ] ?? array() );
			}
		}
		return $out;
	}

	/**
	 * Grupos globais da página "Adicionais": com opções, categorias e produtos
	 * deixados de fora.
	 */
	public static function globalGroupsForPanel(): array {
		$groups = self::globalRows();
		$ids    = array_map( 'intval', array_column( $groups, 'id' ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$options = self::optionsByGroup( $ids );

		$categories = array();
		$rows       = DB::query( 'extra_group_category', 'gc' )
			->join( 'categories', 'c', 'c.id', '=', 'gc.category_id' )
			->select( 'gc.group_id', 'c.id', 'c.name' )
			->whereIn( 'gc.group_id', $ids )
			->orderBy( 'c.sort_order' )
			->orderBy( 'c.id' )
			->get();
		foreach ( $rows as $r ) {
			$categories[ (int) $r['group_id'] ][] = array(
				'id'   => (int) $r['id'],
				'name' => (string) $r['name'],
			);
		}

		$excluded = array();
		$rows     = DB::query( 'extra_group_exclusions', 'ge' )
			->join( 'products', 'p', 'p.id', '=', 'ge.product_id' )
			->select( 'ge.group_id', 'p.id', 'p.name', 'p.category_id' )
			->whereIn( 'ge.group_id', $ids )
			->whereNull( 'p.deleted_at' )
			->orderBy( 'p.name' )
			->get();
		foreach ( $rows as $r ) {
			$excluded[ (int) $r['group_id'] ][] = array(
				'id'          => (int) $r['id'],
				'name'        => (string) $r['name'],
				'category_id' => null !== $r['category_id'] ? (int) $r['category_id'] : null,
			);
		}

		return array_map(
			static function ( array $g ) use ( $options, $categories, $excluded ): array {
				$id                       = (int) $g['id'];
				$out                      = self::panelGroup( $g, $options[ $id ] ?? array() );
				$out['categories']        = $categories[ $id ] ?? array();
				$out['excluded_products'] = $excluded[ $id ] ?? array();
				return $out;
			},
			$groups
		);
	}

	/** Grupo → formato do painel (o mesmo do modelo ExtraGroup do SaaS). */
	public static function panelGroup( array $g, array $optionRows ): array {
		$type = self::type( $g['type'] ?? 'addon' );
		return array(
			'id'             => (int) $g['id'],
			'product_id'     => null !== $g['product_id'] ? (int) $g['product_id'] : null,
			'category_id'    => null,
			'title'          => (string) $g['title'],
			'description'    => isset( $g['description'] ) && '' !== $g['description'] ? (string) $g['description'] : null,
			'type'           => $type,
			'pricing_mode'   => 'flavor' === $type ? self::pricingMode( $g['pricing_mode'] ?? 'sum' ) : 'sum',
			'min_selections' => (int) $g['min_selections'],
			'max_selections' => (int) $g['max_selections'],
			'is_required'    => ! empty( $g['is_required'] ),
			'sort_order'     => (int) $g['sort_order'],
			'options'        => array_map( array( self::class, 'panelOption' ), $optionRows ),
		);
	}

	/** Opção → formato do painel. */
	public static function panelOption( array $o ): array {
		$image = ! empty( $o['image_url'] ) ? (string) $o['image_url'] : null;
		return array(
			'id'           => (int) $o['id'],
			'group_id'     => (int) $o['group_id'],
			'name'         => (string) $o['name'],
			'description'  => isset( $o['description'] ) && '' !== $o['description'] ? (string) $o['description'] : null,
			'price'        => (int) $o['price'],
			'availability' => self::availability( $o['availability'] ?? 'available' ),
			'image'        => $image,
			'image_id'     => ! empty( $o['image_id'] ) ? (int) $o['image_id'] : null,
			'image_url'    => $image,
			'sort_order'   => (int) $o['sort_order'],
		);
	}

	/**
	 * Retrato do grupo para os ganchos (com opções e, no global, as categorias
	 * e exclusões).
	 */
	public static function snapshot( int $groupId ): ?array {
		$g = self::findGroup( $groupId );
		if ( null === $g ) {
			return null;
		}
		$out = self::panelGroup( $g, self::optionsByGroup( array( $groupId ) )[ $groupId ] ?? array() );
		if ( null === $g['product_id'] ) {
			$out['category_ids']        = array_map( 'intval', DB::query( 'extra_group_category' )->where( 'group_id', $groupId )->pluck( 'category_id' ) );
			$out['exclude_product_ids'] = array_map( 'intval', DB::query( 'extra_group_exclusions' )->where( 'group_id', $groupId )->pluck( 'product_id' ) );
		}
		return $out;
	}

	// ── Leitura ─────────────────────────────────────────────────────────────

	public static function findGroup( int $id ): ?array {
		return $id > 0 ? DB::query( 'extra_groups' )->find( $id ) : null;
	}

	/** @throws HttpException 404 */
	public static function findGroupOrFail( int $id ): array {
		$row = self::findGroup( $id );
		if ( null === $row ) {
			throw HttpException::notFound( 'Grupo de adicionais não encontrado. Ele pode ter sido excluído.' );
		}
		return $row;
	}

	public static function findOption( int $id ): ?array {
		return $id > 0 ? DB::query( 'extra_options' )->find( $id ) : null;
	}

	/** @throws HttpException 404 */
	public static function findOptionOrFail( int $id ): array {
		$row = self::findOption( $id );
		if ( null === $row ) {
			throw HttpException::notFound( 'Opção não encontrada. Ela pode ter sido excluída.' );
		}
		return $row;
	}

	/** Todos os grupos globais, na ordem. */
	public static function globalRows(): array {
		return DB::query( 'extra_groups' )->whereNull( 'product_id' )->orderBy( 'sort_order' )->orderBy( 'id' )->get();
	}

	/**
	 * Opções de vários grupos numa consulta: [group_id => list<linha>].
	 *
	 * @param int[] $groupIds
	 */
	public static function optionsByGroup( array $groupIds ): array {
		$groupIds = array_values( array_unique( array_filter( array_map( 'intval', $groupIds ) ) ) );
		if ( empty( $groupIds ) ) {
			return array();
		}
		$out = array();
		foreach ( DB::query( 'extra_options' )->whereIn( 'group_id', $groupIds )->orderBy( 'sort_order' )->orderBy( 'id' )->get() as $o ) {
			$out[ (int) $o['group_id'] ][] = $o;
		}
		return $out;
	}

	/**
	 * Categorias de cada grupo global: [group_id => list<category_id>].
	 *
	 * @param int[] $groupIds
	 */
	public static function pivotCategories( array $groupIds ): array {
		if ( empty( $groupIds ) ) {
			return array();
		}
		$out = array();
		foreach ( DB::query( 'extra_group_category' )->whereIn( 'group_id', $groupIds )->get() as $r ) {
			$out[ (int) $r['group_id'] ][] = (int) $r['category_id'];
		}
		return $out;
	}

	// ── Escrita ─────────────────────────────────────────────────────────────

	/**
	 * Apaga grupos com as opções e os vínculos (categorias e exclusões).
	 *
	 * @param int[] $groupIds
	 */
	public static function deleteGroups( array $groupIds ): void {
		$groupIds = array_values( array_unique( array_filter( array_map( 'intval', $groupIds ) ) ) );
		if ( empty( $groupIds ) ) {
			return;
		}
		DB::transaction(
			static function () use ( $groupIds ): void {
				DB::query( 'extra_options' )->whereIn( 'group_id', $groupIds )->delete();
				DB::query( 'extra_group_category' )->whereIn( 'group_id', $groupIds )->delete();
				DB::query( 'extra_group_exclusions' )->whereIn( 'group_id', $groupIds )->delete();
				DB::query( 'extra_groups' )->whereIn( 'id', $groupIds )->delete();
			}
		);
	}

	// ── Normalização ────────────────────────────────────────────────────────

	public static function type( $type ): string {
		return in_array( $type, self::TYPES, true ) ? (string) $type : 'addon';
	}

	public static function pricingMode( $mode ): string {
		return in_array( $mode, self::PRICING_MODES, true ) ? (string) $mode : 'sum';
	}

	public static function availability( $value ): string {
		return in_array( $value, self::AVAILABILITY, true ) ? (string) $value : 'available';
	}
}
