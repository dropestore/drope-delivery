<?php
/**
 * Widget antigo "DROPE Delivery Page" (drope-delivery-page, do 2.2.1).
 *
 * Fica fora da lista do painel, mas as páginas que já o usam continuam
 * funcionando depois da atualização: desenha a loja completa nova e mantém
 * os nomes dos controles antigos (prefixo myd_delivery_page), então o que o
 * lojista escolheu (busca, filtro, categoria, cores e fontes dos produtos)
 * continua valendo nas classes novas da loja.
 *
 * Os controles antigos não têm valor padrão aqui de propósito: só vale o que
 * foi mudado e salvo na página, e o resto fica com o visual novo da loja.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;

defined( 'ABSPATH' ) || exit;

class LegacyDeliveryPage extends Base {

	private const PREFIX = 'myd_delivery_page';

	public function get_name() {
		return 'drope-delivery-page';
	}

	public function get_title() {
		return 'Loja completa (versão antiga)';
	}

	public function get_icon() {
		return 'eicon-cart-medium';
	}

	/** Só para páginas antigas: quem cria página nova usa o "Loja completa". */
	public function show_in_panel() {
		return false;
	}

	protected function view(): string {
		return 'app';
	}

	protected function atts( array $settings ): array {
		$type = (string) ( $settings[ self::PREFIX . '_filter_search_type' ] ?? 'complete' );

		$category = (string) ( $settings[ self::PREFIX . '_filter_search_product_category' ] ?? 'all' );

		return array(
			// O 2.2.1 guardava o NOME da categoria; a ponte acha a categoria pelo nome.
			'category'   => 'all' === $category ? '' : $category,
			'search'     => ! in_array( $type, array( 'hide_search', 'hide' ), true ),
			'categories' => ! in_array( $type, array( 'hide_filter', 'hide' ), true ),
		);
	}

	protected function register_controls() {
		$this->start_controls_section(
			self::PREFIX . '_filter_search_content_section',
			array(
				'label' => 'Cardápio',
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->addNote( 'dd_legacy_note', 'Este é o widget da versão antiga do DROPE Delivery. Ele continua funcionando, mas o widget "Loja completa" tem mais opções de estilo: troque quando puder.' );

		$this->add_control(
			self::PREFIX . '_filter_search_type',
			array(
				'label'   => 'Busca e categorias',
				'type'    => Controls_Manager::SELECT,
				'options' => array(
					'complete'    => 'Mostrar busca e categorias',
					'hide_filter' => 'Esconder as categorias',
					'hide_search' => 'Esconder a busca',
					'hide'        => 'Esconder as duas',
				),
				'default' => 'complete',
			)
		);

		$this->add_control(
			self::PREFIX . '_filter_search_product_category',
			array(
				'label'   => 'Mostrar só uma categoria',
				'type'    => Controls_Manager::SELECT,
				'options' => $this->legacyCategoryOptions(),
				'default' => 'all',
			)
		);

		$this->end_controls_section();

		// Cartão do produto.
		$this->start_controls_section(
			self::PREFIX . '_product_card_style_section',
			array(
				'label' => 'Cartão do produto',
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_control(
			self::PREFIX . '_product_card__background',
			array(
				'label'     => 'Fundo',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::ROOT . ' .dd-product' => 'background-color: {{VALUE}};' ),
			)
		);

		$this->add_responsive_control(
			self::PREFIX . '_product_card_padding',
			array(
				'label'      => 'Espaçamento interno',
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%', 'em' ),
				'selectors'  => array( self::ROOT . ' .dd-product' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->add_group_control(
			Group_Control_Box_Shadow::get_type(),
			array(
				'name'     => self::PREFIX . '_product_card_box_shadow',
				'selector' => self::ROOT . ' .dd-product',
			)
		);

		$this->add_group_control(
			Group_Control_Border::get_type(),
			array(
				'name'     => self::PREFIX . '_product_card_border',
				'selector' => self::ROOT . ' .dd-product',
			)
		);

		$this->end_controls_section();

		$this->legacyTextStyle( '_product_title', 'Nome do produto', ' .dd-product__name' );
		$this->legacyTextStyle( '_product_description', 'Descrição do produto', ' .dd-product__desc' );
		$this->legacyTextStyle( '_product_price', 'Preço', ' .dd-product__price' );

		$this->registerLookControls();
	}

	/** Cor + fonte com os nomes antigos (…_color e …_font). */
	private function legacyTextStyle( string $key, string $label, string $selector ): void {
		$this->start_controls_section(
			self::PREFIX . $key . '_style_section',
			array(
				'label' => $label,
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_control(
			self::PREFIX . $key . '_color',
			array(
				'label'     => 'Cor do texto',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( self::ROOT . $selector => 'color: {{VALUE}};' ),
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => self::PREFIX . $key . '_font',
				'selector' => self::ROOT . $selector,
			)
		);

		$this->end_controls_section();
	}

	/** O 2.2.1 guardava a categoria pelo nome: as opções seguem assim. */
	private function legacyCategoryOptions(): array {
		$options = array( 'all' => 'Todas as categorias' );
		foreach ( \DropeDelivery\Integrations\View::categoryOptions() as $category ) {
			$options[ $category['name'] ] = $category['name'];
		}
		return $options;
	}
}
