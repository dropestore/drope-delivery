<?php
/**
 * Zonas de entrega (tabela drope_delivery_zones): bairros e faixas de CEP,
 * cada uma com a sua taxa. A taxa por distância (mapa) é do PRO, que usa as
 * colunas min_km / max_km com o modo "distance".
 *
 * Dinheiro em centavos; CEP só com os 8 dígitos.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Delivery;

use DropeDelivery\Core\Cache;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Support\Str;

defined( 'ABSPATH' ) || exit;

final class Zones {

	/** Modos de zona do plugin grátis (o PRO soma "distance" pelo filtro). */
	public const MODES = array( 'bairro', 'cep' );

	/** Zonas por loja (proteção contra listas gigantes). */
	public const MAX_ZONES = 1000;

	/** @return string[] */
	public static function modes(): array {
		/**
		 * Modos de zona aceitos no cadastro (o PRO soma "distance").
		 *
		 * @param string[] $modes
		 */
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'drope_delivery_delivery_zone_modes', self::MODES ) ) ) );
	}

	/**
	 * Zonas ativas (cache do grupo "store"), na ordem do painel.
	 *
	 * @return array<int, array>
	 */
	public static function active( ?string $mode = null ): array {
		$rows = Cache::remember(
			'store',
			'delivery_zones_active',
			DAY_IN_SECONDS,
			static function (): array {
				$rows = DB::query( 'delivery_zones' )
					->whereNull( 'deleted_at' )
					->where( 'is_active', 1 )
					->orderBy( 'sort_order' )
					->orderBy( 'id' )
					->limit( self::MAX_ZONES )
					->get();
				return array_map( array( self::class, 'cast' ), $rows );
			}
		);

		if ( null === $mode ) {
			return $rows;
		}
		return array_values( array_filter( $rows, static fn ( array $z ) => $z['mode'] === $mode ) );
	}

	/** Zona ativa pelo id (null se não existe, está apagada ou desligada). */
	public static function findActive( int $id ): ?array {
		foreach ( self::active() as $zone ) {
			if ( $zone['id'] === $id ) {
				return $zone;
			}
		}
		return null;
	}

	/** Zona (ligada ou não) que não foi apagada. */
	public static function find( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$row = DB::query( 'delivery_zones' )->where( 'id', $id )->whereNull( 'deleted_at' )->first();
		return $row ? self::cast( $row ) : null;
	}

	/** @throws HttpException */
	public static function findOrFail( int $id ): array {
		$zone = self::find( $id );
		if ( null === $zone ) {
			throw HttpException::notFound( 'Zona de entrega não encontrada.' );
		}
		return $zone;
	}

	/**
	 * Todas as zonas (painel), de todos os modos, na ordem do painel.
	 *
	 * @return array<int, array>
	 */
	public static function forPanel(): array {
		$rows = DB::query( 'delivery_zones' )
			->whereNull( 'deleted_at' )
			->orderBy( 'sort_order' )
			->orderBy( 'id' )
			->limit( self::MAX_ZONES )
			->get();

		return array_map( static fn ( array $row ) => self::present( self::cast( $row ) ), $rows );
	}

	/** Zona no formato do painel (CEP com hífen). */
	public static function present( array $zone ): array {
		return array(
			'id'                => $zone['id'],
			'name'              => $zone['name'],
			'mode'              => $zone['mode'],
			'bairro'            => $zone['bairro'],
			'cep_min'           => self::formatCep( $zone['cep_min'] ),
			'cep_max'           => self::formatCep( $zone['cep_max'] ),
			'min_km'            => $zone['min_km'],
			'max_km'            => $zone['max_km'],
			'fee'               => $zone['fee'],
			'min_order_value'   => $zone['min_order_value'],
			'estimated_minutes' => $zone['estimated_minutes'],
			'sort_order'        => $zone['sort_order'],
			'is_active'         => $zone['is_active'],
		);
	}

	/** Nome que o cliente vê: o bairro (modo bairro) ou o nome da zona. */
	public static function label( array $zone ): string {
		$bairro = trim( (string) ( $zone['bairro'] ?? '' ) );
		return '' !== $bairro ? $bairro : trim( (string) ( $zone['name'] ?? '' ) );
	}

	/** Linha do banco → tipos certos. */
	public static function cast( array $row ): array {
		return array(
			'id'                => (int) $row['id'],
			'name'              => (string) $row['name'],
			'mode'              => (string) $row['mode'],
			'bairro'            => null !== $row['bairro'] && '' !== $row['bairro'] ? (string) $row['bairro'] : null,
			'cep_min'           => null !== $row['cep_min'] && '' !== $row['cep_min'] ? (string) $row['cep_min'] : null,
			'cep_max'           => null !== $row['cep_max'] && '' !== $row['cep_max'] ? (string) $row['cep_max'] : null,
			'min_km'            => null !== $row['min_km'] ? (float) $row['min_km'] : null,
			'max_km'            => null !== $row['max_km'] ? (float) $row['max_km'] : null,
			'fee'               => (int) $row['fee'],
			'min_order_value'   => null !== $row['min_order_value'] ? (int) $row['min_order_value'] : null,
			'estimated_minutes' => null !== $row['estimated_minutes'] ? (int) $row['estimated_minutes'] : null,
			'sort_order'        => (int) $row['sort_order'],
			'is_active'         => (bool) (int) $row['is_active'],
		);
	}

	/** "01310100" → "01310-100" (vazio → null). */
	public static function formatCep( ?string $cep ): ?string {
		$digits = Str::digits( (string) $cep );
		if ( '' === $digits ) {
			return null;
		}
		$digits = str_pad( $digits, 8, '0', STR_PAD_LEFT );
		return substr( $digits, 0, 5 ) . '-' . substr( $digits, 5, 3 );
	}

	/** CEP com 8 dígitos ou null. Aceita "01310-100", "1310100" (zero à esquerda perdido) etc. */
	public static function cleanCep( $value ): ?string {
		$digits = Str::digits( is_scalar( $value ) ? (string) $value : '' );
		if ( 7 === strlen( $digits ) ) {
			$digits = '0' . $digits; // planilhas comem o zero da frente.
		}
		return 8 === strlen( $digits ) ? $digits : null;
	}

	/** Mesmo bairro, sem diferença de acento, maiúscula e espaços. */
	public static function sameBairro( ?string $a, ?string $b ): bool {
		$a = self::bairroKey( $a );
		return '' !== $a && self::bairroKey( $b ) === $a;
	}

	public static function bairroKey( ?string $value ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', Str::normalize( (string) $value ) ) );
	}

	/** Zonas mudaram: limpa o cache da loja (lista de bairros da vitrine). */
	public static function changed(): void {
		Cache::bump( 'store' );

		/**
		 * Zonas de entrega mudaram (criada, alterada, ligada/desligada, apagada ou reordenada).
		 */
		do_action( 'drope_delivery_delivery_zones_changed' );
	}
}
