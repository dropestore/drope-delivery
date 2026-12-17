<?php
/**
 * Dados da loja em texto pronto, para as tags dinâmicas do Elementor e para
 * as telas de páginas e boas-vindas.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Integrations;

use DropeDelivery\Core\Settings;
use DropeDelivery\Store\Hours;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class StoreInfo {

	private const WEEKDAYS = array(
		1 => 'segunda',
		2 => 'terça',
		3 => 'quarta',
		4 => 'quinta',
		5 => 'sexta',
		6 => 'sábado',
		7 => 'domingo',
	);

	public static function name(): string {
		return Settings::storeName();
	}

	/** Link da loja online (página Cardápio ou o início do site). */
	public static function storeUrl(): string {
		$urls = '\\DropeDelivery\\Storefront\\Urls';
		if ( class_exists( $urls ) && method_exists( $urls, 'store' ) ) {
			$url = (string) $urls::store();
			if ( '' !== $url ) {
				return $url;
			}
		}
		return Settings::storeUrl();
	}

	/**
	 * "Aberta agora", "Aberta até 23:00", "Fechada · abre hoje às 18:00".
	 */
	public static function statusText( string $openText = 'Aberta agora', string $closedText = 'Fechada agora', bool $withTime = true ): string {
		$status = Hours::status();

		if ( $status['is_open'] ) {
			if ( $withTime && ! empty( $status['closes_at'] ) ) {
				return sprintf( '%s · fecha às %s', $openText, $status['closes_at'] );
			}
			return $openText;
		}

		if ( $withTime && ! empty( $status['opens_at'] ) ) {
			$when = self::when( (string) $status['opens_at'] );
			if ( '' !== $when ) {
				return sprintf( '%s · abre %s', $closedText, $when );
			}
		}
		return $closedText;
	}

	public static function isOpen(): bool {
		return Hours::isOpen();
	}

	/**
	 * Horário de hoje: "11:00 às 14:00 e 18:00 às 23:00".
	 *
	 * @param string $closedText quando não abre hoje
	 * @param string $alwaysText quando não há horários cadastrados (sempre aberta)
	 */
	public static function todayText( string $closedText = 'Fechada hoje', string $alwaysText = 'Aberta o dia todo' ): string {
		if ( ! Hours::hasSchedule() ) {
			return $alwaysText;
		}

		$slots = Hours::schedule()[ Hours::todayKey() ] ?? array();
		if ( empty( $slots ) ) {
			return $closedText;
		}

		usort( $slots, static fn ( array $a, array $b ): int => strcmp( $a['open'], $b['open'] ) );

		$parts = array_map(
			static fn ( array $slot ): string => sprintf( '%s às %s', $slot['open'], $slot['close'] ),
			$slots
		);

		if ( count( $parts ) > 1 ) {
			$last = array_pop( $parts );
			return implode( ', ', $parts ) . ' e ' . $last;
		}
		return $parts[0];
	}

	/** Link do WhatsApp da loja (vazio se não houver número). */
	public static function whatsappUrl( string $message = '' ): string {
		$number = Settings::string( 'whatsapp' );
		if ( '' === trim( $number ) ) {
			return '';
		}
		return Phone::whatsappLink( $number, $message );
	}

	public static function minimumOrderCents(): int {
		return max( 0, Settings::int( 'minimum_order_value' ) );
	}

	/** "R$ 20,00" ou o texto de "sem pedido mínimo". */
	public static function minimumOrderText( string $noneText = 'Sem pedido mínimo' ): string {
		$cents = self::minimumOrderCents();
		return $cents > 0 ? Money::format( $cents ) : $noneText;
	}

	/**
	 * Tempo estimado em minutos.
	 *
	 * @param string $type delivery (entrega) ou pickup (retirada)
	 */
	public static function minutes( string $type = 'delivery' ): int {
		$key = 'pickup' === $type ? 'estimated_pickup_minutes' : 'estimated_delivery_minutes';
		return max( 0, Settings::int( $key ) );
	}

	/** "45 min", "1h 30min" ou vazio. */
	public static function minutesText( string $type = 'delivery' ): string {
		$minutes = self::minutes( $type );
		if ( $minutes <= 0 ) {
			return '';
		}
		if ( $minutes < 60 ) {
			return $minutes . ' min';
		}
		$hours = intdiv( $minutes, 60 );
		$rest  = $minutes % 60;
		return $rest > 0 ? sprintf( '%dh %dmin', $hours, $rest ) : sprintf( '%dh', $hours );
	}

	/** "hoje às 18:00", "amanhã às 11:00", "na sexta às 18:00". */
	private static function when( string $iso ): string {
		try {
			$tz   = Date::tz();
			$at   = ( new \DateTimeImmutable( $iso ) )->setTimezone( $tz );
			$now  = Date::now()->setTimezone( $tz );
			$days = (int) $now->setTime( 0, 0 )->diff( $at->setTime( 0, 0 ) )->format( '%r%a' );
		} catch ( \Throwable $e ) {
			return '';
		}

		$time = $at->format( 'H:i' );
		if ( 0 === $days ) {
			return 'hoje às ' . $time;
		}
		if ( 1 === $days ) {
			return 'amanhã às ' . $time;
		}
		$weekday = self::WEEKDAYS[ (int) $at->format( 'N' ) ] ?? '';
		$prefix  = in_array( (int) $at->format( 'N' ), array( 6, 7 ), true ) ? 'no ' : 'na ';
		return '' !== $weekday ? $prefix . $weekday . ' às ' . $time : '';
	}
}
