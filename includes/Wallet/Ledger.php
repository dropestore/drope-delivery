<?php
/**
 * Razão do saldo dos clientes (tabelas wallet_credits e wallet_entries).
 *
 * Cada crédito guarda o valor dado e o que sobra dele (balance); cada
 * movimento fica em wallet_entries com o valor com sinal. Regras:
 *
 * - O saldo nunca fica negativo, nem com dois pedidos ao mesmo tempo: o uso
 *   trava os créditos do cliente (SELECT ... FOR UPDATE) e cada baixa confere
 *   o saldo de novo (UPDATE ... WHERE balance >= x).
 * - O uso no pedido sai primeiro do crédito que vence antes (sem vencimento
 *   por último) e cada baixa leva o pedido: devolver é devolver exatamente o
 *   que saiu de cada crédito.
 * - Nada é apagado: vencer e revogar zeram o saldo e deixam o movimento.
 * - Ganchos sempre depois do commit (DB::afterCommit).
 *
 * As extensões usam a fachada Wallet\Wallet (docs/contratos.md, "Saldo").
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

use DropeDelivery\Database\DatabaseException;
use DropeDelivery\Database\DB;
use DropeDelivery\Orders\OrderService;
use DropeDelivery\Orders\Orders;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Ledger {

	// Situação do crédito.
	public const ACTIVE  = 'active';
	public const USED    = 'used';
	public const EXPIRED = 'expired';
	public const REVOKED = 'revoked';

	// Tipos de movimento.
	public const CREDIT = 'credit';
	public const DEBIT  = 'debit';
	public const REFUND = 'refund';
	public const EXPIRE = 'expire';
	public const REVOKE = 'revoke';

	/** Maior crédito aceito (centavos): R$ 100.000,00. */
	public const MAX_AMOUNT = 10000000;

	/** Validade máxima (dias). */
	public const MAX_DAYS = 3650;

	private const STATUS_LABELS = array(
		self::ACTIVE  => 'Disponível',
		self::USED    => 'Usado',
		self::EXPIRED => 'Vencido',
		self::REVOKED => 'Revogado',
	);

	// ── Dar crédito ─────────────────────────────────────────────────────────

	/**
	 * Dá um crédito ao cliente. Idempotente por origem + referência: a mesma
	 * referência devolve o crédito que já existe (created = false), sem somar.
	 *
	 * @param array $args {phone, amount, origin, reference?, reason?, order_id?, expires_at?, expires_in_days?, created_by?, meta?}
	 * @return array{credit: array, created: bool}
	 * @throws \InvalidArgumentException dado inválido (mensagem em português)
	 */
	public static function credit( array $args ): array {
		$phone = Phone::normalize( is_scalar( $args['phone'] ?? null ) ? (string) $args['phone'] : '' );
		$key   = Phone::key( $phone );
		if ( strlen( $key ) < 10 || ! Phone::isValid( $phone ) ) {
			throw new \InvalidArgumentException( 'Informe o telefone do cliente com DDD.' );
		}

		$amount = $args['amount'] ?? 0;
		if ( ! is_int( $amount ) && ! ( is_string( $amount ) && ctype_digit( $amount ) ) ) {
			throw new \InvalidArgumentException( 'O valor do crédito precisa ser em centavos (número inteiro).' );
		}
		$amount = (int) $amount;
		if ( $amount < 1 || $amount > self::MAX_AMOUNT ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new \InvalidArgumentException( sprintf( 'O valor do crédito precisa ser de 1 centavo a %s.', Money::format( self::MAX_AMOUNT ) ) );
		}

		$origin = is_string( $args['origin'] ?? null ) ? $args['origin'] : '';
		if ( ! Origins::isValid( $origin ) ) {
			throw new \InvalidArgumentException( 'Origem do crédito inválida.' );
		}

		$reference = isset( $args['reference'] ) && is_scalar( $args['reference'] ) ? mb_substr( trim( (string) $args['reference'] ), 0, 100 ) : '';
		$reason    = mb_substr( trim( sanitize_text_field( is_scalar( $args['reason'] ?? null ) ? (string) $args['reason'] : '' ) ), 0, 190 );
		$expires   = self::expiresAt( $args );
		$orderId   = isset( $args['order_id'] ) && is_numeric( $args['order_id'] ) && (int) $args['order_id'] > 0 ? (int) $args['order_id'] : null;
		$by        = isset( $args['created_by'] ) && is_numeric( $args['created_by'] ) && (int) $args['created_by'] > 0 ? (int) $args['created_by'] : null;
		$meta      = isset( $args['meta'] ) && is_array( $args['meta'] ) && ! empty( $args['meta'] ) ? (string) wp_json_encode( $args['meta'] ) : null;
		if ( null !== $meta && strlen( $meta ) > 8192 ) {
			throw new \InvalidArgumentException( 'Dados extras do crédito grandes demais (máximo 8 KB).' );
		}

		[ $row, $created ] = DB::transaction(
			static function () use ( $key, $phone, $amount, $origin, $reference, $reason, $expires, $orderId, $by, $meta ): array {
				if ( '' !== $reference ) {
					$existing = self::findRowByReference( $origin, $reference );
					if ( null !== $existing ) {
						return array( $existing, false );
					}
				}

				$now = DB::now();
				$id  = self::insertOnce(
					array(
						'customer_phone_key' => $key,
						'customer_phone'     => $phone,
						'origin'             => $origin,
						'reference'          => '' !== $reference ? $reference : null,
						'amount'             => $amount,
						'balance'            => $amount,
						'status'             => self::ACTIVE,
						'reason'             => '' !== $reason ? $reason : null,
						'order_id'           => $orderId,
						'expires_at'         => $expires,
						'created_by'         => $by,
						'meta'               => $meta,
						'created_at'         => $now,
						'updated_at'         => $now,
					)
				);
				if ( null === $id ) {
					// Outra requisição gravou a mesma referência agora: vale a dela (leitura
					// travada, que vê a linha mesmo dentro de uma transação mais antiga).
					$existing = self::findRowByReference( $origin, $reference, true );
					if ( null === $existing ) {
						throw new DatabaseException( 'Não foi possível gravar o crédito.' );
					}
					return array( $existing, false );
				}

				self::entry( $id, self::CREDIT, $amount, null, $by, null );
				return array( DB::query( 'wallet_credits' )->find( $id ), true );
			}
		);

		$credit = self::format( (array) $row );
		if ( $created ) {
			DB::afterCommit(
				static function () use ( $credit ): void {
					/**
					 * Crédito novo no saldo do cliente (depois do commit). Não sai de novo
					 * para a mesma origem + referência.
					 *
					 * @param array $credit crédito formatado (Ledger::format)
					 */
					do_action( 'drope_delivery_wallet_credited', $credit );
				}
			);
		}

		return array(
			'credit'  => $credit,
			'created' => $created,
		);
	}

	// ── Uso no pedido ───────────────────────────────────────────────────────

	/**
	 * Usa saldo do cliente num pedido, do crédito que vence primeiro ao último.
	 * Chame DENTRO da transação do pedido: os créditos ficam travados até o commit
	 * (um segundo pedido do mesmo cliente espera e já lê o saldo novo).
	 *
	 * @param bool $exact true = tudo ou nada (InsufficientBalance, nada gravado); false = o que houver
	 * @return int centavos usados
	 * @throws InsufficientBalance
	 */
	public static function debit( string $phone, int $amount, int $orderId, bool $exact = true, string $note = '' ): int {
		$key = Phone::key( $phone );
		if ( '' === $key || $amount <= 0 || $orderId <= 0 ) {
			if ( $exact && $amount > 0 ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw new InsufficientBalance( 0, $amount );
			}
			return 0;
		}

		return (int) DB::transaction(
			static function () use ( $key, $amount, $orderId, $exact, $note ): int {
				$rows      = self::lockUsable( $key );
				$available = (int) array_sum( array_map( static fn ( array $r ): int => (int) $r['balance'], $rows ) );
				if ( $exact && $available < $amount ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
					throw new InsufficientBalance( $available, $amount );
				}

				$table = DB::table( 'wallet_credits' );
				$now   = DB::now();
				$left  = min( $amount, $available );
				$parts = array();
				foreach ( $rows as $row ) {
					if ( $left <= 0 ) {
						break;
					}
					$take = min( (int) $row['balance'], $left );
					if ( $take <= 0 ) {
						continue;
					}
					// status antes de balance: as duas contas usam o saldo de antes (MySQL e MariaDB).
					$changed = DB::statement(
						DB::wpdb()->prepare(
							// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							"UPDATE `{$table}` SET status = IF(balance > %d, %s, %s), balance = balance - %d, updated_at = %s WHERE id = %d AND status = %s AND balance >= %d",
							$take,
							self::ACTIVE,
							self::USED,
							$take,
							$now,
							(int) $row['id'],
							self::ACTIVE,
							$take
						)
					);
					if ( 1 !== $changed ) {
						throw new DatabaseException( 'O saldo mudou durante o uso. Tente de novo.' );
					}
					self::entry( (int) $row['id'], self::DEBIT, -$take, $orderId, null, '' !== $note ? $note : null );
					$parts[] = array(
						'credit_id' => (int) $row['id'],
						'origin'    => (string) $row['origin'],
						'amount'    => $take,
					);
					$left   -= $take;
				}

				$used = (int) array_sum( array_column( $parts, 'amount' ) );
				if ( $used > 0 ) {
					DB::afterCommit(
						static function () use ( $key, $used, $orderId, $parts ): void {
							/**
							 * Saldo usado num pedido (depois do commit).
							 *
							 * @param string $phoneKey
							 * @param int    $amount   centavos
							 * @param int    $orderId
							 * @param array  $parts    [{credit_id, origin, amount}]
							 */
							do_action( 'drope_delivery_wallet_debited', $key, $used, $orderId, $parts );
						}
					);
				}
				return $used;
			}
		);
	}

	/**
	 * Devolve ao cliente o que o pedido usou e ainda não voltou (cancelado,
	 * vencido ou excluído). Cada parte volta para o crédito de onde saiu, com a
	 * mesma validade. Se esse crédito já venceu ou foi revogado, a parte volta e
	 * sai na hora (como teria acontecido sem o pedido): fica no histórico.
	 * Só devolve com o pedido cancelado ou excluído (conferido com a linha travada).
	 *
	 * @return int centavos que voltaram a valer
	 */
	public static function refundOrder( int $orderId, string $note = '' ): int {
		if ( $orderId <= 0 ) {
			return 0;
		}

		$nested = DB::inTransaction();
		$result = DB::transaction(
			static function () use ( $orderId, $note, $nested ): ?array {
				// Ordem das travas: pedido → créditos (pelo id) → movimentos (veja lockUsable).
				$order = DB::query( 'orders' )->where( 'id', $orderId )->lockForUpdate()->first();
				if ( null === $order ) {
					return null;
				}
				$deleted = ! empty( $order['deleted_at'] ) && empty( $order['merged_into_id'] );
				if ( ! $deleted && ! Orders::isCancelled( $order ) ) {
					return null;
				}

				$open = self::outstanding( $orderId );
				if ( empty( $open ) && ! $nested ) {
					return null;
				}
				$credits = self::lockCredits( array_keys( $open ) );
				if ( $nested ) {
					// Dentro de outra transação a primeira leitura pode ser antiga: confere travado.
					$open    = self::outstanding( $orderId, true );
					$missing = array_diff( array_keys( $open ), array_map( 'intval', array_column( $credits, 'id' ) ) );
					if ( ! empty( $missing ) ) {
						$credits = self::lockCredits( array_keys( $open ) );
					}
					if ( empty( $open ) ) {
						return null;
					}
				}

				$now    = DB::now();
				$table  = DB::table( 'wallet_credits' );
				$back   = 0;
				$lapsed = 0;
				$parts  = array();
				$key    = '';
				foreach ( $credits as $c ) {
					$id     = (int) $c['id'];
					$amount = (int) ( $open[ $id ] ?? 0 );
					if ( $amount <= 0 ) {
						continue;
					}
					$key = (string) $c['customer_phone_key'];
					self::entry( $id, self::REFUND, $amount, $orderId, null, '' !== $note ? $note : null );

					$revoked = self::REVOKED === $c['status'];
					$expired = self::EXPIRED === $c['status'] || ( null !== $c['expires_at'] && (string) $c['expires_at'] <= $now );
					if ( $revoked || $expired ) {
						self::entry( $id, $revoked ? self::REVOKE : self::EXPIRE, -$amount, null, null, $revoked ? 'Devolução de crédito revogado' : 'Devolução de crédito vencido' );
						if ( ! $revoked && self::USED === $c['status'] ) {
							// Usado e vencido: com a devolução, ele teria vencido com saldo.
							DB::query( 'wallet_credits' )->where( 'id', $id )->update(
								array(
									'status'     => self::EXPIRED,
									'closed_at'  => $now,
									'updated_at' => $now,
								)
							);
						}
						$lapsed += $amount;
						$parts[] = array(
							'credit_id' => $id,
							'origin'    => (string) $c['origin'],
							'amount'    => $amount,
							'restored'  => false,
						);
						continue;
					}

					DB::statement(
						DB::wpdb()->prepare(
							// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							"UPDATE `{$table}` SET balance = balance + %d, status = %s, updated_at = %s WHERE id = %d",
							$amount,
							self::ACTIVE,
							$now,
							$id
						)
					);
					$back   += $amount;
					$parts[] = array(
						'credit_id' => $id,
						'origin'    => (string) $c['origin'],
						'amount'    => $amount,
						'restored'  => true,
					);
				}

				if ( $back > 0 ) {
					OrderService::addEvent( $orderId, 'wallet_refunded', sprintf( 'Saldo devolvido ao cliente: %s', Money::format( $back ) ), array( 'amount' => $back ) );
				}
				if ( $lapsed > 0 ) {
					OrderService::addEvent( $orderId, 'wallet_lapsed', sprintf( '%s do saldo usado não voltou: o crédito já tinha vencido ou sido revogado.', Money::format( $lapsed ) ), array( 'amount' => $lapsed ) );
				}

				return array( $key, $back, $parts );
			}
		);

		if ( null === $result ) {
			return 0;
		}
		[ $key, $back, $parts ] = $result;
		if ( $back > 0 ) {
			DB::afterCommit(
				static function () use ( $key, $back, $orderId, $parts ): void {
					/**
					 * Saldo de um pedido cancelado, vencido ou excluído voltou ao cliente (depois do commit).
					 *
					 * @param string $phoneKey
					 * @param int    $amount   centavos que voltaram a valer
					 * @param int    $orderId
					 * @param array  $parts    [{credit_id, origin, amount, restored}]
					 */
					do_action( 'drope_delivery_wallet_refunded', $key, $back, $orderId, $parts );
				}
			);
		}
		return $back;
	}

	/**
	 * Pedido reaberto (saiu do cancelamento): usa de novo o saldo que ele tinha.
	 * O total do pedido NÃO muda: se o cliente não tem mais saldo, usa o que
	 * houver e a diferença fica por conta da loja, com aviso no histórico do pedido.
	 *
	 * @return array{debited:int, missing:int}
	 */
	public static function restoreOrder( int $orderId ): array {
		$none = array(
			'debited' => 0,
			'missing' => 0,
		);
		if ( $orderId <= 0 ) {
			return $none;
		}

		$nested = DB::inTransaction();
		$result = DB::transaction(
			static function () use ( $orderId, $nested ): ?array {
				// Ordem das travas: pedido → créditos (pelo id, dentro de debit) → movimentos.
				$order = DB::query( 'orders' )->where( 'id', $orderId )->lockForUpdate()->first();
				if ( null === $order || ! empty( $order['deleted_at'] ) || Orders::isCancelled( $order ) ) {
					return null;
				}
				$wallet = (int) $order['wallet_discount'];
				if ( $wallet <= 0 ) {
					return null;
				}
				$needed = $wallet - (int) array_sum( self::outstanding( $orderId, $nested ) );
				if ( $needed <= 0 ) {
					return null;
				}

				$key     = (string) $order['customer_phone_key'];
				$debited = '' !== $key ? self::debit( $key, $needed, $orderId, false, 'Pedido reaberto' ) : 0;
				$missing = $needed - $debited;
				if ( $debited > 0 ) {
					OrderService::addEvent( $orderId, 'wallet_reapplied', sprintf( 'Pedido reaberto: %s do saldo do cliente usado de novo.', Money::format( $debited ) ), array( 'amount' => $debited ) );
				}
				if ( $missing > 0 ) {
					OrderService::addEvent(
						$orderId,
						'wallet_not_reapplied',
						sprintf( 'Pedido reaberto: o cliente não tinha mais %s de saldo. O desconto continua no pedido e o total não mudou.', Money::format( $missing ) ),
						array( 'amount' => $missing )
					);
				}
				return array(
					'debited' => $debited,
					'missing' => $missing,
				);
			}
		);
		return $result ?? $none;
	}

	/**
	 * Pedido juntado a outro: o saldo que ele usou passa a ser do pedido que ficou
	 * (se este for cancelado depois, devolve tudo).
	 *
	 * @return int movimentos passados
	 */
	public static function transferOrder( int $fromOrderId, int $toOrderId ): int {
		if ( $fromOrderId <= 0 || $toOrderId <= 0 || $fromOrderId === $toOrderId ) {
			return 0;
		}
		return DB::query( 'wallet_entries' )
			->where( 'order_id', $fromOrderId )
			->whereIn( 'type', array( self::DEBIT, self::REFUND ) )
			->update( array( 'order_id' => $toOrderId ) );
	}

	// ── Vencer, revogar, trocar telefone ────────────────────────────────────

	/**
	 * Zera os créditos vencidos (sem apagar). Para a tarefa diária.
	 *
	 * @return int créditos vencidos agora
	 */
	public static function expireDue( int $limit = 200 ): int {
		$ids = array_map(
			'intval',
			DB::query( 'wallet_credits' )
				->where( 'status', self::ACTIVE )
				->whereNotNull( 'expires_at' )
				->where( 'expires_at', '<=', DB::now() )
				->orderBy( 'expires_at' )
				->limit( max( 1, min( 1000, $limit ) ) )
				->pluck( 'id' )
		);

		$count = 0;
		foreach ( $ids as $id ) {
			if ( self::expireOne( $id ) ) {
				++$count;
			}
		}
		return $count;
	}

	private static function expireOne( int $id ): bool {
		$done = DB::transaction(
			static function () use ( $id ): ?array {
				$c   = DB::query( 'wallet_credits' )->where( 'id', $id )->lockForUpdate()->first();
				$now = DB::now();
				if ( null === $c || self::ACTIVE !== $c['status'] || null === $c['expires_at'] || (string) $c['expires_at'] > $now ) {
					return null;
				}
				$amount = (int) $c['balance'];
				DB::query( 'wallet_credits' )->where( 'id', $id )->update(
					array(
						'balance'    => 0,
						'status'     => self::EXPIRED,
						'closed_at'  => $now,
						'updated_at' => $now,
					)
				);
				if ( $amount > 0 ) {
					self::entry( $id, self::EXPIRE, -$amount, null, null, null );
				}
				return array(
					array_merge(
						$c,
						array(
							'balance'   => 0,
							'status'    => self::EXPIRED,
							'closed_at' => $now,
						)
					),
					$amount,
				);
			}
		);
		if ( null === $done ) {
			return false;
		}

		[ $row, $amount ] = $done;
		if ( $amount > 0 ) {
			/**
			 * Crédito venceu com saldo (depois do commit).
			 *
			 * @param array $credit crédito formatado
			 * @param int   $amount centavos que venceram
			 */
			do_action( 'drope_delivery_wallet_expired', self::format( $row ), $amount );
		}
		return true;
	}

	/**
	 * Revoga o que sobra de um crédito (fica no histórico). Crédito sem saldo → null.
	 *
	 * @return array|null crédito formatado
	 */
	public static function revoke( int $creditId, ?int $userId = null, string $reason = '' ): ?array {
		$reason = mb_substr( trim( sanitize_text_field( $reason ) ), 0, 190 );
		$done   = DB::transaction(
			static function () use ( $creditId, $userId, $reason ): ?array {
				$c = DB::query( 'wallet_credits' )->where( 'id', $creditId )->lockForUpdate()->first();
				if ( null === $c || self::ACTIVE !== $c['status'] || (int) $c['balance'] <= 0 ) {
					return null;
				}
				$amount = (int) $c['balance'];
				$now    = DB::now();
				$meta   = DB::json( $c['meta'] ?? null, array() );
				$meta   = is_array( $meta ) ? $meta : array();

				$meta['revoked'] = array(
					'by'     => $userId,
					'reason' => '' !== $reason ? $reason : null,
				);
				$update          = array(
					'balance'    => 0,
					'status'     => self::REVOKED,
					'closed_at'  => $now,
					'meta'       => (string) wp_json_encode( $meta ),
					'updated_at' => $now,
				);
				DB::query( 'wallet_credits' )->where( 'id', $creditId )->update( $update );
				self::entry( $creditId, self::REVOKE, -$amount, null, $userId, '' !== $reason ? $reason : null );
				return array( array_merge( $c, $update ), $amount );
			}
		);
		if ( null === $done ) {
			return null;
		}

		[ $row, $amount ] = $done;
		$credit           = self::format( $row );
		DB::afterCommit(
			static function () use ( $credit, $amount, $userId, $reason ): void {
				/**
				 * Crédito revogado (depois do commit).
				 *
				 * @param array    $credit crédito formatado
				 * @param int      $amount centavos que saíram
				 * @param int|null $userId quem revogou
				 * @param string   $reason
				 */
				do_action( 'drope_delivery_wallet_revoked', $credit, $amount, $userId, $reason );
			}
		);
		$credit['revoked_amount'] = $amount;
		return $credit;
	}

	/** Telefone do cliente trocado no painel: os créditos vão para o número novo. */
	public static function movePhone( string $oldKey, string $newKey, string $newPhone = '' ): int {
		if ( '' === $oldKey || '' === $newKey || $oldKey === $newKey ) {
			return 0;
		}
		$data = array(
			'customer_phone_key' => $newKey,
			'updated_at'         => DB::now(),
		);
		if ( '' !== $newPhone ) {
			$data['customer_phone'] = $newPhone;
		}
		return DB::query( 'wallet_credits' )->where( 'customer_phone_key', $oldKey )->update( $data );
	}

	// ── Leitura ─────────────────────────────────────────────────────────────

	/**
	 * Saldo que vale agora (sem vencidos e sem as origens desligadas).
	 *
	 * @param string[]|null $origins só estas origens (null = todas as que valem)
	 */
	public static function balance( string $phone, ?array $origins = null ): int {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return 0;
		}
		$q = self::usableQuery( $key );
		if ( null !== $origins ) {
			$q->whereIn( 'origin', array_values( array_filter( array_map( 'strval', $origins ) ) ) );
		}
		return (int) $q->sum( 'balance' );
	}

	/** Saldo que vale agora pela chave do telefone (Phone::key, já calculada). */
	public static function balanceForKey( string $phoneKey ): int {
		$key = preg_replace( '/\D+/', '', $phoneKey );
		if ( '' === $key || strlen( $key ) > 11 ) {
			return 0;
		}
		return (int) self::usableQuery( $key )->sum( 'balance' );
	}

	/**
	 * Saldo que vale agora, por origem.
	 *
	 * @return array<string, int>
	 */
	public static function balances( string $phone ): array {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return array();
		}
		$out = array();
		foreach ( self::usableQuery( $key )->select( 'origin' )->selectRaw( 'SUM(balance) AS total' )->groupBy( 'origin' )->get() as $row ) {
			$out[ (string) $row['origin'] ] = (int) $row['total'];
		}
		return array_filter( $out );
	}

	/**
	 * Saldo guardado de origens desligadas agora (ex.: cashback sem a extensão).
	 *
	 * @return array<string, int>
	 */
	public static function onHold( string $phone ): array {
		$key      = Phone::key( $phone );
		$inactive = Origins::inactive();
		if ( '' === $key || empty( $inactive ) ) {
			return array();
		}
		$rows = DB::query( 'wallet_credits' )
			->select( 'origin' )
			->selectRaw( 'SUM(balance) AS total' )
			->where( 'customer_phone_key', $key )
			->where( 'status', self::ACTIVE )
			->whereRaw( '(expires_at IS NULL OR expires_at > ?)', array( DB::now() ) )
			->whereIn( 'origin', $inactive )
			->groupBy( 'origin' )
			->get();
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['origin'] ] = (int) $row['total'];
		}
		return array_filter( $out );
	}

	/**
	 * Saldo de vários clientes de uma vez (listas, sem N+1).
	 *
	 * @param string[]      $keys    phone_keys
	 * @param string[]|null $origins só estas origens
	 * @return array<string, int> phone_key → centavos
	 */
	public static function balancesFor( array $keys, ?array $origins = null ): array {
		$keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) );
		if ( empty( $keys ) ) {
			return array();
		}
		$q = DB::query( 'wallet_credits' )
			->select( 'customer_phone_key' )
			->selectRaw( 'SUM(balance) AS total' )
			->whereIn( 'customer_phone_key', $keys )
			->where( 'status', self::ACTIVE )
			->whereRaw( '(expires_at IS NULL OR expires_at > ?)', array( DB::now() ) )
			->groupBy( 'customer_phone_key' );
		$inactive = Origins::inactive();
		if ( ! empty( $inactive ) ) {
			$q->whereIn( 'origin', $inactive, true );
		}
		if ( null !== $origins ) {
			$q->whereIn( 'origin', array_values( array_filter( array_map( 'strval', $origins ) ) ) );
		}
		$out = array();
		foreach ( $q->get() as $row ) {
			$out[ (string) $row['customer_phone_key'] ] = (int) $row['total'];
		}
		return $out;
	}

	/**
	 * O próximo vencimento com saldo: {amount, at (ISO)} ou null.
	 */
	public static function nextExpiry( string $phone ): ?array {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return null;
		}
		$first = self::usableQuery( $key )->whereNotNull( 'expires_at' )->orderBy( 'expires_at' )->value( 'expires_at' );
		if ( null === $first ) {
			return null;
		}
		// Tudo o que vence no mesmo dia (fuso da loja) entra no aviso.
		$day = Date::fromDb( (string) $first );
		if ( null === $day ) {
			return null;
		}
		$end    = $day->setTime( 23, 59, 59 )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$amount = (int) self::usableQuery( $key )->whereNotNull( 'expires_at' )->where( 'expires_at', '<=', $end )->sum( 'balance' );
		return array(
			'amount' => $amount,
			'at'     => Date::iso( (string) $first ),
		);
	}

	/** O cliente já teve algum crédito (para mostrar a carteira só quando houver movimento)? */
	public static function hasAny( string $phone ): bool {
		$key = Phone::key( $phone );
		return '' !== $key && DB::query( 'wallet_credits' )->where( 'customer_phone_key', $key )->exists();
	}

	/**
	 * Créditos do cliente (os mais novos primeiro), com o que sobra de cada um.
	 *
	 * @param array $args {status?: string|string[], origin?: string, limit?: int (até 200)}
	 * @return list<array> créditos formatados
	 */
	public static function credits( string $phone, array $args = array() ): array {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return array();
		}
		$q = DB::query( 'wallet_credits', 'c' )
			->leftJoin( 'orders', 'o', 'o.id', '=', 'c.order_id' )
			->select( 'c.*' )
			->selectRaw( 'o.order_number AS order_number' )
			->where( 'c.customer_phone_key', $key )
			->orderBy( 'c.id', 'desc' )
			->limit( max( 1, min( 200, (int) ( $args['limit'] ?? 50 ) ) ) );
		if ( ! empty( $args['status'] ) ) {
			$q->whereIn( 'c.status', (array) $args['status'] );
		}
		if ( ! empty( $args['origin'] ) && is_string( $args['origin'] ) ) {
			$q->where( 'c.origin', $args['origin'] );
		}
		$rows  = $q->get();
		$names = self::userNames( array_column( $rows, 'created_by' ) );
		return array_map( static fn ( array $r ): array => self::format( $r, $names ), $rows );
	}

	/**
	 * Os créditos mais novos de uma origem, de todos os clientes (tela do programa),
	 * com o cadastro do cliente: + customer_id, customer_name.
	 *
	 * @return list<array>
	 */
	public static function recent( string $origin, int $limit = 10 ): array {
		if ( ! Origins::isValid( $origin ) ) {
			return array();
		}
		$rows  = DB::query( 'wallet_credits', 'c' )
			->leftJoin( 'orders', 'o', 'o.id', '=', 'c.order_id' )
			->leftJoin( 'customers', 'cu', 'cu.phone_key', '=', 'c.customer_phone_key' )
			->select( 'c.*' )
			->selectRaw( 'o.order_number AS order_number, cu.id AS customer_id, cu.name AS customer_name' )
			->where( 'c.origin', $origin )
			->orderBy( 'c.id', 'desc' )
			->limit( max( 1, min( 50, $limit ) ) )
			->get();
		$names = self::userNames( array_column( $rows, 'created_by' ) );
		return array_map(
			static fn ( array $r ): array => array_merge(
				self::format( $r, $names ),
				array(
					'customer_id'   => null !== $r['customer_id'] ? (int) $r['customer_id'] : null,
					'customer_name' => null !== $r['customer_name'] && '' !== (string) $r['customer_name'] ? (string) $r['customer_name'] : null,
				)
			),
			$rows
		);
	}

	/**
	 * Créditos de uma origem ligados a pedidos (wallet_credits.order_id), o mais novo primeiro.
	 *
	 * @param int[] $orderIds
	 * @return array<int, list<array>> pedido → créditos formatados
	 */
	public static function creditsForOrders( string $origin, array $orderIds ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $orderIds ), static fn ( int $id ): bool => $id > 0 ) ) ), 0, 500 );
		if ( empty( $ids ) || ! Origins::isValid( $origin ) ) {
			return array();
		}
		$rows  = DB::query( 'wallet_credits', 'c' )
			->leftJoin( 'orders', 'o', 'o.id', '=', 'c.order_id' )
			->select( 'c.*' )
			->selectRaw( 'o.order_number AS order_number' )
			->where( 'c.origin', $origin )
			->whereIn( 'c.order_id', $ids )
			->orderBy( 'c.id', 'desc' )
			->get();
		$names = self::userNames( array_column( $rows, 'created_by' ) );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['order_id'] ][] = self::format( $row, $names );
		}
		return $out;
	}

	/**
	 * Extrato do cliente (o mais novo primeiro): {data: list, has_more: bool}.
	 * Página seguinte: $beforeId = id do último movimento recebido.
	 */
	public static function movements( string $phone, int $limit = 20, int $beforeId = 0 ): array {
		$key   = Phone::key( $phone );
		$limit = max( 1, min( 100, $limit ) );
		if ( '' === $key ) {
			return array(
				'data'     => array(),
				'has_more' => false,
			);
		}

		$q = DB::query( 'wallet_entries', 'e' )
			->join( 'wallet_credits', 'c', 'c.id', '=', 'e.credit_id' )
			->leftJoin( 'orders', 'o', 'o.id', '=', 'e.order_id' )
			->leftJoin( 'orders', 'co', 'co.id', '=', 'c.order_id' )
			->select( 'e.id', 'e.credit_id', 'e.type', 'e.amount', 'e.order_id', 'e.user_id', 'e.note', 'e.created_at', 'c.origin', 'c.reason', 'c.expires_at', 'c.created_by' )
			->selectRaw( 'o.order_number AS order_number, co.order_number AS credit_order_number, c.order_id AS credit_order_id' )
			->where( 'c.customer_phone_key', $key )
			->orderBy( 'e.id', 'desc' )
			->limit( $limit + 1 );
		if ( $beforeId > 0 ) {
			$q->where( 'e.id', '<', $beforeId );
		}
		$rows = $q->get();
		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );

		$names = self::userNames( array_merge( array_column( $rows, 'user_id' ), array_column( $rows, 'created_by' ) ) );
		return array(
			'data'     => array_map( static fn ( array $r ): array => self::formatEntry( $r, $names ), $rows ),
			'has_more' => $more,
		);
	}

	/**
	 * O que o pedido usou de saldo e ainda não voltou, por crédito.
	 *
	 * @return list<array{credit_id:int, origin:string, amount:int}>
	 */
	public static function orderUsage( int $orderId ): array {
		$open = self::outstanding( $orderId, false );
		if ( empty( $open ) ) {
			return array();
		}
		$origins = DB::query( 'wallet_credits' )->whereIn( 'id', array_keys( $open ) )->pluck( 'origin', 'id' );
		$out     = array();
		foreach ( $open as $id => $amount ) {
			$out[] = array(
				'credit_id' => (int) $id,
				'origin'    => (string) ( $origins[ $id ] ?? '' ),
				'amount'    => (int) $amount,
			);
		}
		return $out;
	}

	/**
	 * Números de uma origem (ex.: o programa de cashback), no período (UTC) ou desde sempre.
	 *
	 * @return array{given:int, given_count:int, used:int, expired:int, revoked:int, outstanding:int, customers:int}
	 */
	public static function stats( string $origin, ?string $fromUtc = null, ?string $toUtc = null ): array {
		$q = DB::query( 'wallet_entries', 'e' )
			->join( 'wallet_credits', 'c', 'c.id', '=', 'e.credit_id' )
			->select( 'e.type' )
			->selectRaw( 'COALESCE(SUM(e.amount), 0) AS total, COUNT(*) AS n' )
			->where( 'c.origin', $origin )
			->groupBy( 'e.type' );
		if ( null !== $fromUtc ) {
			$q->where( 'e.created_at', '>=', $fromUtc );
		}
		if ( null !== $toUtc ) {
			$q->where( 'e.created_at', '<=', $toUtc );
		}
		$by = array();
		foreach ( $q->get() as $row ) {
			$by[ (string) $row['type'] ] = array(
				'total' => (int) $row['total'],
				'n'     => (int) $row['n'],
			);
		}

		$open = DB::query( 'wallet_credits' )
			->selectRaw( 'COALESCE(SUM(balance), 0) AS total, COUNT(DISTINCT customer_phone_key) AS customers' )
			->where( 'origin', $origin )
			->where( 'status', self::ACTIVE )
			->whereRaw( '(expires_at IS NULL OR expires_at > ?)', array( DB::now() ) )
			->first();

		return array(
			'given'       => (int) ( $by[ self::CREDIT ]['total'] ?? 0 ),
			'given_count' => (int) ( $by[ self::CREDIT ]['n'] ?? 0 ),
			'used'        => max( 0, -( (int) ( $by[ self::DEBIT ]['total'] ?? 0 ) + (int) ( $by[ self::REFUND ]['total'] ?? 0 ) ) ),
			'expired'     => max( 0, -(int) ( $by[ self::EXPIRE ]['total'] ?? 0 ) ),
			'revoked'     => max( 0, -(int) ( $by[ self::REVOKE ]['total'] ?? 0 ) ),
			'outstanding' => (int) ( $open['total'] ?? 0 ),
			'customers'   => (int) ( $open['customers'] ?? 0 ),
		);
	}

	public static function find( int $id ): ?array {
		$row = DB::query( 'wallet_credits', 'c' )
			->leftJoin( 'orders', 'o', 'o.id', '=', 'c.order_id' )
			->select( 'c.*' )
			->selectRaw( 'o.order_number AS order_number' )
			->where( 'c.id', $id )
			->first();
		return null !== $row ? self::format( $row, self::userNames( array( $row['created_by'] ) ) ) : null;
	}

	public static function findByReference( string $origin, string $reference ): ?array {
		$row = self::findRowByReference( $origin, mb_substr( trim( $reference ), 0, 100 ) );
		return null !== $row ? self::find( (int) $row['id'] ) : null;
	}

	/**
	 * Pedidos com saldo usado que deviam ter devolvido (o gancho de cancelamento
	 * falhou ou não rodou): devolve. Para a tarefa diária.
	 *
	 * @return int pedidos acertados
	 */
	public static function reconcile( int $days = 15, int $limit = 200 ): int {
		$since = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		$rows  = DB::query( 'wallet_entries' )
			->select( 'order_id' )
			->selectRaw( 'SUM(amount) AS net' )
			->whereNotNull( 'order_id' )
			->whereIn( 'type', array( self::DEBIT, self::REFUND ) )
			->where( 'created_at', '>=', $since )
			->groupBy( 'order_id' )
			->havingRaw( 'SUM(amount) < 0' )
			->limit( max( 1, min( 1000, $limit ) ) )
			->get();
		$ids = array_map( 'intval', array_column( $rows, 'order_id' ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$fixed = 0;
		foreach ( DB::query( 'orders' )->whereIn( 'id', $ids )->get() as $order ) {
			$id = (int) $order['id'];
			if ( ! empty( $order['merged_into_id'] ) ) {
				$fixed += self::transferOrder( $id, (int) $order['merged_into_id'] ) > 0 ? 1 : 0;
			} elseif ( ! empty( $order['deleted_at'] ) || Orders::isCancelled( $order ) ) {
				$fixed += self::refundOrder( $id, 'Acerto automático' ) > 0 ? 1 : 0;
			}
		}
		return $fixed;
	}

	// ── Formato ─────────────────────────────────────────────────────────────

	/**
	 * Crédito para telas e extensões (datas ISO no fuso da loja).
	 *
	 * @param array<int, string> $names id → nome de quem deu
	 */
	public static function format( array $row, array $names = array() ): array {
		$expiresAt = $row['expires_at'] ?? null;
		$status    = (string) ( $row['status'] ?? self::ACTIVE );
		$expired   = self::EXPIRED === $status || ( self::ACTIVE === $status && null !== $expiresAt && (string) $expiresAt <= DB::now() );
		$by        = isset( $row['created_by'] ) && null !== $row['created_by'] ? (int) $row['created_by'] : null;
		$meta      = DB::json( $row['meta'] ?? null, array() );
		$origin    = (string) ( $row['origin'] ?? '' );

		return array(
			'id'                 => (int) ( $row['id'] ?? 0 ),
			'customer_phone_key' => (string) ( $row['customer_phone_key'] ?? '' ),
			'customer_phone'     => (string) ( $row['customer_phone'] ?? '' ),
			'origin'             => $origin,
			'origin_label'       => Origins::label( $origin ),
			'origin_active'      => Origins::active( $origin ),
			'reference'          => isset( $row['reference'] ) && null !== $row['reference'] ? (string) $row['reference'] : null,
			'amount'             => (int) ( $row['amount'] ?? 0 ),
			'balance'            => $expired ? 0 : (int) ( $row['balance'] ?? 0 ),
			'status'             => $expired ? self::EXPIRED : $status,
			'status_label'       => self::STATUS_LABELS[ $expired ? self::EXPIRED : $status ] ?? $status,
			'reason'             => isset( $row['reason'] ) && null !== $row['reason'] ? (string) $row['reason'] : null,
			'order_id'           => isset( $row['order_id'] ) && null !== $row['order_id'] ? (int) $row['order_id'] : null,
			'order_number'       => isset( $row['order_number'] ) && null !== $row['order_number'] ? (int) $row['order_number'] : null,
			'expires_at'         => Date::iso( null !== $expiresAt ? (string) $expiresAt : null ),
			'closed_at'          => Date::iso( isset( $row['closed_at'] ) && null !== $row['closed_at'] ? (string) $row['closed_at'] : null ),
			'created_by'         => $by,
			'created_by_name'    => null !== $by ? ( $names[ $by ] ?? null ) : null,
			'meta'               => is_array( $meta ) ? $meta : array(),
			'created_at'         => Date::iso( isset( $row['created_at'] ) ? (string) $row['created_at'] : null ),
		);
	}

	/** Movimento do extrato, com o texto pronto para a tela. */
	private static function formatEntry( array $r, array $names ): array {
		$type   = (string) $r['type'];
		$amount = (int) $r['amount'];
		$origin = (string) $r['origin'];
		$order  = null !== $r['order_number'] ? (int) $r['order_number'] : null;
		$note   = null !== $r['note'] && '' !== (string) $r['note'] ? (string) $r['note'] : null;
		$user   = null !== $r['user_id'] ? (int) $r['user_id'] : null;
		if ( self::CREDIT === $type && null === $user && null !== $r['created_by'] ) {
			$user = (int) $r['created_by'];
		}

		switch ( $type ) {
			case self::CREDIT:
				$title = null !== $r['reason'] && '' !== (string) $r['reason'] ? (string) $r['reason'] : Origins::label( $origin );
				break;
			case self::DEBIT:
				$title = null !== $order ? sprintf( 'Usado no pedido #%d', $order ) : 'Usado num pedido';
				break;
			case self::REFUND:
				$title = null !== $order ? sprintf( 'Devolvido do pedido #%d', $order ) : 'Devolvido';
				break;
			case self::EXPIRE:
				$title = 'Venceu';
				break;
			case self::REVOKE:
				$title = 'Revogado';
				break;
			default:
				$title = $type;
		}

		return array(
			'id'           => (int) $r['id'],
			'credit_id'    => (int) $r['credit_id'],
			'type'         => $type,
			'amount'       => $amount,
			'title'        => $title,
			'note'         => $note,
			'origin'       => $origin,
			'origin_label' => Origins::label( $origin ),
			'order_id'     => null !== $r['order_id'] ? (int) $r['order_id'] : ( self::CREDIT === $type && null !== $r['credit_order_id'] ? (int) $r['credit_order_id'] : null ),
			'order_number' => null !== $order ? $order : ( self::CREDIT === $type && null !== $r['credit_order_number'] ? (int) $r['credit_order_number'] : null ),
			'expires_at'   => self::CREDIT === $type ? Date::iso( null !== $r['expires_at'] ? (string) $r['expires_at'] : null ) : null,
			'user_id'      => $user,
			'user_name'    => null !== $user ? ( $names[ $user ] ?? null ) : null,
			'created_at'   => Date::iso( (string) $r['created_at'] ),
		);
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/** Créditos que valem agora (para somar). */
	private static function usableQuery( string $key ): \DropeDelivery\Database\Query {
		$q = DB::query( 'wallet_credits' )
			->where( 'customer_phone_key', $key )
			->where( 'status', self::ACTIVE )
			->where( 'balance', '>', 0 )
			->whereRaw( '(expires_at IS NULL OR expires_at > ?)', array( DB::now() ) );
		$inactive = Origins::inactive();
		if ( ! empty( $inactive ) ) {
			$q->whereIn( 'origin', $inactive, true );
		}
		return $q;
	}

	/**
	 * Créditos que valem, travados, na ordem de uso (vence primeiro → sem vencimento).
	 *
	 * Ordem das travas, a mesma em todo o razão: pedido (quando houver) → créditos
	 * pela chave primária, do id menor ao maior → movimentos (só INSERT). Os
	 * créditos são achados numa leitura sem trava e travados pelo id: travar pelo
	 * índice do telefone seguraria o "vão" do índice, e a devolução (que muda a
	 * situação do crédito de "usado" para "disponível") esperaria o pedido novo
	 * enquanto o pedido novo espera a devolução (deadlock).
	 *
	 * @return list<array>
	 */
	private static function lockUsable( string $key ): array {
		$ids = array_map( 'intval', self::usableQuery( $key )->orderBy( 'id' )->pluck( 'id' ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$rows = self::lockCredits( $ids );

		// Confere de novo com a linha travada: a leitura travada vê o que outro pedido acabou de gravar.
		$now      = DB::now();
		$inactive = Origins::inactive();
		$rows     = array_values(
			array_filter(
				$rows,
				static fn ( array $r ): bool => self::ACTIVE === (string) $r['status']
					&& (int) $r['balance'] > 0
					&& ( null === $r['expires_at'] || (string) $r['expires_at'] > $now )
					&& ! in_array( (string) $r['origin'], $inactive, true )
			)
		);
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$ae = null === $a['expires_at'] ? '9999-12-31 23:59:59' : (string) $a['expires_at'];
				$be = null === $b['expires_at'] ? '9999-12-31 23:59:59' : (string) $b['expires_at'];
				return array( $ae, (string) $a['created_at'], (int) $a['id'] ) <=> array( $be, (string) $b['created_at'], (int) $b['id'] );
			}
		);
		return $rows;
	}

	/**
	 * Trava créditos pela chave primária, do id menor ao maior (só a linha, sem "vão").
	 *
	 * @param int[] $ids
	 * @return list<array>
	 */
	private static function lockCredits( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		sort( $ids );
		return DB::query( 'wallet_credits' )->whereIn( 'id', $ids )->orderBy( 'id' )->lockForUpdate()->get();
	}

	/**
	 * [credit_id => centavos que o pedido usou e ainda não voltaram].
	 *
	 * Sem trava (o normal): quem chama já travou a linha do pedido, e todo
	 * movimento de um pedido existente passa por essa trava. Com $lock (chamada
	 * dentro de outra transação, que pode ter uma "foto" antiga do banco), a
	 * leitura travada vê o que outra transação acabou de gravar.
	 */
	private static function outstanding( int $orderId, bool $lock = false ): array {
		$q = DB::query( 'wallet_entries' )
			->select( 'credit_id', 'amount' )
			->where( 'order_id', $orderId )
			->whereIn( 'type', array( self::DEBIT, self::REFUND ) );
		if ( $lock ) {
			$q->lockForUpdate();
		}
		$net = array();
		foreach ( $q->get() as $row ) {
			$id         = (int) $row['credit_id'];
			$net[ $id ] = ( $net[ $id ] ?? 0 ) + (int) $row['amount'];
		}
		$out = array();
		foreach ( $net as $id => $sum ) {
			if ( $sum < 0 ) {
				$out[ $id ] = -$sum;
			}
		}
		return $out;
	}

	private static function entry( int $creditId, string $type, int $amount, ?int $orderId, ?int $userId, ?string $note ): void {
		DB::query( 'wallet_entries' )->insert(
			array(
				'credit_id'  => $creditId,
				'type'       => $type,
				'amount'     => $amount,
				'order_id'   => $orderId,
				'user_id'    => $userId,
				'note'       => null !== $note ? mb_substr( $note, 0, 190 ) : null,
				'created_at' => DB::now(),
			)
		);
	}

	private static function findRowByReference( string $origin, string $reference, bool $lock = false ): ?array {
		if ( '' === $reference ) {
			return null;
		}
		if ( $lock ) {
			// Chave única (origem, referência): trava só a linha que existe.
			$row = DB::query( 'wallet_credits' )->where( 'origin', $origin )->where( 'reference', $reference )->lockForUpdate()->first();
			if ( null === $row ) {
				return null;
			}
			$row['order_number'] = null !== $row['order_id'] ? DB::query( 'orders' )->where( 'id', (int) $row['order_id'] )->value( 'order_number' ) : null;
			return $row;
		}
		return DB::query( 'wallet_credits', 'c' )
			->leftJoin( 'orders', 'o', 'o.id', '=', 'c.order_id' )
			->select( 'c.*' )
			->selectRaw( 'o.order_number AS order_number' )
			->where( 'c.origin', $origin )
			->where( 'c.reference', $reference )
			->first();
	}

	/** INSERT que devolve null se a origem + referência já existe (outra requisição ganhou). */
	private static function insertOnce( array $data ): ?int {
		$cols = array();
		$vals = array();
		foreach ( $data as $column => $value ) {
			$cols[] = DB::identifier( (string) $column );
			$vals[] = DB::literal( $value );
		}
		$wpdb = DB::wpdb();
		$prev = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- valores escapados por DB::literal.
		$ok    = $wpdb->query( sprintf( 'INSERT INTO `%s` (%s) VALUES (%s)', DB::table( 'wallet_credits' ), implode( ', ', $cols ), implode( ', ', $vals ) ) );
		$error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		if ( false === $ok || '' !== $error ) {
			if ( false !== stripos( $error, 'Duplicate' ) ) {
				return null;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new DatabaseException( 'Erro no banco de dados: ' . $error );
		}
		return (int) $wpdb->insert_id;
	}

	/** Validade: expires_in_days (dias a partir de agora) ou expires_at (sem fuso = horário da loja). */
	private static function expiresAt( array $args ): ?string {
		if ( isset( $args['expires_in_days'] ) && null !== $args['expires_in_days'] && '' !== $args['expires_in_days'] ) {
			$days = is_numeric( $args['expires_in_days'] ) ? (int) $args['expires_in_days'] : 0;
			if ( $days < 1 || $days > self::MAX_DAYS ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
				throw new \InvalidArgumentException( sprintf( 'A validade precisa ser de 1 a %d dias.', self::MAX_DAYS ) );
			}
			return gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
		}
		$value = $args['expires_at'] ?? null;
		if ( null === $value || '' === $value ) {
			return null;
		}
		$utc = $value instanceof \DateTimeInterface || is_string( $value ) ? Date::toDb( $value ) : null;
		if ( null === $utc ) {
			throw new \InvalidArgumentException( 'Data de validade inválida.' );
		}
		if ( $utc <= DB::now() ) {
			throw new \InvalidArgumentException( 'A validade precisa ser uma data futura.' );
		}
		if ( $utc > gmdate( 'Y-m-d H:i:s', time() + self::MAX_DAYS * DAY_IN_SECONDS ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new \InvalidArgumentException( sprintf( 'A validade pode ser de até %d dias.', self::MAX_DAYS ) );
		}
		return $utc;
	}

	/**
	 * Nomes de usuários (uma consulta).
	 *
	 * @param array<int|string|null> $ids
	 * @return array<int, string>
	 */
	private static function userNames( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$out = array();
		foreach ( get_users(
			array(
				'include' => $ids,
				'fields'  => array( 'ID', 'display_name' ),
			)
		) as $user ) {
			$out[ (int) $user->ID ] = (string) $user->display_name;
		}
		return $out;
	}
}
