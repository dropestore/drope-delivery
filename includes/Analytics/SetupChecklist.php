<?php
/**
 * Primeiros passos para a loja começar a vender (aparece no Início até
 * terminar).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Analytics;

use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Store\Hours;

defined( 'ABSPATH' ) || exit;

final class SetupChecklist {

	public function build(): array {
		$modes       = (array) Settings::get( 'operation_modes', array() );
		$hasDelivery = empty( $modes ) || in_array( 'delivery', $modes, true );
		$catalog     = ( new StoreAnalytics() )->catalogHealth();
		$methods     = array_filter( (array) Settings::get( 'payment_methods', array() ) );

		$steps = array();

		$steps[] = array(
			'key'         => 'pages',
			'title'       => 'Crie as páginas da loja',
			'description' => 'Cardápio online e acompanhamento do pedido, prontas em um clique (Elementor ou blocos).',
			'href'        => '/dashboard/paginas',
			'done'        => (int) Settings::get( 'pages.store', 0 ) > 0 && 'publish' === get_post_status( (int) Settings::get( 'pages.store', 0 ) ),
		);

		$steps[] = array(
			'key'         => 'logo',
			'title'       => 'Coloque o logo da sua loja',
			'description' => 'Ele aparece no cardápio online e passa mais confiança.',
			'href'        => '/dashboard/store',
			'done'        => '' !== Settings::string( 'logo_url' ),
		);

		$steps[] = array(
			'key'         => 'hours',
			'title'       => 'Defina seus horários',
			'description' => 'Assim a loja abre e fecha sozinha e o cliente sabe quando pedir.',
			'href'        => '/dashboard/store/hours',
			'done'        => Hours::hasSchedule(),
		);

		$steps[] = array(
			'key'         => 'payments',
			'title'       => 'Escolha as formas de pagamento',
			'description' => 'Pix, cartão, dinheiro… o que você aceita.',
			'href'        => '/dashboard/store#pagamentos',
			'done'        => ! empty( $methods ) && (bool) get_option( 'drope_delivery_payments_reviewed' ),
		);

		if ( $hasDelivery ) {
			$mode  = Settings::string( 'delivery_pricing_mode', 'fixed' );
			$zones = DB::query( 'delivery_zones' )->whereNull( 'deleted_at' )->where( 'is_active', 1 )->count();
			$steps[] = array(
				'key'         => 'delivery',
				'title'       => 'Configure a entrega',
				'description' => 'Defina a taxa de entrega e os bairros que você atende.',
				'href'        => '/dashboard/store#entrega',
				'done'        => $zones > 0 || ( 'fixed' === $mode && (bool) get_option( 'drope_delivery_delivery_reviewed' ) ) || 'distance' === $mode,
			);
		}

		$steps[] = array(
			'key'         => 'products',
			'title'       => 'Monte seu cardápio',
			'description' => 'Cadastre pelo menos 5 produtos com preço.',
			'href'        => '/dashboard/products/create',
			'done'        => $catalog['available'] >= 5,
		);

		$steps[] = array(
			'key'         => 'photos',
			'title'       => 'Coloque fotos nos produtos',
			'description' => 'Fotos deixam o cardápio mais apetitoso e ajudam o cliente a decidir.',
			'href'        => '/dashboard/products',
			'done'        => $catalog['available'] > 0 && $catalog['no_image'] <= max( 0, (int) floor( $catalog['available'] * 0.2 ) ),
		);

		$steps[] = array(
			'key'         => 'crm',
			'title'       => 'Conecte o Drope CRM',
			'description' => 'Receba os pedidos no WhatsApp e guarde os contatos dos clientes.',
			'href'        => '/dashboard/whatsapp',
			'done'        => (bool) Settings::get( 'crm_enabled', false ) && Settings::hasSecret( 'crm_token' ),
		);

		$steps[] = array(
			'key'         => 'first_order',
			'title'       => 'Receba seu primeiro pedido',
			'description' => 'Compartilhe o link da sua loja no Instagram e no WhatsApp.',
			'href'        => Settings::storeUrl(),
			'external'    => true,
			'done'        => DB::query( 'orders' )->whereNull( 'deleted_at' )->exists(),
		);

		/**
		 * Passos do "primeiros passos" (extensões acrescentam os seus).
		 *
		 * @param array $steps
		 */
		$steps = array_values( (array) apply_filters( 'drope_delivery_setup_steps', $steps ) );
		$done  = count( array_filter( $steps, static fn ( $s ) => ! empty( $s['done'] ) ) );

		return array(
			'steps'   => $steps,
			'done'    => $done,
			'total'   => count( $steps ),
			'percent' => count( $steps ) > 0 ? (int) round( $done / count( $steps ) * 100 ) : 100,
		);
	}
}
