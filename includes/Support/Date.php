<?php
/**
 * Datas: o banco guarda UTC; a loja vive no fuso do WordPress.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

final class Date {

	public static function tz(): \DateTimeZone {
		return wp_timezone();
	}

	/** Agora no fuso da loja. */
	public static function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', self::tz() );
	}

	/** "2026-12-15 13:00:00" (UTC do banco) → DateTimeImmutable no fuso da loja. */
	public static function fromDb( ?string $value ): ?\DateTimeImmutable {
		if ( null === $value || '' === $value || str_starts_with( $value, '0000' ) ) {
			return null;
		}
		try {
			return ( new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) ) )->setTimezone( self::tz() );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/** Qualquer data → texto UTC para gravar no banco. */
	public static function toDb( $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		try {
			if ( $value instanceof \DateTimeInterface ) {
				$dt = \DateTimeImmutable::createFromInterface( $value );
			} elseif ( is_numeric( $value ) ) {
				$dt = new \DateTimeImmutable( '@' . (int) $value );
			} else {
				// Sem fuso no texto: é horário da loja.
				$dt = new \DateTimeImmutable( (string) $value, self::tz() );
			}
			return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/** Data do banco (UTC) → ISO 8601 com fuso (o que o painel espera). */
	public static function iso( ?string $value ): ?string {
		$dt = self::fromDb( $value );
		return $dt ? $dt->format( DATE_ATOM ) : null;
	}

	/** Início e fim do dia (fuso da loja) em UTC, para filtrar no banco. */
	public static function dayRangeUtc( ?\DateTimeImmutable $day = null ): array {
		$day   = $day ?? self::now();
		$start = $day->setTime( 0, 0, 0 );
		$end   = $day->setTime( 23, 59, 59 );
		$utc   = new \DateTimeZone( 'UTC' );
		return array( $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
	}

	/** Período "Y-m-d".."Y-m-d" (fuso da loja) em UTC. */
	public static function rangeUtc( string $from, string $to ): array {
		$tz    = self::tz();
		$utc   = new \DateTimeZone( 'UTC' );
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $from, $tz ) ?: self::now()->setTime( 0, 0 );
		$end   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $to, $tz ) ?: self::now();
		return array(
			$start->setTime( 0, 0, 0 )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			$end->setTime( 23, 59, 59 )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		);
	}
}
