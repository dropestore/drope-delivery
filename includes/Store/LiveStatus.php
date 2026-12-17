<?php
/**
 * "Ao vivo" do topo do painel: aberta/fechada e pedidos em andamento.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Store;

use DropeDelivery\Core\Hook;
use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Orders\Statuses;

defined( 'ABSPATH' ) || exit;

final class LiveStatus {

	/**
	 * @return array{is_open:bool, force_status:?string, closes_at:?string, opens_at:?string, always_open:bool, active_orders:int, url:string, public_url:string, badges:array<string,int>}
	 */
	public static function get(): array {
		$status = Hours::status();
		$url    = Settings::storeUrl();

		return array(
			'is_open'       => $status['is_open'],
			'force_status'  => $status['force_status'],
			'closes_at'     => $status['closes_at'],
			'opens_at'      => $status['opens_at'],
			'always_open'   => $status['always_open'],
			'active_orders' => self::activeOrders(),
			'url'           => $url,
			'public_url'    => $url,
			'badges'        => self::badges(),
		);
	}

	/**
	 * Contadores dos itens do menu além de active_orders: chave = o "badge" do
	 * item (filtro drope_delivery_admin_nav), valor = número (0 esconde). Vão na
	 * primeira tela (store_status) e no pulso do topo do painel, a cada minuto
	 * (GET /dashboard/live-status): quem soma o seu deve ser barato (cache curto)
	 * e conferir a permissão do usuário.
	 *
	 * @return array<string, int>
	 */
	public static function badges(): array {
		/**
		 * Contadores do menu do painel (ex.: 'reviews_pending' => 3).
		 *
		 * @param array<string, int> $badges
		 * @param \WP_User           $user quem vai ver
		 */
		$raw = Hook::filter( 'drope_delivery_nav_badges', array(), wp_get_current_user() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $count ) {
			$key = sanitize_key( (string) $key );
			if ( '' !== $key && 'active_orders' !== $key && is_numeric( $count ) ) {
				$out[ $key ] = max( 0, (int) $count );
			}
		}
		return $out;
	}

	/**
	 * Pedidos em andamento: últimos 2 dias, fora de etapa final/cancelada e
	 * sem pagamento online pendente.
	 */
	public static function activeOrders(): int {
		try {
			// As etapas abertas pela lista (em memória), não por JOIN: com a junção o MariaDB lia
			// a tabela de pedidos inteira num dia de muitos pedidos (aparece em toda tela do painel).
			// Com status_id IN (...) ele usa o índice (status_id, created_at). Ver docs/carga.md.
			$open = self::openStatusIds();
			if ( empty( $open ) ) {
				return 0;
			}
			return DB::query( 'orders', 'o' )
				->whereIn( 'o.status_id', $open )
				->whereNull( 'o.deleted_at' )
				->whereNull( 'o.merged_into_id' )
				->where( 'o.created_at', '>=', gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) )
				->whereRaw( 'NOT (o.payment_status = ? AND o.payment_expires_at IS NOT NULL)', array( 'pending' ) )
				->count();
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Etapas em andamento (nem final nem cancelamento) que existem.
	 *
	 * @return list<int>
	 */
	public static function openStatusIds(): array {
		$ids = array();
		foreach ( Statuses::all() as $id => $status ) {
			if ( ! $status['is_terminal'] && ! $status['is_cancellation'] ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}
}
