<?php
/**
 * Base dos widgets do DROPE Delivery no Elementor.
 *
 * Quem desenha é a loja (Renderer), pelo mesmo caminho do shortcode e do
 * bloco. Os controles de estilo mexem nas variáveis CSS da loja
 * (--dd-accent, --dd-accent-contrast, --dd-radius, --dd-font) e nas classes
 * estáveis dela (.dd-sf, .dd-product__name, .dd-product__price, .dd-btn,
 * .dd-pill...), combinadas com a área Loja online.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Widgets;

use DropeDelivery\Integrations\Assets;
use DropeDelivery\Integrations\Elementor\Loader;
use DropeDelivery\Integrations\Embeds;
use DropeDelivery\Integrations\View;
use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;
use Elementor\Widget_Base;

defined( 'ABSPATH' ) || exit;

abstract class Base extends Widget_Base {

	/**
	 * Raiz da loja dentro do widget. O CSS da loja sai com o prefixo
	 * :is(.dd-sf,#dd_#dd_) (peso de 2 ids); repetir esse peso aqui, mais o
	 * wrapper do Elementor, faz os controles de estilo vencerem sem !important.
	 * (#dd_#dd_ nunca existe na página: só dá peso.)
	 */
	protected const ROOT = '{{WRAPPER}} :is(.dd-sf,#dd_#dd_)';

	/** View do Renderer (app, products, ...). */
	abstract protected function view(): string;

	/** Palavras para a busca do painel do Elementor. */
	protected function keywords(): array {
		return array();
	}

	/** Controles → atributos da view. */
	protected function atts( array $settings ): array {
		unset( $settings );
		return array();
	}

	public function get_categories() {
		return array( Loader::CATEGORY );
	}

	public function get_keywords() {
		return array_merge( array( 'drope', 'delivery', 'loja', 'cardapio', 'cardápio' ), $this->keywords() );
	}

	public function get_style_depends() {
		return array_merge( Assets::styleHandles(), array( Assets::EMBEDS ) );
	}

	public function get_custom_help_url() {
		return admin_url( 'admin.php?page=drope-delivery#/dashboard/paginas' );
	}

	/** Marcação enxuta (sem a div interna), no Elementor que suporta. */
	public function has_widget_inner_wrapper(): bool {
		return false;
	}

	/** Status da loja e cardápio mudam a toda hora: nunca guardar o HTML em cache. */
	protected function is_dynamic_content(): bool {
		return true;
	}

	protected function render() {
		$settings = $this->get_settings_for_display();
		$settings = is_array( $settings ) ? $settings : array();
		$context  = Loader::isEditor() ? 'elementor-editor' : 'elementor';
		$html     = View::render( $this->view(), $this->atts( $settings ), $context );

		// Cor própria do widget: os tons que a loja tira dela (preços, texto sobre a cor...)
		// vão num envoltório, já que o CSS do Elementor só repassa a cor escolhida.
		$vars = $this->accentStyle( $settings );
		if ( '' !== $vars && '' !== $html ) {
			$html = '<div class="dd-embed-accent" style="' . esc_attr( $vars ) . '">' . $html . '</div>';
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML montado e escapado pela loja (Renderer).
		echo $html;
	}

	/** Variáveis derivadas da "Cor de destaque" do widget ('' se ele usa a cor da loja). */
	private function accentStyle( array $settings ): string {
		$accent = $this->colorSetting( $settings, 'dd_accent' );
		if ( '' === $accent ) {
			return '';
		}
		$manual = '' !== $this->colorSetting( $settings, 'dd_accent_contrast' ) || ! empty( $settings['__globals__']['dd_accent_contrast'] );
		$css    = '';
		foreach ( Assets::accentVars( $accent, ! $manual ) as $name => $value ) {
			$css .= $name . ':' . $value . ';';
		}
		return $css;
	}

	/** Cor de um controle, também quando é uma cor global do Elementor. */
	private function colorSetting( array $settings, string $key ): string {
		$value = isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) ? $settings[ $key ] : '';
		if ( '' === $value && ! empty( $settings['__globals__'][ $key ] ) && is_string( $settings['__globals__'][ $key ] ) ) {
			$value = Loader::globalColor( $settings['__globals__'][ $key ] );
		}
		return Assets::hex( $value );
	}

	/**
	 * Conteúdo "comum" da página (o Elementor grava em post_content): o
	 * shortcode equivalente. Se o Elementor for desativado, a loja continua lá.
	 */
	public function render_plain_content() {
		$settings = $this->get_settings();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode com valores já limpos (Embeds::shortcode).
		echo Embeds::shortcode( $this->view(), $this->atts( is_array( $settings ) ? $settings : array() ) );
	}

	// ── Controles comuns ───────────────────────────────────────────────────

	/** Opções de categoria: '' = todas, id => nome. */
	protected function categoryOptions(): array {
		$options = array( '' => 'Todas as categorias' );
		foreach ( View::categoryOptions() as $category ) {
			$options[ (string) $category['id'] ] = $category['name'];
		}
		return $options;
	}

	/** Seção "Visual da loja": cor de destaque, texto sobre ela, cantos e fonte. */
	protected function registerLookControls(): void {
		$this->start_controls_section(
			'dd_look_section',
			array(
				'label' => 'Visual da loja',
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_control(
			'dd_look_note',
			array(
				'type'            => Controls_Manager::RAW_HTML,
				'raw'             => 'Por padrão vale a cor da loja (DROPE Delivery › Configurações › Aparência). Mude aqui só para este widget.',
				'content_classes' => 'elementor-descriptor',
			)
		);

		$this->add_control(
			'dd_accent',
			array(
				'label'     => 'Cor de destaque',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--dd-accent: {{VALUE}};' ),
			)
		);

		$this->add_control(
			'dd_accent_contrast',
			array(
				'label'       => 'Texto sobre a cor de destaque',
				'description' => 'Vazio: automático (branco, ou quase preto em cores claras).',
				'type'        => Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}}' => '--dd-accent-contrast: {{VALUE}};' ),
			)
		);

		$this->add_control(
			'dd_radius',
			array(
				'label'      => 'Arredondamento dos cantos',
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array(
					'px' => array(
						'min' => 0,
						'max' => 40,
					),
				),
				'selectors'  => array( '{{WRAPPER}}' => '--dd-radius: {{SIZE}}{{UNIT}};' ),
			)
		);

		$this->add_control(
			'dd_inherit_font',
			array(
				'label'        => 'Usar a fonte do site',
				'description'  => 'Desligado, a loja usa a fonte dela (a mesma do app).',
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => 'Sim',
				'label_off'    => 'Não',
				'return_value' => 'yes',
				// Direto na raiz: "--dd-font: inherit" herdaria só a variável do :root, não a fonte do site.
				'selectors'    => array( self::ROOT => 'font-family: inherit;' ),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Seção de texto (cor + tipografia) para uma classe estável da loja.
	 */
	protected function registerTextStyle( string $id, string $label, string $selector ): void {
		$this->start_controls_section(
			$id . '_section',
			array(
				'label' => $label,
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_control(
			$id . '_color',
			array(
				'label'     => 'Cor do texto',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( $selector => 'color: {{VALUE}};' ),
			)
		);

		$this->add_group_control(
			Group_Control_Typography::get_type(),
			array(
				'name'     => $id . '_typography',
				'selector' => $selector,
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Alinhamento do conteúdo: texto da raiz e, se informado, os itens de um
	 * elemento flex (justify-content aceita left/center/right).
	 */
	protected function registerAlignControl( string $id = 'dd_align', string $flexSelector = '' ): void {
		$selectors = array( '{{WRAPPER}}, ' . self::ROOT => 'text-align: {{VALUE}};' );
		if ( '' !== $flexSelector ) {
			$selectors[ $flexSelector ] = 'justify-content: {{VALUE}};';
		}

		$this->add_responsive_control(
			$id,
			array(
				'label'     => 'Alinhamento',
				'type'      => Controls_Manager::CHOOSE,
				'options'   => array(
					'left'   => array(
						'title' => 'Esquerda',
						'icon'  => 'eicon-text-align-left',
					),
					'center' => array(
						'title' => 'Centro',
						'icon'  => 'eicon-text-align-center',
					),
					'right'  => array(
						'title' => 'Direita',
						'icon'  => 'eicon-text-align-right',
					),
				),
				'selectors' => $selectors,
			)
		);
	}

	/**
	 * Seção de caixa (cartão, faixa, botão): fundo e cor do texto (normal e
	 * ao passar o mouse), borda, cantos, espaçamento interno e sombra.
	 */
	protected function registerBoxStyle( string $id, string $label, string $selector, bool $hover = true ): void {
		$this->start_controls_section(
			$id . '_section',
			array(
				'label' => $label,
				'tab'   => Controls_Manager::TAB_STYLE,
			)
		);

		$hoverSelector = $selector . ':hover, ' . $selector . ':focus-visible';

		if ( $hover ) {
			$this->start_controls_tabs( $id . '_tabs' );
			$this->start_controls_tab( $id . '_tab_normal', array( 'label' => 'Normal' ) );
		}

		$this->add_control(
			$id . '_background',
			array(
				'label'     => 'Fundo',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( $selector => 'background-color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			$id . '_color',
			array(
				'label'     => 'Cor do texto',
				'type'      => Controls_Manager::COLOR,
				'selectors' => array( $selector => 'color: {{VALUE}};' ),
			)
		);

		if ( $hover ) {
			$this->end_controls_tab();
			$this->start_controls_tab( $id . '_tab_hover', array( 'label' => 'Passar o mouse' ) );
			$this->add_control(
				$id . '_background_hover',
				array(
					'label'     => 'Fundo',
					'type'      => Controls_Manager::COLOR,
					'selectors' => array( $hoverSelector => 'background-color: {{VALUE}};' ),
				)
			);
			$this->add_control(
				$id . '_color_hover',
				array(
					'label'     => 'Cor do texto',
					'type'      => Controls_Manager::COLOR,
					'selectors' => array( $hoverSelector => 'color: {{VALUE}};' ),
				)
			);
			$this->add_control(
				$id . '_border_color_hover',
				array(
					'label'     => 'Cor da borda',
					'type'      => Controls_Manager::COLOR,
					'selectors' => array( $hoverSelector => 'border-color: {{VALUE}};' ),
				)
			);
			$this->end_controls_tab();
			$this->end_controls_tabs();
		}

		$this->add_group_control(
			Group_Control_Border::get_type(),
			array(
				'name'      => $id . '_border',
				'selector'  => $selector,
				'separator' => 'before',
			)
		);

		$this->add_responsive_control(
			$id . '_radius',
			array(
				'label'      => 'Arredondamento',
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%', 'em' ),
				'selectors'  => array( $selector => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->add_responsive_control(
			$id . '_padding',
			array(
				'label'      => 'Espaçamento interno',
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em', '%' ),
				'selectors'  => array( $selector => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);

		$this->add_group_control(
			Group_Control_Box_Shadow::get_type(),
			array(
				'name'     => $id . '_shadow',
				'selector' => $selector,
			)
		);

		$this->end_controls_section();
	}

	/** Espaço entre os itens de uma lista/grade (gap). */
	protected function registerGapControl( string $id, string $selector, string $label = 'Espaço entre os itens' ): void {
		$this->add_responsive_control(
			$id,
			array(
				'label'      => $label,
				'type'       => Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em' ),
				'range'      => array(
					'px' => array(
						'min' => 0,
						'max' => 60,
					),
				),
				'selectors'  => array( $selector => 'gap: {{SIZE}}{{UNIT}};' ),
			)
		);
	}

	/**
	 * Chave "Esconder ...": ligada, some com o elemento (só CSS, a loja continua igual).
	 */
	protected function addHideSwitch( string $id, string $label, string $selector ): void {
		$this->add_control(
			$id,
			array(
				'label'        => $label,
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => 'Sim',
				'label_off'    => 'Não',
				'return_value' => 'none',
				'default'      => '',
				'selectors'    => array( $selector => 'display: {{VALUE}} !important;' ),
			)
		);
	}

	/** Aviso no painel quando a parte da loja depende de dados ainda não cadastrados. */
	protected function addNote( string $id, string $text ): void {
		$this->add_control(
			$id,
			array(
				'type'            => Controls_Manager::RAW_HTML,
				'raw'             => esc_html( $text ),
				'content_classes' => 'elementor-descriptor',
			)
		);
	}
}
