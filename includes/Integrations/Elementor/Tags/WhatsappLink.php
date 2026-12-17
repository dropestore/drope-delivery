<?php
/**
 * Tag "Link do WhatsApp": conversa com a loja, com mensagem pronta opcional.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Elementor\Tags;

use DropeDelivery\Integrations\StoreInfo;
use Elementor\Controls_Manager;

defined( 'ABSPATH' ) || exit;

class WhatsappLink extends UrlTag {

	public function get_name() {
		return 'drope-delivery-whatsapp-link';
	}

	public function get_title() {
		return 'Link do WhatsApp da loja';
	}

	protected function register_controls() {
		$this->add_control(
			'dd_message',
			array(
				'label'       => 'Mensagem pronta',
				'description' => 'Opcional. O número vem do painel do DROPE Delivery (Configurações › Loja).',
				'type'        => Controls_Manager::TEXTAREA,
				'placeholder' => 'Olá! Vim pelo site e quero fazer um pedido.',
				'default'     => '',
			)
		);
	}

	protected function url(): string {
		$message = $this->get_settings( 'dd_message' );
		$message = is_scalar( $message ) ? trim( sanitize_textarea_field( (string) $message ) ) : '';
		return StoreInfo::whatsappUrl( $message );
	}
}
