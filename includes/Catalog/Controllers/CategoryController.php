<?php
/**
 * Painel › Cardápio › Categorias (porte do CategoryController do SaaS).
 *
 * Esta é a tela de referência para portar as outras: mesmas props, mesmos
 * textos e o mesmo comportamento do SaaS, com o banco próprio do plugin.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog\Controllers;

use DropeDelivery\Catalog\Availability;
use DropeDelivery\Catalog\Categories;
use DropeDelivery\Catalog\Slugs;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\Media;

defined( 'ABSPATH' ) || exit;

final class CategoryController {

	/** Limite de itens numa reordenação (proteção). */
	private const MAX_REORDER = 500;

	public function index( Request $request ): Response {
		return Response::page(
			'Owner/Category/Index',
			array(
				'categories' => Categories::all(),
			)
		);
	}

	public function store( Request $request ): Response {
		$data = $this->validated( $request );
		$now  = DB::now();

		$data['slug']       = Slugs::unique( 'categories', $data['name'], 0, 'categoria' );
		$data['sort_order'] = (int) DB::query( 'categories' )->max( 'sort_order' ) + 1;
		$data['is_active']  = $data['is_active'] ?? true;
		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		$id = DB::query( 'categories' )->insert( $data );

		Categories::changed();

		/**
		 * Categoria criada ou alterada no painel.
		 *
		 * @param int        $id
		 * @param array      $after  linha nova
		 * @param array|null $before linha anterior (null = criada agora)
		 */
		do_action( 'drope_delivery_category_saved', $id, Categories::find( $id ) ?? array(), null );

		return Response::back()->with( 'success', 'Categoria criada com sucesso!' );
	}

	public function update( Request $request, string $category ): Response {
		$before = Categories::findOrFail( (int) $category );
		$data   = $this->validated( $request );

		if ( isset( $data['name'] ) ) {
			$data['slug'] = Slugs::unique( 'categories', $data['name'], (int) $before['id'], 'categoria' );
		}
		$data['updated_at'] = DB::now();

		DB::query( 'categories' )->where( 'id', (int) $before['id'] )->update( $data );

		Categories::changed();
		do_action( 'drope_delivery_category_saved', (int) $before['id'], Categories::find( (int) $before['id'] ) ?? array(), $before );

		return Response::back()->with( 'success', 'Categoria atualizada!' );
	}

	public function destroy( Request $request, string $category ): Response {
		$row = Categories::findOrFail( (int) $category );
		$id  = (int) $row['id'];

		if ( Categories::hasProducts( $id ) ) {
			$message = 'Não é possível excluir uma categoria com produtos. Mova os produtos primeiro.';
			return Response::errors( array( 'error' => $message ), $message );
		}

		// Grupo compartilhado só desta categoria passaria a valer para todas (nenhuma = todas).
		$group = self::soleCategoryGroup( $id );
		if ( null !== $group ) {
			$message = sprintf( 'Esta categoria é a única do grupo de adicionais “%s”. Em Adicionais, escolha outras categorias para o grupo ou exclua o grupo antes.', $group );
			return Response::errors( array( 'error' => $message ), $message );
		}

		DB::transaction(
			static function () use ( $id ): void {
				DB::query( 'categories' )->where( 'id', $id )->delete();
				DB::query( 'extra_group_category' )->where( 'category_id', $id )->delete();
				// Produtos já excluídos não ficam apontando para uma categoria que não existe.
				DB::query( 'products' )->where( 'category_id', $id )->whereNotNull( 'deleted_at' )->update( array( 'category_id' => null ) );
			}
		);

		Categories::changed();

		/**
		 * Categoria excluída no painel.
		 *
		 * @param int   $id
		 * @param array $before linha excluída
		 */
		do_action( 'drope_delivery_category_deleted', $id, $row );

		return Response::back()->with( 'success', 'Categoria excluída.' );
	}

	/** Arrastar e soltar: order[] = {id, sort_order}. Responde JSON (a tela usa fetch). */
	public function reorder( Request $request ): Response {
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

		self::applyOrder( 'categories', $positions );
		Categories::changed();

		/**
		 * Categorias reordenadas.
		 *
		 * @param array<int,int> $positions id => posição
		 */
		do_action( 'drope_delivery_categories_reordered', $positions );

		return Response::json( array( 'message' => 'Reordenado com sucesso' ) );
	}

	/**
	 * Grava várias posições num UPDATE só (CASE), dentro da tabela informada.
	 *
	 * @param array<int,int> $positions id => sort_order
	 */
	public static function applyOrder( string $table, array $positions ): void {
		if ( empty( $positions ) ) {
			return;
		}
		$cases = array();
		foreach ( $positions as $id => $position ) {
			$cases[] = 'WHEN ' . (int) $id . ' THEN ' . (int) $position;
		}
		DB::statement(
			sprintf(
				'UPDATE `%s` SET `sort_order` = CASE `id` %s ELSE `sort_order` END, `updated_at` = %s WHERE `id` IN (%s)',
				DB::table( $table ),
				implode( ' ', $cases ),
				DB::literal( DB::now() ),
				implode( ',', array_map( 'intval', array_keys( $positions ) ) )
			)
		);
	}

	/** Título do grupo compartilhado que só tem esta categoria, ou null. */
	private static function soleCategoryGroup( int $categoryId ): ?string {
		$groupIds = array_map( 'intval', DB::query( 'extra_group_category' )->where( 'category_id', $categoryId )->pluck( 'group_id' ) );
		if ( empty( $groupIds ) ) {
			return null;
		}
		$shared = DB::query( 'extra_group_category' )
			->select( 'group_id' )
			->whereIn( 'group_id', $groupIds )
			->groupBy( 'group_id' )
			->havingRaw( 'COUNT(*) = 1' )
			->pluck( 'group_id' );
		if ( empty( $shared ) ) {
			return null;
		}
		$title = DB::query( 'extra_groups' )->whereIn( 'id', array_map( 'intval', $shared ) )->whereNull( 'product_id' )->orderBy( 'sort_order' )->value( 'title' );
		return null !== $title ? (string) $title : null;
	}

	/**
	 * Campos aceitos na criação e na edição (mesmas regras do StoreCategoryRequest do SaaS).
	 */
	private function validated( Request $request ): array {
		$data = $request->validate(
			array(
				'name'                 => 'required|string|min:2|max:80',
				'is_active'            => 'sometimes|boolean',
				'description'          => 'sometimes|nullable|text|max:300',
				'display_mode'         => 'sometimes|nullable|in:cards,list,grid,carousel',
				'availability_windows' => 'sometimes|nullable|raw',
			),
			array( 'name' => 'o nome da categoria' )
		);

		if ( array_key_exists( 'availability_windows', $data ) ) {
			$data['availability_windows'] = Availability::encode( Availability::validated( $data['availability_windows'] ) );
		}

		// Imagem: arquivo novo (image), escolhida na biblioteca (image_id) ou removida (remove_image).
		$data = array_merge( $data, Media::fromRequest( $request, 'image', 'image_id', 'remove_image', 'medium_large' ) );

		return $data;
	}
}
