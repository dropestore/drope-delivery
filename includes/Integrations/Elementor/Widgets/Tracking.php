<?php
/**
 * Widget "Acompanhar pedido": o andamento do pedido aberto pelo link do cliente.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class Tracking extends Base {

	public function get_name() {
		return 'drope-delivery-tracking';
	}

	public function get_title() {
		return 'Acompanhar pedido';
	}

	public function get_icon() {
		return 'eicon-map-pin';
	}

	protected function view(): string {
		return 'tracking';
	}

	protected function keywords(): array {
		return array( 'acompanhar', 'rastrear', 'pedido', 'status', 'entrega' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'dd_content_section',
			array(
				'label' => 'Acompanhar pedido',
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->addNote( 'dd_tracking_note', 'O cliente chega aqui pelo link que recebe ao fazer o pedido e vê cada etapa, do preparo à entrega. Use este widget na página "Acompanhar pedido". No editor não há um pedido aberto, então as etapas só aparecem para o cliente.' );

		$this->end_controls_section();

		$this->registerLookControls();
	}
}
