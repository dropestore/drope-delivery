<?php
/**
 * Widget "Horários": os horários de funcionamento da semana.
 *
 * Marcação da loja: table.dd-hours (tr.is-today, th = dia, td = horários,
 * .dd-hours__today) ou, sem horários cadastrados, p.dd-muted.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Typography;

defined( 'ABSPATH' ) || exit;

class Hours extends Base {

	private const TABLE = self::ROOT . ' .dd-hours';

	public function get_name() {
		return 'drope-delivery-hours';
	}

	public function get_title() {
		return 'Horários';
	}

	public function get_icon() {
		return 'eicon-clock-o';
	}

	protected function view(): string {
		return 'hours';
	}

	protected function keywords(): array {
		return array( 'horarios', 'horários', 'funcionamento', 'expediente', 'semana' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'dd_content_section',
			array(
				'label' => 'Horários',
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->addNote( 'dd_hours_note', 'Os horários de cada dia da semana, como estão no painel do DROPE Delivery (Loja › Horários). O dia de hoje fica em destaque.' );

		$this->add_responsive_control(
			'dd_width',
			array(
				'label'      => 'Largura máxima',
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px', '%' ),
				'range'      => array(
					'px' => array(
						'min' => 200,
						'max' => 900,
					),
					'%'  => array(
						'min' => 20,
						'max' => 100,
					),
				),
				'selectors'  => array( self::TABLE => 'width: 100%; max-width: {{SIZE}}{{UNIT}};' ),
			)
		);

		$this->add_responsive_control(
			'dd_table_align',
			array(
				'label'                => 'Posição da tabela',
				'type'                 => Controls_Manager::CHOOSE,
				'options'              => array(
					'left'   => array(
						'title' => 'Esquerda',
						'icon'  => 'eicon-h-align-left',
					),
					'center' => array(
						'title' => 'Centro',
						'icon'  => 'eicon-h-align-center',
					),
					'right'  => array(
						'title' => 'Direita',
						'icon'  => 'eicon-h-align-right',
					),
				),
				'selectors_dictionary' => array(
					'left'   => 'margin-left: 0; margin-right: auto;',
					'center' => 'margin-left: auto; margin-right: auto;',
					'right'  => 'margin-left: auto; margin-right: 0;',
				),
				'selectors'            => array( self::TABLE => '{{VALUE}}' ),
			)
		);

		$this->end_controls_section();

		$this->start_controls_section(
			'dd_table_section',
			array(
				'label' => 'Tabela',
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_control(
			'dd_day_heading',
			array(
				'label' => 'Dia da semana',
				'type'  => Controls_Manager::HEADING,
			)
		);
		$this->add_control(
			'dd_day_color',
			array(
				'label'     => 'Cor do texto',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::TABLE . ' th' => 'color: {{VALUE}};' ),
			)
		);
		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'dd_day_typography',
				'selector' => self::TABLE . ' th',
			)
		);

		$this->add_control(
			'dd_time_heading',
			array(
				'label'     => 'Horários',
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'dd_time_color',
			array(
				'label'     => 'Cor do texto',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::TABLE . ' td, ' . self::ROOT . ' .dd-muted' => 'color: {{VALUE}};' ),
			)
		);
		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'dd_time_typography',
				'selector' => self::TABLE . ' td, ' . self::ROOT . ' .dd-muted',
			)
		);

		$this->add_control(
			'dd_today_heading',
			array(
				'label'     => 'Hoje',
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'dd_today_background',
			array(
				'label'     => 'Fundo da linha de hoje',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::TABLE . ' tr.is-today' => 'background-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'dd_today_color',
			array(
				'label'     => 'Cor do texto de hoje',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::TABLE . ' tr.is-today th, ' . self::TABLE . ' tr.is-today td' => 'color: {{VALUE}};' ),
			)
		);

		$this->add_control(
			'dd_row_border',
			array(
				'label'     => 'Cor das linhas',
				'type'      => Controls_Manager::COLOR,
				'separator' => 'before',
				'selectors' => array( self::TABLE . ' th, ' . self::TABLE . ' td' => 'border-color: {{VALUE}};' ),
			)
		);

		$this->add_responsive_control(
			'dd_cell_padding',
			array(
				'label'      => 'Espaçamento das linhas',
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em' ),
				'selectors'  => array( self::TABLE . ' th, ' . self::TABLE . ' td' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->end_controls_section();

		$this->registerLookControls();
	}
}
