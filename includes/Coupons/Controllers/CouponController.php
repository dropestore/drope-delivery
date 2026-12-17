<?php
/**
 * Cupons de desconto no painel (porte do Owner\CouponController do SaaS).
 *
 * Lista, criar, editar, ligar/desligar e excluir. Cupons de prêmio das extensões
 * (roleta, raspadinha, cartão fidelidade, indicação) são ajustados em "Fidelização".
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Coupons\Controllers;

use DropeDelivery\Core\Cache;
use DropeDelivery\Coupons\Coupons;
use DropeDelivery\Database\DatabaseException;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class CouponController {

	private const DUPLICATE = 'Já existe um cupom com este código nesta loja.';

	public function index( Request $request ): Response {
		return Response::page(
			'Owner/Coupons/Index',
			array(
				'coupons'              => Coupons::manualList(),
				'reward_coupons_count' => Coupons::rewardCount(),
			)
		);
	}

	public function create( Request $request ): Response {
		return Response::page(
			'Owner/Coupons/Form',
			array(
				'coupon'     => null,
				'categories' => self::categories(),
				'products'   => self::products(),
			)
		);
	}

	public function store( Request $request ): Response {
		$data = $this->validated( $request, null );
		$now  = DB::now();

		$data += array(
			'is_active'        => 1,
			'is_public'        => 0,
			'first_order_only' => 0,
		);
		$data['usage_count'] = 0;
		$data['created_at']  = $now;
		$data['updated_at']  = $now;

		$id = self::write( static fn (): int => DB::query( 'coupons' )->insert( $data ) );

		$this->saved( $id, true );

		return Response::redirect( '/dashboard/coupons' )->with( 'success', 'Cupom criado com sucesso!' );
	}

	public function edit( Request $request, string $coupon ): Response {
		$row = Coupons::findOrFail( (int) $coupon );
		if ( Coupons::isReward( $row ) ) {
			return self::rewardRedirect();
		}

		return Response::page(
			'Owner/Coupons/Form',
			array(
				'coupon'     => Coupons::format( $row, self::categoryName( $row ) ),
				'categories' => self::categories(),
				'products'   => self::products(),
			)
		);
	}

	public function update( Request $request, string $coupon ): Response {
		$row = Coupons::findOrFail( (int) $coupon );
		if ( Coupons::isReward( $row ) ) {
			return self::rewardRedirect();
		}

		$data               = $this->validated( $request, $row );
		$data['updated_at'] = DB::now();
		$id                 = (int) $row['id'];

		self::write( static fn (): int => DB::query( 'coupons' )->where( 'id', $id )->update( $data ) );

		$this->saved( $id, false );

		return Response::redirect( '/dashboard/coupons' )->with( 'success', 'Cupom atualizado com sucesso!' );
	}

	public function destroy( Request $request, string $coupon ): Response {
		$row = Coupons::findOrFail( (int) $coupon );

		Coupons::softDelete( $row );
		Cache::bump( 'coupons' );

		/**
		 * Cupom excluído (soft delete: os pedidos continuam apontando para ele).
		 *
		 * @param int   $couponId
		 * @param array $coupon   formato do painel, antes de excluir
		 */
		do_action( 'drope_delivery_coupon_deleted', (int) $row['id'], Coupons::format( $row ) );

		return Response::redirect( '/dashboard/coupons' )->with( 'success', 'Cupom excluído.' );
	}

	public function toggleActive( Request $request, string $coupon ): Response {
		$row    = Coupons::findOrFail( (int) $coupon );
		$active = empty( $row['is_active'] );

		DB::query( 'coupons' )->where( 'id', (int) $row['id'] )->update(
			array(
				'is_active'  => $active ? 1 : 0,
				'updated_at' => DB::now(),
			)
		);

		$this->saved( (int) $row['id'], false );

		return Response::redirect( '/dashboard/coupons' )->with( 'success', $active ? 'Cupom ativado com sucesso.' : 'Cupom desativado com sucesso.' );
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/**
	 * Valida o formulário (regras do StoreCouponRequest do SaaS) e devolve as
	 * colunas para gravar.
	 *
	 * @param array|null $current cupom sendo editado
	 */
	private function validated( Request $request, ?array $current ): array {
		$errors = array();

		// Código: maiúsculas, só letras sem acento, números, - e _.
		$code = Coupons::normalizeCode( is_scalar( $request->input( 'code' ) ) ? (string) $request->input( 'code' ) : '' );
		if ( '' === $code ) {
			$errors['code'] = 'Preencha o código do cupom.';
		} elseif ( mb_strlen( $code ) > Coupons::CODE_MAX ) {
			$errors['code'] = sprintf( 'Use no máximo %d caracteres.', Coupons::CODE_MAX );
		} elseif ( ! Coupons::isValidCode( $code ) ) {
			$errors['code'] = 'Use só letras sem acento, números, - ou _. Sem espaços.';
		} elseif ( Coupons::codeTaken( $code, null !== $current ? (int) $current['id'] : 0 ) ) {
			$errors['code'] = self::DUPLICATE;
		}

		try {
			$data = $request->validate(
				array(
					'type'                     => 'required|in:delivery,order,total',
					'format'                   => 'required|in:value,percentage',
					'amount'                   => 'required|integer|min:1|max:100000000',
					'description'              => 'nullable|string|max:255',
					'valid_from'               => 'nullable|date_format:Y-m-d',
					'valid_until'              => 'nullable|date_format:Y-m-d',
					'category_id'              => 'nullable|integer|min:1',
					'usage_limit'              => 'nullable|integer|min:1|max:1000000000',
					'usage_limit_per_customer' => 'nullable|integer|min:1|max:1000000',
					'min_order_value'          => 'nullable|integer|min:0|max:100000000',
					'min_order_scope'          => 'nullable|in:products,delivery,total',
					'excluded_product_ids'     => 'nullable|array|max:' . Coupons::EXCLUDED_MAX,
					'excluded_product_ids.*'   => 'integer|min:1',
					'is_public'                => 'boolean',
					'is_active'                => 'boolean',
					'first_order_only'         => 'sometimes|boolean',
				),
				array(
					'type'   => 'Onde o desconto vale',
					'format' => 'Tipo de desconto',
					'amount' => 'O valor do desconto',
				)
			);
		} catch ( ValidationException $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors + self::flatErrors( $e->errors() ) );
		}

		if ( 'percentage' === $data['format'] && (int) $data['amount'] > 100 ) {
			$errors['amount'] = 'O desconto em porcentagem vai de 1% a 100%.';
		}

		$from  = $data['valid_from'] ?? null;
		$until = $data['valid_until'] ?? null;
		if ( null !== $from && null !== $until && $until < $from ) {
			$errors['valid_until'] = 'Use uma data igual ou depois de "Começa a valer em".';
		}

		$categoryId = ! empty( $data['category_id'] ) ? (int) $data['category_id'] : null;
		if ( null !== $categoryId && ! DB::query( 'categories' )->where( 'id', $categoryId )->exists() ) {
			$errors['category_id'] = 'Categoria não encontrada. Ela pode ter sido excluída.';
		}

		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors );
		}

		$excluded = array();
		foreach ( (array) ( $data['excluded_product_ids'] ?? array() ) as $id ) {
			$excluded[ (int) $id ] = (int) $id;
		}

		$row = array(
			'code'                     => $code,
			'type'                     => $data['type'],
			'format'                   => $data['format'],
			'amount'                   => (int) $data['amount'],
			'description'              => isset( $data['description'] ) && '' !== $data['description'] ? $data['description'] : null,
			'valid_from'               => $from,
			'valid_until'              => $until,
			'category_id'              => $categoryId,
			'usage_limit'              => isset( $data['usage_limit'] ) ? (int) $data['usage_limit'] : null,
			'usage_limit_per_customer' => isset( $data['usage_limit_per_customer'] ) ? (int) $data['usage_limit_per_customer'] : null,
			// "Sem pedido mínimo" = 0 (igual ao SaaS).
			'min_order_value'          => isset( $data['min_order_value'] ) ? (int) $data['min_order_value'] : 0,
			'min_order_scope'          => $data['min_order_scope'] ?? 'products',
			'excluded_product_ids'     => empty( $excluded ) ? null : wp_json_encode( array_values( $excluded ) ),
		);

		foreach ( array( 'is_public', 'is_active', 'first_order_only' ) as $flag ) {
			if ( array_key_exists( $flag, $data ) ) {
				$row[ $flag ] = $data[ $flag ] ? 1 : 0;
			}
		}

		return $row;
	}

	/** Erros de lista ("excluded_product_ids.3") viram um erro do campo. */
	private static function flatErrors( array $errors ): array {
		$out = array();
		foreach ( $errors as $field => $message ) {
			$key = (string) preg_replace( '/\.\d+$/', '', (string) $field );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $message;
			}
		}
		return $out;
	}

	/**
	 * Grava, tratando o código repetido que passou na conferência por um triz
	 * (dois cadastros ao mesmo tempo): índice único no banco.
	 */
	private static function write( callable $callback ): int {
		$wpdb     = DB::wpdb();
		$suppress = $wpdb->suppress_errors( true );
		try {
			return (int) $callback();
		} catch ( DatabaseException $e ) {
			if ( str_contains( $e->getMessage(), 'Duplicate entry' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw new ValidationException( array( 'code' => self::DUPLICATE ) );
			}
			throw $e;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	private function saved( int $id, bool $created ): void {
		Cache::bump( 'coupons' );

		$row = Coupons::find( $id );
		if ( null === $row ) {
			return;
		}

		/**
		 * Cupom criado ou alterado no painel (inclui ligar/desligar).
		 *
		 * @param int   $couponId
		 * @param array $coupon   formato do painel
		 * @param bool  $created
		 */
		do_action( 'drope_delivery_coupon_saved', $id, Coupons::format( $row ), $created );
	}

	private static function rewardRedirect(): Response {
		return Response::redirect( '/dashboard/fidelidade' )
			->with( 'error', 'Este cupom é um prêmio gerado automaticamente. Ajuste os prêmios em Fidelização.' );
	}

	/** Categorias por nome (o SaaS ordenava assim no formulário). */
	private static function categories(): array {
		return array_map(
			static fn ( array $row ): array => array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
			),
			DB::query( 'categories' )->select( 'id', 'name' )->orderBy( 'name' )->orderBy( 'id' )->get()
		);
	}

	/** Produtos (id e nome) para "produtos fora da promoção". */
	private static function products(): array {
		return array_map(
			static fn ( array $row ): array => array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
			),
			DB::query( 'products' )->select( 'id', 'name' )->whereNull( 'deleted_at' )->orderBy( 'name' )->orderBy( 'id' )->limit( Coupons::EXCLUDED_MAX )->get()
		);
	}

	private static function categoryName( array $row ): ?string {
		if ( empty( $row['category_id'] ) ) {
			return null;
		}
		$name = DB::query( 'categories' )->where( 'id', (int) $row['category_id'] )->value( 'name' );
		return null !== $name ? (string) $name : null;
	}
}
