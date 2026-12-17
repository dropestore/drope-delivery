<?php
/**
 * Widget "Botão da sacola": quantidade de itens e atalho para o pedido.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;

defined( 'ABSPATH' ) || exit;

class CartButton extends Base {

	private const BUTTON = self::ROOT . ' .dd-btn';

	public function get_name() {
		return 'drope-delivery-cart-button';
	}

	public function get_title() {
		return 'Botão da sacola';
	}

	public function get_icon() {
		return 'eicon-cart-solid';
	}

	protected function view(): string {
		return 'cart_button';
	}

	protected function keywords(): array {
		return array( 'sacola', 'carrinho', 'botao', 'botão', 'pedido' );
	}

	protected function atts( array $settings ): array {
		return array( 'label' => (string) ( $settings['dd_label'] ?? '' ) );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'dd_content_section',
			array(
				'label' => 'Botão',
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'dd_label',
			array(
				'label'       => 'Texto do botão',
				'type'        => Controls_Manager::TEXT,
				'placeholder' => 'Sacola',
				'default'     => '',
				'dynamic'     => array( 'active' => true ),
			)
		);

		$this->registerAlignControl();

		$this->add_control(
			'dd_full_width',
			array(
				'label'        => 'Largura total',
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => 'Sim',
				'label_off'    => 'Não',
				'return_value' => 'yes',
				'selectors'    => array( self::BUTTON => 'width: 100%; justify-content: center;' ),
			)
		);

		$this->addHideSwitch( 'dd_hide_label', 'Esconder o texto (só o ícone)', self::ROOT . ' .dd-cartbtn__label' );
		$this->addHideSwitch( 'dd_hide_total', 'Esconder o valor da sacola', self::ROOT . ' .dd-cartbtn__total' );

		$this->addNote( 'dd_cart_note', 'O botão mostra a quantidade de itens e o valor da sacola, e abre a sacola para o cliente finalizar o pedido.' );

		$this->end_controls_section();

		$this->start_controls_section(
			'dd_button_section',
			array(
				'label' => 'Botão',
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => 'dd_button_typography',
				'selector' => self::BUTTON,
			)
		);

		$this->start_controls_tabs( 'dd_button_tabs' );

		$this->start_controls_tab( 'dd_button_normal', array( 'label' => 'Normal' ) );
		$this->add_control(
			'dd_button_color',
			array(
				'label'     => 'Cor do texto',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::BUTTON => 'color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'dd_button_background',
			array(
				'label'     => 'Fundo',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::BUTTON => 'background-color: {{VALUE}};' ),
			)
		);
		$this->end_controls_tab();

		$this->start_controls_tab( 'dd_button_hover', array( 'label' => 'Passar o mouse' ) );
		$this->add_control(
			'dd_button_color_hover',
			array(
				'label'     => 'Cor do texto',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::BUTTON . ':hover, ' . self::BUTTON . ':focus-visible' => 'color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'dd_button_background_hover',
			array(
				'label'     => 'Fundo',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::BUTTON . ':hover, ' . self::BUTTON . ':focus-visible' => 'background-color: {{VALUE}};' ),
			)
		);
		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->add_group_control(
			Group_Control_Border::get_type(),
			array(
				'name'      => 'dd_button_border',
				'selector'  => self::BUTTON,
				'separator' => 'before',
			)
		);

		$this->add_responsive_control(
			'dd_button_radius',
			array(
				'label'      => 'Arredondamento',
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%', 'em' ),
				'selectors'  => array( self::BUTTON => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->add_responsive_control(
			'dd_button_padding',
			array(
				'label'      => 'Espaçamento interno',
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em' ),
				'selectors'  => array( self::BUTTON => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->add_group_control(
			Group_Control_Box_Shadow::get_type(),
			array(
				'name'     => 'dd_button_shadow',
				'selector' => self::BUTTON,
			)
		);

		$this->add_control(
			'dd_count_heading',
			array(
				'label'     => 'Contador de itens',
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			)
		);
		$this->add_control(
			'dd_count_background',
			array(
				'label'     => 'Fundo',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::ROOT . ' .dd-cartbtn__count' => 'background-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'dd_count_color',
			array(
				'label'     => 'Cor do número',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::ROOT . ' .dd-cartbtn__count' => 'color: {{VALUE}};' ),
			)
		);
		$this->add_responsive_control(
			'dd_icon_size',
			array(
				'label'      => 'Tamanho do ícone',
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array(
					'px' => array(
						'min' => 12,
						'max' => 48,
					),
				),
				'selectors'  => array( self::ROOT . ' .dd-cartbtn__icon svg' => 'width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}};' ),
			)
		);

		$this->end_controls_section();

		$this->registerLookControls();
	}
}
