<?php
/**
 * Apagar os dados pessoais de um cliente (LGPD): a parte do núcleo, usada
 * pelo WordPress (page(), uma chamada por página), e o apagar completo do
 * painel (run(): PRO e extensões primeiro, núcleo por último).
 *
 * Decisões do dono (17/12/2026, docs/wporg-revisao.md §6):
 *  - sai: a ficha, os endereços, os cupons pessoais (sem o telefone e
 *    desligados), os créditos sem saldo e as tarefas da fila que levariam o
 *    telefone;
 *  - fica, sem os dados da pessoa: o pedido (itens, valores, datas e forma de
 *    pagamento: contabilidade e obrigação legal, LGPD art. 16);
 *  - fica com o telefone: o crédito com saldo (o dinheiro é do cliente; sai
 *    sozinho quando acaba ou vence, sweep()) e a saída das promoções (para
 *    continuar respeitando o pedido).
 *
 * Com pedido em andamento nada sai: a loja ainda precisa do endereço.
 * Nenhuma chamada externa: a API do Drope CRM não apaga contato, então a
 * mensagem pede para apagar por lá.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers;

use DropeDelivery\Core\Cache;
use DropeDelivery\Database\DB;
use DropeDelivery\Orders\OrderService;
use DropeDelivery\Support\Money;
use DropeDelivery\Wallet\Ledger;

defined( 'ABSPATH' ) || exit;

final class Erasure {

	public const FROM_WORDPRESS = 'wordpress';
	public const FROM_PANEL     = 'panel';

	/** Evento na linha do tempo de cada pedido anonimizado. */
	public const EVENT = 'privacy_erased';

	/** Registro de que foi feito (sem nenhum dado da pessoa): os últimos LOG_MAX. */
	public const LOG      = 'drope_delivery_privacy_log';
	private const LOG_MAX = 200;

	/** Marca no meta do crédito que ficou: sai quando acabar ou vencer. */
	public const CREDIT_MARK = 'privacy_erased_at';

	/** Tempo do apagar do painel: passou disso, para no meio e pede para continuar. */
	private const PANEL_SECONDS = 20;

	// ── Painel ──────────────────────────────────────────────────────────────

	/**
	 * O que vai sair e o que vai ficar, para a confirmação do painel.
	 *
	 * @return array{orders: int, open_orders: string[], addresses: int, coupons: int, balance: int, opted_out: bool, crm: bool, others: array, missing: string[]}
	 */
	public static function preview( array $subject ): array {
		$others = array();
		foreach ( Privacy::handlers() as $handler ) {
			$count = null !== $handler['count'] && null !== $handler['erase'] ? (int) call_user_func( $handler['count'], $subject ) : 0;
			if ( $count > 0 ) {
				$others[] = array(
					'name'  => $handler['name'],
					'count' => $count,
				);
			}
		}
		return array(
			'orders'      => Privacy::ordersQuery( $subject )->count(),
			'open_orders' => Privacy::openOrders( $subject ),
			'addresses'   => DB::query( 'customer_addresses' )->whereIn( 'customer_id', $subject['customer_ids'] )->whereNull( 'deleted_at' )->count(),
			'coupons'     => DB::query( 'coupons' )->whereIn( 'customer_phone', $subject['phones'] )->whereNull( 'deleted_at' )->count(),
			'balance'     => (int) self::creditsWithBalance( $subject['phone_keys'] )->sum( 'balance' ),
			'opted_out'   => self::optedOut( $subject['phone_keys'] ),
			'crm'         => self::sentToCrm( $subject['customer_ids'] ),
			'others'      => $others,
			// Sem nada nos outros, dá para saber se o plugin excluído deixou algo deste cliente.
			'missing'     => empty( $others ) ? Privacy::leftBehind( $subject ) : Privacy::missing(),
		);
	}

	/**
	 * Apaga tudo de uma vez (painel). Quem guarda dado fora do núcleo vem
	 * antes; se algum falhar ou o tempo acabar, a ficha fica e dá para repetir.
	 *
	 * @return array{done: bool, blocked: string[], error: string, orders: int, balance: int, messages: string[]}
	 */
	public static function run( array $subject, ?int $userId = null ): array {
		$out = array(
			'done'     => false,
			'blocked'  => Privacy::openOrders( $subject ),
			'error'    => '',
			'orders'   => 0,
			'balance'  => 0,
			'messages' => array(),
		);
		if ( ! empty( $out['blocked'] ) ) {
			return $out;
		}
		$until   = microtime( true ) + self::PANEL_SECONDS;
		$removed = array();

		foreach ( Privacy::handlers() as $id => $handler ) {
			if ( null === $handler['erase'] ) {
				continue;
			}
			$page = 0;
			do {
				try {
					$result = (array) call_user_func( $handler['erase'], $subject, ++$page );
				} catch ( \Throwable $e ) {
					$out['error'] = sprintf( 'Não deu para apagar os dados de “%s”. Nada foi tirado da ficha: tente de novo.', $handler['name'] );
					self::report( $id, $e );
					return $out;
				}
				$removed[ $id ]  = ( $removed[ $id ] ?? 0 ) + (int) ( $result['items_removed'] ?? 0 );
				$out['messages'] = array_merge( $out['messages'], array_map( 'strval', (array) ( $result['messages'] ?? array() ) ) );
				$finished        = ! array_key_exists( 'done', $result ) || (bool) $result['done'];
				if ( ! $finished && microtime( true ) > $until ) {
					return $out;
				}
			} while ( ! $finished );
		}

		do {
			$result = self::page( $subject, self::FROM_PANEL, $userId, array_filter( $removed ) );
			if ( ! $result['done'] && microtime( true ) > $until ) {
				return $out;
			}
		} while ( ! $result['done'] );

		$out['done']     = empty( $result['blocked'] );
		$out['blocked']  = $result['blocked'];
		$out['orders']   = $result['orders'];
		$out['balance']  = $result['balance'];
		$out['messages'] = array_values( array_unique( array_merge( $out['messages'], $result['messages'] ) ) );
		return $out;
	}

	// ── Núcleo, página por página ───────────────────────────────────────────

	/**
	 * Uma página: 50 pedidos e, quando não sobra nenhum, o resto. Pedido já
	 * anonimizado não volta na busca, então cada chamada pega os que faltam.
	 *
	 * @param array $removed o que o PRO e as extensões já apagaram (id => quantidade), para o registro
	 * @return array{items_removed: int, items_retained: int, messages: string[], done: bool, blocked: string[], orders: int, balance: int}
	 */
	public static function page( array $subject, string $source, ?int $userId = null, array $removed = array() ): array {
		$userId = $userId ?? ( get_current_user_id() ?: null );
		$result = array(
			'items_removed'  => 0,
			'items_retained' => 0,
			'messages'       => array(),
			'done'           => false,
			'blocked'        => Privacy::openOrders( $subject ),
			'orders'         => 0,
			'balance'        => 0,
		);

		if ( empty( $result['blocked'] ) ) {
			$result['items_removed'] = self::anonymizeOrders( $subject, $userId );
			self::tally( $subject, $result['items_removed'] );
			if ( $result['items_removed'] >= Privacy::ORDERS_PER_PAGE ) {
				return $result;
			}
			$final = self::finish( $subject );
			if ( null === $final ) {
				// Pedido novo no meio do caminho: a próxima chamada vê se ele está em andamento.
				$result['blocked'] = Privacy::openOrders( $subject );
				if ( empty( $result['blocked'] ) ) {
					return $result;
				}
			}
		}
		if ( ! empty( $result['blocked'] ) ) {
			$result['done']           = true;
			$result['items_retained'] = 1;
			$result['messages'][]     = self::openMessage( $result['blocked'] );
			return $result;
		}

		$result['done']            = true;
		$result['orders']          = self::tally( $subject, 0, true );
		$result['balance']         = $final['balance'];
		$result['items_removed']  += $final['removed'];
		$result['items_retained']  = $result['orders'] + $final['credits_kept'] + ( $final['opted_out'] ? 1 : 0 );
		$result['messages']        = self::messages( $result['orders'], $final, Privacy::leftBehind( $subject ) );
		self::record( $subject, $source, $userId, $result, $final, $removed );
		return $result;
	}

	/** "O cliente tem 2 pedidos em andamento (#12, #13)…" */
	public static function openMessage( array $open ): string {
		return 1 === count( $open )
			? sprintf( 'O cliente tem um pedido em andamento (%s): os dados dele ficam guardados até lá. Termine ou cancele o pedido e apague de novo.', $open[0] )
			: sprintf( 'O cliente tem %1$d pedidos em andamento (%2$s): os dados dele ficam guardados até lá. Termine ou cancele os pedidos e apague de novo.', count( $open ), implode( ', ', $open ) );
	}

	/** Plugin excluído (as tabelas ficam) ou sem privacy.php, e com dados deste cliente: Privacy::leftBehind(). */
	public static function leftMessage( array $names ): string {
		return 1 === count( $names )
			? sprintf( 'Não deu para apagar o que o plugin %s guardou deste cliente: ele foi excluído ou está numa versão antiga, e os dados ficaram no banco.', $names[0] )
			: sprintf( 'Não deu para apagar o que estes plugins guardaram deste cliente: %s. Eles foram excluídos ou estão numa versão antiga, e os dados ficaram no banco.', implode( ', ', $names ) );
	}

	/** Os próximos pedidos (até 50), sem os dados da pessoa. Devolve quantos. */
	private static function anonymizeOrders( array $subject, ?int $userId ): int {
		return (int) DB::transaction(
			static function () use ( $subject, $userId ): int {
				// Cliente antes dos pedidos, a ordem de trava de um pedido novo.
				DB::query( 'customers' )->whereIn( 'id', $subject['customer_ids'] )->lockForUpdate()->get();
				$rows = Privacy::ordersQuery( $subject )->select( 'id', 'meta' )->orderBy( 'id' )->limit( Privacy::ORDERS_PER_PAGE )->lockForUpdate()->get();
				if ( empty( $rows ) ) {
					return 0;
				}
				$ids = array_map( static fn ( array $o ): int => (int) $o['id'], $rows );

				foreach ( $rows as $row ) {
					$meta = Scrubber::json( $row['meta'], $subject );
					if ( null !== $meta && $meta !== $row['meta'] ) {
						DB::query( 'orders' )->where( 'id', (int) $row['id'] )->update( array( 'meta' => $meta ) );
					}
				}
				DB::query( 'orders' )->whereIn( 'id', $ids )->update(
					array(
						'customer_id'        => null,
						'customer_name'      => Privacy::REMOVED_NAME,
						'customer_phone'     => '',
						'customer_phone_key' => '',
						'device_id'          => null,
						'address'            => null,
						'observations'       => null,
						'tracking'           => null,
						'cancel_reason'      => null,
						'updated_at'         => DB::now(),
					)
				);
				DB::query( 'order_items' )->whereIn( 'order_id', $ids )->whereNotNull( 'observations' )->update( array( 'observations' => null ) );
				self::cleanTimeline( $ids, $subject );

				foreach ( $ids as $id ) {
					OrderService::addEvent( $id, self::EVENT, 'Dados pessoais do cliente apagados a pedido dele (LGPD)', array(), $userId );
				}
				return count( $ids );
			}
		);
	}

	/** Linha do tempo e histórico de etapas dos pedidos: fica o que aconteceu, sai quem é a pessoa. */
	private static function cleanTimeline( array $orderIds, array $subject ): void {
		foreach ( DB::query( 'order_events' )->select( 'id', 'action', 'description', 'meta' )->whereIn( 'order_id', $orderIds )->get() as $event ) {
			$old  = array(
				'description' => (string) $event['description'],
				'meta'        => $event['meta'],
			);
			$new  = array(
				'description' => Scrubber::text( self::withoutAddress( $old['description'], $event['meta'] ), $subject ),
				'meta'        => Scrubber::json( $event['meta'], $subject ),
			);
			// Estes dois são o próprio dado (também um telefone antigo, que a ficha já não tem).
			if ( 'phone_updated' === $event['action'] ) {
				$new = array(
					'description' => 'Telefone alterado',
					'meta'        => null,
				);
			} elseif ( 'notes_added' === $event['action'] ) {
				$new['description'] = 'Observação adicionada';
			}
			if ( $new !== $old ) {
				$new['description'] = mb_substr( $new['description'], 0, 500 );
				DB::query( 'order_events' )->where( 'id', (int) $event['id'] )->update( $new );
			}
		}
		foreach ( DB::query( 'order_status_history' )->select( 'id', 'notes' )->whereIn( 'order_id', $orderIds )->whereNotNull( 'notes' )->get() as $row ) {
			$notes = Scrubber::text( (string) $row['notes'], $subject );
			if ( $notes !== (string) $row['notes'] ) {
				DB::query( 'order_status_history' )->where( 'id', (int) $row['id'] )->update( array( 'notes' => mb_substr( $notes, 0, 500 ) ) );
			}
		}
	}

	/**
	 * "Endereço: Rua X, 10 - Centro; taxa de entrega de…" → "Endereço
	 * alterado; taxa de entrega de…". O meta do evento traz o endereço escrito
	 * igual; a segunda expressão é para o texto cortado pelo tamanho da coluna.
	 *
	 * @param mixed $meta JSON do evento
	 */
	private static function withoutAddress( string $text, $meta ): string {
		$line = DB::json( $meta, array() )['after']['address'] ?? null;
		if ( is_string( $line ) && '' !== $line ) {
			$text = (string) preg_replace( '/(endereço): ' . preg_quote( $line, '/' ) . '/iu', '$1 alterado', $text );
		}
		return (string) preg_replace( '/(endereço): .*?(?=; taxa de entrega de |\. Total de |$)/iu', '$1 alterado', $text );
	}

	/**
	 * Depois dos pedidos: cupons, créditos sem saldo, fila, importador,
	 * endereços e ficha. null = entrou um pedido novo no meio (nada mudou).
	 *
	 * @return array{removed: int, coupons: int, credits_kept: int, balance: int, opted_out: bool, crm: bool}|null
	 */
	private static function finish( array $subject ): ?array {
		$keys   = $subject['phone_keys'];
		$result = DB::transaction(
			static function () use ( $subject, $keys ): ?array {
				// Pedido novo do mesmo cliente espera esta trava (upsertFromOrder).
				DB::query( 'customers' )->whereIn( 'id', $subject['customer_ids'] )->lockForUpdate()->get();
				if ( Privacy::ordersQuery( $subject )->exists() ) {
					return null;
				}
				$crm     = self::sentToCrm( $subject['customer_ids'] );
				$coupons = self::cleanCoupons( $subject );
				$kept    = self::cleanCredits( $subject );

				// Voltou a aceitar promoções: não há pedido a respeitar, só o telefone guardado.
				$removed  = DB::query( 'marketing_opt_outs' )->whereIn( 'phone_key', $keys )->whereNull( 'opted_out_at' )->delete();
				$removed += DB::query( 'import_map' )->where( 'kind', 'customer' )->whereIn( 'legacy_id', $keys )->delete();
				$removed += DB::query( 'customer_addresses' )->whereIn( 'customer_id', $subject['customer_ids'] )->delete();
				$removed += DB::query( 'customers' )->whereIn( 'id', $subject['customer_ids'] )->delete();
				return array(
					'removed'      => $removed + $coupons + $kept['removed'],
					'coupons'      => $coupons,
					'credits_kept' => $kept['kept'],
					'balance'      => $kept['balance'],
					'opted_out'    => self::optedOut( $keys ),
					'crm'          => $crm,
				);
			}
		);
		if ( null !== $result ) {
			$result['removed'] += self::cleanQueue( $subject );
			self::cleanCache( $subject );
			if ( $result['coupons'] > 0 ) {
				Cache::bump( 'coupons' );
			}
		}
		return $result;
	}

	/**
	 * Caches do plugin (transients) que ainda citam o cliente, como os "melhores
	 * clientes" dos relatórios do PRO: vencem em minutos, mas a linha ficaria no
	 * banco até a limpeza diária do WordPress. Em cache de objetos, só vencem.
	 */
	private static function cleanCache( array $subject ): void {
		global $wpdb;
		$pattern = Scrubber::pattern( $subject, true );
		if ( '' === $pattern || wp_using_ext_object_cache() ) {
			return;
		}
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value REGEXP %s", $wpdb->esc_like( '_transient_drope_' ) . '%', $pattern ) );
		foreach ( $names as $name ) {
			delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
		}
	}

	/**
	 * Cupom só deste cliente (prêmio) ou do código de indicação dele: sem o
	 * telefone qualquer um usaria, então também é desligado. O uso continua
	 * contado, sem dizer de quem foi.
	 */
	private static function cleanCoupons( array $subject ): int {
		$count = 0;
		foreach ( array( 'customer_phone', 'referrer_phone' ) as $column ) {
			foreach ( DB::query( 'coupons' )->select( 'id', 'description' )->whereIn( $column, array_merge( $subject['phones'], $subject['phone_keys'] ) )->get() as $row ) {
				DB::query( 'coupons' )->where( 'id', (int) $row['id'] )->update(
					array(
						$column       => null,
						'is_active'   => 0,
						'description' => null !== $row['description'] ? mb_substr( Scrubber::text( (string) $row['description'], $subject ), 0, 255 ) : null,
						'updated_at'  => DB::now(),
					)
				);
				++$count;
			}
		}
		DB::query( 'coupon_usages' )->whereIn( 'customer_phone_key', $subject['phone_keys'] )->update( array( 'customer_phone_key' => '' ) );
		return $count;
	}

	/**
	 * Crédito com saldo fica com o telefone (marcado para sair quando fechar) e
	 * sem o nome no motivo; os outros saem, com os movimentos antes.
	 *
	 * @return array{kept: int, balance: int, removed: int}
	 */
	private static function cleanCredits( array $subject ): array {
		$out  = array(
			'kept'    => 0,
			'balance' => 0,
			'removed' => 0,
		);
		$drop = array();
		foreach ( DB::query( 'wallet_credits' )->select( 'id', 'status', 'balance', 'reason', 'meta' )->whereIn( 'customer_phone_key', $subject['phone_keys'] )->lockForUpdate()->get() as $credit ) {
			if ( Ledger::ACTIVE !== $credit['status'] || (int) $credit['balance'] <= 0 ) {
				$drop[] = (int) $credit['id'];
				continue;
			}
			$meta                      = (array) DB::json( $credit['meta'], array() );
			$meta[ self::CREDIT_MARK ] = DB::now();
			DB::query( 'wallet_credits' )->where( 'id', (int) $credit['id'] )->update(
				array(
					'reason' => null !== $credit['reason'] ? mb_substr( Scrubber::text( (string) $credit['reason'], $subject ), 0, 190 ) : null,
					'meta'   => wp_json_encode( $meta ),
				)
			);
			foreach ( DB::query( 'wallet_entries' )->select( 'id', 'note' )->where( 'credit_id', (int) $credit['id'] )->whereNotNull( 'note' )->get() as $entry ) {
				$note = mb_substr( Scrubber::text( (string) $entry['note'], $subject ), 0, 190 );
				if ( $note !== (string) $entry['note'] ) {
					DB::query( 'wallet_entries' )->where( 'id', (int) $entry['id'] )->update( array( 'note' => $note ) );
				}
			}
			++$out['kept'];
			$out['balance'] += (int) $credit['balance'];
		}
		$out['removed'] = self::dropCredits( $drop );
		return $out;
	}

	private static function dropCredits( array $ids ): int {
		if ( empty( $ids ) ) {
			return 0;
		}
		DB::query( 'wallet_entries' )->whereIn( 'credit_id', $ids )->delete();
		return DB::query( 'wallet_credits' )->whereIn( 'id', $ids )->delete();
	}

	/** Tarefas que ainda não rodaram (ou falharam) e levariam o telefone ou o e-mail, ex.: contato para o Drope CRM. */
	private static function cleanQueue( array $subject ): int {
		$pattern = Scrubber::pattern( $subject );
		if ( '' === $pattern ) {
			return 0;
		}
		return DB::query( 'jobs' )
			->whereRaw( 'payload REGEXP ?', array( $pattern ) )
			->whereRaw( 'locked_until IS NULL OR locked_until < ?', array( DB::now() ) )
			->delete();
	}

	/**
	 * Tarefa diária: o crédito que ficou de um cliente apagado e já foi usado,
	 * venceu ou foi tirado não tem mais por que guardar o telefone.
	 */
	public static function sweep(): int {
		return DB::transaction(
			static fn (): int => self::dropCredits(
				array_map(
					'intval',
					DB::query( 'wallet_credits' )
						->whereLike( 'meta', self::CREDIT_MARK )
						->where( static fn ( $q ) => $q->where( 'status', '!=', Ledger::ACTIVE )->orWhere( 'balance', '<=', 0 ) )
						->orderBy( 'id' )
						->limit( 500 )
						->lockForUpdate()
						->pluck( 'id' )
				)
			)
		);
	}

	// ── O que fica e o registro ─────────────────────────────────────────────

	private static function creditsWithBalance( array $keys ) {
		return DB::query( 'wallet_credits' )->whereIn( 'customer_phone_key', $keys )->where( 'status', Ledger::ACTIVE )->where( 'balance', '>', 0 );
	}

	private static function optedOut( array $keys ): bool {
		return DB::query( 'marketing_opt_outs' )->whereIn( 'phone_key', $keys )->whereNotNull( 'opted_out_at' )->exists();
	}

	private static function sentToCrm( array $customerIds ): bool {
		return DB::query( 'customers' )->whereIn( 'id', $customerIds )->whereNotNull( 'crm_synced_at' )->exists();
	}

	/** O que ficou e por quê (mensagens do WordPress e do painel). */
	private static function messages( int $orders, array $final, array $left ): array {
		$out = array();
		if ( $orders > 0 ) {
			$out[] = ( 1 === $orders ? 'Um pedido ficou' : sprintf( '%d pedidos ficaram', $orders ) )
				. ' sem o nome, o telefone, o endereço e as observações do cliente. Os itens, os valores, as datas e a forma de pagamento foram mantidos para a contabilidade e as obrigações legais da loja (LGPD, art. 16).';
		}
		if ( $final['balance'] > 0 ) {
			$out[] = sprintf( 'O saldo de %s foi mantido, porque o dinheiro é do cliente: ele continua ligado ao telefone até ser usado ou vencer.', Money::format( $final['balance'] ) );
		}
		if ( $final['opted_out'] ) {
			$out[] = 'O pedido do cliente para não receber promoções foi mantido, para a loja continuar respeitando.';
		}
		if ( $final['crm'] ) {
			$out[] = 'O contato deste cliente foi enviado ao Drope CRM: apague-o também por lá.';
		}
		if ( ! empty( $left ) ) {
			$out[] = self::leftMessage( $left );
		}
		return $out;
	}

	/**
	 * Pedidos anonimizados até agora (o WordPress faz uma página por
	 * requisição). Um contador que vence, e não uma marca nos pedidos: ela
	 * deixaria os pedidos da mesma pessoa ligados entre si para sempre.
	 */
	private static function tally( array $subject, int $add, bool $close = false ): int {
		$who   = empty( $subject['customer_ids'] ) ? $subject['phone_keys'] : $subject['customer_ids'];
		$key   = 'drope_delivery_erase_' . substr( hash_hmac( 'sha256', (string) wp_json_encode( $who ), wp_salt( 'auth' ) ), 0, 20 );
		$total = (int) get_transient( $key ) + $add;
		if ( $close ) {
			delete_transient( $key );
		} elseif ( $add > 0 ) {
			set_transient( $key, $total, DAY_IN_SECONDS );
		}
		return $total;
	}

	private static function record( array $subject, string $source, ?int $userId, array $result, array $final, array $removed ): void {
		$summary = array(
			'at'        => DB::now(),
			'source'    => $source,
			'user_id'   => $userId,
			'customers' => $subject['customer_ids'],
			'orders'    => $result['orders'],
			'balance'   => $final['balance'],
			'opted_out' => $final['opted_out'],
			'others'    => $removed,
		);
		$log     = get_option( self::LOG );
		$log     = is_array( $log ) ? $log : array();
		$log[]   = $summary;
		update_option( self::LOG, array_slice( $log, -self::LOG_MAX ), false );

		/**
		 * Dados pessoais de um cliente apagados (depois do commit), pelo painel
		 * ou pelo WordPress. Sem nenhum dado da pessoa.
		 *
		 * @param array $summary {at, source: panel|wordpress, user_id, customers: int[] (ids das fichas apagadas), orders, balance, opted_out, others: id => registros}
		 */
		do_action( 'drope_delivery_customer_erased', $summary );
	}

	private static function report( string $id, \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DROPE Delivery] Apagar dados pessoais (' . $id . '): ' . $e->getMessage() );
		}
	}
}
