<?php
/**
 * Tag "Pedido mínimo": "R$ 20,00".
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\StoreInfo;
use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class MinimumOrder extends TextTag {

	public function get_name() {
		return 'drope-delivery-minimum-order';
	}

	public function get_title() {
		return 'Pedido mínimo';
	}

	protected function register_controls() {
		$this->add_control(
			'dd_none_text',
			array(
				'label'   => 'Texto sem pedido mínimo',
				'type'    => Controls_Manager::TEXT,
				'default' => 'Sem pedido mínimo',
			)
		);
	}

	protected function value(): string {
		return StoreInfo::minimumOrderText( $this->text( 'dd_none_text', 'Sem pedido mínimo' ) );
	}
}
