<?php
/**
 * Tag "Link da loja": a página do cardápio.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\StoreInfo;

defined( 'ABSPATH' ) || exit;

class StoreLink extends UrlTag {

	public function get_name() {
		return 'drope-delivery-store-link';
	}

	public function get_title() {
		return 'Link da loja (cardápio)';
	}

	protected function url(): string {
		return StoreInfo::storeUrl();
	}
}
