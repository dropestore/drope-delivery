<?php
/**
 * Shortcodes sem prefixo do 2.x ([status_store] e [produtos_destaque]) no conteúdo dos posts: ao terminar a
 * importação, o importador troca pelos novos, que mostram a mesma coisa. Desfazer a importação volta os posts que
 * a troca mudou.
 *
 * A troca só mexe no texto, nunca dentro de uma tag: o shortcode novo tem aspas, e num atributo (title="[...]") elas
 * fechariam o valor e o resto do texto viraria atributo (onmouseover=...). E nada depois da troca filtra o HTML.
 *
 * Widgets, construtores (ex.: dados do Elementor) e atributos a troca não alcança: para eles o núcleo continua registrando os
 * nomes velhos, mas só em site que veio do 2.x (Integrations\Shortcodes, com Source::found()).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

defined( 'ABSPATH' ) || exit;

final class LegacyShortcodes {

	/** Nome do 2.x => shortcode novo com a mesma saída (o 2.x não lia atributo nenhum). */
	public const MAP = array(
		'status_store'      => '[drope_delivery_status]',
		'produtos_destaque' => '[drope_delivery_products featured="sim" limit="12"]',
	);

	/** Posts que a troca mudou (lista de ids), para o desfazer. */
	public const OPTION = 'drope_delivery_import_2x_shortcode_posts';

	/** Além dos tipos públicos: blocos reutilizáveis e modelos do tema de blocos. */
	private const EXTRA_TYPES = array( 'wp_block', 'wp_template', 'wp_template_part' );

	/** Situações em que o conteúdo pode aparecer (lixeira e rascunho automático ficam de fora). */
	private const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	public static function hooks(): void {
		add_action( 'drope_delivery_import_2x_finished', array( self::class, 'finished' ) );
	}

	/**
	 * Importação terminou: troca; desfazer terminou: volta.
	 *
	 * @param mixed $run estado final do Runner (mode: import|undo).
	 */
	public static function finished( $run ): void {
		$mode = is_array( $run ) ? (string) ( $run['mode'] ?? '' ) : '';
		if ( 'import' === $mode ) {
			self::migrate();
		} elseif ( 'undo' === $mode ) {
			self::restore();
		}
	}

	/** Troca os nomes velhos no texto. [[status_store]] (escrito para aparecer como texto) fica como está. */
	public static function replace( string $content ): string {
		foreach ( self::MAP as $old => $new ) {
			if ( ! str_contains( $content, '[' . $old ) ) {
				continue;
			}
			$regex   = '/' . get_shortcode_regex( array( $old ) ) . '/';
			$changed = self::inText(
				$content,
				static fn ( string $text ): string => (string) preg_replace_callback(
					$regex,
					static function ( array $m ) use ( $new ): string {
						return ( '[' === $m[1] && ']' === $m[6] ) ? $m[0] : $new;
					},
					$text
				)
			);
			// [nome]...[/nome] com tags no meio: trocar só o começo deixaria o fim à mostra. Fica o velho, que ainda funciona.
			if ( substr_count( $changed, '[/' . $old . ']' ) === substr_count( self::inText( $changed, '__return_empty_string' ), '[/' . $old . ']' ) ) {
				$content = $changed;
			}
		}
		return $content;
	}

	/** Aplica $change só ao texto entre as tags (e os comentários) do HTML. */
	private static function inText( string $content, callable $change ): string {
		$out = '';
		foreach ( wp_html_split( $content ) as $part ) {
			$out .= '' === $part || '<' === $part[0] ? $part : $change( $part );
		}
		return $out;
	}

	/**
	 * Troca nos posts que têm os nomes velhos.
	 *
	 * @return int posts mudados
	 */
	public static function migrate(): int {
		$changed = array();
		foreach ( self::candidates() as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$content = (string) $post->post_content;
			$new     = self::replace( $content );
			if ( $new !== $content && self::save( $id, $new ) ) {
				$changed[] = $id;
			}
		}

		if ( ! empty( $changed ) ) {
			$known = array_map( 'absint', (array) get_option( self::OPTION, array() ) );
			update_option( self::OPTION, array_values( array_unique( array_merge( $known, $changed ) ) ), false );
		}
		return count( $changed );
	}

	/**
	 * Volta os nomes velhos só nos posts que a troca mudou (e só o texto exato que ela gravou).
	 *
	 * @return int posts voltados
	 */
	public static function restore(): int {
		$count = 0;
		foreach ( array_map( 'absint', (array) get_option( self::OPTION, array() ) ) as $id ) {
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$content = (string) $post->post_content;
			$old     = $content;
			foreach ( self::MAP as $tag => $new ) {
				$content = self::inText( $content, static fn ( string $text ): string => str_replace( $new, '[' . $tag . ']', $text ) );
			}
			if ( $content !== $old && self::save( $id, $content ) ) {
				++$count;
			}
		}
		delete_option( self::OPTION );
		return $count;
	}

	/**
	 * Ids dos posts com algum nome velho no conteúdo (busca do WordPress só na coluna do conteúdo).
	 *
	 * @return list<int>
	 */
	private static function candidates(): array {
		$types = array_values( array_diff( array_merge( array_values( get_post_types( array( 'public' => true ) ) ), self::EXTRA_TYPES ), array( 'attachment' ) ) );
		$ids   = array();
		foreach ( array_keys( self::MAP ) as $old ) {
			$found = get_posts(
				array(
					'post_type'      => $types,
					'post_status'    => self::STATUSES,
					's'              => '[' . $old,
					'sentence'       => true,
					'search_columns' => array( 'post_content' ),
					'fields'         => 'ids',
					'nopaging'       => true,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
			$ids = array_merge( $ids, array_map( 'intval', (array) $found ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Grava o conteúdo pelo WordPress (revisão, ganchos e cache como numa edição).
	 *
	 * O HTML é o que já estava no post (a troca só mexe no texto entre as tags): o filtro de HTML de quem não tem
	 * unfiltered_html (administrador de um site da rede) não pode cortar o resto (ex.: o iframe de um mapa).
	 */
	private static function save( int $id, string $content ): bool {
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		try {
			$result = wp_update_post(
				wp_slash(
					array(
						'ID'           => $id,
						'post_content' => $content,
					)
				),
				true
			);
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}
		return ! is_wp_error( $result ) && (int) $result > 0;
	}
}
