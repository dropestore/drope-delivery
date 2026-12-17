<?php
/**
 * Páginas montadas no Elementor pelo assistente: um contêiner em largura
 * total com o widget da loja, pronto para personalizar.
 *
 * Só é chamado com o Elementor ativo (Pages confere antes).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor;

defined( 'ABSPATH' ) || exit;

final class Documents {

	/** Grava o conteúdo do Elementor na página (pela API do Elementor; se falhar, direto nos metadados). */
	public static function build( int $postId, string $widget ): void {
		$elements = self::elements( $widget );
		$saved    = false;

		try {
			$document = \Elementor\Plugin::$instance->documents->get( $postId, false );
			if ( $document ) {
				$document->set_is_built_with_elementor( true );
				$saved = (bool) $document->save( array( 'elements' => $elements ) );
			}
		} catch ( \Throwable $e ) {
			$saved = false;
		}

		if ( ! $saved ) {
			self::writeMeta( $postId, $elements );
		}
	}

	public static function editUrl( int $postId ): string {
		return add_query_arg(
			array(
				'post'   => $postId,
				'action' => 'elementor',
			),
			admin_url( 'post.php' )
		);
	}

	/** Estrutura: contêiner (ou seção + coluna, no Elementor sem contêineres) com o widget. */
	public static function elements( string $widget ): array {
		$zero = array(
			'unit'     => 'px',
			'top'      => '0',
			'right'    => '0',
			'bottom'   => '0',
			'left'     => '0',
			'isLinked' => true,
		);

		$item = array(
			'id'         => self::newId(),
			'elType'     => 'widget',
			'widgetType' => $widget,
			'settings'   => array(),
			'elements'   => array(),
			'isInner'    => false,
		);

		if ( self::usesContainers() ) {
			return array(
				array(
					'id'       => self::newId(),
					'elType'   => 'container',
					'isInner'  => false,
					'settings' => array(
						'content_width'  => 'full',
						'flex_direction' => 'column',
						'padding'        => $zero,
						'flex_gap'       => array(
							'unit'   => 'px',
							'size'   => 0,
							'column' => '0',
							'row'    => '0',
						),
					),
					'elements' => array( $item ),
				),
			);
		}

		return array(
			array(
				'id'       => self::newId(),
				'elType'   => 'section',
				'isInner'  => false,
				'settings' => array(
					'layout'  => 'full_width',
					'gap'     => 'no',
					'padding' => $zero,
				),
				'elements' => array(
					array(
						'id'       => self::newId(),
						'elType'   => 'column',
						'isInner'  => false,
						'settings' => array( '_column_size' => 100 ),
						'elements' => array( $item ),
					),
				),
			),
		);
	}

	private static function usesContainers(): bool {
		try {
			$experiments = \Elementor\Plugin::$instance->experiments ?? null;
			return $experiments && $experiments->is_feature_active( 'container' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Plano B: os mesmos metadados que o Elementor grava. */
	private static function writeMeta( int $postId, array $elements ): void {
		update_post_meta( $postId, '_elementor_edit_mode', 'builder' );
		update_post_meta( $postId, '_elementor_template_type', 'wp-page' );
		update_post_meta( $postId, '_elementor_version', defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.5.0' );
		update_post_meta( $postId, '_elementor_data', wp_slash( (string) wp_json_encode( $elements ) ) );
		delete_post_meta( $postId, '_elementor_css' ); // o Elementor gera de novo na próxima visita.
	}

	/** Id no formato do Elementor (7 caracteres). */
	private static function newId(): string {
		return substr( bin2hex( random_bytes( 4 ) ), 0, 7 );
	}
}
