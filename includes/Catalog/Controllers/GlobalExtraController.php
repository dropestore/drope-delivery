<?php
/**
 * Painel › Cardápio › Adicionais (grupos compartilhados), porte do
 * GlobalExtraController do SaaS.
 *
 * Grupo compartilhado = extra_groups com product_id NULL. Vale para os
 * produtos das categorias escolhidas (nenhuma = todas), menos os produtos
 * deixados de fora (extra_group_exclusions). As opções usam as rotas de
 * ExtraOptionController, como no SaaS.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog\Controllers;

use DropeDelivery\Catalog\Extras;
use DropeDelivery\Catalog\Products;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\ValidationException;
use DropeDelivery\Support\Validator;

defined( 'ABSPATH' ) || exit;

final class GlobalExtraController {

	/** Limite de grupos compartilhados (proteção). */
	private const MAX_GROUPS = 200;

	public function index( Request $request ): Response {
		$categories = DB::query( 'categories' )->select( 'id', 'name' )->orderBy( 'sort_order' )->orderBy( 'id' )->get();
		$products   = DB::query( 'products' )->select( 'id', 'name', 'category_id' )->whereNull( 'deleted_at' )->orderBy( 'name' )->orderBy( 'id' )->get();

		return Response::page(
			'Owner/GlobalExtras/Index',
			array(
				'groups'     => Extras::globalGroupsForPanel(),
				'categories' => array_map(
					static fn ( array $c ): array => array(
						'id'   => (int) $c['id'],
						'name' => (string) $c['name'],
					),
					$categories
				),
				'products'   => array_map(
					static fn ( array $p ): array => array(
						'id'          => (int) $p['id'],
						'name'        => (string) $p['name'],
						'category_id' => null !== $p['category_id'] ? (int) $p['category_id'] : null,
					),
					$products
				),
			)
		);
	}

	public function store( Request $request ): Response {
		if ( DB::query( 'extra_groups' )->whereNull( 'product_id' )->count() >= self::MAX_GROUPS ) {
			return Response::errors( array(), sprintf( 'Você já tem %d grupos compartilhados, o máximo. Exclua um grupo antes de criar outro.', self::MAX_GROUPS ) );
		}

		[ $data, $categoryIds, $excludeIds ] = $this->validated( $request, null );
		$now = DB::now();

		$data['product_id'] = null;
		$data['sort_order'] = (int) DB::query( 'extra_groups' )->whereNull( 'product_id' )->max( 'sort_order' ) + 1;
		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		$id = DB::transaction(
			static function () use ( $data, $categoryIds, $excludeIds ): int {
				$id = DB::query( 'extra_groups' )->insert( $data );
				self::sync( $id, $categoryIds, $excludeIds );
				return $id;
			}
		);

		ExtraGroupController::saved( $id, null );

		return Response::back()->with( 'success', 'Grupo global criado.' );
	}

	public function update( Request $request, string $group ): Response {
		$before = $this->findGlobal( (int) $group );
		$id     = (int) $before['id'];
		$old    = Extras::snapshot( $id );

		[ $data, $categoryIds, $excludeIds ] = $this->validated( $request, $before );
		$data['updated_at']                  = DB::now();

		DB::transaction(
			static function () use ( $id, $data, $categoryIds, $excludeIds ): void {
				DB::query( 'extra_groups' )->where( 'id', $id )->update( $data );
				self::sync( $id, $categoryIds, $excludeIds );
			}
		);

		ExtraGroupController::saved( $id, $old );

		return Response::back()->with( 'success', 'Grupo global atualizado.' );
	}

	public function destroy( Request $request, string $group ): Response {
		$row = $this->findGlobal( (int) $group );
		$id  = (int) $row['id'];
		$old = Extras::snapshot( $id ) ?? array();

		Extras::deleteGroups( array( $id ) );

		ExtraGroupController::deleted( $id, $old );

		return Response::back()->with( 'success', 'Grupo global removido.' );
	}

	/** order[] = {id, sort_order} dos grupos compartilhados. */
	public function reorder( Request $request ): Response {
		$positions = ExtraGroupController::positions( $request );

		$ids       = DB::query( 'extra_groups' )->whereIn( 'id', array_keys( $positions ) )->whereNull( 'product_id' )->pluck( 'id' );
		$positions = array_intersect_key( $positions, array_flip( array_map( 'intval', $ids ) ) );

		CategoryController::applyOrder( 'extra_groups', $positions );
		Products::changed();

		/** Este gancho está documentado em ExtraGroupController::reorder(). */
		do_action( 'drope_delivery_extra_groups_reordered', $positions );

		return Response::back();
	}

	/**
	 * Campos do grupo + categorias + produtos deixados de fora.
	 *
	 * @return array{0: array, 1: list<int>, 2: list<int>}
	 * @throws ValidationException
	 */
	private function validated( Request $request, ?array $before ): array {
		$input  = $request->all();
		$errors = array();
		$data   = array();

		try {
			$data = ExtraGroupController::groupData( $input, $before );
		} catch ( ValidationException $e ) {
			$errors = $e->errors();
		}

		$lists = array();
		try {
			$lists = Validator::make(
				$input,
				array(
					'category_ids'          => 'nullable|array|max:500',
					'category_ids.*'        => 'integer|exists:categories,id',
					'exclude_product_ids'   => 'nullable|array|max:5000',
					'exclude_product_ids.*' => 'integer|exists:products,id',
				)
			);
		} catch ( ValidationException $e ) {
			$errors += $this->listErrors( $e->errors() );
		}

		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors );
		}

		$categoryIds = array_values( array_unique( array_map( 'intval', (array) ( $lists['category_ids'] ?? array() ) ) ) );
		$excludeIds  = array_values( array_unique( array_map( 'intval', (array) ( $lists['exclude_product_ids'] ?? array() ) ) ) );

		// Produto excluído não precisa ficar de fora de nada.
		if ( ! empty( $excludeIds ) ) {
			$excludeIds = array_map( 'intval', DB::query( 'products' )->whereIn( 'id', $excludeIds )->whereNull( 'deleted_at' )->pluck( 'id' ) );
		}

		return array( $data, $categoryIds, $excludeIds );
	}

	/** "category_ids.3: Item não encontrado." → mensagem no campo da lista. */
	private function listErrors( array $errors ): array {
		$out = array();
		foreach ( $errors as $key => $message ) {
			if ( str_starts_with( (string) $key, 'category_ids' ) ) {
				$out['category_ids'] = 'Uma das categorias escolhidas não existe mais. Recarregue a página e tente de novo.';
			} elseif ( str_starts_with( (string) $key, 'exclude_product_ids' ) ) {
				$out['exclude_product_ids'] = 'Um dos produtos escolhidos não existe mais. Recarregue a página e tente de novo.';
			} else {
				$out[ $key ] = $message;
			}
		}
		return $out;
	}

	/** Troca as categorias e as exclusões do grupo pelas novas listas. */
	private static function sync( int $id, array $categoryIds, array $excludeIds ): void {
		DB::query( 'extra_group_category' )->where( 'group_id', $id )->delete();
		DB::query( 'extra_group_exclusions' )->where( 'group_id', $id )->delete();

		DB::query( 'extra_group_category' )->insertMany(
			array_map(
				static fn ( int $categoryId ): array => array(
					'group_id'    => $id,
					'category_id' => $categoryId,
				),
				$categoryIds
			)
		);
		DB::query( 'extra_group_exclusions' )->insertMany(
			array_map(
				static fn ( int $productId ): array => array(
					'group_id'   => $id,
					'product_id' => $productId,
				),
				$excludeIds
			)
		);
	}

	/**
	 * Grupo compartilhado ou erro (um grupo de produto não se edita por aqui).
	 *
	 * @throws HttpException
	 */
	private function findGlobal( int $id ): array {
		$row = Extras::findGroupOrFail( $id );
		if ( null !== $row['product_id'] ) {
			throw HttpException::forbidden( 'Este grupo é de um produto. Edite-o na página do produto.' );
		}
		return $row;
	}
}
