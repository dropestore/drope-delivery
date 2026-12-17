<?php
/**
 * Painel › Fidelização › Boas-vindas (porte do módulo "welcome" do SaaS).
 *
 *   GET   /dashboard/fidelidade/boas-vindas   tela (Owner/Engagement/Welcome)
 *   PATCH /dashboard/fidelidade/boas-vindas   {enabled, coupon_id, title, message}
 *
 * O cupom precisa ser da loja (não um prêmio pessoal), ligado, só de primeiro
 * pedido, dentro da validade e sem ter esgotado. Os cupons são da área
 * Clientes e Cupons: esta tela só escolhe um deles.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront\Controllers;

use DropeDelivery\Coupons\Coupons;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Storefront\Urls;
use DropeDelivery\Storefront\Welcome;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class WelcomeController {

	public function index( Request $request ): Response {
		$config   = Welcome::config();
		$selected = null;

		// O cupom salvo pode ter deixado de valer: a tela avisa e pede outro.
		if ( null !== $config['coupon_id'] ) {
			$row      = Coupons::find( (int) $config['coupon_id'] );
			$selected = array(
				'id'      => (int) $config['coupon_id'],
				'code'    => null !== $row ? (string) $row['code'] : '',
				'label'   => null !== $row ? Welcome::couponLabel( $row ) : '',
				'problem' => Welcome::couponProblem( $row ),
			);
		}

		return Response::page(
			'Owner/Engagement/Welcome',
			array(
				'config'            => $config,
				'coupons'           => Welcome::couponOptions(),
				'selected'          => $selected,
				'limits'            => array(
					'title'   => Welcome::TITLE_MAX,
					'message' => Welcome::MESSAGE_MAX,
				),
				'defaults'          => array(
					'title'   => Welcome::DEFAULT_TITLE,
					'message' => Welcome::DEFAULT_MESSAGE,
				),
				'store_url'         => Urls::store(),
				'coupons_href'      => '/dashboard/coupons/create?primeiro_pedido=1',
				'coupons_list_href' => '/dashboard/coupons',
			)
		);
	}

	public function update( Request $request ): Response {
		$data = $request->validate(
			array(
				'enabled'   => 'sometimes|boolean',
				'coupon_id' => 'nullable|integer',
				'title'     => 'required|string|max:' . Welcome::TITLE_MAX,
				'message'   => 'required|string|max:' . Welcome::MESSAGE_MAX,
			)
		);

		$enabled  = ! empty( $data['enabled'] );
		$couponId = isset( $data['coupon_id'] ) ? (int) $data['coupon_id'] : 0;

		if ( $couponId > 0 ) {
			$problem = Welcome::couponProblem( Coupons::find( $couponId ) );
			if ( null !== $problem ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw ValidationException::with( 'coupon_id', $problem );
			}
		} elseif ( $enabled ) {
			throw ValidationException::with( 'coupon_id', 'Escolha o cupom de primeiro pedido.' );
		}

		Welcome::save(
			array(
				'enabled'   => $enabled,
				'coupon_id' => $couponId > 0 ? $couponId : null,
				'title'     => $data['title'],
				'message'   => $data['message'],
			)
		);

		return Response::back()->with( 'success', 'Boas-vindas salvo.' );
	}
}
