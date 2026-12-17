<?php
/**
 * Importador do 2.x › cardápio: categorias, produtos, adicionais do produto
 * e adicionais globais (por categoria).
 *
 * Tudo entra pelas ações do painel (CategoryController, ProductController,
 * ExtraGroupController, GlobalExtraController, ExtraOptionController), na
 * mesma transação da linha do mapa: um produto entra inteiro (com os
 * grupos) ou não entra, e rodar de novo não duplica.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Catalog\Categories;
use DropeDelivery\Catalog\Controllers\CategoryController;
use DropeDelivery\Catalog\Controllers\ExtraGroupController;
use DropeDelivery\Catalog\Controllers\ExtraOptionController;
use DropeDelivery\Catalog\Controllers\GlobalExtraController;
use DropeDelivery\Catalog\Controllers\ProductController;
use DropeDelivery\Catalog\Extras;
use DropeDelivery\Database\DB;
use DropeDelivery\Support\Media;

defined( 'ABSPATH' ) || exit;

final class MenuStep {

	/** Produtos por lote (cada um com os seus grupos). */
	private const BATCH = 10;

	/** Chave da categoria criada para produtos sem categoria no 2.x. */
	public const NO_CATEGORY = '__sem_categoria__';

	/** Limite de grupos compartilhados do painel. */
	private const MAX_GLOBAL_GROUPS = 200;

	/** @var array<string, int>|null nome normalizado → id (categorias do 3.0) */
	private static ?array $categoryIndex = null;

	// ── Categorias ──────────────────────────────────────────────────────────

	public static function categories( array &$run, float $deadline ): bool {
		$names = Source::categoryNames();
		$index = (int) $run['cursor'];

		while ( $index < count( $names ) ) {
			if ( microtime( true ) >= $deadline ) {
				$run['cursor'] = $index;
				return false;
			}
			self::category( $names[ $index ], (string) $run['id'] );
			++$index;
			Runner::tick( $run );
		}

		$run['cursor'] = $index;
		return true;
	}

	/**
	 * Id da categoria no 3.0 para um nome do 2.x: a já importada, a do 3.0
	 * com o mesmo nome ou uma nova. Null se não deu (o motivo fica no mapa).
	 */
	public static function category( string $name, string $runId ): ?int {
		$key = Source::categoryKey( $name );
		if ( '' === $key ) {
			$key  = self::NO_CATEGORY;
			$name = 'Sem categoria';
		}

		$row = Map::get( 'category', $key );
		if ( null !== $row ) {
			if ( Map::SKIPPED === $row['status'] ) {
				return null;
			}
			if ( null !== $row['new_id'] && null !== Categories::find( (int) $row['new_id'] ) ) {
				return (int) $row['new_id'];
			}
			Map::delete( (int) $row['id'] ); // apagada no 3.0 depois de importada: entra de novo.
		}

		$existing = self::existingCategory( $name );
		if ( null !== $existing ) {
			Map::put( 'category', $key, $existing, false, null, null, $runId );
			return $existing;
		}

		[ $label, $note ] = self::categoryLabel( $name );

		try {
			$id = DB::transaction(
				static function () use ( $label, $key, $note, $runId ): int {
					$id = Panel::create(
						static fn () => ( new CategoryController() )->store( Panel::request( 'POST', '/dashboard/categories', array( 'name' => $label ) ) ),
						'drope_delivery_category_saved'
					);
					Map::put( 'category', $key, $id, true, $note, null, $runId );
					return $id;
				}
			);
		} catch ( Problem $e ) {
			Map::skip( 'category', $key, sprintf( 'Categoria “%s”: %s', $name, $e->getMessage() ), $runId );
			return null;
		}

		self::$categoryIndex = null;
		return $id;
	}

	/** Categoria do 3.0 para um nome do 2.x, sem criar (ex.: cupom de uma categoria). */
	public static function findCategory( string $name ): ?int {
		$key = Source::categoryKey( $name );
		if ( '' === $key ) {
			return null;
		}
		$id = Map::newId( 'category', $key );
		if ( null !== $id && null !== Categories::find( $id ) ) {
			return $id;
		}
		return self::existingCategory( $name );
	}

	/** Categoria do 3.0 com o mesmo nome (sem contar acento e maiúscula). */
	private static function existingCategory( string $name ): ?int {
		if ( null === self::$categoryIndex ) {
			self::$categoryIndex = array();
			foreach ( DB::query( 'categories' )->select( 'id', 'name' )->orderBy( 'id' )->get() as $row ) {
				$norm = self::norm( (string) $row['name'] );
				if ( ! isset( self::$categoryIndex[ $norm ] ) ) {
					self::$categoryIndex[ $norm ] = (int) $row['id'];
				}
			}
		}
		return self::$categoryIndex[ self::norm( $name ) ] ?? null;
	}

	/** Nome aceito pelo painel (2 a 80 letras) + aviso se mudou. */
	private static function categoryLabel( string $name ): array {
		$name = Parse::line( $name, 200 );
		if ( mb_strlen( $name ) < 2 ) {
			return array( 'Categoria ' . $name, sprintf( 'Nome “%s” curto demais: entrou como “Categoria %s”.', $name, $name ) );
		}
		if ( mb_strlen( $name ) > 80 ) {
			return array( mb_substr( $name, 0, 80 ), 'Nome encurtado para 80 letras.' );
		}
		return array( $name, null );
	}

	// ── Produtos ────────────────────────────────────────────────────────────

	public static function products( array &$run, float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			$posts = Source::posts( Source::PRODUCT, (int) $run['cursor'], self::BATCH );
			if ( empty( $posts ) ) {
				return true;
			}
			Source::prime( array_column( $posts, 'ID' ) );

			foreach ( $posts as $post ) {
				self::product( $post, (string) $run['id'] );
				$run['cursor'] = (int) $post['ID'];
				Runner::tick( $run );
				wp_cache_delete( (int) $post['ID'], 'post_meta' );
			}

			Runner::save( $run );
			if ( count( $posts ) < self::BATCH ) {
				return true;
			}
		}
		return false;
	}

	private static function product( array $post, string $runId ): void {
		$legacy = (string) $post['ID'];
		if ( null !== Map::get( 'product', $legacy ) ) {
			return;
		}

		$meta  = Source::meta( (int) $post['ID'] );
		$notes = array();

		$categoryName = Parse::line( $meta['product_type'] ?? '', 200 );
		$categoryId   = self::category( $categoryName, $runId );
		if ( null === $categoryId ) {
			Map::skip( 'product', $legacy, sprintf( '%s: a categoria “%s” não foi importada.', self::label( $post ), '' !== $categoryName ? $categoryName : 'Sem categoria' ), $runId );
			return;
		}
		if ( '' === $categoryName ) {
			$notes[] = 'Sem categoria no 2.x: entrou em “Sem categoria”.';
		}

		$name = Parse::line( $post['post_title'] ?? '', 200 );
		if ( mb_strlen( $name ) < 2 ) {
			$name    = '' === $name ? 'Produto ' . $legacy : 'Produto ' . $name;
			$notes[] = sprintf( 'Nome curto demais: entrou como “%s”.', $name );
		} elseif ( mb_strlen( $name ) > 120 ) {
			$name    = mb_substr( $name, 0, 120 );
			$notes[] = 'Nome encurtado para 120 letras.';
		}

		// Produto com o mesmo nome na mesma categoria já existe no 3.0: só liga.
		$existing = DB::query( 'products' )->where( 'category_id', $categoryId )->where( 'name', $name )->whereNull( 'deleted_at' )->value( 'id' );
		if ( null !== $existing ) {
			Map::put( 'product', $legacy, (int) $existing, false, 'Já existia no 3.0 com o mesmo nome: mantido como está, sem os adicionais do 2.x.', null, $runId );
			return;
		}

		$available = (string) ( $meta['product_available'] ?? 'show' );
		$isOn      = 'publish' === $post['post_status'] && ! in_array( $available, array( 'hide', 'not-available' ), true );
		if ( 'publish' !== $post['post_status'] ) {
			$notes[] = 'Era rascunho no 2.x: entrou pausado.';
		} elseif ( 'hide' === $available ) {
			$notes[] = 'Estava oculto no 2.x: entrou pausado.';
		} elseif ( 'not-available' === $available ) {
			$notes[] = 'Aparecia como indisponível no 2.x: entrou pausado (produto pausado não aparece na loja).';
		}

		$featured = Parse::flag( $meta['product_featured'] ?? '' );
		$tag      = Parse::line( $meta['product_tag'] ?? '', 60 );
		if ( '' !== $tag ) {
			if ( preg_match( '/mais\s*vendid/iu', $tag ) ) {
				$featured = true;
			} else {
				$notes[] = sprintf( 'A etiqueta “%s” não existe no plugin grátis (etiquetas são do PRO).', $tag );
			}
		}

		$description = Parse::text( $meta['product_description'] ?? '', 1000 );
		if ( Parse::longer( $meta['product_description'] ?? '', 1000 ) ) {
			$notes[] = 'Descrição encurtada para 1.000 letras.';
		}

		$data = array(
			'name'                 => $name,
			'description'          => '' !== $description ? $description : null,
			'price'                => max( 0, Parse::typedMoney( $meta['product_price'] ?? '' ) ),
			'category_id'          => $categoryId,
			'is_available'         => $isOn,
			'is_featured'          => $featured,
			'pricing_display_mode' => self::priceMode( (string) ( $meta['product_price_label'] ?? 'show' ) ),
		);

		$image = self::image( $meta['product_image'] ?? null );
		if ( null !== $image ) {
			$data['image_id'] = $image;
		} elseif ( ! empty( $meta['product_image'] ) ) {
			$notes[] = 'A foto do 2.x não está mais na biblioteca de mídia: entrou sem foto.';
		}

		/**
		 * Produto do 2.x a importar: extensões copiam os seus campos (o PRO copia o estoque).
		 * As colunas vão para o cadastro do produto (ProductController::store, com os filtros
		 * dele) e as notas, para o relatório da importação.
		 *
		 * @param array{0: array, 1: list<string>} $result [colunas, notas]
		 * @param array                            $meta   metadados do produto no 2.x
		 */
		[ $data, $notes ] = apply_filters( 'drope_delivery_import_2x_product', array( $data, $notes ), $meta );

		if ( 'yes' === ( $meta['product_manage_stock'] ?? 'no' ) && ! array_key_exists( 'manage_stock', $data ) ) {
			$notes[] = 'Controle de estoque é do DROPE Delivery PRO: a quantidade do 2.x não foi copiada.';
		}

		$groups = Source::productExtras( $meta );

		try {
			DB::transaction(
				static function () use ( $data, $groups, $legacy, $runId, $notes ): void {
					$id = Panel::create(
						static fn () => ( new ProductController() )->store( Panel::request( 'POST', '/dashboard/products', $data ) ),
						'drope_delivery_product_saved'
					);
					$notes = array_merge( $notes, self::productGroups( $id, $groups, $legacy, $runId ) );
					Map::put( 'product', $legacy, $id, true, implode( ' ', $notes ), null, $runId );
				}
			);
		} catch ( Problem $e ) {
			Map::skip( 'product', $legacy, self::label( $post ) . ': ' . $e->getMessage(), $runId );
		}
	}

	/** Foto: id de anexo que ainda é imagem na biblioteca (ou endereço de um). */
	private static function image( $value ): ?int {
		if ( is_numeric( $value ) && (int) $value > 0 ) {
			$id = (int) $value;
		} elseif ( is_string( $value ) && str_starts_with( trim( $value ), 'http' ) ) {
			$id = (int) attachment_url_to_postid( trim( $value ) );
		} else {
			return null;
		}
		return $id > 0 && null !== Media::image( $id, 'medium_large' ) ? $id : null;
	}

	private static function priceMode( string $label ): string {
		switch ( $label ) {
			case 'hide':
				return 'hide';
			case 'from':
				return 'from';
			case 'consult':
				return 'consultation';
		}
		return 'show';
	}

	/**
	 * Grupos de adicionais do produto. Cada grupo entra inteiro ou fica de
	 * fora (ponto de salvamento próprio); o produto entra mesmo assim.
	 *
	 * @return list<string> avisos
	 */
	private static function productGroups( int $productId, array $rows, string $legacy, string $runId ): array {
		$notes = array();
		foreach ( array_values( $rows ) as $i => $row ) {
			if ( $i >= Extras::MAX_GROUPS_PER_PRODUCT ) {
				$notes[] = sprintf( 'Mais de %d grupos de adicionais: os demais ficaram de fora.', Extras::MAX_GROUPS_PER_PRODUCT );
				break;
			}

			[ $input, $options, $groupNotes ] = self::groupInput( (array) $row, 'publish' );
			$key                              = $legacy . ':' . $i;

			try {
				$skipped = DB::transaction(
					static function () use ( $productId, $input, $options, $key, $runId ): array {
						$gid = Panel::create(
							static fn () => ( new ExtraGroupController() )->store( Panel::request( 'POST', '/dashboard/products/' . $productId . '/extra-groups', $input ), (string) $productId ),
							'drope_delivery_extra_group_saved'
						);
						$skipped = self::options( $gid, $options );
						Map::put( 'group', $key, $gid, true, null, null, $runId );
						return $skipped;
					}
				);
				$notes = array_merge( $notes, $groupNotes, $skipped );
			} catch ( Problem $e ) {
				$notes[] = sprintf( 'Grupo “%s” ficou de fora: %s', $input['title'], $e->getMessage() );
			}
		}
		return $notes;
	}

	/**
	 * Linha de grupo do 2.x → campos do painel + opções + avisos.
	 *
	 * @param string $postStatus status do post (rascunho = grupo escondido)
	 * @return array{0: array, 1: list<array>, 2: list<string>}
	 */
	private static function groupInput( array $row, string $postStatus ): array {
		$notes = array();
		$title = Parse::line( $row['extra_title'] ?? '', 200 );
		if ( mb_strlen( $title ) < 2 ) {
			$title = '' === $title ? 'Adicionais' : 'Adicionais ' . $title;
		} elseif ( mb_strlen( $title ) > 80 ) {
			$title = mb_substr( $title, 0, 80 );
		}

		// Grupo oculto ou indisponível no 2.x: as opções seguem o grupo e ele deixa de ser obrigatório.
		$groupState = (string) ( $row['extra_available'] ?? 'show' );
		if ( 'publish' !== $postStatus ) {
			$groupState = 'hide';
		}
		$forced = null;
		if ( 'hide' === $groupState ) {
			$forced  = 'hidden';
			$notes[] = sprintf( 'Grupo “%s” estava oculto no 2.x: entrou com as opções ocultas.', $title );
		} elseif ( 'not-available' === $groupState ) {
			$forced  = 'unavailable';
			$notes[] = sprintf( 'Grupo “%s” estava indisponível no 2.x: entrou com as opções indisponíveis.', $title );
		}

		$options = array();
		foreach ( array_values( (array) ( $row['myd_extra_options'] ?? array() ) ) as $j => $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			if ( $j >= Extras::MAX_OPTIONS_PER_GROUP ) {
				$notes[] = sprintf( 'Grupo “%s” tinha mais de %d opções: as demais ficaram de fora.', $title, Extras::MAX_OPTIONS_PER_GROUP );
				break;
			}
			$name = Parse::line( $option['extra_option_name'] ?? '', 200 );
			if ( '' === $name ) {
				continue; // linha vazia do repetidor.
			}
			$state       = (string) ( $option['extra_option_available'] ?? 'show' );
			$description = Parse::text( $option['extra_option_description'] ?? '', 200 );
			$options[]   = array(
				'name'         => mb_substr( $name, 0, 80 ),
				'price'        => max( 0, Parse::typedMoney( $option['extra_option_price'] ?? '' ) ),
				'description'  => '' !== $description ? $description : null,
				'availability' => $forced ?? ( 'hide' === $state ? 'hidden' : ( 'not-available' === $state ? 'unavailable' : 'available' ) ),
			);
		}

		$required = null === $forced && Parse::flag( $row['extra_required'] ?? '' );
		$count    = max( 1, count( $options ) );
		$max      = Parse::int( $row['extra_max_limit'] ?? '' );
		$max      = $max > 0 ? $max : $count; // vazio no 2.x = sem limite.
		$max      = min( Extras::MAX_SELECTIONS, $max );
		$min      = $required ? max( 1, Parse::int( $row['extra_min_limit'] ?? '', 1 ) ) : 0;
		$min      = min( $min, $max );

		return array(
			array(
				'title'          => $title,
				'type'           => 'addon',
				'min_selections' => $min,
				'max_selections' => $max,
				'is_required'    => $required,
			),
			$options,
			$notes,
		);
	}

	/**
	 * Opções de um grupo recém-criado. Uma opção recusada não derruba o grupo.
	 *
	 * @return list<string> avisos
	 */
	private static function options( int $groupId, array $options ): array {
		$notes = array();
		foreach ( $options as $option ) {
			try {
				DB::transaction(
					static function () use ( $groupId, $option ): void {
						Panel::run( static fn () => ( new ExtraOptionController() )->store( Panel::request( 'POST', '/dashboard/extra-groups/' . $groupId . '/options', $option ), (string) $groupId ) );
					}
				);
			} catch ( Problem $e ) {
				$notes[] = sprintf( 'Opção “%s” ficou de fora: %s', $option['name'], $e->getMessage() );
			}
		}
		return $notes;
	}

	// ── Adicionais globais ──────────────────────────────────────────────────

	public static function globals( array &$run, float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			$posts = Source::posts( Source::GLOBALS, (int) $run['cursor'], self::BATCH );
			if ( empty( $posts ) ) {
				return true;
			}
			Source::prime( array_column( $posts, 'ID' ) );

			foreach ( $posts as $post ) {
				self::globalPost( $post, (string) $run['id'] );
				$run['cursor'] = (int) $post['ID'];
				Runner::tick( $run );
				wp_cache_delete( (int) $post['ID'], 'post_meta' );
			}

			Runner::save( $run );
			if ( count( $posts ) < self::BATCH ) {
				return true;
			}
		}
		return false;
	}

	/** Um post de adicionais globais: cada linha vira um grupo compartilhado. */
	private static function globalPost( array $post, string $runId ): void {
		$rows = Source::globalExtras( Source::meta( (int) $post['ID'] ) );

		// No 2.x, o produto via todos os grupos do post que citava a categoria dele.
		$categories = array();
		foreach ( $rows as $row ) {
			$name = Parse::line( is_array( $row ) ? ( $row['extra_cat'] ?? '' ) : '', 200 );
			if ( '' !== $name ) {
				$categories[ Source::categoryKey( $name ) ] = $name;
			}
		}

		foreach ( array_values( $rows ) as $i => $row ) {
			$key = $post['ID'] . ':' . $i;
			if ( ! is_array( $row ) || null !== Map::get( 'global_group', $key ) ) {
				continue;
			}

			$categoryName = Parse::line( $row['extra_cat'] ?? '', 200 );
			$title        = Parse::line( $row['extra_title'] ?? '', 80 );
			$label        = sprintf( 'Adicional global “%s”', '' !== $title ? $title : 'sem título' );

			if ( '' === $categoryName ) {
				Map::skip( 'global_group', $key, $label . ': sem categoria no 2.x (não aparecia em nenhum produto).', $runId );
				continue;
			}
			$categoryId = self::category( $categoryName, $runId );
			if ( null === $categoryId ) {
				Map::skip( 'global_group', $key, sprintf( '%s: a categoria “%s” não foi importada.', $label, $categoryName ), $runId );
				continue;
			}
			if ( DB::query( 'extra_groups' )->whereNull( 'product_id' )->count() >= self::MAX_GLOBAL_GROUPS ) {
				Map::skip( 'global_group', $key, sprintf( '%s: o painel aceita no máximo %d grupos compartilhados.', $label, self::MAX_GLOBAL_GROUPS ), $runId );
				continue;
			}

			[ $input, $options, $notes ] = self::groupInput( $row, (string) $post['post_status'] );
			$input['category_ids']       = array( $categoryId );
			if ( 'publish' !== $post['post_status'] ) {
				$notes[] = 'Era rascunho no 2.x (não aparecia na loja).';
			}
			$others = array_diff_key( $categories, array( Source::categoryKey( $categoryName ) => true ) );
			if ( ! empty( $others ) ) {
				$notes[] = sprintf( 'No 2.x este grupo aparecia também em: %s. Agora vale só para “%s”; ajuste em Adicionais se quiser.', implode( ', ', $others ), $categoryName );
			}

			try {
				DB::transaction(
					static function () use ( $input, $options, $key, $runId, $notes ): void {
						$gid   = Panel::create(
							static fn () => ( new GlobalExtraController() )->store( Panel::request( 'POST', '/dashboard/global-extras', $input ) ),
							'drope_delivery_extra_group_saved'
						);
						$notes = array_merge( $notes, self::options( $gid, $options ) );
						Map::put( 'global_group', $key, $gid, true, implode( ' ', $notes ), null, $runId );
					}
				);
			} catch ( Problem $e ) {
				Map::skip( 'global_group', $key, $label . ': ' . $e->getMessage(), $runId );
			}
		}
	}

	// ── Desfazer ────────────────────────────────────────────────────────────

	/** Produtos importados vão para a lixeira do painel (com os grupos deles). */
	public static function undoProducts( array &$run, float $deadline ): bool {
		return Runner::undoKind(
			$run,
			$deadline,
			'product',
			static function ( int $id ): void {
				foreach ( DB::query( 'extra_groups' )->where( 'product_id', $id )->pluck( 'id' ) as $gid ) {
					Panel::run( static fn () => ( new ExtraGroupController() )->destroy( Panel::request( 'DELETE', '/dashboard/extra-groups/' . $gid ), (string) $gid ) );
				}
				if ( null !== DB::query( 'products' )->where( 'id', $id )->whereNull( 'deleted_at' )->value( 'id' ) ) {
					Panel::run( static fn () => ( new ProductController() )->destroy( Panel::request( 'DELETE', '/dashboard/products/' . $id ), (string) $id ) );
				}
			},
			'Produto'
		);
	}

	/** Linhas de grupo de produto (os grupos saem com o produto). */
	public static function undoGroups( array &$run, float $deadline ): bool {
		return Runner::undoKind( $run, $deadline, 'group', null, 'Grupo' );
	}

	public static function undoGlobals( array &$run, float $deadline ): bool {
		return Runner::undoKind(
			$run,
			$deadline,
			'global_group',
			static function ( int $id ): void {
				if ( null !== Extras::findGroup( $id ) ) {
					Panel::run( static fn () => ( new GlobalExtraController() )->destroy( Panel::request( 'DELETE', '/dashboard/global-extras/' . $id ), (string) $id ) );
				}
			},
			'Adicional global'
		);
	}

	public static function undoCategories( array &$run, float $deadline ): bool {
		self::$categoryIndex = null;
		return Runner::undoKind(
			$run,
			$deadline,
			'category',
			static function ( int $id ): void {
				if ( null !== Categories::find( $id ) ) {
					Panel::run( static fn () => ( new CategoryController() )->destroy( Panel::request( 'DELETE', '/dashboard/categories/' . $id ), (string) $id ) );
				}
			},
			'Categoria'
		);
	}

	/** Rótulo do produto nas mensagens. */
	private static function label( array $post ): string {
		$name = Parse::line( $post['post_title'] ?? '', 80 );
		return sprintf( 'Produto “%s”', '' !== $name ? $name : '#' . $post['ID'] );
	}

	private static function norm( string $value ): string {
		return remove_accents( mb_strtolower( Parse::line( $value, 200 ) ) );
	}
}
