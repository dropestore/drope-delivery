<?php
/**
 * Assistente de páginas: "Cardápio" (loja) e "Acompanhar pedido".
 *
 * Cria a página com um clique no construtor escolhido (editor de blocos,
 * Elementor ou shortcode), guarda o id nas configurações (pages.store e
 * pages.track), recria a página apagada, refaz o conteúdo mantendo o
 * endereço e liga/desliga o cardápio como página inicial do site.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

use DropeDelivery\Core\Settings;
use DropeDelivery\Integrations\Elementor\Documents;
use DropeDelivery\Integrations\Elementor\Loader as Elementor;

defined( 'ABSPATH' ) || exit;

final class Pages {

	public const KEYS     = array( 'store', 'track' );
	public const BUILDERS = array( 'blocks', 'elementor', 'shortcode' );
	public const LAYOUTS  = array( 'canvas', 'theme' );

	/** Modelo de tela cheia da Loja online (quando não houver a constante). */
	public const CANVAS_FALLBACK = 'drope-delivery-canvas';

	/** Página inicial de antes (para desfazer). */
	private const FRONT_BACKUP = 'drope_delivery_front_page_backup';

	/** @return array<string, array{title:string, slug:string, description:string, embed:string}> */
	public static function definitions(): array {
		return array(
			'store' => array(
				'title'       => 'Cardápio',
				'slug'        => 'cardapio',
				'description' => 'O cardápio online: o cliente escolhe os produtos e faz o pedido. O endereço desta página é o link da sua loja.',
				'embed'       => 'store',
			),
			'track' => array(
				'title'       => 'Acompanhar pedido',
				'slug'        => 'acompanhar-pedido',
				'description' => 'Depois de pedir, o cliente acompanha aqui cada etapa do pedido (o link vai na confirmação e no WhatsApp).',
				'embed'       => 'tracking',
			),
		);
	}

	public static function id( string $key ): int {
		return max( 0, (int) Settings::get( 'pages.' . $key, 0 ) );
	}

	/** A página configurada (qualquer status), ou null. */
	public static function post( string $key ): ?\WP_Post {
		$id   = self::id( $key );
		$post = $id > 0 ? get_post( $id ) : null;
		return $post instanceof \WP_Post && 'page' === $post->post_type ? $post : null;
	}

	// ── Situação ───────────────────────────────────────────────────────────

	/**
	 * Como está a página (para o painel).
	 *
	 * state: published | draft | trash | deleted (o id aponta para uma página que não existe mais) | missing (nunca criada)
	 */
	public static function state( string $key ): array {
		self::assertKey( $key );
		$def  = self::definitions()[ $key ];
		$id   = self::id( $key );
		$post = self::post( $key );

		$out = array(
			'key'           => $key,
			'name'          => $def['title'],
			'description'   => $def['description'],
			'id'            => null,
			'state'         => $id > 0 ? 'deleted' : 'missing',
			'title'         => null,
			'status'        => null,
			'url'           => null,
			'edit_url'      => null,
			'elementor_url' => null,
			'builder'       => null,
			'layout'        => null,
			'has_embed'     => false,
			'is_front'      => false,
			'modified_at'   => null,
		);

		if ( null === $post ) {
			return $out;
		}

		$status  = (string) $post->post_status;
		$state   = 'trash' === $status ? 'trash' : ( 'publish' === $status ? 'published' : 'draft' );
		$builder = self::builderOf( $post );
		$visible = 'trash' !== $state;

		$url = null;
		if ( 'published' === $state ) {
			$url = (string) get_permalink( $post );
		} elseif ( $visible ) {
			$url = (string) get_preview_post_link( $post );
		}

		return array_merge(
			$out,
			array(
				'id'            => (int) $post->ID,
				'state'         => $state,
				'title'         => '' !== trim( $post->post_title ) ? wp_strip_all_tags( $post->post_title ) : $def['title'],
				'status'        => $status,
				'url'           => $url ?: null,
				'edit_url'      => $visible ? ( (string) get_edit_post_link( $post->ID, 'raw' ) ?: null ) : null,
				'elementor_url' => $visible && 'elementor' === $builder && Elementor::active() ? Documents::editUrl( (int) $post->ID ) : null,
				'builder'       => $builder,
				'layout'        => self::layoutOf( (string) get_page_template_slug( $post ) ),
				'has_embed'     => self::hasEmbed( $post, $key ),
				'is_front'      => self::isFront( (int) $post->ID ),
				'modified_at'   => mysql_to_rfc3339( (string) $post->post_modified_gmt ) ?: null,
			)
		);
	}

	/** elementor | blocks | shortcode | classic | empty */
	public static function builderOf( \WP_Post $post ): string {
		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			return 'elementor';
		}
		$content = (string) $post->post_content;
		if ( str_contains( $content, '<!-- wp:drope-delivery/' ) ) {
			return 'blocks';
		}
		if ( preg_match( '/\[(?:drope_delivery|drope-delivery-|status_store|produtos_destaque)/', $content ) ) {
			return 'shortcode';
		}
		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
			return 'blocks';
		}
		return '' === trim( $content ) ? 'empty' : 'classic';
	}

	/** A página ainda tem a parte da loja (bloco, shortcode ou widget)? */
	public static function hasEmbed( \WP_Post $post, string $key ): bool {
		$markers = self::markers( $key );
		$content = (string) $post->post_content;

		foreach ( $markers['content'] as $needle ) {
			if ( str_contains( $content, $needle ) ) {
				return true;
			}
		}

		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			$data = (string) get_post_meta( $post->ID, '_elementor_data', true );
			foreach ( $markers['elementor'] as $widget ) {
				if ( str_contains( $data, '"widgetType":"' . $widget . '"' ) ) {
					return true;
				}
			}
			foreach ( $markers['content'] as $needle ) {
				if ( str_contains( $data, $needle ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Outras páginas que já mostram a loja (ex.: as do 2.x), para "usar esta página".
	 *
	 * @return list<array{id:int, title:string, url:string, status:string, builder:string}>
	 */
	public static function candidates( string $key ): array {
		global $wpdb;
		self::assertKey( $key );

		$markers = self::markers( $key );
		$skip    = array( self::id( 'store' ), self::id( 'track' ) );
		$ids     = array();

		$where = array();
		$args  = array();
		foreach ( $markers['content'] as $needle ) {
			$where[] = 'post_content LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $needle ) . '%';
		}
		$ids = array_merge(
			$ids,
			array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $where só tem placeholders (%s) montados aqui; os valores vão no prepare.
						"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status IN ('publish','draft','private') AND (" . implode( ' OR ', $where ) . ') ORDER BY ID DESC LIMIT 10',
						$args
					)
				)
			)
		);

		$where = array();
		$args  = array();
		foreach ( $markers['elementor'] as $widget ) {
			$where[] = 'pm.meta_value LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( '"widgetType":"' . $widget . '"' ) . '%';
		}
		$ids = array_merge(
			$ids,
			array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $where só tem placeholders (%s) montados aqui; os valores vão no prepare.
						"SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_elementor_data' AND p.post_type = 'page' AND p.post_status IN ('publish','draft','private') AND (" . implode( ' OR ', $where ) . ') ORDER BY pm.post_id DESC LIMIT 10',
						$args
					)
				)
			)
		);

		// 2.x: a página de acompanhamento ficava nesta opção.
		if ( 'track' === $key ) {
			$legacy = (int) get_option( 'fdm-page-order-track', 0 );
			if ( $legacy > 0 ) {
				array_unshift( $ids, $legacy );
			}
		}

		$out = array();
		foreach ( array_unique( $ids ) as $id ) {
			if ( $id <= 0 || in_array( $id, $skip, true ) ) {
				continue;
			}
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || 'page' !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'draft', 'private' ), true ) ) {
				continue;
			}
			$out[] = array(
				'id'      => (int) $post->ID,
				'title'   => '' !== trim( $post->post_title ) ? wp_strip_all_tags( $post->post_title ) : '(sem título)',
				'url'     => 'publish' === $post->post_status ? (string) get_permalink( $post ) : (string) get_preview_post_link( $post ),
				'status'  => (string) $post->post_status,
				'builder' => self::builderOf( $post ),
			);
			if ( count( $out ) >= 5 ) {
				break;
			}
		}
		return $out;
	}

	// ── Ações ──────────────────────────────────────────────────────────────

	/**
	 * Cria a página ou refaz a que já existe (mesmo endereço). Página na
	 * lixeira volta; página apagada é criada de novo.
	 *
	 * @throws \RuntimeException mensagem para o lojista
	 */
	public static function create( string $key, string $builder, string $layout = 'canvas' ): array {
		self::assertKey( $key );
		if ( ! in_array( $builder, self::BUILDERS, true ) ) {
			throw new \RuntimeException( 'Escolha como montar a página.' );
		}
		if ( 'elementor' === $builder && ! Elementor::active() ) {
			throw new \RuntimeException( 'O Elementor não está ativo neste site. Escolha o editor de blocos ou o shortcode.' );
		}
		$layout = in_array( $layout, self::LAYOUTS, true ) ? $layout : 'canvas';
		$def    = self::definitions()[ $key ];

		$post = self::post( $key );
		if ( $post && 'trash' === $post->post_status ) {
			wp_untrash_post( $post->ID );
			$post = get_post( $post->ID );
		}

		$postarr = array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_content' => self::content( $key, $builder ),
		);

		if ( $post instanceof \WP_Post ) {
			$postarr['ID'] = (int) $post->ID;
			$id            = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$postarr['post_title']     = $def['title'];
			$postarr['post_name']      = $def['slug'];
			$postarr['post_author']    = get_current_user_id();
			$postarr['comment_status'] = 'closed';
			$postarr['ping_status']    = 'closed';
			$id                        = wp_insert_post( wp_slash( $postarr ), true );
		}

		if ( is_wp_error( $id ) || ! $id ) {
			throw new \RuntimeException( 'Não foi possível salvar a página. Tente de novo.' );
		}
		$id = (int) $id;

		$template = self::template( $builder, $layout );
		if ( 'elementor' === $builder ) {
			Documents::build( $id, Embeds::all()[ $def['embed'] ]['widget'] );
		} else {
			self::leaveElementor( $id );
		}
		self::setTemplate( $id, $template );
		self::remember( $key, $id );

		/**
		 * Página da loja criada ou refeita pelo assistente.
		 *
		 * @param int    $id
		 * @param string $key     store | track
		 * @param string $builder blocks | elementor | shortcode
		 */
		do_action( 'drope_delivery_page_created', $id, $key, $builder );

		return self::state( $key );
	}

	/** Publica (rascunho) ou tira da lixeira, sem mexer no conteúdo. */
	public static function publish( string $key ): array {
		self::assertKey( $key );
		$post = self::post( $key );
		if ( null === $post ) {
			throw new \RuntimeException( 'Esta página não existe mais. Crie de novo.' );
		}
		if ( 'trash' === $post->post_status ) {
			wp_untrash_post( $post->ID );
		}
		$result = wp_update_post(
			array(
				'ID'          => (int) $post->ID,
				'post_status' => 'publish',
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( 'Não foi possível publicar a página. Tente de novo.' );
		}
		return self::state( $key );
	}

	/** Usa uma página que já existe (ex.: a do 2.x). */
	public static function adopt( string $key, int $pageId ): array {
		self::assertKey( $key );
		$post = $pageId > 0 ? get_post( $pageId ) : null;
		if ( ! $post instanceof \WP_Post || 'page' !== $post->post_type || 'trash' === $post->post_status ) {
			throw new \RuntimeException( 'Página não encontrada. Ela pode ter sido excluída.' );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			throw new \RuntimeException( 'Você não tem permissão para editar esta página.' );
		}
		$other = 'store' === $key ? 'track' : 'store';
		if ( self::id( $other ) === (int) $post->ID ) {
			throw new \RuntimeException( 'store' === $key ? 'Esta página já é a de acompanhar pedido.' : 'Esta página já é a do cardápio.' );
		}

		self::remember( $key, (int) $post->ID );
		return self::state( $key );
	}

	// ── Página inicial ─────────────────────────────────────────────────────

	/** O que o site mostra hoje na página inicial. */
	public static function front(): array {
		$mode  = 'page' === get_option( 'show_on_front' ) ? 'page' : 'posts';
		$id    = (int) get_option( 'page_on_front', 0 );
		$store = self::id( 'store' );
		$title = null;
		if ( 'page' === $mode && $id > 0 ) {
			$post  = get_post( $id );
			$title = $post instanceof \WP_Post ? wp_strip_all_tags( $post->post_title ) : null;
		}

		return array(
			'mode'     => $mode,
			'page_id'  => 'page' === $mode && $id > 0 ? $id : null,
			'title'    => $title,
			'is_store' => 'page' === $mode && $store > 0 && $id === $store,
			'site_url' => home_url( '/' ),
		);
	}

	/**
	 * Liga (cardápio vira a página inicial) ou desliga (volta a anterior).
	 *
	 * @throws \RuntimeException
	 */
	public static function setFront( bool $enable ): array {
		$store = self::post( 'store' );

		if ( $enable ) {
			if ( null === $store || 'publish' !== $store->post_status ) {
				throw new \RuntimeException( 'Publique a página do cardápio antes de usá-la como página inicial.' );
			}
			if ( ! self::isFront( (int) $store->ID ) ) {
				update_option(
					self::FRONT_BACKUP,
					array(
						'show_on_front' => (string) get_option( 'show_on_front', 'posts' ),
						'page_on_front' => (int) get_option( 'page_on_front', 0 ),
					),
					false
				);
			}
			if ( (int) get_option( 'page_for_posts', 0 ) === (int) $store->ID ) {
				update_option( 'page_for_posts', 0 );
			}
			update_option( 'page_on_front', (int) $store->ID );
			update_option( 'show_on_front', 'page' );
			return self::front();
		}

		$storeId = $store ? (int) $store->ID : 0;
		if ( $storeId > 0 && self::isFront( $storeId ) ) {
			$backup   = get_option( self::FRONT_BACKUP );
			$prevMode = is_array( $backup ) ? (string) ( $backup['show_on_front'] ?? 'posts' ) : 'posts';
			$prevPage = is_array( $backup ) ? (int) ( $backup['page_on_front'] ?? 0 ) : 0;
			$valid    = $prevPage > 0 && $prevPage !== $storeId && 'publish' === get_post_status( $prevPage );

			update_option( 'page_on_front', $valid ? $prevPage : 0 );
			update_option( 'show_on_front', 'page' === $prevMode && $valid ? 'page' : 'posts' );
		}
		delete_option( self::FRONT_BACKUP );

		return self::front();
	}

	public static function isFront( int $pageId ): bool {
		return $pageId > 0 && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front', 0 ) === $pageId;
	}

	// ── Modelos de página ──────────────────────────────────────────────────

	/** Modelo de página para o construtor e o layout escolhidos. */
	public static function template( string $builder, string $layout ): string {
		if ( 'elementor' === $builder ) {
			return 'canvas' === $layout ? 'elementor_canvas' : 'elementor_header_footer';
		}
		if ( 'canvas' === $layout ) {
			$canvas = self::canvasTemplate();
			if ( '' !== $canvas ) {
				return $canvas;
			}
		}
		return 'default';
	}

	/** Modelo "tela cheia" da Loja online, se estiver disponível. */
	public static function canvasTemplate(): string {
		$urls = '\\DropeDelivery\\Storefront\\Urls';
		$slug = class_exists( $urls ) && defined( $urls . '::CANVAS_TEMPLATE' ) ? (string) constant( $urls . '::CANVAS_TEMPLATE' ) : self::CANVAS_FALLBACK;
		return self::templateAvailable( $slug ) ? $slug : '';
	}

	/** canvas (sem cabeçalho e rodapé do tema) ou theme. */
	public static function layoutOf( string $template ): string {
		$canvas = array( 'elementor_canvas', self::CANVAS_FALLBACK );
		$urls   = '\\DropeDelivery\\Storefront\\Urls';
		if ( class_exists( $urls ) && defined( $urls . '::CANVAS_TEMPLATE' ) ) {
			$canvas[] = (string) constant( $urls . '::CANVAS_TEMPLATE' );
		}
		return in_array( $template, $canvas, true ) ? 'canvas' : 'theme';
	}

	private static function templateAvailable( string $slug ): bool {
		if ( 'default' === $slug ) {
			return true;
		}
		$templates = wp_get_theme()->get_page_templates( null, 'page' );
		return is_array( $templates ) && isset( $templates[ $slug ] );
	}

	private static function setTemplate( int $id, string $template ): void {
		if ( 'default' === $template || ! self::templateAvailable( $template ) ) {
			delete_post_meta( $id, '_wp_page_template' );
			return;
		}
		update_post_meta( $id, '_wp_page_template', $template );
	}

	// ── Apoio ──────────────────────────────────────────────────────────────

	/** Conteúdo da página para cada construtor. */
	private static function content( string $key, string $builder ): string {
		$embed = Embeds::all()[ self::definitions()[ $key ]['embed'] ];

		switch ( $builder ) {
			case 'blocks':
				return '<!-- wp:' . $embed['block'] . ' {"align":"full"} /-->';
			case 'shortcode':
				return "<!-- wp:shortcode -->\n[" . $embed['shortcode'] . "]\n<!-- /wp:shortcode -->";
			default:
				// Elementor: o conteúdo "comum" fica com o shortcode. Se o Elementor
				// for desativado um dia, a página continua mostrando a loja.
				return '[' . $embed['shortcode'] . ']';
		}
	}

	/** Volta a página para o editor do WordPress (como o botão do próprio Elementor). */
	private static function leaveElementor( int $id ): void {
		if ( 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ) {
			delete_post_meta( $id, '_elementor_edit_mode' );
		}
	}

	private static function remember( string $key, int $id ): void {
		$pages         = (array) Settings::get( 'pages', array() );
		$pages         = array_merge(
			array(
				'store' => 0,
				'track' => 0,
			),
			$pages
		);
		$pages[ $key ] = $id;
		Settings::update( array( 'pages' => array_map( 'intval', $pages ) ) );
	}

	/** @return array{content: string[], elementor: string[]} */
	private static function markers( string $key ): array {
		if ( 'track' === $key ) {
			return array(
				'content'   => array( '<!-- wp:drope-delivery/tracking', '[drope_delivery_tracking', '[drope-delivery-track-order' ),
				'elementor' => array( 'drope-delivery-tracking' ),
			);
		}
		return array(
			'content'   => array( '<!-- wp:drope-delivery/store', '[drope_delivery]', '[drope_delivery ', '[drope-delivery-products' ),
			'elementor' => array( 'drope-delivery-store', 'drope-delivery-page' ),
		);
	}

	private static function assertKey( string $key ): void {
		if ( ! in_array( $key, self::KEYS, true ) ) {
			throw new \InvalidArgumentException( 'Página desconhecida.' );
		}
	}
}
