<?php
/**
 * Tag "Tempo de entrega": "45 min" (ou o tempo de retirada).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\StoreInfo;
use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class DeliveryTime extends TextTag {

	public function get_name() {
		return 'drope-delivery-delivery-time';
	}

	public function get_title() {
		return 'Tempo de entrega';
	}

	protected function register_controls() {
		$this->add_control(
			'dd_type',
			array(
				'label'   => 'Tempo de',
				'type'    => Controls_Manager::SELECT,
				'options' => array(
					'delivery' => 'Entrega',
					'pickup'   => 'Retirada',
				),
				'default' => 'delivery',
			)
		);
	}

	protected function value(): string {
		return StoreInfo::minutesText( 'pickup' === $this->get_settings( 'dd_type' ) ? 'pickup' : 'delivery' );
	}
}
