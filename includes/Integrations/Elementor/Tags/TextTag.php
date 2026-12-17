<?php
/**
 * Base das tags dinâmicas de texto do DROPE Delivery no Elementor.
 *
 * Só é carregada pelo gancho elementor/dynamic_tags/register (Loader), ou
 * seja, quando o Elementor está ativo.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\Elementor\Loader;
use Elementor\Core\DynamicTags\Tag;
use Elementor\Modules\DynamicTags\Module;

defined( 'ABSPATH' ) || exit;

abstract class TextTag extends Tag {

	/** O texto da tag, sem HTML. */
	abstract protected function value(): string;

	public function get_group() {
		return Loader::TAG_GROUP;
	}

	public function get_categories() {
		return array( Module::TEXT_CATEGORY );
	}

	public function render() {
		try {
			$value = $this->value();
		} catch ( \Throwable $e ) {
			$value = '';
		}
		echo esc_html( $value );
	}

	/** Texto de um controle, com o padrão quando ficou em branco. */
	protected function text( string $key, string $default ): string {
		$value = $this->get_settings( $key );
		$value = is_scalar( $value ) ? trim( wp_strip_all_tags( (string) $value ) ) : '';
		return '' !== $value ? $value : $default;
	}
}
