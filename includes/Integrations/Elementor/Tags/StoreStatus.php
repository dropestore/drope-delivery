<?php
/**
 * Tag "Loja aberta ou fechada": "Aberta agora · fecha às 23:00".
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\StoreInfo;
use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class StoreStatus extends TextTag {

	public function get_name() {
		return 'drope-delivery-store-status';
	}

	public function get_title() {
		return 'Loja aberta ou fechada';
	}

	protected function register_controls() {
		$this->add_control(
			'dd_open_text',
			array(
				'label'   => 'Texto quando aberta',
				'type'    => Controls_Manager::TEXT,
				'default' => 'Aberta agora',
			)
		);

		$this->add_control(
			'dd_closed_text',
			array(
				'label'   => 'Texto quando fechada',
				'type'    => Controls_Manager::TEXT,
				'default' => 'Fechada agora',
			)
		);

		$this->add_control(
			'dd_show_time',
			array(
				'label'        => 'Mostrar quando fecha ou abre',
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => 'Sim',
				'label_off'    => 'Não',
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);
	}

	protected function value(): string {
		return StoreInfo::statusText(
			$this->text( 'dd_open_text', 'Aberta agora' ),
			$this->text( 'dd_closed_text', 'Fechada agora' ),
			'yes' === $this->get_settings( 'dd_show_time' )
		);
	}
}
