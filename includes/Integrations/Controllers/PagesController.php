<?php
/**
 * Painel › Páginas e Elementor: cria as páginas da loja com um clique,
 * mostra o Elementor e a lista de blocos e shortcodes.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Controllers;

use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Integrations\Elementor\Loader as Elementor;
use DropeDelivery\Integrations\Embeds;
use DropeDelivery\Integrations\Pages;

defined( 'ABSPATH' ) || exit;

final class PagesController {

	private const ELEMENTOR_FILE = 'elementor/elementor.php';

	private const LABELS = array(
		'page'    => 'página',
		'builder' => 'jeito de montar',
		'layout'  => 'visual',
		'id'      => 'página',
		'enable'  => 'página inicial',
	);

	public function index( Request $request ): Response {
		return Response::page( 'Core/Pages', self::props() );
	}

	/** Cria a página ou refaz a que já existe (o endereço continua o mesmo). */
	public function store( Request $request ): Response {
		$data = $request->validate(
			array(
				'page'    => 'required|in:store,track',
				'builder' => 'required|in:blocks,elementor,shortcode',
				'layout'  => 'sometimes|in:canvas,theme',
			),
			self::LABELS
		);

		$before = Pages::state( $data['page'] )['state'];

		try {
			Pages::create( $data['page'], $data['builder'], $data['layout'] ?? 'canvas' );
		} catch ( \RuntimeException $e ) {
			return Response::error( 422, $e->getMessage() );
		}

		$messages = array(
			'published' => 'Página refeita!',
			'draft'     => 'Página refeita e publicada!',
			'trash'     => 'Página restaurada e publicada!',
		);
		return Response::back()->with( 'success', $messages[ $before ] ?? 'Página criada!' );
	}

	/**
	 * Cria as páginas que faltam. Página antiga que já mostra a loja (2.x) é
	 * aproveitada, para o endereço que os clientes conhecem continuar valendo.
	 */
	public function createAll( Request $request ): Response {
		$data    = $request->validate(
			array(
				'builder' => 'sometimes|in:blocks,elementor,shortcode',
				'layout'  => 'sometimes|in:canvas,theme',
			),
			self::LABELS
		);
		$builder = $data['builder'] ?? self::recommendedBuilder();
		$layout  = $data['layout'] ?? 'canvas';
		$changed = 0;

		try {
			foreach ( Pages::KEYS as $key ) {
				$state = Pages::state( $key )['state'];

				if ( 'published' === $state ) {
					continue;
				}
				if ( in_array( $state, array( 'draft', 'trash' ), true ) ) {
					Pages::publish( $key );
					++$changed;
					continue;
				}
				if ( 'missing' === $state ) {
					$existing = self::firstPublished( Pages::candidates( $key ) );
					if ( null !== $existing ) {
						Pages::adopt( $key, $existing );
						++$changed;
						continue;
					}
				}
				Pages::create( $key, $builder, $layout );
				++$changed;
			}
		} catch ( \RuntimeException $e ) {
			return Response::error( 422, $e->getMessage() );
		}

		return Response::back()->with(
			$changed > 0 ? 'success' : 'info',
			$changed > 0 ? 'Páginas prontas! Sua loja já está no ar.' : 'As páginas já estavam prontas.'
		);
	}

	/** Publica o rascunho ou tira da lixeira, sem mexer no conteúdo. */
	public function publish( Request $request ): Response {
		$data = $request->validate( array( 'page' => 'required|in:store,track' ), self::LABELS );

		try {
			Pages::publish( $data['page'] );
		} catch ( \RuntimeException $e ) {
			return Response::error( 422, $e->getMessage() );
		}

		return Response::back()->with( 'success', 'Página publicada!' );
	}

	/** Usa uma página que já existe (ex.: a da versão 2.x). */
	public function adopt( Request $request ): Response {
		$data = $request->validate(
			array(
				'page' => 'required|in:store,track',
				'id'   => 'required|integer|min:1',
			),
			self::LABELS
		);

		try {
			Pages::adopt( $data['page'], (int) $data['id'] );
		} catch ( \RuntimeException $e ) {
			return Response::error( 422, $e->getMessage() );
		}

		return Response::back()->with(
			'success',
			'store' === $data['page'] ? 'Pronto! Esta agora é a página do cardápio.' : 'Pronto! Esta agora é a página de acompanhar pedido.'
		);
	}

	/** Cardápio como página inicial do site (ou volta a de antes). */
	public function front( Request $request ): Response {
		$data = $request->validate( array( 'enable' => 'required|boolean' ), self::LABELS );

		try {
			Pages::setFront( (bool) $data['enable'] );
		} catch ( \RuntimeException $e ) {
			return Response::error( 422, $e->getMessage() );
		}

		return Response::back()->with(
			'success',
			$data['enable'] ? 'O cardápio agora é a página inicial do site.' : 'A página inicial voltou a ser a de antes.'
		);
	}

	// ── Props ──────────────────────────────────────────────────────────────

	public static function props(): array {
		$pages = array();
		foreach ( Pages::KEYS as $key ) {
			$state               = Pages::state( $key );
			$state['slug']       = Pages::definitions()[ $key ]['slug'];
			$state['candidates'] = 'published' === $state['state'] && $state['has_embed'] ? array() : Pages::candidates( $key );
			$pages[]             = $state;
		}

		$all    = Embeds::all();
		$embeds = array();
		foreach ( $all as $key => $embed ) {
			$embeds[] = array_merge( array( 'key' => $key ), $embed );
		}

		// "Equivale a": o nome da parte nova da loja.
		$legacy = array_map(
			static function ( array $item ) use ( $all ): array {
				$item['equivalent'] = null !== $item['equivalent'] ? ( $all[ $item['equivalent'] ]['title'] ?? null ) : null;
				return $item;
			},
			Embeds::legacy()
		);

		return array(
			'pages'               => $pages,
			'recommended_builder' => self::recommendedBuilder(),
			'canvas_available'    => '' !== Pages::canvasTemplate(),
			'front_page'          => Pages::front(),
			'elementor'           => self::elementor(),
			'embeds'              => $embeds,
			'legacy'              => $legacy,
			'theme'               => array(
				'name'     => (string) wp_get_theme()->get( 'Name' ),
				'is_block' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			),
			'reading_url'         => admin_url( 'options-reading.php' ),
		);
	}

	/** Elementor ativo → Elementor; senão, o editor de blocos. */
	public static function recommendedBuilder(): string {
		return Elementor::active() ? 'elementor' : 'blocks';
	}

	/** Situação do Elementor no site, com os atalhos de instalar/ativar. */
	public static function elementor(): array {
		$active    = Elementor::active();
		$installed = $active || file_exists( WP_PLUGIN_DIR . '/' . self::ELEMENTOR_FILE );
		$catalog   = Elementor::catalog();

		$activate = null;
		if ( ! $active && $installed && current_user_can( 'activate_plugins' ) ) {
			$activate = wp_nonce_url(
				admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( self::ELEMENTOR_FILE ) ),
				'activate-plugin_' . self::ELEMENTOR_FILE
			);
		}

		$install = null;
		if ( ! $installed && current_user_can( 'install_plugins' ) ) {
			$install = admin_url( 'plugin-install.php?s=elementor&tab=search&type=term' );
		}

		return array(
			'active'       => $active,
			'installed'    => $installed,
			'version'      => $active ? Elementor::version() : null,
			'activate_url' => $activate,
			'install_url'  => $install,
			'widgets'      => $catalog['widgets'],
			'tags'         => $catalog['tags'],
		);
	}

	/** @param list<array{id:int, status:string}> $candidates */
	private static function firstPublished( array $candidates ): ?int {
		foreach ( $candidates as $candidate ) {
			if ( 'publish' === $candidate['status'] ) {
				return (int) $candidate['id'];
			}
		}
		return null;
	}
}
