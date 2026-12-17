<?php
/**
 * Painel › Horários (porte do BusinessHoursController do SaaS).
 *
 *   GET   /dashboard/store/hours          tela (Owner/Store/BusinessHours)
 *   PATCH /dashboard/store/hours          salva os horários e o aviso de fechamento
 *   PATCH /dashboard/store/force-status   {force_status: 'open'|'closed'|null}
 *
 * force-status responde "voltar" (a tela atual recarrega): as props
 * compartilhadas trazem store_status no formato de LiveStatus::get(), e o
 * pulso avisa as outras abas.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Store\Controllers;

use DropeDelivery\Core\Settings;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Realtime\Pulse;
use DropeDelivery\Store\Hours;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class BusinessHoursController {

	public function index( Request $request ): Response {
		$status = Hours::status();
		$now    = Date::now();

		return Response::page(
			'Owner/Store/BusinessHours',
			array(
				'business_hours'             => Hours::schedule(),
				'force_status'               => $status['force_status'],
				'is_open_now'                => $status['is_open'],
				'close_order_buffer_minutes' => max( 0, min( 240, Settings::int( 'close_order_buffer_minutes' ) ) ),
				'status'                     => $status,
				// Relógio da loja (fuso do WordPress), não o do computador.
				'clock'                      => array(
					'today'        => Hours::todayKey( $now ),
					'date'         => $now->format( 'Y-m-d' ),
					'minutes'      => (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' ),
					'now'          => $now->format( DATE_ATOM ),
					'offset'       => $now->getOffset(),
					'timezone'     => wp_timezone_string(),
					'settings_url' => current_user_can( 'manage_options' ) ? admin_url( 'options-general.php' ) : null,
				),
			)
		);
	}

	public function update( Request $request ): Response {
		$errors = array();
		$data   = array();

		try {
			$data = $request->validate( array( 'close_order_buffer_minutes' => 'sometimes|nullable|integer|between:0,240' ) );
		} catch ( ValidationException $e ) {
			$errors = $e->errors();
		}

		// Sem business_hours no envio, os horários ficam como estão (só o aviso muda).
		$input = $request->input( 'business_hours' );
		$hours = null;
		if ( null !== $input ) {
			try {
				$hours = Hours::validate( $input );
			} catch ( ValidationException $e ) {
				$errors += $e->errors();
			}
		}

		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors, 'Alguns horários não foram aceitos. Confira os campos marcados.' );
		}

		$values = array();
		if ( null !== $hours ) {
			$values['business_hours'] = $hours;
		}
		if ( array_key_exists( 'close_order_buffer_minutes', $data ) ) {
			$values['close_order_buffer_minutes'] = (int) ( $data['close_order_buffer_minutes'] ?? 0 );
		}
		if ( empty( $values ) ) {
			throw ValidationException::with( 'business_hours', 'Envie os horários para salvar.' );
		}

		Settings::update( $values );
		Pulse::touch();

		return Response::back()->with( 'success', 'Horários salvos com sucesso!' );
	}

	public function forceStatus( Request $request ): Response {
		$data  = $request->validate( array( 'force_status' => 'sometimes|nullable|in:open,closed,auto' ) );
		$force = $data['force_status'] ?? null;
		$force = in_array( $force, array( 'open', 'closed' ), true ) ? $force : null;

		Settings::update( array( 'force_status' => $force ) );
		Pulse::touch();

		/**
		 * A loja foi aberta ou fechada na mão (null = voltou aos horários).
		 *
		 * @param string|null $force 'open', 'closed' ou null
		 * @param int         $userId
		 */
		do_action( 'drope_delivery_store_force_status', $force, $request->userId() );

		if ( 'open' === $force ) {
			$message = 'Loja forçada como ABERTA.';
		} elseif ( 'closed' === $force ) {
			$message = 'Loja forçada como FECHADA.';
		} else {
			$message = 'Loja voltou ao horário normal.';
		}

		return Response::back()->with( 'success', $message );
	}
}
