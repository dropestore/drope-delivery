<?php
/**
 * Widget "Categorias": atalhos para as categorias do cardápio (cada uma leva
 * à sua seção na página da loja).
 *
 * Marcação da loja: ul.dd-cats > li.dd-cats__item > a.dd-cats__link.dd-card
 * (.dd-cats__media, .dd-cats__name, .dd-cats__count).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class Categories extends Base {

	private const LIST = self::ROOT . ' .dd-cats';
	private const CARD = self::ROOT . ' .dd-cats__link';

	public function get_name() {
		return 'drope-delivery-categories';
	}

	public function get_title() {
		return 'Categorias';
	}

	public function get_icon() {
		return 'eicon-product-categories';
	}

	protected function view(): string {
		return 'categories';
	}

	protected function keywords(): array {
		return array( 'categorias', 'secoes', 'seções', 'menu' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'dd_content_section',
			array(
				'label' => 'Categorias',
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_responsive_control(
			'dd_columns',
			array(
				'label'     => 'Colunas',
				'type'      => Controls_Manager::SELECT,
				'options'   => array(
					''  => 'Padrão da loja',
					'1' => '1 coluna',
					'2' => '2 colunas',
					'3' => '3 colunas',
					'4' => '4 colunas',
					'5' => '5 colunas',
					'6' => '6 colunas',
				),
				'default'   => '',
				'selectors' => array( self::LIST => 'display: grid; grid-template-columns: repeat({{VALUE}}, minmax(0, 1fr));' ),
			)
		);

		$this->registerGapControl( 'dd_gap', self::LIST, 'Espaço entre as categorias' );

		$this->addHideSwitch( 'dd_hide_media', 'Esconder as fotos', self::ROOT . ' .dd-cats__media' );
		$this->addHideSwitch( 'dd_hide_count', 'Esconder a quantidade de produtos', self::ROOT . ' .dd-cats__count' );

		$this->addNote( 'dd_categories_note', 'Mostra as categorias ativas, na ordem do cardápio. Para mudar nomes, fotos e ordem, use o painel do DROPE Delivery (Cardápio › Categorias).' );

		$this->end_controls_section();

		$this->registerBoxStyle( 'dd_card', 'Cartão da categoria', self::CARD );
		$this->registerTextStyle( 'dd_name', 'Nome da categoria', self::ROOT . ' .dd-cats__name' );
		$this->registerTextStyle( 'dd_count', 'Quantidade de produtos', self::ROOT . ' .dd-cats__count' );
		$this->registerLookControls();
	}
}
