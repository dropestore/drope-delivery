<?php
/**
 * Painel › Cardápio › opções dos grupos de adicionais (porte do
 * ExtraOptionController do SaaS): criar, editar (com foto), excluir,
 * disponível/indisponível e reordenar. Vale para grupos do produto e
 * compartilhados.
 *
 * A foto da opção chega no FormData (image), por isso a edição também
 * aceita POST /dashboard/extra-options/{id}.
 *
 * Cada mudança conta como alteração do grupo: derruba o cache do cardápio e
 * dispara drope_delivery_extra_group_saved com o retrato antes e depois.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog\Controllers;

use DropeDelivery\Catalog\Extras;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\Media;
use DropeDelivery\Support\ValidationException;
use DropeDelivery\Support\Validator;

defined( 'ABSPATH' ) || exit;

final class ExtraOptionController {

	public function store( Request $request, string $group ): Response {
		$g   = Extras::findGroupOrFail( (int) $group );
		$gid = (int) $g['id'];

		if ( DB::query( 'extra_options' )->where( 'group_id', $gid )->count() >= Extras::MAX_OPTIONS_PER_GROUP ) {
			return Response::errors( array(), sprintf( 'Este grupo já tem %d opções, o máximo. Exclua uma opção antes de criar outra.', Extras::MAX_OPTIONS_PER_GROUP ) );
		}

		$before = Extras::snapshot( $gid );
		$data   = $this->validated( $request, null );
		$now    = DB::now();

		$data['group_id']   = $gid;
		$data['sort_order'] = (int) DB::query( 'extra_options' )->where( 'group_id', $gid )->max( 'sort_order' ) + 1;
		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		DB::query( 'extra_options' )->insert( $data );

		ExtraGroupController::saved( $gid, $before );

		return Response::back()->with( 'success', 'Opção adicionada!' );
	}

	public function update( Request $request, string $option ): Response {
		$row    = Extras::findOptionOrFail( (int) $option );
		$gid    = (int) $row['group_id'];
		$before = Extras::snapshot( $gid );

		$data               = $this->validated( $request, $row );
		$data['updated_at'] = DB::now();

		DB::query( 'extra_options' )->where( 'id', (int) $row['id'] )->update( $data );

		ExtraGroupController::saved( $gid, $before );

		return Response::back()->with( 'success', 'Opção atualizada!' );
	}

	public function destroy( Request $request, string $option ): Response {
		$row    = Extras::findOptionOrFail( (int) $option );
		$gid    = (int) $row['group_id'];
		$before = Extras::snapshot( $gid );

		DB::query( 'extra_options' )->where( 'id', (int) $row['id'] )->delete();

		ExtraGroupController::saved( $gid, $before );

		return Response::back()->with( 'success', 'Opção excluída.' );
	}

	/** Disponível ↔ indisponível (oculta volta para disponível), como no SaaS. */
	public function toggleAvailability( Request $request, string $option ): Response {
		$row    = Extras::findOptionOrFail( (int) $option );
		$gid    = (int) $row['group_id'];
		$before = Extras::snapshot( $gid );
		$next   = 'available' === $row['availability'] ? 'unavailable' : 'available';

		DB::query( 'extra_options' )->where( 'id', (int) $row['id'] )->update(
			array(
				'availability' => $next,
				'updated_at'   => DB::now(),
			)
		);

		ExtraGroupController::saved( $gid, $before );

		// As telas chamam pelo router: recarregam a página.
		return Response::back();
	}

	/** order[] = {id, sort_order}: opções de um mesmo grupo. */
	public function reorder( Request $request ): Response {
		$positions = ExtraGroupController::positions( $request );

		$rows   = DB::query( 'extra_options' )->select( 'id', 'group_id' )->whereIn( 'id', array_keys( $positions ) )->get();
		$groups = array_values( array_unique( array_map( 'intval', array_column( $rows, 'group_id' ) ) ) );
		$found  = array_flip( array_map( 'intval', array_column( $rows, 'id' ) ) );

		$before = array();
		foreach ( $groups as $gid ) {
			$before[ $gid ] = Extras::snapshot( $gid );
		}

		CategoryController::applyOrder( 'extra_options', array_intersect_key( $positions, $found ) );

		foreach ( $groups as $gid ) {
			ExtraGroupController::saved( $gid, $before[ $gid ] );
		}

		return Response::back();
	}

	/**
	 * Campos da opção (StoreExtraOptionRequest do SaaS) + foto.
	 * Na edição, campo que não veio não é tocado.
	 *
	 * @throws ValidationException
	 */
	private function validated( Request $request, ?array $before ): array {
		$maybe = null !== $before ? 'sometimes|' : '';

		$data = Validator::make(
			$request->all(),
			array(
				'name'         => $maybe . 'required|string|min:1|max:80',
				'price'        => $maybe . 'required|integer|min:0|max:100000000',
				'description'  => $maybe . 'nullable|text|max:200',
				'availability' => $maybe . 'required|in:available,hidden,unavailable',
			),
			array(
				'name'         => 'o nome da opção',
				'price'        => 'o preço',
				'availability' => 'a disponibilidade',
			)
		);

		// Foto (só com o resto certo, para não deixar anexo órfão): arquivo novo
		// (image), escolhida na biblioteca (image_id) ou removida (remove_image).
		$image = Media::fromRequest( $request, 'image', 'image_id', 'remove_image', 'medium' );

		if ( array_key_exists( 'description', $data ) && '' === (string) $data['description'] ) {
			$data['description'] = null;
		}

		return array_merge( $data, $image );
	}
}
