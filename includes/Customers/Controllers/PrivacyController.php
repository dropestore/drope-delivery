<?php
/**
 * Apagar os dados pessoais de um cliente pela ficha (LGPD), para quem pede
 * pelo telefone (a ferramenta do WordPress procura pelo e-mail):
 *
 *   GET    /dashboard/customers/{customer}/personal-data   o que sai e o que fica (a confirmação)
 *   DELETE /dashboard/customers/{customer}/personal-data   apaga; done=false: chame de novo para continuar
 *
 * Só o dono e o gerente (drope_manage). A lógica é de Customers\Erasure, a
 * mesma da ferramenta do WordPress.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers\Controllers;

use DropeDelivery\Customers\Erasure;
use DropeDelivery\Customers\Privacy;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;

defined( 'ABSPATH' ) || exit;

final class PrivacyController {

	public function show( Request $request ): Response {
		$preview = Erasure::preview( self::subject( $request ) );
		return Response::json( $preview + array( 'open_message' => ! empty( $preview['open_orders'] ) ? Erasure::openMessage( $preview['open_orders'] ) : null ) );
	}

	public function destroy( Request $request ): Response {
		$result = Erasure::run( self::subject( $request ), get_current_user_id() );
		if ( ! empty( $result['blocked'] ) ) {
			return Response::error( 422, Erasure::openMessage( $result['blocked'] ) );
		}
		if ( '' !== $result['error'] ) {
			return Response::error( 500, $result['error'] );
		}
		return Response::json( array_intersect_key( $result, array_flip( array( 'done', 'orders', 'balance', 'messages' ) ) ) );
	}

	/** @throws HttpException */
	private static function subject( Request $request ): array {
		$subject = Privacy::subjectForCustomer( (int) $request->param( 'customer' ) );
		if ( null === $subject ) {
			throw HttpException::notFound( 'Cliente não encontrado.' );
		}
		return $subject;
	}
}
