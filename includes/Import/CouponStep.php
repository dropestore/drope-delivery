<?php
/**
 * Importador do 2.x › cupons, pela ação do painel (CouponController::store).
 *
 *   discount-total sem categoria   → "total" (pedido + entrega)
 *   discount-total com categoria   → "order" na mesma categoria
 *   discount-delivery              → "delivery"
 *   amount / percent               → value (centavos) / percentage
 *   myd_coupon_validaty (d/m/Y)    → valid_until
 *   myd_coupon_limite              → usos que ainda restam (limite − usos no 2.x)
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Coupons\Controllers\CouponController;
use DropeDelivery\Coupons\Coupons;
use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class CouponStep {

	private const BATCH = 25;

	public static function run( array &$run, float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			$posts = Source::posts( Source::COUPON, (int) $run['cursor'], self::BATCH );
			if ( empty( $posts ) ) {
				return true;
			}
			Source::prime( array_column( $posts, 'ID' ) );

			foreach ( $posts as $post ) {
				self::coupon( $post, (string) $run['id'] );
				$run['cursor'] = (int) $post['ID'];
				Runner::tick( $run );
				wp_cache_delete( (int) $post['ID'], 'post_meta' );
			}

			Runner::save( $run );
			if ( count( $posts ) < self::BATCH ) {
				return true;
			}
		}
		return false;
	}

	private static function coupon( array $post, string $runId ): void {
		$legacy = (string) $post['ID'];
		if ( null !== Map::get( 'coupon', $legacy ) ) {
			return;
		}

		$meta  = Source::meta( (int) $post['ID'] );
		$raw   = Parse::line( $post['post_title'] ?? '', 100 );
		$label = sprintf( 'Cupom “%s”', '' !== $raw ? $raw : '#' . $legacy );
		$notes = array();

		$code = Coupons::normalizeCode( $raw );
		if ( ! Coupons::isValidCode( $code ) ) {
			$clean = substr( (string) preg_replace( '/[^A-Z0-9_-]+/', '', strtoupper( remove_accents( $raw ) ) ), 0, Coupons::CODE_MAX );
			if ( ! Coupons::isValidCode( $clean ) ) {
				Map::skip( 'coupon', $legacy, $label . ': código inválido (use letras sem acento, números, - e _).', $runId );
				return;
			}
			$notes[] = sprintf( 'Código “%s” virou “%s” (o 3.0 aceita só letras sem acento, números, - e _).', $raw, $clean );
			$code    = $clean;
		}

		if ( Coupons::codeTaken( $code ) ) {
			$id = DB::query( 'coupons' )->where( 'code', $code )->whereNull( 'deleted_at' )->value( 'id' );
			Map::put( 'coupon', $legacy, null !== $id ? (int) $id : null, false, 'Já existia um cupom com este código no 3.0: mantido como está.', null, $runId );
			return;
		}

		$oldType      = (string) ( $meta['myd_coupon_type'] ?? 'discount-total' );
		$categoryName = Parse::line( $meta['myd_coupon_categoria'] ?? '', 200 );
		$categoryId   = null;
		if ( 'discount-delivery' !== $oldType && '' !== $categoryName ) {
			$categoryId = MenuStep::findCategory( $categoryName );
			if ( null === $categoryId ) {
				Map::skip( 'coupon', $legacy, sprintf( '%s: a categoria “%s” não está no cardápio do 3.0 (importe o cardápio junto).', $label, $categoryName ), $runId );
				return;
			}
		}

		$format = 'percent' === ( $meta['myd_discount_format'] ?? 'amount' ) ? 'percentage' : 'value';
		$value  = $meta['myd_discount_value'] ?? '';
		if ( 'percentage' === $format ) {
			$percent = (float) str_replace( ',', '.', (string) preg_replace( '/[^\d,.]/', '', is_scalar( $value ) ? (string) $value : '' ) );
			$amount  = (int) round( $percent );
			if ( abs( $percent - $amount ) > 0.001 ) {
				$notes[] = sprintf( 'Desconto de %s%% arredondado para %d%%.', str_replace( '.', ',', (string) $percent ), $amount );
			}
			$amount = min( 100, $amount );
		} else {
			$amount = Parse::typedMoney( $value );
		}
		if ( $amount <= 0 ) {
			Map::skip( 'coupon', $legacy, $label . ': desconto zerado no 2.x.', $runId );
			return;
		}

		$description = Parse::line( $meta['myd_coupon_description'] ?? '', 255 );
		$data        = array(
			'code'        => $code,
			'type'        => 'discount-delivery' === $oldType ? 'delivery' : ( null !== $categoryId ? 'order' : 'total' ),
			'format'      => $format,
			'amount'      => $amount,
			'description' => '' !== $description ? $description : null,
			'valid_until' => Parse::day( $meta['myd_coupon_validaty'] ?? '' ),
			'category_id' => $categoryId,
			'is_public'   => false,
			'is_active'   => 'publish' === $post['post_status'],
		);
		if ( 'publish' !== $post['post_status'] ) {
			$notes[] = 'Era rascunho no 2.x: entrou desligado.';
		}

		$limit = Parse::int( $meta['myd_coupon_limite'] ?? '' );
		if ( $limit > 0 ) {
			$used = Source::couponUses()[ mb_strtoupper( $raw ) ] ?? 0;
			$left = $limit - $used;
			if ( $left <= 0 ) {
				$data['usage_limit'] = $limit;
				$data['is_active']   = false;
				$notes[]             = sprintf( 'Limite de %d usos já atingido no 2.x: entrou desligado.', $limit );
			} else {
				$data['usage_limit'] = $left;
				if ( $used > 0 ) {
					$notes[] = sprintf( 'Limite do 2.x: %d usos, %d já usados. Restam %d.', $limit, $used, $left );
				}
			}
		}

		try {
			DB::transaction(
				static function () use ( $data, $legacy, $runId, $notes ): void {
					$id = Panel::create(
						static fn () => ( new CouponController() )->store( Panel::request( 'POST', '/dashboard/coupons', $data ) ),
						'drope_delivery_coupon_saved'
					);
					Map::put( 'coupon', $legacy, $id, true, implode( ' ', $notes ), null, $runId );
				}
			);
		} catch ( Problem $e ) {
			Map::skip( 'coupon', $legacy, $label . ': ' . $e->getMessage(), $runId );
		}
	}

	public static function undo( array &$run, float $deadline ): bool {
		return Runner::undoKind(
			$run,
			$deadline,
			'coupon',
			static function ( int $id ): void {
				if ( null !== DB::query( 'coupons' )->where( 'id', $id )->whereNull( 'deleted_at' )->value( 'id' ) ) {
					Panel::run( static fn () => ( new CouponController() )->destroy( Panel::request( 'DELETE', '/dashboard/coupons/' . $id ), (string) $id ) );
				}
			},
			'Cupom'
		);
	}
}
