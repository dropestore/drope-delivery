<?php
/**
 * Tag "Nome da loja".
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\StoreInfo;

defined( 'ABSPATH' ) || exit;

class StoreName extends TextTag {

	public function get_name() {
		return 'drope-delivery-store-name';
	}

	public function get_title() {
		return 'Nome da loja';
	}

	protected function value(): string {
		return StoreInfo::name();
	}
}
