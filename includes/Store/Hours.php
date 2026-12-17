<?php
/**
 * Horário de funcionamento: aberta agora? fecha quando? abre quando?
 *
 * business_hours = { monday: [ {open:"18:00", close:"02:00"} ], ... }
 * Vários horários por dia; um horário que fecha antes de abrir cruza a
 * meia-noite (18:00–02:00 vai até as 2h do dia seguinte). "00:00" e "23:59"
 * no fechamento são meia-noite (00:00–23:59 = o dia todo, sem buraco).
 *
 * Regras (iguais às do SaaS, com a correção da meia-noite):
 *  - força manual vence (aberta/fechada);
 *  - nenhum horário cadastrado = sempre aberta;
 *  - "parar de aceitar pedidos X min antes de fechar" encurta o fim.
 *
 * Tudo no fuso do site (Configurações › Geral do WordPress).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Store;

use DropeDelivery\Core\Settings;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class Hours {

	public const DAYS = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );

	/** Fechamento às 23:59 vale como meia-noite (o campo de hora não aceita 24:00). */
	public const END_OF_DAY = '23:59';

	/** Horários por dia (abre/fecha) aceitos no painel. */
	public const MAX_SLOTS_PER_DAY = 6;

	public const LABELS = array(
		'monday'    => 'Segunda',
		'tuesday'   => 'Terça',
		'wednesday' => 'Quarta',
		'thursday'  => 'Quinta',
		'friday'    => 'Sexta',
		'saturday'  => 'Sábado',
		'sunday'    => 'Domingo',
	);

	/** Horários limpos e válidos, por dia. */
	public static function schedule(): array {
		$raw = Settings::get( 'business_hours', array() );
		$out = array();
		foreach ( self::DAYS as $day ) {
			$out[ $day ] = array();
			foreach ( (array) ( $raw[ $day ] ?? array() ) as $slot ) {
				$open  = self::time( $slot['open'] ?? '' );
				$close = self::time( $slot['close'] ?? '' );
				if ( null !== $open && null !== $close && $open !== $close ) {
					$out[ $day ][] = array(
						'open'  => $open,
						'close' => $close,
					);
				}
			}
		}
		return $out;
	}

	public static function hasSchedule(): bool {
		foreach ( self::schedule() as $slots ) {
			if ( ! empty( $slots ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Janelas de funcionamento entre ontem e $days dias à frente, já com o
	 * aviso de fechamento aplicado e janelas encostadas unidas.
	 *
	 * @return array<int, array{0:\DateTimeImmutable, 1:\DateTimeImmutable}>
	 */
	public static function windows( ?\DateTimeImmutable $now = null, int $days = 8, bool $withBuffer = true ): array {
		$now      = ( $now ?? Date::now() )->setTimezone( Date::tz() );
		$schedule = self::schedule();
		$buffer   = $withBuffer ? max( 0, min( 240, Settings::int( 'close_order_buffer_minutes' ) ) ) : 0;
		$windows  = array();

		$today = $now->setTime( 0, 0 );
		for ( $i = -1; $i <= $days; $i++ ) {
			$date = $today->modify( ( $i >= 0 ? '+' : '' ) . $i . ' days' );
			$day  = strtolower( $date->format( 'l' ) );
			foreach ( $schedule[ $day ] ?? array() as $slot ) {
				list( $oh, $om ) = array_map( 'intval', explode( ':', $slot['open'] ) );
				list( $ch, $cm ) = array_map( 'intval', explode( ':', $slot['close'] ) );
				$start           = $date->setTime( $oh, $om );
				if ( self::END_OF_DAY === $slot['close'] ) {
					$end = $date->modify( '+1 day' ); // 23:59 = até a meia-noite.
				} else {
					$end = $date->setTime( $ch, $cm );
					if ( $end <= $start ) {
						$end = $end->modify( '+1 day' ); // cruza a meia-noite.
					}
				}
				$windows[] = array( $start, $end );
			}
		}

		usort( $windows, static fn ( $a, $b ) => $a[0] <=> $b[0] );

		// Une janelas que se encostam ou se sobrepõem (ex.: 18–00 e 00–02).
		$merged = array();
		foreach ( $windows as $w ) {
			$last = count( $merged ) - 1;
			if ( $last >= 0 && $w[0] <= $merged[ $last ][1] ) {
				if ( $w[1] > $merged[ $last ][1] ) {
					$merged[ $last ][1] = $w[1];
				}
				continue;
			}
			$merged[] = $w;
		}

		if ( $buffer > 0 ) {
			foreach ( $merged as $k => $w ) {
				$merged[ $k ][1] = $w[1]->modify( '-' . $buffer . ' minutes' );
				if ( $merged[ $k ][1] <= $w[0] ) {
					unset( $merged[ $k ] );
				}
			}
			$merged = array_values( $merged );
		}

		return $merged;
	}

	/**
	 * Situação agora.
	 *
	 * @return array{is_open:bool, force_status:?string, closes_at:?string, opens_at:?string, always_open:bool}
	 */
	public static function status( ?\DateTimeImmutable $now = null ): array {
		$now   = ( $now ?? Date::now() )->setTimezone( Date::tz() );
		$force = Settings::get( 'force_status' );
		$force = in_array( $force, array( 'open', 'closed' ), true ) ? $force : null;

		$result = array(
			'is_open'      => false,
			'force_status' => $force,
			'closes_at'    => null,
			'opens_at'     => null,
			'always_open'  => false,
		);

		if ( 'open' === $force ) {
			$result['is_open'] = true;
			return $result;
		}

		if ( ! self::hasSchedule() ) {
			$result['is_open']     = 'closed' !== $force;
			$result['always_open'] = true;
			return $result;
		}

		foreach ( self::windows( $now ) as $w ) {
			if ( $w[0] <= $now && $now < $w[1] ) {
				if ( 'closed' !== $force ) {
					$result['is_open'] = true;
					// Só mostra o fechamento se for nas próximas 24h (aberta direto
					// vários dias não "fecha às 00:00").
					if ( $w[1]->getTimestamp() - $now->getTimestamp() <= DAY_IN_SECONDS ) {
						$result['closes_at'] = $w[1]->format( 'H:i' );
					}
				}
				continue;
			}
			if ( $w[0] > $now && null === $result['opens_at'] && 'closed' !== $force ) {
				$result['opens_at'] = $w[0]->format( DATE_ATOM );
			}
		}

		if ( $result['is_open'] ) {
			$result['opens_at'] = null;
		}

		return $result;
	}

	public static function isOpen( ?\DateTimeImmutable $now = null ): bool {
		return self::status( $now )['is_open'];
	}

	/** Dia da semana no fuso da loja ("monday"...). */
	public static function todayKey( ?\DateTimeImmutable $now = null ): string {
		return strtolower( ( $now ?? Date::now() )->setTimezone( Date::tz() )->format( 'l' ) );
	}

	/**
	 * Horários enviados pelo painel → formato gravado (business_hours), com
	 * os sete dias. Erros saem por campo: business_hours.monday.0.close.
	 *
	 * @throws ValidationException
	 */
	public static function validate( $input ): array {
		$input  = is_array( $input ) ? $input : array();
		$out    = array();
		$errors = array();

		foreach ( self::DAYS as $day ) {
			$out[ $day ] = array();
			$slots       = $input[ $day ] ?? array();
			if ( '' === $slots || null === $slots ) {
				continue; // dia fechado (o FormData manda lista vazia como "").
			}
			if ( ! is_array( $slots ) ) {
				$errors[ 'business_hours.' . $day ] = 'Formato inválido.';
				continue;
			}
			if ( count( $slots ) > self::MAX_SLOTS_PER_DAY ) {
				$errors[ 'business_hours.' . $day ] = sprintf( 'Use no máximo %d horários por dia.', self::MAX_SLOTS_PER_DAY );
				continue;
			}

			foreach ( array_values( $slots ) as $i => $slot ) {
				$key   = 'business_hours.' . $day . '.' . $i;
				$open  = is_array( $slot ) ? self::strictTime( $slot['open'] ?? '' ) : null;
				$close = is_array( $slot ) ? self::strictTime( $slot['close'] ?? '' ) : null;

				if ( null === $open ) {
					$errors[ $key . '.open' ] = 'Use o formato 00:00.';
					continue;
				}
				if ( null === $close ) {
					$errors[ $key . '.close' ] = 'Use o formato 00:00.';
					continue;
				}
				if ( $open === $close ) {
					$errors[ $key . '.close' ] = 'A abertura e o fechamento estão iguais. Para abrir o dia todo, use 00:00 até 23:59.';
					continue;
				}
				$out[ $day ][] = array(
					'open'  => $open,
					'close' => $close,
				);
			}

			usort( $out[ $day ], static fn ( $a, $b ) => strcmp( $a['open'], $b['open'] ) );
		}

		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors, 'Alguns horários não foram aceitos. Confira os campos marcados.' );
		}

		return $out;
	}

	/** "HH:MM" com dois dígitos (o que o campo de hora manda); "24:00" vira "23:59". */
	private static function strictTime( $value ): ?string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '24:00' === $value ) {
			return self::END_OF_DAY;
		}
		if ( preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(:00)?$/', $value, $m ) ) {
			return $m[1] . ':' . $m[2];
		}
		return null;
	}

	/** "HH:MM" válido ou null. Aceita "24:00" como meia-noite. */
	private static function time( $value ): ?string {
		$value = trim( (string) $value );
		if ( '24:00' === $value ) {
			return '00:00';
		}
		if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $m ) ) {
			return null;
		}
		return sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] );
	}
}
