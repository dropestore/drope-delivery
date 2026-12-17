<?php
/**
 * Boas-vindas (grátis): quem nunca pediu neste aparelho vê, na loja, um aviso
 * com o cupom do primeiro pedido (porte do módulo "welcome" do SaaS).
 *
 * Configuração (Settings, grupo "welcome"):
 *   { enabled:bool, coupon_id:?int, title:string (até 60), message:string (até 240) }
 *
 * A mensagem aceita {codigo} e {desconto}. A loja recebe o aviso em
 * StoreConfig "welcome" só quando está ligado e o cupom ainda vale para
 * qualquer cliente novo: ligado, só de primeiro pedido, sem dono (não é
 * prêmio pessoal), dentro das datas e sem ter esgotado. Quem já pediu neste
 * aparelho não vê: a loja confere no navegador, porque o HTML é o mesmo para
 * todos (cache de página).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Cache;
use DropeDelivery\Core\Settings;
use DropeDelivery\Coupons\Coupons;
use DropeDelivery\Database\DB;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;

defined( 'ABSPATH' ) || exit;

final class Welcome {

	/** Chave nas configurações. */
	public const KEY = 'welcome';

	public const TITLE_MAX   = 60;
	public const MESSAGE_MAX = 240;

	public const DEFAULT_TITLE   = 'Boas-vindas!';
	public const DEFAULT_MESSAGE = 'Primeiro pedido? Use o cupom {codigo} e ganhe {desconto}.';

	/** Cupons na lista do painel (como no SaaS). */
	private const OPTIONS_LIMIT = 100;

	public static function defaults(): array {
		return array(
			'enabled'   => false,
			'coupon_id' => null,
			'title'     => self::DEFAULT_TITLE,
			'message'   => self::DEFAULT_MESSAGE,
		);
	}

	/** Filtro drope_delivery_settings_defaults. */
	public static function settingsDefaults( $defaults ): array {
		$defaults = (array) $defaults;
		if ( ! isset( $defaults[ self::KEY ] ) || ! is_array( $defaults[ self::KEY ] ) ) {
			$defaults[ self::KEY ] = self::defaults();
		}
		return $defaults;
	}

	// ── Configuração ────────────────────────────────────────────────────────

	/** O que está salvo, já limpo. */
	public static function config(): array {
		$saved = Settings::get( self::KEY, array() );
		return self::normalize( is_array( $saved ) ? $saved : array() );
	}

	/** Limpa o que veio do formulário (ou do banco): texto de uma linha, nos tamanhos máximos. */
	public static function normalize( array $data ): array {
		$title   = self::clean( $data['title'] ?? '', self::TITLE_MAX );
		$message = self::clean( $data['message'] ?? '', self::MESSAGE_MAX );
		$coupon  = $data['coupon_id'] ?? null;

		return array(
			'enabled'   => (bool) filter_var( $data['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN ),
			'coupon_id' => is_numeric( $coupon ) && (int) $coupon > 0 ? (int) $coupon : null,
			'title'     => '' !== $title ? $title : self::DEFAULT_TITLE,
			'message'   => '' !== $message ? $message : self::DEFAULT_MESSAGE,
		);
	}

	/** Salva (já validado por quem chama). Settings::update derruba o cache da loja. */
	public static function save( array $data ): array {
		$clean = self::normalize( $data );
		Settings::update( array( self::KEY => $clean ) );
		return $clean;
	}

	private static function clean( $value, int $max ): string {
		$value = is_scalar( $value ) ? wp_strip_all_tags( (string) $value ) : '';
		$value = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		return mb_substr( $value, 0, $max );
	}

	// ── Cupom ───────────────────────────────────────────────────────────────

	/**
	 * Cupons que podem ser o das boas-vindas (a lista do painel), por código.
	 *
	 * @return list<array{id:int, code:string, label:string, starts:?string}>
	 */
	public static function couponOptions(): array {
		$today = self::today();
		$rows  = DB::query( 'coupons' )
			->whereNull( 'deleted_at' )
			->where( 'is_active', 1 )
			->where( 'first_order_only', 1 )
			->whereRaw( "customer_phone IS NULL OR customer_phone = ''" )
			->whereRaw( 'source IS NULL OR source NOT IN (' . implode( ', ', array_fill( 0, count( Coupons::REWARD_SOURCES ), '?' ) ) . ')', Coupons::REWARD_SOURCES )
			->whereRaw( 'valid_until IS NULL OR valid_until >= ?', array( $today ) )
			->whereRaw( 'usage_limit IS NULL OR usage_count < usage_limit' )
			->orderBy( 'code' )
			->limit( self::OPTIONS_LIMIT )
			->get();

		return array_map( array( self::class, 'option' ), $rows );
	}

	/** Linha do banco → item da lista do painel. */
	public static function option( array $row ): array {
		$from = Coupons::date( $row['valid_from'] ?? null );
		return array(
			'id'     => (int) $row['id'],
			'code'   => (string) $row['code'],
			'label'  => self::couponLabel( $row ),
			// Ainda não começou: aparece na loja a partir desta data.
			'starts' => null !== $from && $from > self::today() ? $from : null,
		);
	}

	/**
	 * Por que o cupom não serve (ou null quando serve). As datas de início
	 * não contam aqui: o cupom pode ser escolhido antes e aparece quando começar.
	 */
	public static function couponProblem( ?array $row ): ?string {
		if ( null === $row || ! empty( $row['deleted_at'] ) ) {
			return 'O cupom escolhido foi excluído.';
		}

		$code  = (string) $row['code'];
		$until = Coupons::date( $row['valid_until'] ?? null );
		$limit = $row['usage_limit'] ?? null;

		if ( Coupons::isReward( $row ) || ! empty( $row['customer_phone'] ) ) {
			return sprintf( 'O cupom %s é um prêmio pessoal: escolha um cupom da loja.', $code );
		}
		if ( empty( $row['is_active'] ) ) {
			return sprintf( 'O cupom %s está desligado.', $code );
		}
		if ( empty( $row['first_order_only'] ) ) {
			return sprintf( 'O cupom %s não é mais só de primeiro pedido.', $code );
		}
		if ( null !== $until && $until < self::today() ) {
			return sprintf( 'O cupom %s venceu em %s.', $code, self::dayMonthYear( $until ) );
		}
		if ( null !== $limit && '' !== $limit && (int) ( $row['usage_count'] ?? 0 ) >= (int) $limit ) {
			return sprintf( 'O cupom %s esgotou.', $code );
		}
		return null;
	}

	/** Serve para as boas-vindas (o painel aceita) e já começou a valer (a loja mostra)? */
	public static function isLive( ?array $row ): bool {
		if ( null === $row || null !== self::couponProblem( $row ) ) {
			return false;
		}
		$from = Coupons::date( $row['valid_from'] ?? null );
		return null === $from || $from <= self::today();
	}

	/** "10% de desconto", "R$ 5,00 no frete", "frete grátis" (o couponLabel do SaaS). */
	public static function couponLabel( array $row ): string {
		$type   = Coupons::type( $row );
		$format = Coupons::formatOf( $row );
		$amount = (int) ( $row['amount'] ?? 0 );

		if ( 'delivery' === $type && 'percentage' === $format && $amount >= 100 ) {
			return 'frete grátis';
		}
		$what = 'delivery' === $type ? ' no frete' : ' de desconto';
		return ( 'percentage' === $format ? $amount . '%' : Money::format( $amount ) ) . $what;
	}

	// ── Loja ────────────────────────────────────────────────────────────────

	/**
	 * O aviso que a loja recebe (StoreConfig "welcome"), ou null sem aviso.
	 * Nada de dado de cliente: é o mesmo para todos.
	 *
	 * @return array{title:string, message:string, parts:list<array{text:string, strong:bool}>, code:string, discount:string, until:?string}|null
	 */
	public static function forStore(): ?array {
		$cfg = self::config();
		if ( ! $cfg['enabled'] || null === $cfg['coupon_id'] ) {
			return null;
		}

		$id  = (int) $cfg['coupon_id'];
		$row = Cache::remember(
			'coupons',
			'welcome:' . $id,
			5 * MINUTE_IN_SECONDS,
			static fn (): array => Coupons::find( $id ) ?? array()
		);
		$row = is_array( $row ) && ! empty( $row['id'] ) ? $row : null;
		if ( ! self::isLive( $row ) ) {
			return null;
		}

		$code     = (string) $row['code'];
		$discount = self::couponLabel( $row );
		$parts    = self::parts( $cfg['message'], $code, $discount );

		return array(
			'title'    => $cfg['title'],
			'message'  => implode( '', array_column( $parts, 'text' ) ),
			'parts'    => $parts,
			'code'     => $code,
			'discount' => $discount,
			// Último dia (a loja esconde sozinha depois, mesmo numa página do cache).
			'until'    => Coupons::date( $row['valid_until'] ?? null ),
		);
	}

	/**
	 * "Use o cupom {codigo} e ganhe {desconto}." → partes, com o código e o
	 * desconto em destaque.
	 *
	 * @return list<array{text:string, strong:bool}>
	 */
	public static function parts( string $message, string $code, string $discount ): array {
		$pieces = preg_split( '/(\{codigo\}|\{desconto\})/u', $message, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$parts  = array();

		foreach ( is_array( $pieces ) ? $pieces : array( $message ) as $piece ) {
			if ( '{codigo}' === $piece ) {
				$parts[] = array(
					'text'   => $code,
					'strong' => true,
				);
			} elseif ( '{desconto}' === $piece ) {
				$parts[] = array(
					'text'   => $discount,
					'strong' => true,
				);
			} else {
				$parts[] = array(
					'text'   => $piece,
					'strong' => false,
				);
			}
		}
		return $parts;
	}

	// ── Apoio ───────────────────────────────────────────────────────────────

	/** Hoje no fuso da loja ("Y-m-d"). */
	private static function today(): string {
		return Date::now()->format( 'Y-m-d' );
	}

	private static function dayMonthYear( string $ymd ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd );
		return $date ? $date->format( 'd/m/Y' ) : $ymd;
	}
}
