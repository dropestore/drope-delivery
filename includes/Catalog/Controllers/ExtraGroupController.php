<?php
/**
 * Painel › Cardápio › grupos de adicionais do produto (porte do
 * ExtraGroupController do SaaS): criar, editar, excluir e reordenar.
 *
 * As regras de grupo (título, tipo, cobrança dos sabores, mínimo e máximo)
 * são as mesmas para os grupos compartilhados (GlobalExtraController).
 *
 * Toda escrita derruba o cache do cardápio e dispara
 * drope_delivery_extra_group_saved / drope_delivery_extra_group_deleted.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog\Controllers;

use DropeDelivery\Catalog\Extras;
use DropeDelivery\Catalog\Products;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\ValidationException;
use DropeDelivery\Support\Validator;

defined( 'ABSPATH' ) || exit;

final class ExtraGroupController {

	/** Limite de itens numa reordenação (proteção). */
	public const MAX_REORDER = 500;

	public function store( Request $request, string $product ): Response {
		$row = Products::findOrFail( (int) $product );
		$pid = (int) $row['id'];

		if ( DB::query( 'extra_groups' )->where( 'product_id', $pid )->count() >= Extras::MAX_GROUPS_PER_PRODUCT ) {
			return Response::errors( array(), sprintf( 'Este produto já tem %d grupos de adicionais, o máximo. Exclua um grupo antes de criar outro.', Extras::MAX_GROUPS_PER_PRODUCT ) );
		}

		$data = self::groupData( $request->all(), null );
		$now  = DB::now();

		$data['product_id'] = $pid;
		$data['sort_order'] = (int) DB::query( 'extra_groups' )->where( 'product_id', $pid )->max( 'sort_order' ) + 1;
		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		$id = DB::query( 'extra_groups' )->insert( $data );

		self::saved( $id, null );

		return Response::back()->with( 'success', 'Grupo de adicionais criado!' );
	}

	public function update( Request $request, string $group ): Response {
		$before = Extras::findGroupOrFail( (int) $group );
		$id     = (int) $before['id'];
		$old    = Extras::snapshot( $id );

		$data               = self::groupData( $request->all(), $before );
		$data['updated_at'] = DB::now();

		DB::query( 'extra_groups' )->where( 'id', $id )->update( $data );

		self::saved( $id, $old );

		return Response::back()->with( 'success', 'Grupo atualizado!' );
	}

	public function destroy( Request $request, string $group ): Response {
		$row = Extras::findGroupOrFail( (int) $group );
		$id  = (int) $row['id'];
		$old = Extras::snapshot( $id ) ?? array();

		Extras::deleteGroups( array( $id ) );

		self::deleted( $id, $old );

		return Response::back()->with( 'success', 'Grupo excluído.' );
	}

	/** order[] = {id, sort_order} dos grupos de um produto. */
	public function reorder( Request $request ): Response {
		$positions = self::positions( $request );

		// Só grupos de produto (os compartilhados têm a própria ordem).
		$ids       = DB::query( 'extra_groups' )->whereIn( 'id', array_keys( $positions ) )->whereNotNull( 'product_id' )->pluck( 'id' );
		$positions = array_intersect_key( $positions, array_flip( array_map( 'intval', $ids ) ) );

		CategoryController::applyOrder( 'extra_groups', $positions );
		Products::changed();

		/**
		 * Grupos de adicionais reordenados.
		 *
		 * @param array<int,int> $positions id => posição
		 */
		do_action( 'drope_delivery_extra_groups_reordered', $positions );

		return Response::json( array( 'message' => 'Reordenado' ) );
	}

	// ── Compartilhado com os grupos globais e as opções ─────────────────────

	/**
	 * Campos do grupo (StoreExtraGroupRequest do SaaS) prontos para gravar.
	 * Na edição ($before), campo que não veio não é tocado.
	 *
	 * Cobrança: grupo de adicionais sempre soma; grupo de sabores usa o modo
	 * escolhido (sem escolha: o atual, ou "o sabor mais caro" num grupo novo).
	 *
	 * @throws ValidationException
	 */
	public static function groupData( array $input, ?array $before ): array {
		$maybe = null !== $before ? 'sometimes|' : '';

		$data = Validator::make(
			$input,
			array(
				'title'          => $maybe . 'required|string|min:2|max:80',
				'description'    => $maybe . 'nullable|text|max:300',
				'type'           => $maybe . 'required|in:addon,flavor',
				'pricing_mode'   => 'nullable|in:sum,highest,average',
				'min_selections' => $maybe . 'required|integer|min:0|max:' . Extras::MAX_SELECTIONS,
				'max_selections' => $maybe . 'required|integer|min:1|max:' . Extras::MAX_SELECTIONS,
				'is_required'    => 'sometimes|boolean',
			),
			array(
				'title'          => 'o título do grupo',
				'type'           => 'o tipo do grupo',
				'min_selections' => 'o mínimo de escolhas',
				'max_selections' => 'o máximo de escolhas',
			)
		);

		$min = $data['min_selections'] ?? ( null !== $before ? (int) $before['min_selections'] : 0 );
		$max = $data['max_selections'] ?? ( null !== $before ? (int) $before['max_selections'] : 1 );
		if ( $min > $max ) {
			throw ValidationException::with( 'min_selections', 'O mínimo de escolhas não pode ser maior que o máximo.' );
		}

		$type = $data['type'] ?? ( null !== $before ? Extras::type( $before['type'] ) : 'addon' );
		$mode = $data['pricing_mode'] ?? null;
		unset( $data['pricing_mode'] );

		if ( 'flavor' !== $type ) {
			$data['pricing_mode'] = 'sum';
		} elseif ( null !== $mode ) {
			$data['pricing_mode'] = $mode;
		} elseif ( null !== $before && 'flavor' === $before['type'] ) {
			$data['pricing_mode'] = Extras::pricingMode( $before['pricing_mode'] );
		} else {
			$data['pricing_mode'] = 'highest';
		}

		if ( array_key_exists( 'description', $data ) && '' === (string) $data['description'] ) {
			$data['description'] = null;
		}

		return $data;
	}

	/**
	 * Reordenação: order[] = {id, sort_order} → [id => posição].
	 *
	 * @return array<int,int>
	 * @throws ValidationException
	 */
	public static function positions( Request $request ): array {
		$data = $request->validate(
			array(
				'order'              => 'required|array|max:' . self::MAX_REORDER,
				'order.*.id'         => 'required|integer|min:1',
				'order.*.sort_order' => 'required|integer|min:0|max:100000',
			)
		);

		$positions = array();
		foreach ( $data['order'] as $item ) {
			$positions[ (int) $item['id'] ] = (int) $item['sort_order'];
		}
		return $positions;
	}

	/**
	 * Depois de criar ou alterar um grupo (ou uma opção dele): cache e gancho.
	 *
	 * @param array|null $before retrato anterior (null = criado agora)
	 */
	public static function saved( int $id, ?array $before ): void {
		Products::changed();

		/**
		 * Grupo de adicionais criado ou alterado no painel — também quando
		 * uma opção dele é criada, alterada, excluída ou reordenada.
		 *
		 * @param int        $id
		 * @param array      $after  retrato do grupo (Extras::snapshot: com opções; no
		 *                           compartilhado, também category_ids e exclude_product_ids)
		 * @param array|null $before retrato anterior (null = criado agora)
		 */
		do_action( 'drope_delivery_extra_group_saved', $id, Extras::snapshot( $id ) ?? array(), $before );
	}

	/** Depois de excluir um grupo: cache e gancho. */
	public static function deleted( int $id, array $before ): void {
		Products::changed();

		/**
		 * Grupo de adicionais excluído no painel (com as opções e os vínculos).
		 *
		 * @param int   $id
		 * @param array $before retrato do grupo antes da exclusão
		 */
		do_action( 'drope_delivery_extra_group_deleted', $id, $before );
	}
}
