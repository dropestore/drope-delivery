<?php
/**
 * Nome das formas de pagamento: um só para o painel, o recibo, o histórico,
 * os relatórios, a API e as mensagens.
 *
 * O núcleo conhece as formas dele. Uma extensão que traz a sua (o addon do
 * WooCommerce, um gateway de terceiros) dá o nome pelo filtro
 * drope_delivery_payment_method_label. As telas não guardam lista fixa: usam o
 * payment_method_label que vem com o pedido e, nos filtros, options().
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

use DropeDelivery\Core\Cache;
use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class PaymentMethods {

	/** Formas do núcleo, na ordem dos filtros do painel. */
	public const LABELS = array(
		'pix'              => 'Pix',
		'credit_card'      => 'Cartão de crédito',
		'debit_card'       => 'Cartão de débito',
		'cash'             => 'Dinheiro',
		'card_on_delivery' => 'Cartão na entrega',
		'pix_on_delivery'  => 'Pix na entrega',
		'store_credit'     => 'Saldo da loja',
	);

	/** Chaves antigas que têm o nome de uma forma do núcleo. */
	private const ALIASES = array(
		'pix_manual' => 'pix',
	);

	/** Chave aceitável de forma de pagamento (a coluna é varchar(30)). */
	public const KEY_PATTERN = '/^[a-z0-9_]{1,30}$/';

	/** Quantas formas de extensões os filtros listam, no máximo. */
	private const MAX_EXTRA = 20;

	/**
	 * Nome da forma para pessoas: "Pix", "Cartão de crédito", o nome que a
	 * extensão deu... Sem forma: ''.
	 */
	public static function label( string $method ): string {
		$method = trim( $method );
		if ( '' === $method ) {
			return '';
		}
		$base = self::LABELS[ self::ALIASES[ $method ] ?? $method ] ?? $method;

		/**
		 * Nome da forma de pagamento (painel, recibo, relatórios, API e mensagens).
		 *
		 * @param string $label nome do núcleo; para uma forma que o núcleo não conhece, a própria chave
		 * @param string $method chave (pix, cash, wc_mercadopago...)
		 */
		$label = apply_filters( 'drope_delivery_payment_method_label', $base, $method );
		$label = is_scalar( $label ) ? trim( wp_strip_all_tags( (string) $label ) ) : '';

		return '' !== $label ? $label : $base;
	}

	/** A forma é do núcleo (ou um nome antigo de uma delas)? */
	public static function isCore( string $method ): bool {
		return isset( self::LABELS[ self::ALIASES[ $method ] ?? $method ] );
	}

	/**
	 * Formas para os filtros do painel (histórico, relatórios): as do núcleo,
	 * na ordem de sempre, e depois as de extensões que já aparecem em pedidos
	 * dos últimos 12 meses, pelo nome. O nome é lido na hora (filtro); só as
	 * chaves ficam 10 minutos no cache.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public static function options(): array {
		$extra = array();
		foreach ( self::used() as $key ) {
			if ( ! self::isCore( $key ) ) {
				$extra[ $key ] = self::label( $key );
			}
		}
		asort( $extra, SORT_NATURAL | SORT_FLAG_CASE );

		$out = array();
		foreach ( array_keys( self::LABELS ) as $key ) {
			$out[] = array(
				'value' => $key,
				'label' => self::label( $key ),
			);
		}
		foreach ( array_slice( $extra, 0, self::MAX_EXTRA, true ) as $key => $label ) {
			$out[] = array(
				'value' => (string) $key,
				'label' => $label,
			);
		}
		return $out;
	}

	/**
	 * Chaves que aparecem nos pedidos dos últimos 12 meses (pelo índice de
	 * data dos pedidos; 10 minutos no cache).
	 *
	 * @return list<string>
	 */
	private static function used(): array {
		$keys = Cache::remember(
			'analytics',
			'payment_methods:v1',
			10 * MINUTE_IN_SECONDS,
			static function (): array {
				$table = DB::table( 'orders' );
				$since = gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS );
				$rows  = DB::wpdb()->get_col(
					DB::wpdb()->prepare(
						"SELECT DISTINCT payment_method FROM {$table} WHERE deleted_at IS NULL AND created_at >= %s AND payment_method <> '' LIMIT 100", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$since
					)
				);
				return array_values( array_map( 'strval', (array) $rows ) );
			}
		);

		return array_values(
			array_filter(
				is_array( $keys ) ? $keys : array(),
				static fn ( $key ): bool => is_string( $key ) && 1 === preg_match( self::KEY_PATTERN, $key )
			)
		);
	}
}
