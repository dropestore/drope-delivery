<?php
/**
 * Dias e horários de venda de produtos e categorias (café da manhã, almoço
 * executivo, rodízio de sexta...).
 *
 * Janelas (coluna JSON availability_windows em products e categories):
 *
 *   [
 *     {"days": [1, 2, 3, 4, 5], "start": "07:00", "end": "10:30"},
 *     {"days": [5, 6],          "start": "18:00", "end": "02:00"}    // vira a meia-noite
 *   ]
 *
 *  - days: 0 = domingo ... 6 = sábado;
 *  - start/end: "HH:MM" no fuso da loja; o fim vale o minuto inteiro (até 10:30:59);
 *  - end < start: a janela vira a meia-noite e vale pelo dia do INÍCIO
 *    ("sex 18:00 às 02:00" ainda vale no sábado à 01:00);
 *  - no máximo MAX_WINDOWS janelas; null ou lista vazia = sempre.
 *
 * Herança: produto sem janelas próprias usa as da categoria. Janelas próprias
 * têm prioridade (não somam com as da categoria).
 *
 * Produtos e categorias são as linhas do banco (arrays). Passe a categoria
 * quando já tiver em mãos, para evitar consulta.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

use DropeDelivery\Database\DB;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class Availability {

	public const MAX_WINDOWS = 4;

	private const DAY_SHORT = array( 'dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb' );

	private const DAY_PLURAL = array( 'aos domingos', 'às segundas', 'às terças', 'às quartas', 'às quintas', 'às sextas', 'aos sábados' );

	/** @var array<int, array|null> categorias já lidas nesta requisição */
	private static array $categories = array();

	// ── Regras ──────────────────────────────────────────────────────────────

	/** Produto à venda em $at: ligado, categoria ativa e dentro dos dias e horários. */
	public static function isAvailableAt( array $product, \DateTimeInterface $at, ?array $category = null ): bool {
		if ( empty( $product['is_available'] ) || ! empty( $product['deleted_at'] ) ) {
			return false;
		}
		$category = $category ?? self::categoryOf( $product );
		if ( null !== $category && empty( $category['is_active'] ) ) {
			return false;
		}
		return self::isWithinWindowsAt( $product, $at, $category );
	}

	/** Só a regra de dias e horários (sem janelas = sempre dentro). */
	public static function isWithinWindowsAt( array $product, \DateTimeInterface $at, ?array $category = null ): bool {
		$windows = self::windowsFor( $product, $category );
		return array() === $windows || self::windowsMatch( $windows, $at );
	}

	public static function isAvailableNow( array $product, ?array $category = null ): bool {
		return self::isAvailableAt( $product, new \DateTimeImmutable( 'now', wp_timezone() ), $category );
	}

	/** O produto (ou a categoria dele) tem dias e horários definidos? */
	public static function hasSchedule( array $product, ?array $category = null ): bool {
		return array() !== self::windowsFor( $product, $category );
	}

	/**
	 * Janelas efetivas: as do produto ou, se ele não tiver, as da categoria.
	 *
	 * @return list<array{days: list<int>, start: string, end: string}>
	 */
	public static function windowsFor( array $product, ?array $category = null ): array {
		$own = self::normalizeWindows( $product['availability_windows'] ?? null );
		if ( null !== $own ) {
			return $own;
		}
		$category = $category ?? self::categoryOf( $product );
		return null !== $category ? ( self::normalizeWindows( $category['availability_windows'] ?? null ) ?? array() ) : array();
	}

	/**
	 * As janelas (já normalizadas) casam com o instante $at, no fuso da loja?
	 *
	 * @param list<array{days: list<int>, start: string, end: string}> $windows
	 */
	public static function windowsMatch( array $windows, \DateTimeInterface $at, ?\DateTimeZone $tz = null ): bool {
		$local  = \DateTimeImmutable::createFromInterface( $at )->setTimezone( $tz ?? wp_timezone() );
		$day    = (int) $local->format( 'w' );
		$prev   = ( $day + 6 ) % 7;
		$minute = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );

		foreach ( $windows as $w ) {
			$start = self::minutes( $w['start'] );
			$end   = self::minutes( $w['end'] );
			if ( $end > $start ) {
				if ( in_array( $day, $w['days'], true ) && $minute >= $start && $minute <= $end ) {
					return true;
				}
			} else {
				// Vira a meia-noite: a noite é no dia da janela; a madrugada, no dia seguinte.
				if ( in_array( $day, $w['days'], true ) && $minute >= $start ) {
					return true;
				}
				if ( in_array( $prev, $w['days'], true ) && $minute <= $end ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Próximo início de janela depois de $from (null = sem horário ou nada em 8 dias).
	 * Se $from já está dentro de uma janela, devolve o PRÓXIMO início, não o atual.
	 */
	public static function nextStart( array $product, \DateTimeInterface $from, ?array $category = null ): ?\DateTimeImmutable {
		return self::nextStartOf( self::windowsFor( $product, $category ), $from );
	}

	/** @param list<array{days: list<int>, start: string, end: string}> $windows */
	public static function nextStartOf( array $windows, \DateTimeInterface $from, ?\DateTimeZone $tz = null ): ?\DateTimeImmutable {
		if ( array() === $windows ) {
			return null;
		}
		$local = \DateTimeImmutable::createFromInterface( $from )->setTimezone( $tz ?? wp_timezone() );
		$today = $local->setTime( 0, 0 );

		for ( $offset = 0; $offset <= 7; $offset++ ) {
			$date = $today->modify( '+' . $offset . ' days' );
			$best = null;
			foreach ( $windows as $w ) {
				if ( ! in_array( (int) $date->format( 'w' ), $w['days'], true ) ) {
					continue;
				}
				[ $h, $i ] = array_map( 'intval', explode( ':', $w['start'] ) );
				$start     = $date->setTime( $h, $i );
				if ( $start > $local && ( null === $best || $start < $best ) ) {
					$best = $start;
				}
			}
			if ( null !== $best ) {
				return $best;
			}
		}

		return null;
	}

	// ── Textos ──────────────────────────────────────────────────────────────

	/** "Disponível de seg a sex, 7h às 10h30" ou null quando é sempre. */
	public static function windowText( array $product, ?array $category = null ): ?string {
		$text = self::describeWindows( self::windowsFor( $product, $category ) );
		return null !== $text ? 'Disponível ' . $text : null;
	}

	/** Texto da categoria (cabeçalho da seção no cardápio). */
	public static function categoryWindowText( array $category ): ?string {
		$text = self::describeWindows( self::normalizeWindows( $category['availability_windows'] ?? null ) ?? array() );
		return null !== $text ? 'Disponível ' . $text : null;
	}

	/**
	 * "de seg a sex, 7h às 10h30; sáb e dom, 8h às 12h" (sem o "Disponível").
	 * Janelas com os mesmos dias viram um trecho só: "de seg a sex, 11h às 14h e 18h às 22h".
	 */
	public static function describeWindows( $windows ): ?string {
		$windows = self::normalizeWindows( $windows );
		if ( null === $windows ) {
			return null;
		}

		$groups = array();
		foreach ( $windows as $w ) {
			$key                     = implode( ',', $w['days'] );
			$groups[ $key ]['days']  = $w['days'];
			$groups[ $key ]['times'][] = ( '00:00' === $w['start'] && '23:59' === $w['end'] )
				? 'o dia todo'
				: self::clock( $w['start'] ) . ' às ' . self::clock( $w['end'] );
		}

		$parts = array();
		foreach ( $groups as $g ) {
			$parts[] = self::describeDays( $g['days'] ) . ', ' . self::joinPt( array_values( array_unique( $g['times'] ) ) );
		}

		return implode( '; ', $parts );
	}

	/** "de seg a sex", "sáb e dom", "aos sábados", "todos os dias", "seg, qua e sex". */
	public static function describeDays( array $days ): string {
		$days = array_values( array_unique( array_map( 'intval', $days ) ) );
		sort( $days );
		if ( 7 === count( $days ) ) {
			return 'todos os dias';
		}
		if ( 1 === count( $days ) ) {
			return self::DAY_PLURAL[ $days[0] ] ?? '';
		}

		// Começa logo depois de um dia de folga, para juntar sequências que
		// passam pelo domingo (sex, sáb, dom = "de sex a dom").
		$first = $days[0];
		foreach ( $days as $d ) {
			if ( ! in_array( ( $d + 6 ) % 7, $days, true ) ) {
				$first = $d;
				break;
			}
		}
		$runs = array();
		$run  = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$d = ( $first + $i ) % 7;
			if ( in_array( $d, $days, true ) ) {
				$run[] = $d;
			} elseif ( array() !== $run ) {
				$runs[] = $run;
				$run    = array();
			}
		}
		if ( array() !== $run ) {
			$runs[] = $run;
		}

		$items = array();
		foreach ( $runs as $r ) {
			if ( count( $r ) >= 3 ) {
				$items[] = 'de ' . self::DAY_SHORT[ $r[0] ] . ' a ' . self::DAY_SHORT[ $r[ count( $r ) - 1 ] ];
			} else {
				foreach ( $r as $d ) {
					$items[] = self::DAY_SHORT[ $d ];
				}
			}
		}

		return self::joinPt( $items );
	}

	/** "hoje às 18h", "amanhã às 7h", "seg às 7h" (null = sem próximo horário). */
	public static function nextStartText( array $product, ?\DateTimeInterface $from = null, ?array $category = null ): ?string {
		return self::nextStartTextOf( self::windowsFor( $product, $category ), $from ?? new \DateTimeImmutable( 'now', wp_timezone() ) );
	}

	/** @param list<array{days: list<int>, start: string, end: string}> $windows */
	public static function nextStartTextOf( array $windows, \DateTimeInterface $from, ?\DateTimeZone $tz = null ): ?string {
		$tz   = $tz ?? wp_timezone();
		$from = \DateTimeImmutable::createFromInterface( $from )->setTimezone( $tz );
		$next = self::nextStartOf( $windows, $from, $tz );
		if ( null === $next ) {
			return null;
		}
		$days = (int) $from->setTime( 0, 0 )->diff( $next->setTime( 0, 0 ) )->days;
		if ( 0 === $days ) {
			$when = 'hoje';
		} elseif ( 1 === $days ) {
			$when = 'amanhã';
		} else {
			$when = self::DAY_SHORT[ (int) $next->format( 'w' ) ];
		}

		return $when . ' às ' . self::clock( $next->format( 'H:i' ) );
	}

	/**
	 * Mensagem para o cliente quando o item está fora do horário. Ex.:
	 * "Café da manhã" está fora do horário de venda agora. Disponível de seg a sex, 7h às 10h30.
	 */
	public static function outsideWindowMessage( array $product, ?\DateTimeInterface $at = null, ?array $category = null ): string {
		$window = self::windowText( $product, $category );
		$isNow  = null === $at || abs( time() - $at->getTimestamp() ) < 120;
		$name   = (string) ( $product['name'] ?? 'Este item' );
		$lead   = $isNow
			? sprintf( '"%s" está fora do horário de venda agora.', $name )
			: sprintf( '"%s" não está disponível no horário escolhido.', $name );

		return null !== $window ? $lead . ' ' . $window . '.' : $lead;
	}

	// ── Validação e normalização ────────────────────────────────────────────

	/**
	 * Janelas limpas (dias únicos e ordenados, horas "HH:MM") ou null quando
	 * não há nenhuma válida (= sempre). Aceita array ou JSON. Descarta o que
	 * estiver inválido; para recusar com mensagem, use validationErrors().
	 *
	 * @return list<array{days: list<int>, start: string, end: string}>|null
	 */
	public static function normalizeWindows( $raw ): ?array {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) || array() === $raw ) {
			return null;
		}

		$out = array();
		foreach ( $raw as $w ) {
			if ( ! is_array( $w ) ) {
				continue;
			}
			$days  = self::cleanDays( $w['days'] ?? null );
			$start = self::cleanTime( $w['start'] ?? null );
			$end   = self::cleanTime( $w['end'] ?? null );
			if ( array() === $days || null === $start || null === $end || $start === $end ) {
				continue;
			}
			$out[] = array(
				'days'  => $days,
				'start' => $start,
				'end'   => $end,
			);
			if ( count( $out ) >= self::MAX_WINDOWS ) {
				break;
			}
		}

		return array() !== $out ? $out : null;
	}

	/** Janelas prontas para gravar na coluna (null = sempre). */
	public static function encode( $raw ): ?string {
		$windows = self::normalizeWindows( $raw );
		return null === $windows ? null : wp_json_encode( $windows );
	}

	/**
	 * Problemas das janelas enviadas (lista vazia = válidas). Mensagens em pt-BR.
	 *
	 * @return list<string>
	 */
	public static function validationErrors( $raw ): array {
		if ( null === $raw || array() === $raw || '' === $raw ) {
			return array();
		}
		if ( ! \DropeDelivery\Support\Arr::isList( $raw ) ) {
			return array( 'Envie os horários como uma lista de janelas com dias, início e fim.' );
		}
		if ( count( $raw ) > self::MAX_WINDOWS ) {
			return array( 'Use no máximo ' . self::MAX_WINDOWS . ' horários.' );
		}

		$errors = array();
		foreach ( $raw as $i => $w ) {
			$n = $i + 1;
			if ( ! is_array( $w ) ) {
				$errors[] = "Horário {$n}: formato inválido.";
				continue;
			}
			$days = $w['days'] ?? null;
			if ( ! is_array( $days ) || array() === $days ) {
				$errors[] = "Horário {$n}: escolha pelo menos um dia da semana.";
			} else {
				foreach ( $days as $d ) {
					if ( false === filter_var( $d, FILTER_VALIDATE_INT ) || (int) $d < 0 || (int) $d > 6 ) {
						$errors[] = "Horário {$n}: dia da semana inválido (use 0 = domingo até 6 = sábado).";
						break;
					}
				}
			}
			$start = self::cleanTime( $w['start'] ?? null );
			$end   = self::cleanTime( $w['end'] ?? null );
			if ( null === $start || null === $end ) {
				$errors[] = "Horário {$n}: informe início e fim no formato HH:MM, por exemplo 07:00 e 10:30.";
			} elseif ( $start === $end ) {
				$errors[] = "Horário {$n}: o fim precisa ser diferente do início. Para o dia todo, use 00:00 às 23:59.";
			}
		}

		return $errors;
	}

	/**
	 * Confere as janelas enviadas em $field e devolve a versão limpa (null = sempre).
	 *
	 * @throws ValidationException
	 */
	public static function validated( $raw, string $field = 'availability_windows' ): ?array {
		$errors = self::validationErrors( $raw );
		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, $errors[0] );
		}
		return self::normalizeWindows( $raw );
	}

	/** Esquece as categorias lidas (depois de editar uma categoria). */
	public static function flush(): void {
		self::$categories = array();
	}

	// ── Internos ────────────────────────────────────────────────────────────

	private static function categoryOf( array $product ): ?array {
		$id = (int) ( $product['category_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $id, self::$categories ) ) {
			self::$categories[ $id ] = DB::query( 'categories' )->select( 'id', 'is_active', 'availability_windows' )->find( $id );
		}
		return self::$categories[ $id ];
	}

	/** @return list<int> */
	private static function cleanDays( $days ): array {
		if ( ! is_array( $days ) ) {
			return array();
		}
		$out = array();
		foreach ( $days as $d ) {
			if ( false !== filter_var( $d, FILTER_VALIDATE_INT ) && (int) $d >= 0 && (int) $d <= 6 ) {
				$out[ (int) $d ] = (int) $d;
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	/** "7:00", "07:00", "07:00:00" → "07:00"; inválido → null. */
	private static function cleanTime( $time ): ?string {
		if ( ! is_string( $time ) || ! preg_match( '/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim( $time ), $m ) ) {
			return null;
		}
		$h = (int) $m[1];
		$i = (int) $m[2];
		if ( $h > 23 || $i > 59 ) {
			return null;
		}
		return sprintf( '%02d:%02d', $h, $i );
	}

	private static function minutes( string $time ): int {
		[ $h, $i ] = array_map( 'intval', explode( ':', $time ) );
		return $h * 60 + $i;
	}

	/** "07:00" → "7h"; "10:30" → "10h30"; "00:00" → "0h". */
	private static function clock( string $time ): string {
		[ $h, $i ] = array_map( 'intval', explode( ':', $time ) );
		return $h . 'h' . ( $i > 0 ? sprintf( '%02d', $i ) : '' );
	}

	/** ["a", "b", "c"] → "a, b e c". */
	private static function joinPt( array $items ): string {
		if ( count( $items ) <= 1 ) {
			return (string) ( $items[0] ?? '' );
		}
		$last = array_pop( $items );
		return implode( ', ', $items ) . ' e ' . $last;
	}
}
