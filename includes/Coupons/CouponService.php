<?php
/**
 * Regras dos cupons (porte do App\Services\Coupon\CouponService do SaaS,
 * com as mesmas mensagens). Contrato em docs/contratos.md §2.
 *
 *   check()      confere um código contra o carrinho (prévia e cotação).
 *   redeem()     usa o cupom DENTRO da transação do pedido, com a linha do
 *                cupom travada (FOR UPDATE): nenhum cupom passa do limite,
 *                nem com milhares de pedidos ao mesmo tempo.
 *   release()    pedido cancelado: devolve o uso (idempotente).
 *   publicList() cupons públicos ativos (vitrine "Promoções").
 *
 * Contexto ($ctx): {subtotal, delivery_fee, phone, phone_key, order_type,
 * channel, items: [{product_id, category_id, quantity, total}], exclude_order_id}.
 * Valores em centavos.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Coupons;

use DropeDelivery\Core\Cache;
use DropeDelivery\Core\Modules;
use DropeDelivery\Database\DB;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\Str;

defined( 'ABSPATH' ) || exit;

final class CouponService {

	/** Cupons públicos mostrados na vitrine (no máximo). */
	private const PUBLIC_LIMIT = 50;

	/** @var int[]|null etapas de cancelamento (memória da requisição) */
	private static ?array $cancellationIds = null;

	// ── Contrato ────────────────────────────────────────────────────────────

	/**
	 * Confere o cupom para o carrinho. Não grava nada.
	 *
	 * Sem telefone (prévia do carrinho), as regras de quem pode usar ficam
	 * para a hora do pedido (redeem), quando o telefone é conhecido.
	 *
	 * @return array{valid:bool, message:string, discount:int, coupon:?array{id:int, code:string, type:string, format:string, amount:int, description:?string}}
	 */
	public static function check( string $code, array $ctx ): array {
		$ctx    = self::context( $ctx );
		$coupon = Coupons::findActiveByCode( $code );

		if ( null === $coupon ) {
			return self::invalid( 'Cupom inválido.' );
		}

		$error = self::rules( $coupon, $ctx, false );
		if ( null !== $error ) {
			return self::invalid( $error['message'] );
		}

		return array(
			'valid'    => true,
			'message'  => 'Cupom aplicado!',
			'discount' => self::discount( $coupon, $ctx ),
			'coupon'   => self::summary( $coupon ),
		);
	}

	/**
	 * Usa o cupom no pedido. Chame DENTRO da transação do pedido, depois de
	 * gravar o pedido (e os itens): trava a linha do cupom, confere tudo de
	 * novo com dados atuais (limite total, por cliente, primeiro pedido...),
	 * grava coupon_usages e soma usage_count.
	 *
	 * Idempotente: o mesmo pedido de novo devolve o mesmo desconto sem gastar
	 * outro uso (UNIQUE coupon_id + order_id).
	 *
	 * Itens vazios (pedido reaberto): lê os itens do próprio pedido.
	 *
	 * @return int desconto em centavos (use este valor no pedido)
	 * @throws CouponException cupom não vale mais (mensagem pt-BR para o cliente)
	 */
	public static function redeem( int $couponId, int $orderId, array $ctx ): int {
		if ( $couponId <= 0 || $orderId <= 0 ) {
			throw new CouponException( 'Cupom inválido.', 'invalid' );
		}

		$ctx = self::context( $ctx );

		return DB::transaction(
			static function () use ( $couponId, $orderId, $ctx ): int {
				if ( empty( $ctx['items'] ) ) {
					$ctx['items'] = self::orderItems( $orderId );
				}
				$exclude = array( $orderId, $ctx['exclude_order_id'] );

				// Primeiro pedido: leitura com trava ANTES de travar o cupom. Assim a
				// ordem das travas é sempre pedido → cupom (a mesma do cancelamento,
				// que trava o pedido e depois devolve o cupom): sem deadlock.
				$peek      = DB::query( 'coupons' )->find( $couponId );
				$hasOrders = null;
				if ( null !== $peek && ! empty( $peek['first_order_only'] ) && '' !== $ctx['phone_key'] ) {
					$hasOrders = self::hasOrders( $ctx['phone_key'], $exclude, true );
				}

				// Todos os pedidos com este cupom fazem fila aqui até o commit.
				$coupon = DB::query( 'coupons' )->where( 'id', $couponId )->lockForUpdate()->first();
				if ( null === $coupon || null !== $coupon['deleted_at'] ) {
					throw new CouponException( 'Cupom inválido.', 'invalid' );
				}

				// Já usado neste pedido: devolve o mesmo desconto, sem gastar outro uso.
				$used = DB::query( 'coupon_usages' )
					->where( 'coupon_id', $couponId )
					->where( 'order_id', $orderId )
					->lockForUpdate()
					->exists();
				if ( $used ) {
					return self::discount( $coupon, $ctx );
				}

				if ( null === $hasOrders && ! empty( $coupon['first_order_only'] ) && '' !== $ctx['phone_key'] ) {
					// O lojista ligou "primeiro pedido" agora há pouco: confere com o cupom já travado.
					$hasOrders = self::hasOrders( $ctx['phone_key'], $exclude, true );
				}

				$ctx['exclude_order_id'] = $orderId;
				$error                   = self::rules( $coupon, $ctx, true, $hasOrders );
				if ( null !== $error ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
					throw new CouponException( $error['message'], $error['reason'] );
				}

				DB::query( 'coupon_usages' )->insert(
					array(
						'coupon_id'          => $couponId,
						'order_id'           => $orderId,
						'customer_phone_key' => $ctx['phone_key'],
						'created_at'         => DB::now(),
					)
				);

				// Proteção extra: só soma se ainda houver vaga (a linha está travada).
				$updated = DB::query( 'coupons' )
					->where( 'id', $couponId )
					->whereRaw( 'usage_limit IS NULL OR usage_count < usage_limit' )
					->increment( 'usage_count' );
				if ( 1 !== $updated ) {
					throw new CouponException( 'Cupom esgotado.', 'exhausted' );
				}

				$discount = self::discount( $coupon, $ctx );
				$soldOut  = null !== $coupon['usage_limit'] && (int) $coupon['usage_count'] + 1 >= (int) $coupon['usage_limit'];

				DB::afterCommit(
					static function () use ( $couponId, $orderId, $discount, $soldOut ): void {
						if ( $soldOut ) {
							Cache::bump( 'coupons' ); // sai da vitrine "Promoções".
						}

						/**
						 * Cupom usado num pedido (depois do commit).
						 *
						 * @param int $couponId
						 * @param int $orderId
						 * @param int $discount centavos
						 */
						do_action( 'drope_delivery_coupon_redeemed', $couponId, $orderId, $discount );
					}
				);

				return $discount;
			}
		);
	}

	/**
	 * Pedido cancelado: devolve o uso do cupom (apaga coupon_usages e desconta
	 * usage_count), também o dos pedidos juntados a ele no painel.
	 * Idempotente: chamar de novo não desconta duas vezes.
	 * Não mexe no pedido (o desconto gravado no pedido é do motor de pedidos).
	 */
	public static function release( int $orderId ): void {
		if ( $orderId <= 0 ) {
			return;
		}

		DB::transaction(
			static function () use ( $orderId ): void {
				// Sem trava aqui: travar por order_id seguraria o "vão" do índice e
				// poderia travar pedidos novos (deadlock). A trava é no cupom, abaixo.
				$order    = DB::query( 'orders' )->select( 'coupon_id', 'customer_phone_key' )->find( $orderId );
				$orderIds = array( $orderId );
				// Pedidos juntados a este no painel: o desconto deles veio junto, então
				// o uso deles também volta. Juntar é sempre do mesmo cliente (índice do telefone).
				$phoneKey = null !== $order ? (string) $order['customer_phone_key'] : '';
				if ( strlen( $phoneKey ) >= 10 ) {
					foreach ( DB::query( 'orders' )->where( 'customer_phone_key', $phoneKey )->where( 'merged_into_id', $orderId )->pluck( 'id' ) as $mergedId ) {
						$orderIds[] = (int) $mergedId;
					}
				}

				$couponIds = array_map( 'intval', DB::query( 'coupon_usages' )->whereIn( 'order_id', $orderIds )->pluck( 'coupon_id' ) );
				if ( null !== $order && (int) $order['coupon_id'] > 0 ) {
					$couponIds[] = (int) $order['coupon_id'];
				}
				$couponIds = array_values( array_unique( array_filter( $couponIds ) ) );
				sort( $couponIds );

				$released = array();
				foreach ( $couponIds as $couponId ) {
					$coupon = DB::query( 'coupons' )->where( 'id', $couponId )->lockForUpdate()->first();

					$deleted = DB::query( 'coupon_usages' )->where( 'coupon_id', $couponId )->whereIn( 'order_id', $orderIds )->delete();
					if ( $deleted < 1 || null === $coupon ) {
						continue;
					}

					// Linha travada acima: o valor lido é o atual e nunca fica negativo.
					$back = min( $deleted, (int) $coupon['usage_count'] );
					if ( $back > 0 ) {
						DB::query( 'coupons' )->where( 'id', $couponId )->decrement( 'usage_count', $back );
					}
					$released[ $couponId ] = null !== $coupon['usage_limit'] && (int) $coupon['usage_count'] >= (int) $coupon['usage_limit'];
				}

				if ( empty( $released ) ) {
					return;
				}

				DB::afterCommit(
					static function () use ( $orderId, $released ): void {
						if ( in_array( true, $released, true ) ) {
							Cache::bump( 'coupons' ); // estava esgotado: volta para a vitrine.
						}
						foreach ( array_keys( $released ) as $couponId ) {
							/**
							 * Uso do cupom devolvido (pedido cancelado), depois do commit.
							 *
							 * @param int $couponId
							 * @param int $orderId
							 */
							do_action( 'drope_delivery_coupon_released', (int) $couponId, $orderId );
						}
					}
				);
			}
		);
	}

	/**
	 * Cupons públicos ativos para a vitrine ("Promoções"): ligados, públicos,
	 * dentro da validade e com vaga. Sem a anotação interna (description).
	 *
	 * @return list<array{id:int, code:string, type:string, format:string, amount:int, headline:string, summary:string, valid_until:?string, min_order_value:int, min_order_scope:string, first_order_only:bool, usage_limit_per_customer:?int, remaining:?int, category:?array{id:int, name:string}}>
	 */
	public static function publicList(): array {
		$today = Date::now()->format( 'Y-m-d' );

		return Cache::remember(
			'coupons',
			'public:' . $today,
			5 * MINUTE_IN_SECONDS,
			static function () use ( $today ): array {
				$rows = DB::query( 'coupons', 'c' )
					->leftJoin( 'categories', 'cat', 'cat.id', '=', 'c.category_id' )
					->select( 'c.*' )
					->selectRaw( 'cat.name AS category_name' )
					->whereNull( 'c.deleted_at' )
					->where( 'c.is_active', 1 )
					->where( 'c.is_public', 1 )
					->whereNull( 'c.customer_phone' )
					->whereRaw( 'c.source IS NULL OR c.source NOT IN (' . implode( ', ', array_fill( 0, count( Coupons::REWARD_SOURCES ), '?' ) ) . ')', Coupons::REWARD_SOURCES )
					->whereRaw( 'c.valid_from IS NULL OR c.valid_from <= ?', array( $today ) )
					->whereRaw( 'c.valid_until IS NULL OR c.valid_until >= ?', array( $today ) )
					->whereRaw( 'c.usage_limit IS NULL OR c.usage_count < c.usage_limit' )
					->orderBy( 'c.created_at', 'desc' )
					->orderBy( 'c.id', 'desc' )
					->limit( self::PUBLIC_LIMIT )
					->get();

				return array_map( array( self::class, 'publicItem' ), $rows );
			}
		);
	}

	// ── Regras ──────────────────────────────────────────────────────────────

	/**
	 * Mesma ordem e mesmas mensagens do SaaS. null = vale.
	 *
	 * @param bool      $final     hora do pedido (redeem): contagens com leitura atual e telefone obrigatório no cupom pessoal
	 * @param bool|null $hasOrders resultado do "primeiro pedido" já conferido
	 * @return array{reason:string, message:string}|null
	 */
	private static function rules( array $coupon, array $ctx, bool $final, ?bool $hasOrders = null ): ?array {
		if ( empty( $coupon['is_active'] ) || ! empty( $coupon['deleted_at'] ) ) {
			return self::fail( 'invalid', 'Cupom inválido.' );
		}

		// valid_until é uma DATA: vale até o fim do dia (fuso da loja).
		$today = Date::now()->format( 'Y-m-d' );
		$until = Coupons::date( $coupon['valid_until'] ?? null );
		if ( null !== $until && $until < $today ) {
			return self::fail( 'expired', 'Cupom expirado.' );
		}
		$from = Coupons::date( $coupon['valid_from'] ?? null );
		if ( null !== $from && $from > $today ) {
			return self::fail( 'not_started', 'Cupom ainda não está ativo.' );
		}

		if ( null !== $coupon['usage_limit'] && (int) $coupon['usage_count'] >= (int) $coupon['usage_limit'] ) {
			return self::fail( 'exhausted', 'Cupom esgotado.' );
		}

		$audience = self::audienceError( $coupon, $ctx, $final, $hasOrders );
		if ( null !== $audience ) {
			return $audience;
		}

		$perCustomer = (int) ( $coupon['usage_limit_per_customer'] ?? 0 );
		if ( $perCustomer > 0 && '' !== $ctx['phone_key'] ) {
			$q = DB::query( 'coupon_usages' )->where( 'coupon_id', (int) $coupon['id'] )->where( 'customer_phone_key', $ctx['phone_key'] );
			if ( $final ) {
				$q->lockForUpdate(); // leitura atual (o cupom já está travado).
			}
			if ( $q->count() >= $perCustomer ) {
				return self::fail( 'customer_limit', 'Você já utilizou este cupom o número máximo de vezes.' );
			}
		}

		$min = (int) ( $coupon['min_order_value'] ?? 0 );
		if ( $min > 0 ) {
			$value = match ( Coupons::scope( $coupon ) ) {
				'delivery' => $ctx['delivery_fee'],
				'total'    => $ctx['subtotal'] + $ctx['delivery_fee'],
				default    => $ctx['subtotal'],
			};
			if ( $value < $min ) {
				return self::fail( 'min_order', sprintf( 'Pedido mínimo de %s para este cupom.', Money::format( $min ) ) );
			}
		}

		// Produtos fora da promoção: o cupom não vale se TODOS os itens estiverem fora.
		$excluded = Coupons::excludedIds( $coupon['excluded_product_ids'] ?? null );
		if ( ! empty( $excluded ) ) {
			$excluded    = array_flip( $excluded );
			$allExcluded = true;
			foreach ( $ctx['items'] as $item ) {
				if ( ! isset( $excluded[ $item['product_id'] ] ) ) {
					$allExcluded = false;
					break;
				}
			}
			if ( $allExcluded ) {
				return self::fail( 'not_applicable', 'Cupom não aplicável aos produtos do pedido.' );
			}
		}

		// Categoria: pelo menos um item precisa ser dela.
		$categoryId = (int) ( $coupon['category_id'] ?? 0 );
		if ( $categoryId > 0 ) {
			$match = false;
			foreach ( self::withCategories( $ctx['items'] ) as $item ) {
				if ( $categoryId === $item['category_id'] ) {
					$match = true;
					break;
				}
			}
			if ( ! $match ) {
				return self::fail( 'not_applicable', 'Cupom não aplicável aos produtos do pedido.' );
			}
		}

		/**
		 * Regra extra de cupom (PRO e addons). Devolva uma mensagem para recusar.
		 *
		 * @param string|null $error  null = sem objeção
		 * @param array       $coupon linha do cupom
		 * @param array       $ctx    contexto normalizado
		 * @param bool        $final  true na hora do pedido (redeem)
		 */
		$extra = apply_filters( 'drope_delivery_coupon_rule_error', null, $coupon, $ctx, $final );
		if ( is_string( $extra ) && '' !== trim( $extra ) ) {
			return self::fail( 'rule', trim( wp_strip_all_tags( $extra ) ) );
		}

		return null;
	}

	/** Cupom de indicação, pessoal (prêmio) e de primeiro pedido. */
	private static function audienceError( array $coupon, array $ctx, bool $final, ?bool $hasOrders ): ?array {
		$key = $ctx['phone_key'];

		if ( 'referral' === ( $coupon['source'] ?? null ) ) {
			/**
			 * O programa de indicação está ligado? A extensão Indicação responde.
			 *
			 * @param bool  $active
			 * @param array $coupon
			 */
			$active = (bool) apply_filters( 'drope_delivery_referral_active', Modules::active( 'referral' ), $coupon );
			if ( ! $active ) {
				return self::fail( 'audience', 'O programa de indicação desta loja foi encerrado.' );
			}
			if ( '' !== $key && ! empty( $coupon['referrer_phone'] ) && Phone::key( (string) $coupon['referrer_phone'] ) === $key ) {
				return self::fail( 'audience', 'Este é o seu código de indicação: envie para um amigo usar.' );
			}
		}

		// Prêmio pessoal: só o telefone que ganhou. Na hora do pedido, sem telefone não vale.
		if ( ! empty( $coupon['customer_phone'] ) ) {
			$owner = Phone::key( (string) $coupon['customer_phone'] );
			if ( ( '' !== $key && $key !== $owner ) || ( '' === $key && $final ) ) {
				return self::fail( 'audience', 'Este cupom é pessoal e vale só para o telefone que ganhou o prêmio.' );
			}
		}

		if ( ! empty( $coupon['first_order_only'] ) && '' !== $key ) {
			$has = $hasOrders ?? self::hasOrders( $key, array( $ctx['exclude_order_id'] ), $final );
			if ( $has ) {
				return self::fail( 'first_order', 'Este cupom vale só no primeiro pedido na loja.' );
			}
		}

		return null;
	}

	/**
	 * O cliente já tem pedido na loja (não excluído, não cancelado)?
	 *
	 * @param int[] $excludeOrderIds pedidos que não contam (o próprio pedido)
	 * @param bool  $locking         leitura atual com trava compartilhada (dentro da transação do pedido)
	 */
	public static function hasOrders( string $phoneKey, array $excludeOrderIds = array(), bool $locking = false ): bool {
		if ( '' === $phoneKey ) {
			return false;
		}

		$table = DB::table( 'orders' );
		$sql   = "SELECT id FROM `{$table}` WHERE customer_phone_key = %s AND deleted_at IS NULL AND cancelled_at IS NULL";
		$args  = array( $phoneKey );

		$cancel = self::cancellationIds();
		if ( ! empty( $cancel ) ) {
			$sql .= ' AND status_id NOT IN (' . implode( ', ', array_fill( 0, count( $cancel ), '%d' ) ) . ')';
			$args = array_merge( $args, $cancel );
		}

		$exclude = array_values( array_unique( array_filter( array_map( 'intval', $excludeOrderIds ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( ! empty( $exclude ) ) {
			$sql .= ' AND id NOT IN (' . implode( ', ', array_fill( 0, count( $exclude ), '%d' ) ) . ')';
			$args = array_merge( $args, $exclude );
		}

		$sql .= ' LIMIT 1' . ( $locking ? ' LOCK IN SHARE MODE' : '' );

		return ! empty( DB::select( DB::wpdb()->prepare( $sql, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- montado com placeholders acima.
	}

	// ── Desconto ────────────────────────────────────────────────────────────

	/** Desconto em centavos (mesma conta do SaaS). */
	public static function discount( array $coupon, array $ctx ): int {
		$subtotal = max( 0, (int) ( $ctx['subtotal'] ?? 0 ) );
		$fee      = max( 0, (int) ( $ctx['delivery_fee'] ?? 0 ) );
		$base     = match ( Coupons::type( $coupon ) ) {
			'delivery' => $fee,
			'total'    => $subtotal + $fee,
			default    => $subtotal,
		};
		$amount = max( 0, (int) $coupon['amount'] );

		if ( 'percentage' === Coupons::formatOf( $coupon ) ) {
			return intdiv( $base * min( 100, $amount ), 100 );
		}

		return min( $amount, $base );
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/** Contexto com tipos certos (valores em centavos, nunca negativos). */
	private static function context( array $ctx ): array {
		$phone = isset( $ctx['phone'] ) && is_scalar( $ctx['phone'] ) ? trim( (string) $ctx['phone'] ) : '';
		$key   = isset( $ctx['phone_key'] ) && is_scalar( $ctx['phone_key'] ) ? Str::digits( $ctx['phone_key'] ) : '';
		if ( '' === $key && '' !== $phone ) {
			$key = Phone::key( $phone );
		}
		if ( strlen( $key ) > 11 ) {
			$key = substr( $key, -11 );
		}

		$items = array();
		foreach ( (array) ( $ctx['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || (int) ( $item['product_id'] ?? 0 ) <= 0 ) {
				continue; // taxa extra ou linha sem produto: não conta nas regras de produto.
			}
			$items[] = array(
				'product_id'  => (int) $item['product_id'],
				'category_id' => isset( $item['category_id'] ) && (int) $item['category_id'] > 0 ? (int) $item['category_id'] : null,
				'quantity'    => max( 0, (int) ( $item['quantity'] ?? 1 ) ),
				'total'       => max( 0, (int) ( $item['total'] ?? 0 ) ),
			);
		}

		return array(
			'subtotal'         => max( 0, (int) ( $ctx['subtotal'] ?? 0 ) ),
			'delivery_fee'     => max( 0, (int) ( $ctx['delivery_fee'] ?? 0 ) ),
			'phone'            => $phone,
			'phone_key'        => $key,
			'order_type'       => isset( $ctx['order_type'] ) && is_scalar( $ctx['order_type'] ) ? (string) $ctx['order_type'] : '',
			'channel'          => isset( $ctx['channel'] ) && is_scalar( $ctx['channel'] ) ? (string) $ctx['channel'] : '',
			'items'            => $items,
			'exclude_order_id' => max( 0, (int) ( $ctx['exclude_order_id'] ?? 0 ) ),
		);
	}

	/** Itens sem categoria informada: completa pelo cadastro do produto (uma consulta). */
	private static function withCategories( array $items ): array {
		$missing = array();
		foreach ( $items as $item ) {
			if ( null === $item['category_id'] ) {
				$missing[] = $item['product_id'];
			}
		}
		if ( empty( $missing ) ) {
			return $items;
		}

		$categories = DB::query( 'products' )->whereIn( 'id', $missing )->pluck( 'category_id', 'id' );
		foreach ( $items as &$item ) {
			if ( null === $item['category_id'] && ! empty( $categories[ $item['product_id'] ] ) ) {
				$item['category_id'] = (int) $categories[ $item['product_id'] ];
			}
		}
		unset( $item );

		return $items;
	}

	/** Itens do pedido gravado (sem taxas extras), com a categoria do produto. */
	private static function orderItems( int $orderId ): array {
		$rows = DB::query( 'order_items', 'oi' )
			->leftJoin( 'products', 'p', 'p.id', '=', 'oi.product_id' )
			->select( 'oi.product_id', 'oi.quantity', 'oi.total' )
			->selectRaw( 'p.category_id AS category_id' )
			->where( 'oi.order_id', $orderId )
			->where( 'oi.is_extra_fee', 0 )
			->whereNotNull( 'oi.product_id' )
			->get();

		return array_map(
			static fn ( array $row ): array => array(
				'product_id'  => (int) $row['product_id'],
				'category_id' => ! empty( $row['category_id'] ) ? (int) $row['category_id'] : null,
				'quantity'    => (int) $row['quantity'],
				'total'       => (int) $row['total'],
			),
			$rows
		);
	}

	/** @return int[] */
	private static function cancellationIds(): array {
		if ( null === self::$cancellationIds ) {
			self::$cancellationIds = array_map( 'intval', DB::query( 'order_statuses' )->where( 'is_cancellation', 1 )->pluck( 'id' ) );
		}
		return self::$cancellationIds;
	}

	/** Resumo do cupom aplicado (sem a anotação interna do lojista, que nunca sai para o cliente). */
	private static function summary( array $coupon ): array {
		return array(
			'id'     => (int) $coupon['id'],
			'code'   => (string) $coupon['code'],
			'type'   => Coupons::type( $coupon ),
			'format' => Coupons::formatOf( $coupon ),
			'amount' => (int) $coupon['amount'],
		);
	}

	/** Item da vitrine: o que o cliente precisa saber para usar o cupom. */
	private static function publicItem( array $row ): array {
		$type       = Coupons::type( $row );
		$format     = Coupons::formatOf( $row );
		$amount     = (int) $row['amount'];
		$limit      = null !== $row['usage_limit'] ? (int) $row['usage_limit'] : null;
		$perClient  = ! empty( $row['usage_limit_per_customer'] ) ? (int) $row['usage_limit_per_customer'] : null;
		$min        = max( 0, (int) ( $row['min_order_value'] ?? 0 ) );
		$scope      = Coupons::scope( $row );
		$until      = Coupons::date( $row['valid_until'] ?? null );
		$categoryId = ! empty( $row['category_id'] ) ? (int) $row['category_id'] : null;
		$category   = null !== $categoryId && isset( $row['category_name'] ) ? array(
			'id'   => $categoryId,
			'name' => (string) $row['category_name'],
		) : null;

		return array(
			'id'                       => (int) $row['id'],
			'code'                     => (string) $row['code'],
			'type'                     => $type,
			'format'                   => $format,
			'amount'                   => $amount,
			'headline'                 => self::headline( $type, $format, $amount ),
			'summary'                  => self::sentence( $type, $format, $amount, $min, $scope, $category['name'] ?? null, $until, $perClient, ! empty( $row['first_order_only'] ) ),
			'valid_until'              => $until,
			'min_order_value'          => $min,
			'min_order_scope'          => $scope,
			'first_order_only'         => (bool) (int) $row['first_order_only'],
			'usage_limit_per_customer' => $perClient,
			'remaining'                => null !== $limit ? max( 0, $limit - (int) $row['usage_count'] ) : null,
			'category'                 => $category,
		);
	}

	/** "10% OFF" · "R$ 5 OFF" · "Entrega grátis". */
	private static function headline( string $type, string $format, int $amount ): string {
		if ( 'percentage' === $format ) {
			return 'delivery' === $type && $amount >= 100 ? 'Entrega grátis' : $amount . '% OFF';
		}
		return str_replace( ',00', '', Money::format( $amount ) ) . ' OFF';
	}

	/** "10% de desconto nos produtos, em pedidos a partir de R$ 50,00 em produtos, válido até 30/12." */
	private static function sentence( string $type, string $format, int $amount, int $min, string $scope, ?string $category, ?string $until, ?int $perClient, bool $firstOrder ): string {
		$where = array(
			'order'    => 'nos produtos',
			'delivery' => 'na taxa de entrega',
			'total'    => 'no total do pedido',
		);
		$minScope = array(
			'products' => 'em produtos',
			'delivery' => 'de taxa de entrega',
			'total'    => 'no total (produtos + entrega)',
		);

		if ( 'percentage' === $format && 'delivery' === $type && $amount >= 100 ) {
			$parts = array( 'Entrega grátis' );
		} else {
			$value = 'percentage' === $format ? $amount . '%' : Money::format( $amount );
			$parts = array( $value . ' de desconto ' . $where[ $type ] );
		}
		if ( $min > 0 ) {
			$parts[] = 'em pedidos a partir de ' . Money::format( $min ) . ' ' . $minScope[ $scope ];
		}
		if ( null !== $category && '' !== $category ) {
			$parts[] = sprintf( 'com pelo menos um item de "%s"', $category );
		}
		if ( $firstOrder ) {
			$parts[] = 'só no primeiro pedido';
		}
		if ( null !== $until ) {
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $until );
			if ( $date ) {
				$parts[] = 'válido até ' . $date->format( 'd/m' );
			}
		}
		if ( null !== $perClient ) {
			$parts[] = 1 === $perClient ? '1 uso por cliente' : $perClient . ' usos por cliente';
		}

		return implode( ', ', $parts ) . '.';
	}

	private static function fail( string $reason, string $message ): array {
		return array(
			'reason'  => $reason,
			'message' => $message,
		);
	}

	private static function invalid( string $message ): array {
		return array(
			'valid'    => false,
			'message'  => $message,
			'discount' => 0,
			'coupon'   => null,
		);
	}
}
