<?php
/**
 * Etapas do pedido (Novo, Confirmado, Em entrega, Finalizado, Cancelado...).
 *
 * As etapas padrão vêm em Database\Schema::seedDefaults(); personalizar é do
 * PRO (módulo order_statuses). Leitura em cache (muda pouco, lida muito).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Core\Cache;
use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class Statuses {

	public const SCOPE_DELIVERY = 'delivery';
	public const SCOPE_PICKUP   = 'pickup';
	public const SCOPE_ANY      = 'any';

	/** @var array<int, array>|null memória da requisição */
	private static ?array $memo = null;

	/** Todas, na ordem, formatadas (id => etapa). */
	public static function all(): array {
		if ( null === self::$memo ) {
			$rows       = Cache::remember(
				'statuses',
				'all',
				DAY_IN_SECONDS,
				static fn (): array => DB::query( 'order_statuses' )->orderBy( 'sort_order' )->orderBy( 'id' )->get()
			);
			self::$memo = array();
			foreach ( (array) $rows as $row ) {
				self::$memo[ (int) $row['id'] ] = self::format( $row );
			}
		}
		return self::$memo;
	}

	/** Lista na ordem (para o painel). */
	public static function ordered(): array {
		return array_values( self::all() );
	}

	public static function find( int $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/** Etapa inicial dos pedidos novos. */
	public static function default(): array {
		foreach ( self::all() as $status ) {
			if ( $status['is_default'] ) {
				return $status;
			}
		}
		$first = self::ordered()[0] ?? null;
		if ( null === $first ) {
			throw new \RuntimeException( 'Nenhuma etapa de pedido configurada.' );
		}
		return $first;
	}

	public static function cancellation(): ?array {
		foreach ( self::all() as $status ) {
			if ( $status['is_cancellation'] ) {
				return $status;
			}
		}
		return null;
	}

	/** Etapa final de sucesso: a "Finalizado" do sistema; sem ela, a primeira final que não é cancelamento. */
	public static function completed(): ?array {
		$first = null;
		foreach ( self::all() as $status ) {
			if ( $status['is_terminal'] && ! $status['is_cancellation'] ) {
				if ( 'finalizado' === $status['role'] ) {
					return $status;
				}
				$first ??= $status;
			}
		}
		return $first;
	}

	/** Ids das etapas que encerram o pedido (finalizado ou cancelado). */
	public static function closedIds(): array {
		$ids = array();
		foreach ( self::all() as $id => $status ) {
			if ( $status['is_terminal'] || $status['is_cancellation'] ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	public static function format( array $row ): array {
		$status                     = array(
			'id'              => (int) $row['id'],
			'name'            => (string) $row['name'],
			'slug'            => (string) $row['slug'],
			'role'            => isset( $row['role'] ) && '' !== $row['role'] ? (string) $row['role'] : null,
			'color'           => (string) ( $row['color'] ?? '#6B7280' ),
			'sort_order'      => (int) ( $row['sort_order'] ?? 0 ),
			'is_default'      => (bool) ( $row['is_default'] ?? false ),
			'is_terminal'     => (bool) ( $row['is_terminal'] ?? false ),
			'is_cancellation' => (bool) ( $row['is_cancellation'] ?? false ),
			'is_in_delivery'  => (bool) ( $row['is_in_delivery'] ?? false ),
			'is_system'       => (bool) ( $row['is_system'] ?? false ),
		);
		$status['order_type_scope'] = self::orderTypeScope( $status );
		return $status;
	}

	/**
	 * Para que tipo de pedido a etapa serve (vem da marca "em entrega" e do nome):
	 * sugere o próximo passo certo no gestor e evita "pronto para retirada" num pedido de entrega.
	 */
	public static function orderTypeScope( array $status ): string {
		$label = mb_strtolower( ( $status['slug'] ?? '' ) . ' ' . ( $status['name'] ?? '' ) );

		$isDelivery = ! empty( $status['is_in_delivery'] )
			|| 1 === preg_match( '/saiu.{0,5}(para|pra).{0,5}entrega|\bem[\s-]+entrega\b|out.?for.?delivery|a caminho/u', $label );
		$isPickup   = 1 === preg_match( '/retirad|retirar|pickup|pode buscar|pronto para buscar/u', $label );

		if ( $isDelivery && ! $isPickup ) {
			return self::SCOPE_DELIVERY;
		}
		if ( $isPickup && ! $isDelivery ) {
			return self::SCOPE_PICKUP;
		}
		return self::SCOPE_ANY;
	}

	public static function fitsOrderType( array $status, string $orderType ): bool {
		switch ( $status['order_type_scope'] ?? self::orderTypeScope( $status ) ) {
			case self::SCOPE_DELIVERY:
				return 'delivery' === $orderType;
			case self::SCOPE_PICKUP:
				return 'delivery' !== $orderType;
			default:
				return true;
		}
	}

	/**
	 * Próximo passo do pedido (o "Avançar" do painel, do gestor e da API): a
	 * primeira etapa depois da atual, pela ordem, que não é cancelamento nem a
	 * etapa inicial e serve para o tipo do pedido (entrega pula "aguardando
	 * retirada"; retirada e mesa pulam "em entrega"). Se nenhuma servir, a
	 * próxima da ordem. Pedido encerrado ou etapa desconhecida: null.
	 *
	 * É o "Caminho do pedido" da tela Etapas (docs/pro/etapas.md). O painel
	 * recebe a resposta pronta em next_status_id (Orders::format); o
	 * nextStatusFor do painel é a mesma regra, para a prévia da tela Etapas e
	 * para o pedido que acabou de mudar na tela.
	 */
	public static function next( int $statusId, string $orderType ): ?array {
		$current = self::find( $statusId );
		if ( null === $current || $current['is_terminal'] || $current['is_cancellation'] ) {
			return null;
		}

		$after = array();
		$seen  = false;
		foreach ( self::all() as $status ) {
			if ( $status['id'] === $current['id'] ) {
				$seen = true;
				continue;
			}
			if ( $seen && ! $status['is_cancellation'] && ! $status['is_default'] ) {
				$after[] = $status;
			}
		}

		foreach ( $after as $status ) {
			if ( self::fitsOrderType( $status, $orderType ) ) {
				return $status;
			}
		}
		return $after[0] ?? null;
	}

	/** Depois de criar/editar/excluir etapas (PRO). */
	public static function flush(): void {
		self::$memo = null;
		Cache::bump( 'statuses' );
	}
}
