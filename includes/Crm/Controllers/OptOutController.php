<?php
/**
 * Ficha do cliente: "Não quer receber promoções" (Crm\OptOut).
 *
 * PATCH /dashboard/customers/{customer}/marketing  {opted_out: bool}
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm\Controllers;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Crm\OptOut;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Http\Panel\Router;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class OptOutController {

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::MANAGE,
				'module' => 'customers',
			),
			static function ( Router $r ): void {
				$r->patch( '/customers/{customer}/marketing', array( self::class, 'update' ) )->whereNumber( 'customer' );
			}
		);
	}

	public function update( Request $request, string $customer ): Response {
		$data = $request->validate( array( 'opted_out' => 'required|boolean' ) );

		$row = DB::query( 'customers' )->select( 'id', 'phone' )->where( 'id', (int) $customer )->first();
		if ( null === $row ) {
			throw HttpException::notFound( 'Cliente não encontrado.' );
		}

		$phone = (string) $row['phone'];
		if ( strlen( (string) preg_replace( '/\D/', '', $phone ) ) < 8 ) {
			throw new ValidationException( array( 'opted_out' => 'Este cliente não tem um telefone válido.' ) );
		}

		$userId = get_current_user_id() ?: null;
		if ( ! empty( $data['opted_out'] ) ) {
			OptOut::optOut( $phone, OptOut::SOURCE_PANEL, $userId );
			return Response::back()->with( 'success', 'Pronto: este cliente não recebe mais promoções. Os avisos dos pedidos continuam.' );
		}

		OptOut::optIn( $phone, OptOut::SOURCE_PANEL, $userId );
		return Response::back()->with( 'success', 'Pronto: este cliente volta a receber promoções.' );
	}
}
