<?php
/**
 * Início do painel.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin\Controllers;

use DropeDelivery\Analytics\Dashboard;
use DropeDelivery\Core\Modules;
use DropeDelivery\Http\Panel\Lazy;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;

defined( 'ABSPATH' ) || exit;

final class DashboardController {

	public function index( Request $request ): Response {
		$dashboard = new Dashboard();

		return Response::page(
			'Dashboard',
			array(
				'today'     => static fn () => $dashboard->today(),
				'live'      => static fn () => $dashboard->live(),
				'checklist' => static fn () => $dashboard->checklist(),
				// Avisos do topo (cartão pausado, tarefas paradas): só para quem gerencia; vão no "poll" de 1 min.
				'alerts'    => static fn () => $dashboard->alerts(),
				'features'  => Modules::map(),
				'history'   => Lazy::defer( static fn () => $dashboard->history() ),
				'insights'  => Lazy::defer( static fn () => $dashboard->insights() ),
			)
		);
	}
}
