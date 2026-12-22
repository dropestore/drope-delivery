<?php
/**
 * Juntar pedidos (gestor de pedidos): os itens de um pedido do MESMO cliente
 * passam para outro, que fica com uma taxa de entrega só; o pedido de origem
 * sai das listas (merged_into_id + deleted_at), guardando para onde foi.
 * Porte do OrderMergeService do SaaS (mesmas regras e mensagens).
 *
 * Regras:
 *  - mesmo cliente (mesma chave de telefone, com ou sem o 9), pedidos diferentes;
 *  - nenhum dos dois saiu para entrega, terminou ou foi cancelado;
 *  - nenhum dos dois foi pago (o pagamento ficaria com o valor errado);
 *  - os dois têm itens gravados;
 *  - mesma mesa e mesmo horário de agendamento, quando houver;
 *  - fica o tipo, o endereço, a taxa de entrega, o pagamento e o entregador
 *    do pedido que recebe; o desconto do outro é somado.
 *
 * Ganchos (depois do commit): drope_delivery_order_updated (pedido que
 * recebeu), drope_delivery_order_deleted (o que saiu, com merged_into_id) e
 * drope_delivery_orders_merged (int $targetId, int $sourceId, array $target).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Database\DB;
use DropeDelivery\Realtime\Pulse;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\ValidationException;
use DropeDelivery\Wallet\Identity;

defined( 'ABSPATH' ) || exit;

final class OrderMerge {

	/** Só pedidos destes últimos dias aparecem para juntar. */
	public const WINDOW_DAYS = 2;
	public const LIMIT       = 30;

	/**
	 * Pedidos do mesmo cliente que aparecem na janela "Juntar pedidos", cada
	 * um com o motivo de não poder (problem = null: pode).
	 */
	public static function candidates( array $target ): array {
		$key = (string) ( $target['customer_phone_key'] ?? '' );
		if ( strlen( $key ) < 10 ) {
			return array();
		}

		$rows = PanelOrders::visible()
			->where( 'customer_phone_key', $key )
			->where( 'id', '!=', (int) $target['id'] )
			->where( 'created_at', '>=', gmdate( 'Y-m-d H:i:s', time() - self::WINDOW_DAYS * DAY_IN_SECONDS ) )
			->orderBy( 'created_at', 'desc' )
			->limit( self::LIMIT )
			->get();
		$rows = array_values( array_filter( $rows, static fn ( array $r ): bool => ! Orders::isClosed( $r ) ) );
		if ( empty( $rows ) ) {
			return array();
		}

		$ids   = array_map( static fn ( array $r ): int => (int) $r['id'], $rows );
		$items = Orders::itemsFor( array_merge( $ids, array( (int) $target['id'] ) ) );
		$has   = ! empty( $items[ (int) $target['id'] ] );

		return array_map(
			static function ( array $o ) use ( $target, $items, $has ): array {
				$status = Statuses::find( (int) $o['status_id'] );
				$lines  = array_map( array( Orders::class, 'formatItem' ), $items[ (int) $o['id'] ] ?? array() );
				return array(
					'id'             => (int) $o['id'],
					'order_number'   => (int) $o['order_number'],
					// Nome diferente com o mesmo telefone: a janela avisa antes de juntar pedidos de duas pessoas.
					'other_name'     => self::fold( $o['customer_name'] ) !== self::fold( $target['customer_name'] ) ? (string) $o['customer_name'] : null,
					'created_at'     => Date::iso( $o['created_at'] ),
					'status'         => $status['name'] ?? null,
					'status_color'   => $status['color'] ?? null,
					'order_type'     => (string) $o['order_type'],
					'payment_method' => (string) $o['payment_method'],
					'payment_status' => (string) $o['payment_status'],
					'subtotal'       => (int) $o['subtotal'],
					'delivery_fee'   => (int) $o['delivery_fee'],
					'discount'       => (int) $o['discount'],
					'total'          => (int) $o['total'],
					'items'          => array_map(
						static fn ( array $l ): array => array(
							'quantity' => (int) $l['quantity'],
							'name'     => (string) $l['product_name'],
							'extras'   => array_values( array_filter( array_map( static fn ( $e ) => is_array( $e ) ? (string) ( $e['name'] ?? '' ) : '', (array) $l['extras_snapshot'] ) ) ),
						),
						$lines
					),
					'problem'        => self::problem( $target, $o, $has, ! empty( $lines ) ),
				);
			},
			$rows
		);
	}

	/**
	 * Os dois pedidos saíram do mesmo aparelho? O telefone é só digitado: quem pede com o número de outra pessoa
	 * (ou com um número que mudou de dono) não pode receber o link do pedido dela porque a loja juntou os dois.
	 * O device_id é um uuid guardado no navegador e nunca sai numa resposta pública.
	 */
	public static function sameDevice( array $a, array $b ): bool {
		$device = Identity::device( $a['device_id'] ?? null );
		return '' !== $device && hash_equals( $device, Identity::device( $b['device_id'] ?? null ) );
	}

	private static function fold( $name ): string {
		return remove_accents( mb_strtolower( trim( (string) $name ) ) );
	}

	/** Por que não dá para juntar $source em $target (null = dá). */
	public static function problem( array $target, array $source, bool $targetHasItems, bool $sourceHasItems ): ?string {
		if ( (int) $target['id'] === (int) $source['id'] ) {
			return 'É o mesmo pedido.';
		}
		foreach ( array( $target, $source ) as $o ) {
			if ( ! empty( $o['deleted_at'] ) || ! empty( $o['merged_into_id'] ) ) {
				return 'Pedido não encontrado.';
			}
		}
		$key = (string) ( $target['customer_phone_key'] ?? '' );
		if ( strlen( $key ) < 10 || (string) ( $source['customer_phone_key'] ?? '' ) !== $key ) {
			return 'Só dá para juntar pedidos do mesmo cliente.';
		}
		foreach ( array( $target, $source ) as $o ) {
			$s      = Statuses::find( (int) $o['status_id'] );
			$number = (int) $o['order_number'];
			if ( ( null !== $s && $s['is_cancellation'] ) || ! empty( $o['cancelled_at'] ) ) {
				return sprintf( 'O pedido #%d foi cancelado.', $number );
			}
			if ( null !== $s && $s['is_terminal'] ) {
				return sprintf( 'O pedido #%d já foi finalizado.', $number );
			}
			if ( null !== $s && $s['is_in_delivery'] ) {
				return sprintf( 'O pedido #%d já saiu para entrega.', $number );
			}
			if ( Orders::isAwaitingOnlinePayment( $o ) ) {
				return sprintf( 'O pedido #%d ainda espera o pagamento online.', $number );
			}
			if ( OrderService::PAYMENT_PAID === $o['payment_status'] || ! empty( $o['payment_reference'] ) || in_array( (string) $o['payment_method'], array( 'credit_card', 'debit_card' ), true ) ) {
				return sprintf( 'O pedido #%d já foi pago: o pagamento ficaria com o valor errado.', $number );
			}
		}
		if ( ! empty( $target['table_id'] ) && ! empty( $source['table_id'] ) && (int) $target['table_id'] !== (int) $source['table_id'] ) {
			return 'Os pedidos são de mesas diferentes: junte as mesas.';
		}
		if ( (string) ( $target['scheduled_for'] ?? '' ) !== (string) ( $source['scheduled_for'] ?? '' ) ) {
			return 'Pedido agendado só junta com outro do mesmo horário.';
		}
		if ( ! empty( $target['coupon_id'] ) && ! empty( $source['coupon_id'] ) && (int) $target['coupon_id'] !== (int) $source['coupon_id'] ) {
			return 'Os dois pedidos usaram cupons diferentes.';
		}
		if ( ! $targetHasItems || ! $sourceHasItems ) {
			return 'Pedido antigo, sem os itens gravados: não dá para juntar.';
		}
		return null;
	}

	/**
	 * Junta $sourceId em $targetId.
	 *
	 * @return array{target:array, source:array, moved:list<string>} linhas do banco depois da junção
	 * @throws ValidationException com a mensagem para a loja
	 */
	public static function merge( int $targetId, int $sourceId, ?int $userId = null ): array {
		if ( $targetId === $sourceId ) {
			throw ValidationException::with( 'source_order_id', 'É o mesmo pedido.' );
		}

		return DB::transaction(
			static function () use ( $targetId, $sourceId, $userId ): array {
				// Trava sempre na mesma ordem (id menor primeiro): dois cliques cruzados não travam.
				$locked = array();
				foreach ( DB::query( 'orders' )->whereIn( 'id', array( $targetId, $sourceId ) )->orderBy( 'id' )->lockForUpdate()->get() as $row ) {
					$locked[ (int) $row['id'] ] = $row;
				}
				$t = $locked[ $targetId ] ?? null;
				$s = $locked[ $sourceId ] ?? null;
				if ( null === $t || null === $s ) {
					throw ValidationException::with( 'source_order_id', 'Pedido não encontrado.' );
				}

				$tHas = DB::query( 'order_items' )->where( 'order_id', $targetId )->exists();
				$sHas = DB::query( 'order_items' )->where( 'order_id', $sourceId )->exists();
				$why  = self::problem( $t, $s, $tHas, $sHas );
				if ( null !== $why ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
					throw ValidationException::with( 'source_order_id', $why );
				}

				$moved = array_map(
					static fn ( array $i ): string => (int) $i['quantity'] . 'x ' . (string) $i['product_name'],
					DB::query( 'order_items' )->where( 'order_id', $sourceId )->where( 'is_extra_fee', 0 )->orderBy( 'id' )->get()
				);
				// Itens e taxas extras do outro pedido vêm junto.
				DB::query( 'order_items' )->where( 'order_id', $sourceId )->update( array( 'order_id' => $targetId ) );

				$note   = sprintf( '[Juntado com o pedido #%d]', (int) $s['order_number'] ) . ( '' !== trim( (string) $s['observations'] ) ? ' ' . trim( (string) $s['observations'] ) : '' );
				$update = array(
					'discount'        => (int) $t['discount'] + (int) $s['discount'],
					'coupon_discount' => (int) $t['coupon_discount'] + (int) $s['coupon_discount'],
					'wallet_discount' => (int) $t['wallet_discount'] + (int) $s['wallet_discount'],
					'observations'    => mb_substr( trim( (string) $t['observations'] . "\n" . $note ), 0, 1000 ),
				);
				if ( empty( $t['coupon_id'] ) && ! empty( $s['coupon_id'] ) ) {
					$update['coupon_id']   = (int) $s['coupon_id'];
					$update['coupon_code'] = $s['coupon_code'];
				}
				DB::query( 'orders' )->where( 'id', $targetId )->update( $update );
				$t = OrderEditor::recalculate( array_merge( $t, $update ) );

				$now  = DB::now();
				$meta = DB::json( $s['meta'] ?? null, array() );
				$meta = is_array( $meta ) ? $meta : array();

				$meta['merged_into'] = array(
					'id'           => $targetId,
					'order_number' => (int) $t['order_number'],
				);
				DB::query( 'orders' )->where( 'id', $sourceId )->update(
					array(
						'merged_into_id' => $targetId,
						'deleted_at'     => $now,
						'meta'           => wp_json_encode( $meta ),
						'updated_at'     => $now,
					)
				);

				$who = '';
				if ( null !== $userId && $userId > 0 ) {
					$user = get_userdata( $userId );
					$who  = $user && '' !== (string) $user->display_name ? ' por ' . $user->display_name : '';
				}
				OrderService::addEvent(
					$targetId,
					'orders_merged',
					mb_substr( sprintf( 'Pedido #%d juntado a este%s: %s', (int) $s['order_number'], $who, implode( ', ', $moved ) ), 0, 250 ),
					array(
						'merged_order_id'      => $sourceId,
						'merged_order_number'  => (int) $s['order_number'],
						'items'                => $moved,
						'dropped_delivery_fee' => (int) $s['delivery_fee'],
						'source_total'         => (int) $s['total'],
					),
					$userId
				);
				OrderService::addEvent(
					$sourceId,
					'merged_into',
					mb_substr( sprintf( 'Juntado ao pedido #%d%s; este pedido saiu da lista.', (int) $t['order_number'], $who ), 0, 250 ),
					array(
						'merged_into'        => $targetId,
						'merged_into_number' => (int) $t['order_number'],
					),
					$userId
				);

				OrderEditor::changed( $targetId, 'merge' );
				OrderEditor::deleted( $sourceId );
				$sourceToken = (string) $s['token'];
				DB::afterCommit(
					static function () use ( $targetId, $sourceId, $sourceToken ): void {
						$row = Orders::find( $targetId );
						$src = Orders::find( $sourceId );
						if ( null !== $src ) {
							// Só avisa que mudou: a página relê o pedido, e a REST decide se diz para onde ele foi.
							Pulse::order( $sourceToken, Orders::pulseData( $src ) );
						}
						if ( null === $row ) {
							return;
						}
						/**
						 * Dois pedidos do mesmo cliente foram juntados no painel.
						 *
						 * @param int   $targetId pedido que recebeu os itens
						 * @param int   $sourceId pedido que saiu da lista (merged_into_id = $targetId)
						 * @param array $target   pedido formatado que ficou
						 */
						do_action( 'drope_delivery_orders_merged', $targetId, $sourceId, Orders::format( $row ) );
					}
				);

				return array(
					'target' => $t,
					'source' => array_merge(
						$s,
						array(
							'merged_into_id' => $targetId,
							'deleted_at'     => $now,
						)
					),
					'moved'  => $moved,
				);
			}
		);
	}
}
