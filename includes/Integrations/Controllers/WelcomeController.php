<?php
/**
 * Painel › Boas-vindas: os primeiros passos depois de instalar.
 *
 * Os passos (e se cada um já foi feito) vêm do Analytics\SetupChecklist, o
 * mesmo do Início. A tela é aberta pelo redirecionamento da ativação (núcleo);
 * vista uma vez, marca drope_delivery_setup_done e não abre sozinha de novo.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations\Controllers;

use DropeDelivery\Core\Settings;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Integrations\Elementor\Loader as Elementor;
use DropeDelivery\Integrations\Pages;
use DropeDelivery\Integrations\StoreInfo;

defined( 'ABSPATH' ) || exit;

final class WelcomeController {

	public function index( Request $request ): Response {
		if ( ! get_option( 'drope_delivery_setup_done' ) ) {
			update_option( 'drope_delivery_setup_done', gmdate( 'c' ), false );
		}

		$checklist = self::checklist();

		$pages = array();
		foreach ( Pages::KEYS as $key ) {
			$state         = Pages::state( $key );
			$pages[ $key ] = array(
				'state' => $state['state'],
				'url'   => $state['url'],
				'name'  => $state['name'],
			);
		}

		return Response::page(
			'Core/Welcome',
			array(
				'store_name'          => StoreInfo::name(),
				'store_url'           => StoreInfo::storeUrl(),
				'steps'               => $checklist['steps'],
				'progress'            => array(
					'done'    => $checklist['done'],
					'total'   => $checklist['total'],
					'percent' => $checklist['percent'],
				),
				'pages'               => $pages,
				'can_pages'           => current_user_can( 'manage_options' ),
				'recommended_builder' => PagesController::recommendedBuilder(),
				'elementor_active'    => Elementor::active(),
			)
		);
	}

	/**
	 * Passos do SetupChecklist (o painel decide o ícone pela chave). Sem ele,
	 * uma lista mínima, para a tela nunca quebrar.
	 *
	 * @return array{steps: list<array{key:string, title:string, description:string, href:string, done:bool, external?:bool}>, done:int, total:int, percent:int}
	 */
	private static function checklist(): array {
		$class = '\\DropeDelivery\\Analytics\\SetupChecklist';
		if ( class_exists( $class ) ) {
			try {
				$data  = ( new $class() )->build();
				$steps = array();
				foreach ( (array) ( $data['steps'] ?? array() ) as $step ) {
					if ( ! is_array( $step ) || empty( $step['key'] ) || empty( $step['title'] ) ) {
						continue;
					}
					$steps[] = array(
						'key'         => (string) $step['key'],
						'title'       => (string) $step['title'],
						'description' => (string) ( $step['description'] ?? '' ),
						'href'        => (string) ( $step['href'] ?? '' ),
						'done'        => ! empty( $step['done'] ),
						'external'    => ! empty( $step['external'] ),
					);
				}
				if ( $steps ) {
					return self::summary( $steps );
				}
			} catch ( \Throwable $e ) {
				// Segue com a lista mínima.
				unset( $e );
			}
		}

		$store = Pages::state( 'store' );
		return self::summary(
			array(
				array(
					'key'         => 'pages',
					'title'       => 'Crie as páginas da loja',
					'description' => 'Cardápio online e acompanhamento do pedido, prontas em um clique (Elementor ou blocos).',
					'href'        => '/dashboard/paginas',
					'done'        => 'published' === $store['state'],
					'external'    => false,
				),
				array(
					'key'         => 'logo',
					'title'       => 'Coloque o logo da sua loja',
					'description' => 'Ele aparece no cardápio online e passa mais confiança.',
					'href'        => '/dashboard/store',
					'done'        => '' !== Settings::string( 'logo_url' ),
					'external'    => false,
				),
				array(
					'key'         => 'products',
					'title'       => 'Monte seu cardápio',
					'description' => 'Cadastre seus produtos com preço e foto.',
					'href'        => '/dashboard/products/create',
					'done'        => false,
					'external'    => false,
				),
			)
		);
	}

	private static function summary( array $steps ): array {
		$done  = count( array_filter( $steps, static fn ( array $s ): bool => $s['done'] ) );
		$total = count( $steps );
		return array(
			'steps'   => $steps,
			'done'    => $done,
			'total'   => $total,
			'percent' => $total > 0 ? (int) round( $done / $total * 100 ) : 100,
		);
	}
}
