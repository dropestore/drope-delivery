<?php
/**
 * Widget "Aberta ou fechada": status da loja agora (atualiza sozinho).
 *
 * Marcação da loja: .dd-status-strip (.is-open / .is-closed) com
 * .dd-status-strip__dot e o texto.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Typography;

defined( 'ABSPATH' ) || exit;

class StoreStatus extends Base {

	private const STRIP = self::ROOT . ' .dd-status-strip';

	public function get_name() {
		return 'drope-delivery-store-status';
	}

	public function get_title() {
		return 'Aberta ou fechada';
	}

	public function get_icon() {
		return 'eicon-check-circle-o';
	}

	protected function view(): string {
		return 'store_status';
	}

	protected function keywords(): array {
		return array( 'status', 'aberta', 'fechada', 'aberto', 'fechado', 'horario', 'horário' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'dd_content_section',
			array(
				'label' => 'Status da loja',
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->addNote( 'dd_status_note', 'Mostra se a loja está aberta agora e quando abre de novo, pelos horários do painel do DROPE Delivery. Muda sozinho, sem precisar editar a página.' );

		$this->registerAlignControl( 'dd_align', self::STRIP );

		$this->end_controls_section();

		$this->start_controls_section(
			'dd_strip_section',
			array(
				'label' => 'Faixa',
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'dd_strip_typography',
				'selector' => self::STRIP,
			)
		);

		$this->start_controls_tabs( 'dd_strip_tabs' );
		foreach ( array(
			'open'   => array( 'Aberta', '.is-open' ),
			'closed' => array( 'Fechada', '.is-closed' ),
		) as $key => $state ) {
			$selector = self::STRIP . $state[1];
			$this->start_controls_tab( 'dd_strip_tab_' . $key, array( 'label' => $state[0] ) );
			$this->add_control(
				'dd_strip_' . $key . '_background',
				array(
					'label'     => 'Fundo',
					'type'      => Controls_Manager::COLOR,
					'selectors' => array( $selector => 'background-color: {{VALUE}};' ),
				)
			);
			$this->add_control(
				'dd_strip_' . $key . '_color',
				array(
					'label'     => 'Cor do texto',
					'type'      => Controls_Manager::COLOR,
					'selectors' => array( $selector => 'color: {{VALUE}};' ),
				)
			);
			$this->add_control(
				'dd_strip_' . $key . '_dot',
				array(
					'label'     => 'Cor do ponto',
					'type'      => Controls_Manager::COLOR,
					'selectors' => array( $selector . ' .dd-status-strip__dot' => 'background-color: {{VALUE}};' ),
				)
			);
			$this->end_controls_tab();
		}
		$this->end_controls_tabs();

		$this->add_responsive_control(
			'dd_strip_radius',
			array(
				'label'      => 'Arredondamento',
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%', 'em' ),
				'separator'  => 'before',
				'selectors'  => array( self::STRIP => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->add_responsive_control(
			'dd_strip_padding',
			array(
				'label'      => 'Espaçamento interno',
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em' ),
				'selectors'  => array( self::STRIP => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->addHideSwitch( 'dd_hide_dot', 'Esconder o ponto colorido', self::ROOT . ' .dd-status-strip__dot' );

		$this->end_controls_section();

		$this->registerLookControls();
	}
}
