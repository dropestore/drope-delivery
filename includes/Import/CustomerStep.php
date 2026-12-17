<?php
/**
 * Importador do 2.x › clientes, pelo serviço do núcleo
 * (Customers::import, o mesmo cadastro por telefone dos pedidos, sem o
 * gancho de cliente novo).
 *
 * Os pedidos são lidos do mais novo para o mais velho: o primeiro pedido
 * de cada telefone dá o nome e o endereço mais recentes. Depois entram os
 * da tabela antiga {prefix}myd_customers que não apareceram nos pedidos.
 * Cliente que já existe no 3.0 (mesmo telefone) não é alterado: só ligado.
 *
 * Os números do cliente (pedidos, total gasto, datas) vêm dos pedidos do
 * 3.0: com os pedidos antigos importados, Customers\Stats recalcula.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Customers\Customers;
use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class CustomerStep {

	private const BATCH = 50;

	/** Pedidos do 2.x, do mais novo para o mais velho. */
	public static function fromOrders( array &$run, float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			$posts = Source::posts( Source::ORDER, (int) $run['cursor'], self::BATCH, Source::PLACED, true );
			if ( empty( $posts ) ) {
				return true;
			}
			Source::prime( array_column( $posts, 'ID' ) );

			foreach ( $posts as $post ) {
				$meta = Source::meta( (int) $post['ID'] );
				if ( 'started' !== ( $meta['order_status'] ?? '' ) ) {
					$delivery = in_array( (string) ( $meta['order_ship_method'] ?? 'delivery' ), array( 'delivery', '' ), true );
					self::customer( $meta['customer_phone'] ?? '', $meta['order_customer_name'] ?? '', $delivery ? Parse::address( $meta ) : null, (string) $run['id'] );
				}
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

	/** Tabela antiga de clientes (quem não apareceu nos pedidos). */
	public static function fromTable( array &$run, float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			$rows = Source::legacyCustomers( (int) $run['cursor'], self::BATCH * 4 );
			if ( empty( $rows ) ) {
				return true;
			}
			foreach ( $rows as $row ) {
				self::customer( $row['phone'] ?? '', $row['name'] ?? '', null, (string) $run['id'] );
				$run['cursor'] = (int) $row['id'];
				Runner::tick( $run );
			}
			Runner::save( $run );
			if ( count( $rows ) < self::BATCH * 4 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Um cliente pelo telefone: já importado, já existente no 3.0 (só liga)
	 * ou novo. Sem telefone não há cliente (a chave do 3.0 é o telefone).
	 */
	public static function customer( $phoneRaw, $nameRaw, ?array $address, string $runId ): ?int {
		[ $phone, $key ] = Parse::phone( $phoneRaw );
		if ( '' === $key || strlen( $key ) < 8 ) {
			return null;
		}

		$row = Map::get( 'customer', $key );
		if ( null !== $row ) {
			return Map::DONE === $row['status'] && null !== $row['new_id'] ? (int) $row['new_id'] : null;
		}

		$existing = DB::query( 'customers' )->where( 'phone_key', $key )->value( 'id' );
		if ( null !== $existing ) {
			Map::put( 'customer', $key, (int) $existing, false, null, null, $runId );
			return (int) $existing;
		}

		$name = Parse::line( $nameRaw, 120 );
		try {
			return DB::transaction(
				static function () use ( $phone, $key, $name, $address, $runId ): int {
					// Sem o gancho de "cliente novo": cliente antigo não dispara client.created nem boas-vindas.
					$result = Customers::import(
						array(
							'phone'     => $phone,
							'phone_key' => $key,
							'name'      => $name,
							'address'   => $address,
						)
					);
					if ( $result['id'] <= 0 ) {
						throw new Problem( 'Telefone inválido.' );
					}
					// created = false: alguém pediu no 3.0 neste meio-tempo; o cadastro é dele (só liga).
					Map::put( 'customer', $key, $result['id'], $result['created'], null, null, $runId );
					return $result['id'];
				}
			);
		} catch ( Problem $e ) {
			Map::skip( 'customer', $key, sprintf( 'Cliente “%s”: %s', '' !== $name ? $name : $phone, $e->getMessage() ), $runId );
			return null;
		}
	}

	/** Desfazer: apaga quem o importador criou e ficou sem pedido nenhum. */
	public static function undo( array &$run, float $deadline ): bool {
		return Runner::undoKind(
			$run,
			$deadline,
			'customer',
			static function ( int $id ): void {
				if ( null === Customers::row( $id ) ) {
					return;
				}
				// Os números de quem fica já foram refeitos ao apagar os pedidos importados (OrderStep::undo).
				if ( ! Customers::deleteIfUnused( $id ) ) {
					throw new Problem( 'tem pedidos feitos no 3.0, continua cadastrado.' );
				}
			},
			'Cliente'
		);
	}
}
