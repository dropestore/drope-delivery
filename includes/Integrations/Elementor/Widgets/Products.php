<?php
/**
 * Widget "Produtos": vitrine com filtro de categoria, destaques, quantidade e colunas.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use DropeDelivery\Integrations\View;
use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class Products extends Base {

	/** Colunas no controle do Elementor (o CSS é do widget; a loja aceita até View::COLUMNS_MAX). */
	private const COLUMNS_MAX = 6;

	public function get_name() {
		return 'drope-delivery-products';
	}

	public function get_title() {
		return 'Produtos';
	}

	public function get_icon() {
		return 'eicon-products';
	}

	protected function view(): string {
		return 'products';
	}

	protected function keywords(): array {
		return array( 'produtos', 'destaques', 'vitrine', 'grade', 'lista' );
	}

	protected function atts( array $settings ): array {
		$limit = $settings['dd_limit'] ?? 8;
		if ( is_array( $limit ) ) {
			$limit = $limit['size'] ?? 8;
		}
		return array(
			'category' => (string) ( $settings['dd_category'] ?? '' ),
			'featured' => 'yes' === ( $settings['dd_featured'] ?? '' ),
			'limit'    => (int) $limit,
			'columns'  => self::gridColumns( $settings ),
		);
	}

	/**
	 * Colunas para a loja: escolher colunas em qualquer aparelho liga a grade (a loja
	 * pode estar no modo lista). O número exato de cada aparelho vem do CSS do controle.
	 */
	private static function gridColumns( array $settings ): int {
		$value = (int) ( $settings['dd_columns'] ?? 0 );
		if ( $value <= 0 ) {
			foreach ( $settings as $key => $setting ) {
				if ( is_string( $key ) && str_starts_with( $key, 'dd_columns_' ) && is_scalar( $setting ) && (int) $setting > 0 ) {
					$value = (int) $setting;
					break;
				}
			}
		}
		return $value > 0 ? min( View::COLUMNS_MAX, $value ) : 0;
	}

	protected function register_controls() {
		$this->start_controls_section(
			'dd_content_section',
			array(
				'label' => 'Produtos',
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'dd_category',
			array(
				'label'   => 'Categoria',
				'type'    => Controls_Manager::SELECT,
				'options' => $this->categoryOptions(),
				'default' => '',
			)
		);

		$this->add_control(
			'dd_featured',
			array(
				'label'        => 'Só produtos em destaque',
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => 'Sim',
				'label_off'    => 'Não',
				'return_value' => 'yes',
				'default'      => '',
			)
		);

		$this->add_control(
			'dd_limit',
			array(
				'label'   => 'Quantidade',
				'type'    => Controls_Manager::NUMBER,
				'min'     => 1,
				'max'     => View::PRODUCTS_LIMIT_MAX,
				'step'    => 1,
				'default' => 8,
			)
		);

		// Colunas exatas por aparelho (CSS do próprio controle). A classe dd-cols-* marca
		// o que foi escolhido: sem escolha no celular, 3 ou mais colunas viram 2 (Loader::css).
		$columns = array( '' => 'Igual à loja' );
		for ( $i = 1; $i <= self::COLUMNS_MAX; $i++ ) {
			$columns[ (string) $i ] = 1 === $i ? '1 coluna' : $i . ' colunas';
		}
		$this->add_responsive_control(
			'dd_columns',
			array(
				'label'        => 'Colunas',
				'type'         => Controls_Manager::SELECT,
				'options'      => $columns,
				'default'      => '',
				'prefix_class' => 'dd-cols%s-',
				'selectors'    => array(
					self::ROOT . ' .dd-grid' => 'grid-template-columns: repeat({{VALUE}}, minmax(0, 1fr));',
				),
				'description'  => '"Igual à loja" segue Configurações › Aparência. Mude por aparelho no ícone de tela; no celular, sem escolha, ficam até 2 colunas.',
			)
		);

		$this->registerGapControl( 'dd_gap', self::ROOT . ' .dd-grid, ' . self::ROOT . ' .dd-list', 'Espaço entre os produtos' );

		$this->addHideSwitch( 'dd_hide_media', 'Esconder as fotos', self::ROOT . ' .dd-product__media' );
		$this->addHideSwitch( 'dd_hide_desc', 'Esconder as descrições', self::ROOT . ' .dd-product__desc' );

		$this->addNote( 'dd_products_note', 'Marque produtos como destaque no painel do DROPE Delivery (Cardápio › Produtos). Produtos esgotados ou fora do horário de venda aparecem indisponíveis.' );

		$this->end_controls_section();

		$this->registerBoxStyle( 'dd_card', 'Cartão do produto', self::ROOT . ' .dd-product' );
		$this->registerLookControls();
		$this->registerTextStyle( 'dd_name', 'Nome do produto', self::ROOT . ' .dd-product__name' );
		$this->registerTextStyle( 'dd_desc', 'Descrição', self::ROOT . ' .dd-product__desc' );
		$this->registerTextStyle( 'dd_price', 'Preço', self::ROOT . ' .dd-product__price' );
	}
}
