<?php
/**
 * Painel › Cardápio › Produtos (porte do ProductController do SaaS).
 *
 * Mesmas props, regras e mensagens do SaaS. Diferenças do WordPress:
 *  - a imagem vai para a biblioteca de mídia (image_id + image_url) e o
 *    anexo antigo não é apagado ao trocar ou excluir (ele pode estar em uso
 *    em outro lugar do site; o lojista apaga na biblioteca se quiser);
 *  - estoque (manage_stock, stock_quantity): o núcleo não confere esses campos
 *    do formulário; com o estoque do PRO, ele confere e manda gravar pelo
 *    filtro drope_delivery_product_validate (sem ele, os campos são ignorados);
 *  - excluir é "soft delete" (deleted_at), como no SaaS;
 *  - a edição chega como POST com FormData (a foto vai junto), por isso
 *    POST /dashboard/products/{id} também atualiza;
 *  - extras do porte: duplicar e ligar/desligar destaque pela lista.
 *
 * Toda escrita derruba o cache do cardápio (Products::changed) e dispara os
 * ganchos drope_delivery_product_saved / drope_delivery_product_deleted.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog\Controllers;

use DropeDelivery\Catalog\Extras;
use DropeDelivery\Catalog\ProductDetails;
use DropeDelivery\Catalog\Products;
use DropeDelivery\Catalog\Slugs;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\Media;
use DropeDelivery\Support\ValidationException;
use DropeDelivery\Support\Validator;

defined( 'ABSPATH' ) || exit;

final class ProductController {

	/** Limite de itens numa reordenação (proteção). */
	private const MAX_REORDER = 2000;

	/** Maior preço aceito (R$ 1.000.000,00), o mesmo teto do preço original. */
	private const MAX_PRICE = ProductDetails::MAX_COMPARE_AT;

	private const COPY_SUFFIX = ' (cópia)';

	public function index( Request $request ): Response {
		$products = Products::forPanelList();

		return Response::page(
			'Owner/Product/Index',
			array(
				'products'   => $products,
				'categories' => Products::categoryOptions(),
				// Sem planos no plugin: limite nulo = sem limite.
				'usage'      => array(
					'used'  => count( $products ),
					'limit' => null,
				),
			)
		);
	}

	public function create( Request $request ): Response {
		return Response::page( 'Owner/Product/Create', array( 'categories' => Products::categoryOptions() ) );
	}

	public function store( Request $request ): Response {
		$data = $this->validated( $request, null );
		$now  = DB::now();

		$data['slug']           = Slugs::unique( 'products', $data['name'], 0, 'produto' );
		$data['sort_order']     = Products::lastPosition( $data['category_id'] ) + 1;
		$data['is_available']   = $data['is_available'] ?? true;
		$data['is_featured']    = $data['is_featured'] ?? false;
		$data['manage_stock']   = $data['manage_stock'] ?? false;
		$data['stock_quantity'] = $data['stock_quantity'] ?? 0;
		$data['created_at']     = $now;
		$data['updated_at']     = $now;

		$id = DB::query( 'products' )->insert( $data );

		Products::changed();

		/**
		 * Produto criado ou alterado no painel (também ao ligar/desligar,
		 * destacar e duplicar).
		 *
		 * @param int        $id
		 * @param array      $after  linha nova (tabela products)
		 * @param array|null $before linha anterior (null = criado agora)
		 */
		do_action( 'drope_delivery_product_saved', $id, Products::find( $id ) ?? array(), null );

		return Response::redirect( '/dashboard/products/' . $id . '/edit' )->with( 'success', 'Produto criado com sucesso!' );
	}

	public function edit( Request $request, string $product ): Response {
		$row = Products::findOrFail( (int) $product );
		$id  = (int) $row['id'];

		$out                 = Products::format( $row );
		$out['extra_groups'] = Extras::ownGroups( $id );

		return Response::page(
			'Owner/Product/Edit',
			array(
				'product'             => $out,
				'categories'          => Products::categoryOptions(),
				// Os compartilhados que valem para este produto (categoria e exclusões).
				'global_extra_groups' => Extras::globalGroupsFor( $id ),
			)
		);
	}

	public function update( Request $request, string $product ): Response {
		$before = Products::findOrFail( (int) $product );
		$id     = (int) $before['id'];
		$data   = $this->validated( $request, $before );

		// Mudou de categoria: vai para o fim da nova.
		if ( array_key_exists( 'category_id', $data ) && (int) $data['category_id'] !== (int) $before['category_id'] ) {
			$data['sort_order'] = Products::lastPosition( (int) $data['category_id'] ) + 1;
		}
		$data['updated_at'] = DB::now();

		DB::query( 'products' )->where( 'id', $id )->update( $data );

		Products::changed();
		do_action( 'drope_delivery_product_saved', $id, Products::find( $id ) ?? array(), $before );

		return Response::back()->with( 'success', 'Produto atualizado!' );
	}

	public function destroy( Request $request, string $product ): Response {
		$row = Products::findOrFail( (int) $product );
		$id  = (int) $row['id'];
		$now = DB::now();

		// Soft delete: some do painel e do cardápio; pedidos antigos continuam apontando para ele.
		DB::query( 'products' )->where( 'id', $id )->update(
			array(
				'deleted_at'   => $now,
				'updated_at'   => $now,
				'is_available' => 0,
			)
		);

		Products::changed();

		/**
		 * Produto excluído no painel (soft delete).
		 *
		 * @param int   $id
		 * @param array $before linha antes da exclusão
		 */
		do_action( 'drope_delivery_product_deleted', $id, $row );

		return Response::redirect( '/dashboard/products' )->with( 'success', 'Produto excluído.' );
	}

	/** Liga/desliga "à venda". Responde JSON (a lista usa fetch). */
	public function toggle( Request $request, string $product ): Response {
		$before = Products::findOrFail( (int) $product );
		$id     = (int) $before['id'];
		$next   = empty( $before['is_available'] );

		DB::query( 'products' )->where( 'id', $id )->update(
			array(
				'is_available' => $next,
				'updated_at'   => DB::now(),
			)
		);

		Products::changed();
		do_action( 'drope_delivery_product_saved', $id, Products::find( $id ) ?? array(), $before );

		return Response::json( array( 'is_available' => $next ) );
	}

	/** Liga/desliga o destaque. Responde JSON (a lista usa fetch). */
	public function feature( Request $request, string $product ): Response {
		$before = Products::findOrFail( (int) $product );
		$id     = (int) $before['id'];
		$next   = empty( $before['is_featured'] );

		DB::query( 'products' )->where( 'id', $id )->update(
			array(
				'is_featured' => $next,
				'updated_at'  => DB::now(),
			)
		);

		Products::changed();
		do_action( 'drope_delivery_product_saved', $id, Products::find( $id ) ?? array(), $before );

		return Response::json( array( 'is_featured' => $next ) );
	}

	/**
	 * Cópia pausada logo abaixo do original, com os grupos de adicionais do
	 * produto (e as opções) e as mesmas exclusões dos grupos compartilhados.
	 */
	public function duplicate( Request $request, string $product ): Response {
		$source   = Products::findOrFail( (int) $product );
		$sourceId = (int) $source['id'];

		[ $copyId, $groupIds ] = DB::transaction(
			static function () use ( $source, $sourceId ): array {
				$now        = DB::now();
				$categoryId = null !== $source['category_id'] ? (int) $source['category_id'] : null;
				$position   = (int) $source['sort_order'];

				// Abre espaço logo depois do original.
				$shift = DB::query( 'products' )->whereNull( 'deleted_at' )->where( 'sort_order', '>', $position );
				if ( null === $categoryId ) {
					$shift->whereNull( 'category_id' );
				} else {
					$shift->where( 'category_id', $categoryId );
				}
				$shift->increment( 'sort_order', 1, array( 'updated_at' => $now ) );

				$copy = $source;
				unset( $copy['id'], $copy['deleted_at'] );
				$copy['name']           = self::copyName( (string) $source['name'] );
				$copy['slug']           = Slugs::unique( 'products', $copy['name'], 0, 'produto' );
				$copy['sort_order']     = $position + 1;
				$copy['is_available']   = 0;
				$copy['stock_quantity'] = 0; // estoque é do item físico: a cópia começa zerada.
				$copy['created_at']     = $now;
				$copy['updated_at']     = $now;

				$copyId = DB::query( 'products' )->insert( $copy );

				// Grupos do próprio produto, com as opções.
				$groups   = DB::query( 'extra_groups' )->where( 'product_id', $sourceId )->orderBy( 'sort_order' )->orderBy( 'id' )->get();
				$options  = Extras::optionsByGroup( array_map( 'intval', array_column( $groups, 'id' ) ) );
				$groupIds = array();
				foreach ( $groups as $g ) {
					$oldId = (int) $g['id'];
					unset( $g['id'] );
					$g['product_id'] = $copyId;
					$g['created_at'] = $now;
					$g['updated_at'] = $now;
					$newId           = DB::query( 'extra_groups' )->insert( $g );
					$groupIds[]      = $newId;

					$rows = array();
					foreach ( $options[ $oldId ] ?? array() as $o ) {
						unset( $o['id'] );
						$o['group_id']   = $newId;
						$o['created_at'] = $now;
						$o['updated_at'] = $now;
						$rows[]          = $o;
					}
					DB::query( 'extra_options' )->insertMany( $rows );
				}

				// Grupos compartilhados que não valem para o original também não valem para a cópia.
				$excluded = DB::query( 'extra_group_exclusions' )->where( 'product_id', $sourceId )->pluck( 'group_id' );
				DB::query( 'extra_group_exclusions' )->insertMany(
					array_map(
						static fn ( $groupId ): array => array(
							'group_id'   => (int) $groupId,
							'product_id' => $copyId,
						),
						$excluded
					)
				);

				return array( $copyId, $groupIds );
			}
		);

		Products::changed();
		do_action( 'drope_delivery_product_saved', $copyId, Products::find( $copyId ) ?? array(), null );
		foreach ( $groupIds as $groupId ) {
			do_action( 'drope_delivery_extra_group_saved', $groupId, Extras::snapshot( $groupId ) ?? array(), null );
		}

		/**
		 * Produto duplicado no painel.
		 *
		 * @param int $copyId   id da cópia
		 * @param int $sourceId id do original
		 */
		do_action( 'drope_delivery_product_duplicated', $copyId, $sourceId );

		return Response::redirect( '/dashboard/products/' . $copyId . '/edit' )
			->with( 'success', 'Produto duplicado! A cópia está pausada: revise e coloque à venda.' );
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

		CategoryController::applyOrder( 'products', $positions );
		Products::changed();

		/**
		 * Produtos reordenados.
		 *
		 * @param array<int,int> $positions id => posição
		 */
		do_action( 'drope_delivery_products_reordered', $positions );

		return Response::json( array( 'message' => 'Reordenado' ) );
	}

	// ── Validação ───────────────────────────────────────────────────────────

	/**
	 * Campos aceitos na criação ($before null) e na edição (StoreProductRequest
	 * e UpdateProductRequest do SaaS). Devolve as colunas prontas para gravar.
	 *
	 * @throws ValidationException
	 */
	private function validated( Request $request, ?array $before ): array {
		$input    = $request->all();
		$isUpdate = null !== $before;
		$opt      = $isUpdate ? 'sometimes|' : '';

		// A tela manda NaN quando nenhuma categoria foi escolhida.
		if ( isset( $input['category_id'] ) && is_string( $input['category_id'] ) && 'nan' === strtolower( trim( $input['category_id'] ) ) ) {
			$input['category_id'] = '';
		}

		$rules = array(
			'name'                 => $opt . 'required|string|min:2|max:120',
			'description'          => 'nullable|text|max:1000',
			'price'                => $opt . 'required|integer|min:0',
			'category_id'          => $opt . 'required|integer|exists:categories,id',
			'is_available'         => 'sometimes|boolean',
			'is_featured'          => 'sometimes|boolean',
			'pricing_display_mode' => $opt . 'required|in:show,hide,from,consultation',
		);
		// Na edição, campos que a tela não mandou não são tocados.
		if ( $isUpdate ) {
			$rules['description'] = 'sometimes|' . $rules['description'];
		}

		$labels = array(
			'name'                 => 'o nome do produto',
			'price'                => 'o preço',
			'category_id'          => 'a categoria',
			'pricing_display_mode' => 'como mostrar o preço',
		);

		$errors = array();
		$data   = array();
		try {
			$data = Validator::make( $input, $rules, $labels );
		} catch ( ValidationException $e ) {
			$errors = $e->errors();
		}

		if ( isset( $errors['category_id'] ) ) {
			$errors['category_id'] = ( '' === trim( (string) ( $input['category_id'] ?? '' ) ) )
				? 'Escolha a categoria do produto.'
				: 'Categoria não encontrada. Ela pode ter sido excluída.';
		}
		if ( ! isset( $errors['price'] ) && isset( $data['price'] ) && $data['price'] > self::MAX_PRICE ) {
			$errors['price'] = 'O valor pode ser no máximo R$ 1.000.000,00.';
		}

		// Detalhes: promoção, porção, selos, dias e horários (ver ProductDetails).
		[ $details, $detailErrors ] = ProductDetails::check( ProductDetails::prepare( ProductDetails::fromForm( $input ) ) );
		$errors += $detailErrors;

		if ( ! isset( $errors['compare_at_price'] ) && ! isset( $errors['price'] ) && ( array_key_exists( 'compare_at_price', $details ) || array_key_exists( 'price', $data ) ) ) {
			$price   = array_key_exists( 'price', $data ) ? $data['price'] : ( null !== $before ? (int) $before['price'] : null );
			$compare = array_key_exists( 'compare_at_price', $details ) ? $details['compare_at_price'] : ( isset( $before['compare_at_price'] ) ? (int) $before['compare_at_price'] : null );
			$error   = ProductDetails::compareAtError( null !== $compare ? (int) $compare : null, null !== $price ? (int) $price : null );
			if ( null !== $error ) {
				$errors['compare_at_price'] = $error;
			}
		}

		/**
		 * Campos de extensão no produto (estoque, formas de venda e etiquetas do PRO). Confira os seus
		 * campos em $input, ponha as colunas prontas em $data e as mensagens em $errors (por
		 * campo): elas voltam no mesmo formulário. $before é a linha atual (null na criação).
		 */
		[ $data, $errors ] = apply_filters( 'drope_delivery_product_validate', array( $data, $errors ), $input, $before );

		// A foto só vai para a biblioteca de mídia com o resto certo (sem anexo órfão).
		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors );
		}

		// Imagem: arquivo novo (image), escolhida na biblioteca (image_id) ou removida (remove_image).
		$image = Media::fromRequest( $request, 'image', 'image_id', 'remove_image', 'medium_large' );

		$data = array_merge( $data, ProductDetails::sanitize( $details ), $image );

		if ( array_key_exists( 'description', $data ) && '' === (string) $data['description'] ) {
			$data['description'] = null;
		}

		return $data;
	}

	/** "Nome (cópia)" dentro do limite de 120 caracteres. */
	private static function copyName( string $name ): string {
		$max = 120 - mb_strlen( self::COPY_SUFFIX );
		return rtrim( mb_substr( $name, 0, $max ) ) . self::COPY_SUFFIX;
	}
}
