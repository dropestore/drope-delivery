<?php
/**
 * Preço de um item pela quantidade. O núcleo cobra a unidade (o preço do
 * produto ou o efetivo dos sabores). Outras formas de venda (atacado e pack,
 * do PRO) entram pelo filtro drope_delivery_price_breakdown, e o núcleo confere
 * o que voltar: tipo conhecido, números inteiros, as unidades somando o pedido
 * e o subtotal refeito aqui. Se algo não bater, vale a unidade.
 *
 * Linha: {kind: 'pack'|'wholesale'|'unit', quantity, unit_price, pack_units, label, subtotal}
 * (pedidos antigos com atacado e pack seguem lidos por kindLabel e realUnitsForLine).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

defined( 'ABSPATH' ) || exit;

final class Pricing {

	/** Tipos de linha que o pedido entende. */
	public const KINDS = array( 'unit', 'wholesale', 'pack' );

	/**
	 * @param array    $product           linha do produto (tabela products)
	 * @param int|null $unitPriceOverride preço unitário efetivo (sabores)
	 * @return list<array{kind:string, quantity:int, unit_price:int, pack_units:?int, label:string, subtotal:int}>
	 */
	public static function breakdown( array $product, int $totalUnits, ?int $unitPriceOverride = null ): array {
		if ( $totalUnits <= 0 ) {
			return array();
		}

		$unitPrice = $unitPriceOverride ?? (int) ( $product['price'] ?? 0 );
		$unitLines = array( self::line( 'unit', $totalUnits, $unitPrice ) );

		/**
		 * Linhas de preço do item (formas de venda de extensão). O servidor sempre decide:
		 * a cotação, o pedido, o PDV e a edição do pedido passam por aqui.
		 *
		 * @param array $lines      linhas do contrato (padrão: tudo na unidade)
		 * @param array $product    linha do produto
		 * @param int   $totalUnits unidades pedidas
		 * @param int   $unitPrice  preço da unidade (com sabores)
		 */
		$lines = apply_filters( 'drope_delivery_price_breakdown', $unitLines, $product, $totalUnits, $unitPrice );

		return self::checked( $lines, $totalUnits ) ?? $unitLines;
	}

	/** Uma linha no formato do contrato (o subtotal sai da conta). */
	public static function line( string $kind, int $quantity, int $unitPrice, ?int $packUnits = null ): array {
		$packUnits = 'pack' === $kind ? $packUnits : null;
		return array(
			'kind'       => $kind,
			'quantity'   => $quantity,
			'unit_price' => $unitPrice,
			'pack_units' => $packUnits,
			'label'      => self::kindLabel( $kind, $packUnits ),
			'subtotal'   => $quantity * $unitPrice,
		);
	}

	/** Unidades reais da linha (packs × unidades do pack). */
	public static function realUnitsForLine( array $line ): int {
		if ( 'pack' === ( $line['kind'] ?? null ) ) {
			return (int) $line['quantity'] * max( 1, (int) ( $line['pack_units'] ?? 1 ) );
		}
		return (int) $line['quantity'];
	}

	public static function totalRealUnits( array $lines ): int {
		$total = 0;
		foreach ( $lines as $line ) {
			$total += self::realUnitsForLine( $line );
		}
		return $total;
	}

	/** "Pack 12un", "Atacado", "Unidade". */
	public static function kindLabel( string $kind, ?int $packUnits = null ): string {
		if ( 'pack' === $kind ) {
			return 'Pack ' . ( $packUnits ?? '?' ) . 'un';
		}
		return 'wholesale' === $kind ? 'Atacado' : 'Unidade';
	}

	/** As linhas da extensão, refeitas no formato do contrato; null se algo não bater. */
	private static function checked( $lines, int $totalUnits ): ?array {
		if ( ! is_array( $lines ) || array() === $lines ) {
			return null;
		}

		$out   = array();
		$units = 0;
		foreach ( $lines as $line ) {
			$kind      = is_array( $line ) ? ( $line['kind'] ?? null ) : null;
			$quantity  = self::int( $line['quantity'] ?? null );
			$unitPrice = self::int( $line['unit_price'] ?? null );
			$packUnits = 'pack' === $kind ? self::int( $line['pack_units'] ?? null ) : null;
			if ( ! in_array( $kind, self::KINDS, true ) || ! $quantity || null === $unitPrice
				|| ( 'pack' === $kind && ( null === $packUnits || $packUnits < 2 ) ) ) {
				return null;
			}

			$out[]  = self::line( $kind, $quantity, $unitPrice, $packUnits );
			$units += $quantity * ( $packUnits ?? 1 );
		}

		return $units === $totalUnits ? $out : null;
	}

	/** Inteiro não negativo (int ou texto só com dígitos). */
	private static function int( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		return is_string( $value ) && preg_match( '/^\d{1,12}$/', $value ) ? (int) $value : null;
	}
}
