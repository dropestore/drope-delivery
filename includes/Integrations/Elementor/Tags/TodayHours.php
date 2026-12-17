<?php
/**
 * Tag "Horário de hoje": "11:00 às 14:00 e 18:00 às 23:00".
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\StoreInfo;
use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class TodayHours extends TextTag {

	public function get_name() {
		return 'drope-delivery-today-hours';
	}

	public function get_title() {
		return 'Horário de hoje';
	}

	protected function register_controls() {
		$this->add_control(
			'dd_closed_text',
			array(
				'label'   => 'Texto quando não abre hoje',
				'type'    => Controls_Manager::TEXT,
				'default' => 'Fechada hoje',
			)
		);

		$this->add_control(
			'dd_always_text',
			array(
				'label'       => 'Texto sem horários cadastrados',
				'description' => 'Sem horários no painel, a loja fica sempre aberta.',
				'type'        => Controls_Manager::TEXT,
				'default'     => 'Aberta o dia todo',
			)
		);
	}

	protected function value(): string {
		return StoreInfo::todayText(
			$this->text( 'dd_closed_text', 'Fechada hoje' ),
			$this->text( 'dd_always_text', 'Aberta o dia todo' )
		);
	}
}
