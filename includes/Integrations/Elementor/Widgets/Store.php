<?php
/**
 * Widget "Loja completa": o cardápio com busca, categorias, sacola e pedido.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class Store extends Base {

	public function get_name() {
		return 'drope-delivery-store';
	}

	public function get_title() {
		return 'Loja completa';
	}

	public function get_icon() {
		return 'eicon-cart-medium';
	}

	protected function view(): string {
		return 'app';
	}

	protected function keywords(): array {
		return array( 'menu', 'pedido', 'sacola', 'carrinho', 'loja' );
	}

	protected function atts( array $settings ): array {
		return array(
			'category'   => (string) ( $settings['dd_category'] ?? '' ),
			'search'     => 'yes' === ( $settings['dd_search'] ?? 'yes' ),
			'categories' => 'yes' === ( $settings['dd_categories'] ?? 'yes' ),
		);
	}

	protected function register_controls() {
		$this->start_controls_section(
			'dd_content_section',
			array(
				'label' => 'Cardápio',
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'dd_category',
			array(
				'label'   => 'Mostrar só uma categoria',
				'type'    => Controls_Manager::SELECT,
				'options' => $this->categoryOptions(),
				'default' => '',
			)
		);

		$this->add_control(
			'dd_search',
			array(
				'label'        => 'Mostrar a busca',
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => 'Sim',
				'label_off'    => 'Não',
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$this->add_control(
			'dd_categories',
			array(
				'label'        => 'Mostrar a barra de categorias',
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => 'Sim',
				'label_off'    => 'Não',
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$this->addNote( 'dd_store_note', 'Produtos, preços, fotos e horários vêm do painel do DROPE Delivery. O que você mudar lá aparece aqui na hora.' );

		$this->end_controls_section();

		$this->registerLookControls();
		$this->registerTextStyle( 'dd_name', 'Nome do produto', self::ROOT . ' .dd-product__name' );
		$this->registerTextStyle( 'dd_desc', 'Descrição do produto', self::ROOT . ' .dd-product__desc' );
		$this->registerTextStyle( 'dd_price', 'Preço', self::ROOT . ' .dd-product__price' );
	}
}
