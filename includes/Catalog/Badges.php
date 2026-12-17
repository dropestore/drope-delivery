<?php
/**
 * Selos de status do card no cardápio (porte do CatalogBadges do SaaS).
 * No máximo UM por card, nesta ordem:
 *
 *  1. "Mais vendido": vendas reais. Os produtos com mais unidades vendidas
 *     nos últimos 30 dias, em vendas válidas (mesma regra do Início e dos
 *     relatórios: Analytics\StoreAnalytics::sales()). No máximo 5 por loja e
 *     só com sinal mínimo: 5 unidades em pelo menos 3 pedidos. Calculado no
 *     máximo uma vez por hora (cache).
 *  2. "Novo": criado nos últimos 14 dias, só se a loja já tem produto com
 *     mais de 30 dias (loja nova não fica com "Novo" em tudo) e se o
 *     lojista não desligou o selo no produto (show_new_badge).
 *  3. "Destaque": o destaque manual do lojista (is_featured).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

use DropeDelivery\Analytics\StoreAnalytics;
use DropeDelivery\Core\Cache;
use DropeDelivery\Database\DB;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class Badges {

	public const BEST_SELLER = 'best_seller';
	public const NEW         = 'new';
	public const FEATURED    = 'featured';

	public const LABELS = array(
		self::BEST_SELLER => 'Mais vendido',
		self::NEW         => 'Novo',
		self::FEATURED    => 'Destaque',
	);

	public const BEST_SELLER_DAYS       = 30;
	public const BEST_SELLER_LIMIT      = 5;
	public const BEST_SELLER_MIN_UNITS  = 5;
	public const BEST_SELLER_MIN_ORDERS = 3;
	public const NEW_DAYS               = 14;
	public const MATURE_CATALOG_DAYS    = 30;
	public const CACHE_SECONDS          = 3600;

	/**
	 * Sinais da loja (cache de 1 hora): ids dos mais vendidos (do mais
	 * vendido para o menos) e se o cardápio já é "maduro" (regra do Novo).
	 * Selo é enfeite: falha aqui nunca derruba o cardápio.
	 *
	 * @return array{best_sellers: list<int>, mature: bool}
	 */
	public static function signals(): array {
		try {
			$cached = Cache::remember(
				'catalog',
				'signals',
				self::CACHE_SECONDS,
				static fn (): array => array(
					'best_sellers' => self::bestSellerIds(),
					'mature'       => self::hasMatureCatalog(),
				)
			);
		} catch ( \Throwable $e ) {
			$cached = null;
		}

		return array(
			'best_sellers' => is_array( $cached['best_sellers'] ?? null ) ? array_map( 'intval', $cached['best_sellers'] ) : array(),
			'mature'       => (bool) ( $cached['mature'] ?? false ),
		);
	}

	/**
	 * Mais vendidos (sem cache): unidades reais (pack conta as unidades do
	 * pack) em vendas válidas dos últimos 30 dias, com o sinal mínimo.
	 *
	 * @return list<int>
	 */
	public static function bestSellerIds( ?\DateTimeInterface $now = null ): array {
		$now   = $now ?? Date::now();
		$from  = \DateTimeImmutable::createFromInterface( $now )->modify( '-' . self::BEST_SELLER_DAYS . ' days' );
		$to    = \DateTimeImmutable::createFromInterface( $now )->modify( '+1 second' );
		$units = "SUM(CASE WHEN oi.pricing_kind = 'pack' THEN oi.quantity * COALESCE(oi.pack_units, 1) ELSE oi.quantity END)";

		$rows = ( new StoreAnalytics() )
			->sales( $from, $to )
			->join( 'order_items', 'oi', 'oi.order_id', '=', 'o.id' )
			// Só produtos que ainda existem na loja (e não excluídos).
			->join( 'products', 'p', 'p.id', '=', 'oi.product_id' )
			->whereNull( 'p.deleted_at' )
			->where( 'oi.is_extra_fee', 0 )
			->selectRaw( 'oi.product_id AS product_id' )
			->selectRaw( $units . ' AS units' )
			->selectRaw( 'COUNT(DISTINCT o.id) AS orders_count' )
			->groupBy( 'oi.product_id' )
			->havingRaw( $units . ' >= ? AND COUNT(DISTINCT o.id) >= ?', array( self::BEST_SELLER_MIN_UNITS, self::BEST_SELLER_MIN_ORDERS ) )
			->orderByRaw( 'units DESC, orders_count DESC, oi.product_id ASC' )
			->limit( self::BEST_SELLER_LIMIT )
			->get();

		return array_values( array_map( static fn ( array $r ): int => (int) $r['product_id'], $rows ) );
	}

	/** A loja já tem produto cadastrado há mais de 30 dias? */
	public static function hasMatureCatalog( ?\DateTimeInterface $now = null ): bool {
		$now   = $now ?? Date::now();
		$limit = gmdate( 'Y-m-d H:i:s', $now->getTimestamp() - self::MATURE_CATALOG_DAYS * DAY_IN_SECONDS );

		return DB::query( 'products' )
			->whereNull( 'deleted_at' )
			->where( 'created_at', '<', $limit )
			->exists();
	}

	/** Selo "Novo" para este produto (linha do banco)? */
	public static function isNew( array $product, bool $matureCatalog, ?\DateTimeInterface $now = null ): bool {
		if ( ! $matureCatalog || ( array_key_exists( 'show_new_badge', $product ) && ! $product['show_new_badge'] ) || empty( $product['created_at'] ) ) {
			return false;
		}
		$created = strtotime( (string) $product['created_at'] . ' UTC' );
		if ( false === $created ) {
			return false;
		}
		$now = $now ?? Date::now();
		return $created >= $now->getTimestamp() - self::NEW_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * O selo do card (um só): best_seller, new, featured ou null.
	 *
	 * @param array{best_sellers: list<int>, mature: bool} $signals
	 */
	public static function statusFor( array $product, array $signals, ?\DateTimeInterface $now = null ): ?string {
		if ( in_array( (int) ( $product['id'] ?? 0 ), $signals['best_sellers'] ?? array(), true ) ) {
			return self::BEST_SELLER;
		}
		if ( self::isNew( $product, (bool) ( $signals['mature'] ?? false ), $now ) ) {
			return self::NEW;
		}
		if ( ! empty( $product['is_featured'] ) || self::hasLegacyBestSellerTag( $product['tags'] ?? null ) ) {
			return self::FEATURED;
		}
		return null;
	}

	/**
	 * Etiqueta antiga "mais_vendido" (marcada à mão) vale como destaque
	 * manual: "Mais vendido" agora só com venda real.
	 */
	public static function hasLegacyBestSellerTag( $tags ): bool {
		if ( is_string( $tags ) ) {
			$tags = json_decode( $tags, true );
		}
		foreach ( (array) $tags as $t ) {
			if ( 'mais_vendido' === $t || ( is_array( $t ) && 'mais_vendido' === ( $t['text'] ?? null ) ) ) {
				return true;
			}
		}
		return false;
	}
}
