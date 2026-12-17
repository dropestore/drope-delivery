<?php
/**
 * Base das tags dinâmicas de link do DROPE Delivery no Elementor (botões,
 * ícones, imagens com link...).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\Elementor\Loader;
use Elementor\Core\DynamicTags\Data_Tag;
use Elementor\Modules\DynamicTags\Module;

defined( 'ABSPATH' ) || exit;

abstract class UrlTag extends Data_Tag {

	/** O endereço (vazio quando não existe). */
	abstract protected function url(): string;

	public function get_group() {
		return Loader::TAG_GROUP;
	}

	public function get_categories() {
		return array( Module::URL_CATEGORY );
	}

	protected function get_value( array $options = array() ) {
		unset( $options );
		try {
			return esc_url_raw( $this->url() );
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
