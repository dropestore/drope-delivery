<?php
/**
 * Cupom pessoal de prêmio: a API que a Roleta, a Raspadinha, a Fidelidade e a
 * Indicação usam para entregar o prêmio (porte do RewardIssuer do SaaS).
 *
 *   $reward = Rewards::issue( array(
 *       'source'     => 'loyalty',                 // wheel | scratch | loyalty | referral | vip
 *       'reference'  => 'card:12:3',               // o mesmo prêmio = o mesmo cupom (idempotente)
 *       'phone'      => '(11) 99999-8888',         // só este telefone usa
 *       'prize'      => array( 'type' => 'fixed', 'value' => 2000 ), // percent | fixed | free_delivery
 *       'valid_days' => 30,                        // 0 = sem validade
 *       'label'      => 'Cartão fidelidade: R$ 20,00 de desconto',
 *   ) );
 *   // → Rewards::format() + created (true só na chamada que criou)
 *
 * O cupom é um cupom comum da loja (tabela coupons, CouponService faz valer):
 * uso único, só para o telefone do dono (customer_phone), fora da vitrine e
 * da lista do painel (source em Coupons::REWARD_SOURCES).
 *
 * Idempotência sem coluna nova: o código sai de um HMAC de origem + referência
 * (com os sais do site, imprevisível de fora). Chamar de novo com a mesma
 * referência encontra o mesmo código e devolve o cupom que já existe, mesmo
 * desligado ou excluído: o mesmo prêmio nunca vira dois cupons, nem com dois
 * processos ao mesmo tempo (o código é UNIQUE no banco).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Coupons;

use DropeDelivery\Database\DB;
use DropeDelivery\Support\Crypto;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Rewards {

	/** Começo do código por origem (como no SaaS). */
	public const PREFIXES = array(
		'wheel'    => 'ROLETA',
		'scratch'  => 'RASPA',
		'loyalty'  => 'FIEL',
		'referral' => 'INDICA',
		'vip'      => 'VIP',
	);

	/** Tipos de prêmio em cupom. */
	public const PRIZES = array( 'percent', 'fixed', 'free_delivery' );

	/** Situações do cupom de prêmio. */
	public const STATUSES = array( 'available', 'used', 'expired', 'revoked' );

	/** Sem letras e números que se confundem (0/O, 1/I). */
	private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	/** Tentativas de código (colisão com outro cupom: praticamente nunca). */
	private const ATTEMPTS = 5;

	private const REFERENCE_MAX = 190;
	private const LABEL_MAX     = 255;
	private const VALID_MAX     = 3650;
	private const LIST_MAX      = 200;

	// ── Emitir ──────────────────────────────────────────────────────────────

	/**
	 * Emite o cupom do prêmio ou devolve o que já foi emitido para a mesma
	 * referência. Pode rodar dentro de uma transação (o aviso
	 * drope_delivery_reward_issued sai depois do commit).
	 *
	 * @param array $args {
	 *     @type string $source          wheel | scratch | loyalty | referral | vip
	 *     @type string $reference       identificador do prêmio na extensão (até 190 caracteres)
	 *     @type string $phone           telefone do dono (qualquer formato)
	 *     @type array  $prize           {type: percent|fixed|free_delivery, value: int} (percent 1–100; fixed em centavos)
	 *     @type int    $valid_days      validade: hoje + N dias, até o fim do dia (padrão 30; 0 = sem validade)
	 *     @type string $valid_until     ou a data final "Y-m-d" (fuso da loja)
	 *     @type int    $min_order_value pedido mínimo em centavos (padrão 0)
	 *     @type string $label           descrição do cupom no painel (padrão: o texto do prêmio)
	 *     @type string $referrer_phone  só na indicação: quem indicou (não pode usar o próprio código)
	 * }
	 * @return array Rewards::format() + created (bool)
	 * @throws \InvalidArgumentException dados inválidos
	 * @throws \RuntimeException         sem código livre (não deve acontecer)
	 */
	public static function issue( array $args ): array {
		$data = self::validate( $args );

		for ( $attempt = 0; $attempt < self::ATTEMPTS; $attempt++ ) {
			$code = self::code( $data['source'], $data['reference'], $attempt );

			$existing = self::lookup( $code, false );
			if ( null !== $existing ) {
				if ( self::owns( $existing, $data ) ) {
					return self::format( $existing ) + array( 'created' => false );
				}
				continue; // código de outro cupom: próxima tentativa.
			}

			$id = self::insert( $code, $data );
			if ( $id > 0 ) {
				$row    = DB::query( 'coupons' )->where( 'id', $id )->first();
				$reward = self::format( (array) $row );
				DB::afterCommit(
					static function () use ( $reward, $data ): void {
						/**
						 * Prêmio emitido (cupom pessoal criado), depois do commit.
						 *
						 * @param array $reward Rewards::format()
						 * @param array $args   os dados da emissão, já limpos
						 */
						do_action( 'drope_delivery_reward_issued', $reward, $data );
					}
				);
				return $reward + array( 'created' => true );
			}

			// Outro processo gravou o mesmo código agora: leitura atual (com trava compartilhada).
			$existing = self::lookup( $code, true );
			if ( null !== $existing && self::owns( $existing, $data ) ) {
				return self::format( $existing ) + array( 'created' => false );
			}
		}

		throw new \RuntimeException( 'Não foi possível gerar o código do prêmio. Tente de novo.' );
	}

	/**
	 * O cupom já emitido para esta referência (sem criar nada). Com $phone,
	 * só o do mesmo dono.
	 */
	public static function find( string $source, string $reference, string $phone = '' ): ?array {
		$reference = trim( $reference );
		if ( ! isset( self::PREFIXES[ $source ] ) || '' === $reference ) {
			return null;
		}
		$key = '' !== $phone ? Phone::key( $phone ) : '';
		for ( $attempt = 0; $attempt < self::ATTEMPTS; $attempt++ ) {
			$row = self::lookup( self::code( $source, $reference, $attempt ), false );
			if ( null === $row ) {
				return null; // o código desta tentativa está livre: não há emissão depois dela.
			}
			if ( $source === (string) $row['source'] && ( '' === $key || Phone::key( (string) $row['customer_phone'] ) === $key ) ) {
				return self::format( $row );
			}
		}
		return null;
	}

	// ── Ler ─────────────────────────────────────────────────────────────────

	/**
	 * Prêmios de um cliente, do mais novo ao mais antigo.
	 *
	 * @param array $options {
	 *     @type string[] $sources origens (padrão: todas)
	 *     @type string   $status  só esta situação (available, used, expired, revoked)
	 *     @type int      $limit   até 200 (padrão 50)
	 * }
	 * @return list<array> Rewards::format()
	 */
	public static function forCustomer( string $phone, array $options = array() ): array {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return array();
		}

		$sources = array_values( array_intersect( (array) ( $options['sources'] ?? Coupons::REWARD_SOURCES ), Coupons::REWARD_SOURCES ) );
		if ( empty( $sources ) ) {
			return array();
		}
		$status = isset( $options['status'] ) && in_array( $options['status'], self::STATUSES, true ) ? (string) $options['status'] : null;
		$limit  = max( 1, min( self::LIST_MAX, (int) ( $options['limit'] ?? 50 ) ) );

		$q = DB::query( 'coupons' )
			->whereIn( 'source', $sources )
			->whereNotNull( 'customer_phone' )
			->whereRaw( 'RIGHT(customer_phone, 11) = ?', array( $key ) )
			->orderBy( 'id', 'desc' );

		$today = Date::now()->format( 'Y-m-d' );
		if ( 'available' === $status ) {
			$q->whereNull( 'deleted_at' )
				->where( 'is_active', 1 )
				->whereRaw( 'usage_limit IS NULL OR usage_count < usage_limit' )
				->whereRaw( 'valid_until IS NULL OR valid_until >= ?', array( $today ) );
		}

		$out = array();
		foreach ( $q->limit( null === $status || 'available' === $status ? $limit : self::LIST_MAX )->get() as $row ) {
			$reward = self::format( $row );
			if ( null !== $status && $reward['status'] !== $status ) {
				continue;
			}
			$out[] = $reward;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/** Linha do cupom → prêmio. */
	public static function format( array $row ): array {
		$prize = self::prizeOf( $row );
		$label = isset( $row['description'] ) && '' !== trim( (string) $row['description'] ) ? (string) $row['description'] : self::prizeLabel( $prize );

		return array(
			'id'              => (int) $row['id'],
			'code'            => self::visibleCode( (string) $row['code'] ),
			'source'          => (string) ( $row['source'] ?? '' ),
			'label'           => $label,
			'prize'           => $prize,
			'prize_label'     => self::prizeLabel( $prize ),
			'valid_until'     => Coupons::date( $row['valid_until'] ?? null ),
			'min_order_value' => max( 0, (int) ( $row['min_order_value'] ?? 0 ) ),
			'status'          => self::status( $row ),
			'phone_key'       => Phone::key( (string) ( $row['customer_phone'] ?? '' ) ),
			'created_at'      => Date::iso( $row['created_at'] ?? null ),
		);
	}

	/** available (dá para usar), used, expired ou revoked (desligado ou excluído). */
	public static function status( array $row ): string {
		if ( ! empty( $row['deleted_at'] ) || empty( $row['is_active'] ) ) {
			return 'revoked';
		}
		$limit = isset( $row['usage_limit'] ) && '' !== (string) $row['usage_limit'] ? (int) $row['usage_limit'] : null;
		if ( null !== $limit && (int) $row['usage_count'] >= $limit ) {
			return 'used';
		}
		$until = Coupons::date( $row['valid_until'] ?? null );
		if ( null !== $until && $until < Date::now()->format( 'Y-m-d' ) ) {
			return 'expired';
		}
		return 'available';
	}

	/** {type, value} → "10% de desconto", "R$ 20,00 de desconto", "Frete grátis". */
	public static function prizeLabel( array $prize ): string {
		$value = (int) ( $prize['value'] ?? 0 );
		switch ( (string) ( $prize['type'] ?? '' ) ) {
			case 'percent':
				return $value . '% de desconto';
			case 'free_delivery':
				return 'Frete grátis';
			default:
				return Money::format( $value ) . ' de desconto';
		}
	}

	// ── Mudar ───────────────────────────────────────────────────────────────

	/**
	 * Desliga um prêmio que ainda não foi usado (ex.: a indicação que não
	 * valeu). Devolve false se já foi usado, já estava desligado ou não é prêmio.
	 */
	public static function revoke( int $couponId ): bool {
		$row = DB::query( 'coupons' )->where( 'id', $couponId )->first();
		if ( null === $row || ! Coupons::isReward( $row ) || ! in_array( self::status( $row ), array( 'available', 'expired' ), true ) ) {
			return false;
		}
		$changed = DB::query( 'coupons' )
			->where( 'id', $couponId )
			->where( 'is_active', 1 )
			->whereRaw( 'usage_limit IS NULL OR usage_count < usage_limit' )
			->update(
				array(
					'is_active'  => 0,
					'updated_at' => DB::now(),
				)
			);
		if ( $changed > 0 ) {
			$reward = self::format( array_merge( $row, array( 'is_active' => 0 ) ) );
			DB::afterCommit(
				static function () use ( $reward ): void {
					/**
					 * Prêmio desligado (Rewards::revoke), depois do commit.
					 *
					 * @param array $reward Rewards::format()
					 */
					do_action( 'drope_delivery_reward_revoked', $reward );
				}
			);
		}
		return $changed > 0;
	}

	/**
	 * Passa para outro telefone os prêmios ainda não usados de um cliente (ex.:
	 * a loja trocou o telefone dele). Devolve quantos mudaram.
	 *
	 * @param string[]|null $sources origens (padrão: todas)
	 */
	public static function reassign( string $fromPhone, string $toPhone, ?array $sources = null ): int {
		$from = Phone::key( $fromPhone );
		$to   = Phone::normalize( $toPhone );
		if ( '' === $from || '' === $to || Phone::key( $to ) === $from ) {
			return 0;
		}
		$sources = array_values( array_intersect( $sources ?? Coupons::REWARD_SOURCES, Coupons::REWARD_SOURCES ) );
		if ( empty( $sources ) ) {
			return 0;
		}
		return DB::query( 'coupons' )
			->whereIn( 'source', $sources )
			->whereNotNull( 'customer_phone' )
			->whereRaw( 'RIGHT(customer_phone, 11) = ?', array( $from ) )
			->whereRaw( 'usage_limit IS NULL OR usage_count < usage_limit' )
			->whereNull( 'deleted_at' )
			->update(
				array(
					'customer_phone' => $to,
					'updated_at'     => DB::now(),
				)
			);
	}

	// ── Por dentro ──────────────────────────────────────────────────────────

	/** Confere e limpa os dados da emissão. */
	private static function validate( array $args ): array {
		$source = (string) ( $args['source'] ?? '' );
		if ( ! isset( self::PREFIXES[ $source ] ) ) {
			throw new \InvalidArgumentException( 'Origem do prêmio inválida: use wheel, scratch, loyalty ou referral.' );
		}

		$reference = trim( (string) ( $args['reference'] ?? '' ) );
		if ( '' === $reference || mb_strlen( $reference ) > self::REFERENCE_MAX ) {
			throw new \InvalidArgumentException( 'Informe a referência do prêmio (até 190 caracteres).' );
		}

		$phone = Phone::normalize( (string) ( $args['phone'] ?? '' ) );
		if ( '' === $phone || ! Phone::isValid( $phone ) ) {
			throw new \InvalidArgumentException( 'O prêmio precisa do telefone do cliente.' );
		}

		$prize = is_array( $args['prize'] ?? null ) ? $args['prize'] : array();
		$type  = (string) ( $prize['type'] ?? '' );
		$value = (int) ( $prize['value'] ?? 0 );
		if ( 'percent' === $type && ( $value < 1 || $value > 100 ) ) {
			throw new \InvalidArgumentException( 'Prêmio em porcentagem: de 1% a 100%.' );
		}
		if ( 'fixed' === $type && $value < 1 ) {
			throw new \InvalidArgumentException( 'Prêmio em valor: informe o valor em centavos.' );
		}
		if ( ! in_array( $type, self::PRIZES, true ) ) {
			throw new \InvalidArgumentException( 'Tipo de prêmio inválido: use percent, fixed ou free_delivery.' );
		}
		if ( 'free_delivery' === $type ) {
			$value = 0;
		}

		$until = null;
		if ( isset( $args['valid_until'] ) && null !== $args['valid_until'] && '' !== $args['valid_until'] ) {
			$until = Coupons::date( (string) $args['valid_until'] );
			if ( null === $until || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) ) {
				throw new \InvalidArgumentException( 'Validade do prêmio inválida: use a data "Y-m-d".' );
			}
		} else {
			$days = (int) ( $args['valid_days'] ?? 30 );
			if ( $days < 0 || $days > self::VALID_MAX ) {
				throw new \InvalidArgumentException( 'Validade do prêmio: de 0 a 3650 dias.' );
			}
			// Como no SaaS: hoje + N dias, até o fim do dia (fuso da loja).
			$until = $days > 0 ? Date::now()->modify( '+' . $days . ' days' )->format( 'Y-m-d' ) : null;
		}

		$label = trim( wp_strip_all_tags( (string) ( $args['label'] ?? '' ) ) );
		$label = '' !== $label ? mb_substr( $label, 0, self::LABEL_MAX ) : self::prizeLabel(
			array(
				'type'  => $type,
				'value' => $value,
			)
		);

		$referrer = Phone::normalize( (string) ( $args['referrer_phone'] ?? '' ) );

		return array(
			'source'          => $source,
			'reference'       => $reference,
			'phone'           => $phone,
			'phone_key'       => Phone::key( $phone ),
			'prize'           => array(
				'type'  => $type,
				'value' => $value,
			),
			'valid_until'     => $until,
			'min_order_value' => max( 0, (int) ( $args['min_order_value'] ?? 0 ) ),
			'label'           => $label,
			'referrer_phone'  => 'referral' === $source && '' !== $referrer ? $referrer : null,
		);
	}

	/** "FIEL-K7QM-2XPA": prefixo da origem + 8 letras/números do HMAC. */
	private static function code( string $source, string $reference, int $attempt ): string {
		$hash = Crypto::sign( $source . '|' . $reference . '|' . $attempt, 'reward_code' );
		$body = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$body .= self::ALPHABET[ hexdec( substr( $hash, $i * 2, 2 ) ) % 32 ];
		}
		return self::PREFIXES[ $source ] . '-' . substr( $body, 0, 4 ) . '-' . substr( $body, 4 );
	}

	/**
	 * Cupom com este código, inclusive excluído (o código ganha "~id").
	 * $locking: leitura atual com trava compartilhada (outro processo acabou de gravar).
	 */
	private static function lookup( string $code, bool $locking ): ?array {
		$table = DB::table( 'coupons' );
		$sql   = sprintf(
			'SELECT * FROM `%s` WHERE code = %s OR code LIKE %s ORDER BY deleted_at IS NULL DESC, id ASC LIMIT 1%s',
			$table,
			DB::literal( $code ),
			DB::literal( DB::wpdb()->esc_like( $code . '~' ) . '%' ),
			$locking ? ' LOCK IN SHARE MODE' : ''
		);
		$rows = DB::select( $sql );
		return empty( $rows ) ? null : (array) $rows[0];
	}

	/** O cupom achado é deste prêmio (mesma origem e mesmo dono)? */
	private static function owns( array $row, array $data ): bool {
		return (string) ( $row['source'] ?? '' ) === $data['source']
			&& Phone::key( (string) ( $row['customer_phone'] ?? '' ) ) === $data['phone_key'];
	}

	/** Grava o cupom (INSERT IGNORE: código repetido = 0). Devolve o id. */
	private static function insert( string $code, array $data ): int {
		$prize = $data['prize'];
		$now   = DB::now();
		$row   = array(
			'code'                     => $code,
			'type'                     => 'free_delivery' === $prize['type'] ? 'delivery' : 'order',
			'format'                   => 'fixed' === $prize['type'] ? 'value' : 'percentage',
			'amount'                   => 'free_delivery' === $prize['type'] ? 100 : $prize['value'],
			'description'              => $data['label'],
			'valid_from'               => null,
			'valid_until'              => $data['valid_until'],
			'category_id'              => null,
			'usage_limit'              => 1,
			'usage_count'              => 0,
			'usage_limit_per_customer' => 1,
			'min_order_value'          => $data['min_order_value'],
			'min_order_scope'          => 'products',
			'excluded_product_ids'     => null,
			'is_public'                => 0,
			'is_active'                => 1,
			'first_order_only'         => 0,
			'customer_phone'           => $data['phone'],
			'source'                   => $data['source'],
			'referrer_phone'           => $data['referrer_phone'],
			'created_at'               => $now,
			'updated_at'               => $now,
		);

		$cols = array();
		$vals = array();
		foreach ( $row as $column => $value ) {
			$cols[] = DB::identifier( $column );
			$vals[] = DB::literal( $value );
		}
		$affected = DB::statement( sprintf( 'INSERT IGNORE INTO `%s` (%s) VALUES (%s)', DB::table( 'coupons' ), implode( ', ', $cols ), implode( ', ', $vals ) ) );
		return $affected > 0 ? (int) DB::wpdb()->insert_id : 0;
	}

	/** Prêmio do cupom: frete grátis (entrega 100%), porcentagem ou valor. */
	private static function prizeOf( array $row ): array {
		$amount = (int) ( $row['amount'] ?? 0 );
		$format = Coupons::formatOf( $row );
		if ( 'delivery' === Coupons::type( $row ) && 'percentage' === $format && $amount >= 100 ) {
			return array(
				'type'  => 'free_delivery',
				'value' => 0,
			);
		}
		return array(
			'type'  => 'percentage' === $format ? 'percent' : 'fixed',
			'value' => $amount,
		);
	}

	/** Cupom excluído guarda "CODIGO~id": para mostrar, só o código. */
	private static function visibleCode( string $code ): string {
		$pos = strpos( $code, '~' );
		return false === $pos ? $code : substr( $code, 0, $pos );
	}
}
