<?php
/**
 * Clientes da loja: um cadastro por telefone (phone_key = últimos 11 dígitos
 * do número normalizado, Phone::key()).
 *
 * O motor de pedidos chama upsertFromOrder() DENTRO da transação do pedido
 * (contrato §3), antes de gravar o pedido: a linha do cliente fica travada
 * até o commit, então pedidos do mesmo cliente fazem fila (limite por cliente
 * e "primeiro pedido" dos cupons ficam certos).
 *
 * As estatísticas (orders_count, total_spent, primeiro e último pedido) são
 * mantidas por Stats, ouvindo os ganchos de pedido.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers;

use DropeDelivery\Database\DB;
use DropeDelivery\Database\Migrator;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\Str;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class Customers {

	/** Endereços guardados por cliente: passando disso, os mais antigos saem. */
	public const MAX_ADDRESSES = 20;

	/** Observações do lojista sobre o cliente (caracteres). */
	public const NOTES_MAX = 2000;

	// ── Contrato §3 ─────────────────────────────────────────────────────────

	/**
	 * Cria ou atualiza o cliente pelo telefone e devolve o id (0 sem telefone).
	 * Chame DENTRO da transação do pedido. Endereço novo vira customer_addresses
	 * (o mesmo endereço não duplica).
	 *
	 * O nome acompanha o último pedido, a não ser que o lojista tenha editado
	 * o nome no painel. E-mail e usuário só são trocados por valores novos.
	 *
	 * verified: quem mandou os dados é a equipe ou provou ser o dono do telefone?
	 * Na loja o telefone é só digitado, então o pedido de um aparelho que ainda
	 * não provou (Wallet\Identity::proven) manda false: a ficha nova nasce com os
	 * dados dele, mas numa ficha que já existe nada é trocado (nem endereço
	 * entra). O pedido guarda o que foi digitado, com ou sem a prova.
	 *
	 * @param array $data {name, phone, phone_key, email?:?string, address?:?array, user_id?:?int, verified?:bool (padrão true)}
	 */
	public static function upsertFromOrder( array $data ): int {
		return self::upsert( $data, true )['id'];
	}

	/**
	 * O mesmo cadastro, vindo de uma importação (importador do 2.x): NÃO
	 * dispara drope_delivery_customer_upserted. Cliente antigo não é cliente
	 * novo (nada de client.created no webhook nem boas-vindas).
	 *
	 * @param array $data {name, phone, phone_key, email?:?string, address?:?array}
	 * @return array{id:int, created:bool}
	 */
	public static function import( array $data ): array {
		return self::upsert( $data, false );
	}

	/** @return array{id:int, created:bool} */
	private static function upsert( array $data, bool $notify ): array {
		$phone = Phone::normalize( isset( $data['phone'] ) && is_scalar( $data['phone'] ) ? (string) $data['phone'] : '' );
		$key   = isset( $data['phone_key'] ) && is_scalar( $data['phone_key'] ) ? Str::digits( (string) $data['phone_key'] ) : '';
		if ( '' === $key ) {
			$key = Phone::key( $phone );
		}
		if ( strlen( $key ) > 11 ) {
			$key = substr( $key, -11 );
		}
		if ( '' === $key ) {
			return array(
				'id'      => 0,
				'created' => false,
			);
		}
		if ( '' === $phone ) {
			$phone = $key;
		}

		$email  = isset( $data['email'] ) && is_string( $data['email'] ) && is_email( trim( $data['email'] ) ) ? mb_substr( sanitize_email( trim( $data['email'] ) ), 0, 190 ) : null;
		$userId = isset( $data['user_id'] ) && (int) $data['user_id'] > 0 ? (int) $data['user_id'] : null;
		$proven = (bool) ( $data['verified'] ?? true );
		$now    = DB::now();

		$p     = DB::literal( substr( $phone, 0, 20 ) );
		$k     = DB::literal( $key );
		$n     = DB::literal( Str::clean( $data['name'] ?? '', 120 ) );
		$e     = DB::literal( '' !== (string) $email ? $email : null );
		$u     = DB::literal( $userId );
		$t     = DB::literal( $now );
		$table = DB::table( 'customers' );

		// Uma instrução só (sem corrida entre "existe?" e "insere"): o índice
		// único de phone_key decide. LAST_INSERT_ID(id) devolve o id da linha
		// atualizada também. O e-mail trocado por um pedido deixa de estar
		// confirmado (a comparação vem antes da troca: o MySQL segue a ordem).
		$unconfirm = Migrator::version() >= 7 ? "email_confirmed = IF({$e} IS NULL OR email <=> {$e}, email_confirmed, 0)," : ''; // coluna do banco 7
		$update    = $proven
			? "phone = {$p},
				name = IF(name_locked = 1 OR {$n} = '', name, {$n}),
				{$unconfirm}
				email = COALESCE({$e}, email),
				user_id = COALESCE({$u}, user_id),"
			: "name = IF(name_locked = 1 OR name <> '', name, {$n}),";

		$affected = DB::statement(
			"INSERT INTO `{$table}` (phone, phone_key, name, email, user_id, created_at, updated_at)
			VALUES ({$p}, {$k}, {$n}, {$e}, {$u}, {$t}, {$t})
			ON DUPLICATE KEY UPDATE
				id = LAST_INSERT_ID(id),
				{$update}
				updated_at = {$t}"
		);

		$id = (int) DB::wpdb()->insert_id;
		if ( $id <= 0 ) {
			$id = (int) DB::query( 'customers' )->where( 'phone_key', $key )->value( 'id' );
		}
		if ( $id <= 0 ) {
			return array(
				'id'      => 0,
				'created' => false,
			);
		}

		$created = 1 === $affected;
		if ( ( $proven || $created ) && isset( $data['address'] ) && is_array( $data['address'] ) ) {
			self::rememberAddress( $id, $data['address'] );
		}
		if ( $notify ) {
			DB::afterCommit(
				static function () use ( $id, $created ): void {
					/**
					 * Cliente criado ou atualizado por um pedido (depois do commit).
					 *
					 * @param int  $customerId
					 * @param bool $created
					 */
					do_action( 'drope_delivery_customer_upserted', $id, $created );
				}
			);
		}

		return array(
			'id'      => $id,
			'created' => $created,
		);
	}

	/**
	 * Cliente pelo telefone (qualquer formato: com ou sem 55, máscara, 9).
	 * Datas no formato do banco (UTC). Não traz endereços: só mostre endereços
	 * a quem provou ser o dono do telefone (use addresses()).
	 *
	 * @return array{id:int, phone:string, phone_key:string, name:string, email:?string, user_id:?int, orders_count:int, total_spent:int, first_order_at:?string, last_order_at:?string, notes:?string, name_locked:bool, created_at:string, updated_at:string}|null
	 */
	public static function findByPhone( string $phone ): ?array {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return null;
		}
		$row = DB::query( 'customers' )->where( 'phone_key', $key )->first();
		return null === $row ? null : self::typed( $row );
	}

	// ── Leitura ─────────────────────────────────────────────────────────────

	/** Linha crua do banco. */
	public static function row( int $id ): ?array {
		return $id > 0 ? DB::query( 'customers' )->find( $id ) : null;
	}

	/**
	 * Apaga o cadastro (e os endereços) de quem não tem nenhum pedido. Usado
	 * pelo "Desfazer" do importador do 2.x: quem pediu depois da importação
	 * fica. Depois do commit dispara drope_delivery_customer_deleted.
	 *
	 * @return bool apagou?
	 */
	public static function deleteIfUnused( int $id ): bool {
		$row = self::row( $id );
		if ( null === $row ) {
			return false;
		}
		$key = (string) $row['phone_key'];
		if ( DB::query( 'orders' )->where( 'customer_id', $id )->exists() || ( '' !== $key && DB::query( 'orders' )->where( 'customer_phone_key', $key )->exists() ) ) {
			return false;
		}

		DB::transaction(
			static function () use ( $id, $row ): void {
				DB::query( 'customer_addresses' )->where( 'customer_id', $id )->delete();
				DB::query( 'customers' )->where( 'id', $id )->delete();
				DB::afterCommit(
					static function () use ( $id, $row ): void {
						/**
						 * Cadastro de cliente apagado (sem pedidos), depois do commit.
						 *
						 * @param int   $customerId
						 * @param array $row        linha antes de apagar
						 */
						do_action( 'drope_delivery_customer_deleted', $id, $row );
					}
				);
			}
		);
		return true;
	}

	public static function findOrFail( int $id ): array {
		$row = self::row( $id );
		if ( null === $row ) {
			throw HttpException::notFound( 'Cliente não encontrado. Ele pode ter sido juntado a outro cadastro.' );
		}
		return $row;
	}

	/** Linha do banco com os tipos certos. */
	public static function typed( array $row ): array {
		return array(
			'id'             => (int) $row['id'],
			'phone'          => (string) $row['phone'],
			'phone_key'      => (string) $row['phone_key'],
			'name'           => (string) $row['name'],
			'email'          => isset( $row['email'] ) && '' !== $row['email'] ? (string) $row['email'] : null,
			'user_id'        => ! empty( $row['user_id'] ) ? (int) $row['user_id'] : null,
			'orders_count'   => (int) $row['orders_count'],
			'total_spent'    => (int) $row['total_spent'],
			'first_order_at' => ! empty( $row['first_order_at'] ) ? (string) $row['first_order_at'] : null,
			'last_order_at'  => ! empty( $row['last_order_at'] ) ? (string) $row['last_order_at'] : null,
			'notes'          => isset( $row['notes'] ) && '' !== $row['notes'] ? (string) $row['notes'] : null,
			'name_locked'    => ! empty( $row['name_locked'] ),
			'created_at'     => (string) $row['created_at'],
			'updated_at'     => (string) $row['updated_at'],
		);
	}

	// ── Endereços ───────────────────────────────────────────────────────────

	/** Endereços ativos do cliente: o principal primeiro, depois os mais usados. */
	public static function addresses( int $customerId, int $limit = 0 ): array {
		$q = DB::query( 'customer_addresses' )
			->where( 'customer_id', $customerId )
			->whereNull( 'deleted_at' )
			->orderBy( 'is_default', 'desc' )
			->orderBy( 'updated_at', 'desc' )
			->orderBy( 'id', 'desc' );
		if ( $limit > 0 ) {
			$q->limit( $limit );
		}
		return array_map( array( self::class, 'formatAddress' ), $q->get() );
	}

	public static function formatAddress( array $row ): array {
		$text = static fn ( $v ): ?string => null !== $v && '' !== (string) $v ? (string) $v : null;
		return array(
			'id'         => (int) $row['id'],
			'label'      => '' !== (string) $row['label'] ? (string) $row['label'] : 'Endereço',
			'street'     => (string) $row['street'],
			'number'     => (string) $row['number'],
			'complement' => $text( $row['complement'] ?? null ),
			'reference'  => $text( $row['reference'] ?? null ),
			'bairro'     => $text( $row['bairro'] ?? null ),
			'city'       => $text( $row['city'] ?? null ),
			'state'      => $text( $row['state'] ?? null ),
			'cep'        => $text( $row['cep'] ?? null ),
			'lat'        => null !== ( $row['lat'] ?? null ) ? (float) $row['lat'] : null,
			'lng'        => null !== ( $row['lng'] ?? null ) ? (float) $row['lng'] : null,
			'is_default' => ! empty( $row['is_default'] ),
			'updated_at' => Date::iso( $row['updated_at'] ?? null ),
		);
	}

	/**
	 * Guarda o endereço do pedido sem duplicar (mesma rua, número e
	 * complemento = mesmo endereço: só completa o que faltava). O primeiro
	 * endereço vira o principal.
	 *
	 * @param array $address formato do contrato {cep, street, number, complement, bairro, city, state, reference, lat, lng}
	 * @return int|null id do endereço (null se o endereço não tiver rua)
	 */
	public static function rememberAddress( int $customerId, array $address ): ?int {
		$address = self::normalizeAddress( $address );
		if ( null === $address || $customerId <= 0 ) {
			return null;
		}

		$now  = DB::now();
		$rows = DB::query( 'customer_addresses' )->where( 'customer_id', $customerId )->whereNull( 'deleted_at' )->orderBy( 'id' )->get();
		$mark = self::fingerprint( $address );

		foreach ( $rows as $row ) {
			if ( self::fingerprint( $row ) !== $mark ) {
				continue;
			}
			$update = array( 'updated_at' => $now );
			foreach ( array( 'cep', 'reference', 'bairro', 'city', 'state' ) as $column ) {
				if ( null !== $address[ $column ] && ( null === $row[ $column ] || '' === (string) $row[ $column ] ) ) {
					$update[ $column ] = $address[ $column ];
				}
			}
			// Pino no mapa: o mais recente vale (o cliente pode ter corrigido).
			if ( null !== $address['lat'] && null !== $address['lng'] ) {
				$update['lat'] = $address['lat'];
				$update['lng'] = $address['lng'];
			}
			DB::query( 'customer_addresses' )->where( 'id', (int) $row['id'] )->update( $update );
			return (int) $row['id'];
		}

		$label = $address['label'];
		if ( null === $label ) {
			$label = empty( $rows ) ? 'Casa' : mb_substr( $address['bairro'] ?? 'Outro endereço', 0, 40 );
		}

		$id = DB::query( 'customer_addresses' )->insert(
			array(
				'customer_id' => $customerId,
				'label'       => $label,
				'cep'         => $address['cep'],
				'street'      => $address['street'],
				'number'      => $address['number'],
				'complement'  => $address['complement'],
				'reference'   => $address['reference'],
				'bairro'      => $address['bairro'],
				'city'        => $address['city'],
				'state'       => $address['state'],
				'lat'         => $address['lat'],
				'lng'         => $address['lng'],
				'is_default'  => empty( $rows ) ? 1 : 0,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);

		// Passou do limite: saem os menos usados (nunca o principal).
		$excess = count( $rows ) + 1 - self::MAX_ADDRESSES;
		if ( $excess > 0 ) {
			$old = DB::query( 'customer_addresses' )
				->where( 'customer_id', $customerId )
				->whereNull( 'deleted_at' )
				->where( 'is_default', 0 )
				->where( 'id', '!=', $id )
				->orderBy( 'updated_at' )
				->orderBy( 'id' )
				->limit( $excess )
				->pluck( 'id' );
			if ( ! empty( $old ) ) {
				DB::query( 'customer_addresses' )->whereIn( 'id', array_map( 'intval', $old ) )->update(
					array(
						'deleted_at' => $now,
						'updated_at' => $now,
					)
				);
			}
		}

		return $id;
	}

	/** Remove (soft delete) um endereço; se era o principal, o mais usado vira o principal. */
	public static function removeAddress( array $address ): void {
		DB::transaction(
			static function () use ( $address ): void {
				$now     = DB::now();
				$removed = DB::query( 'customer_addresses' )
					->where( 'id', (int) $address['id'] )
					->whereNull( 'deleted_at' )
					->update(
						array(
							'is_default' => 0,
							'deleted_at' => $now,
							'updated_at' => $now,
						)
					);
				if ( $removed < 1 || empty( $address['is_default'] ) ) {
					return;
				}
				$next = DB::query( 'customer_addresses' )
					->where( 'customer_id', (int) $address['customer_id'] )
					->whereNull( 'deleted_at' )
					->orderBy( 'updated_at', 'desc' )
					->orderBy( 'id', 'desc' )
					->value( 'id' );
				if ( null !== $next ) {
					DB::query( 'customer_addresses' )->where( 'id', (int) $next )->update( array( 'is_default' => 1 ) );
				}
			}
		);
	}

	/**
	 * Endereço com os campos e tamanhos das colunas. null = sem rua.
	 *
	 * @return array{label:?string, cep:?string, street:string, number:string, complement:?string, reference:?string, bairro:?string, city:?string, state:?string, lat:?float, lng:?float}|null
	 */
	public static function normalizeAddress( array $a ): ?array {
		$text = static function ( $value, int $max ): ?string {
			if ( ! is_scalar( $value ) ) {
				return null;
			}
			$value = Str::clean( (string) $value, $max );
			return '' !== $value ? $value : null;
		};

		$street = $text( $a['street'] ?? null, 150 );
		if ( null === $street ) {
			return null;
		}

		$cep   = Str::digits( is_scalar( $a['cep'] ?? null ) ? (string) $a['cep'] : '' );
		$state = strtoupper( (string) preg_replace( '/[^A-Za-z]/', '', is_scalar( $a['state'] ?? null ) ? (string) $a['state'] : '' ) );
		$lat   = self::coordinate( $a['lat'] ?? null, 90.0 );
		$lng   = self::coordinate( $a['lng'] ?? null, 180.0 );
		if ( null === $lat || null === $lng || ( 0.0 === $lat && 0.0 === $lng ) ) {
			$lat = null;
			$lng = null;
		}

		return array(
			'label'      => $text( $a['label'] ?? null, 40 ),
			'cep'        => 8 === strlen( $cep ) ? $cep : null,
			'street'     => $street,
			'number'     => $text( $a['number'] ?? null, 20 ) ?? '',
			'complement' => $text( $a['complement'] ?? null, 150 ),
			'reference'  => $text( $a['reference'] ?? null, 150 ),
			'bairro'     => $text( $a['bairro'] ?? ( $a['neighborhood'] ?? null ), 100 ),
			'city'       => $text( $a['city'] ?? null, 100 ),
			'state'      => 2 === strlen( $state ) ? $state : null,
			'lat'        => $lat,
			'lng'        => $lng,
		);
	}

	// ── Edição no painel ────────────────────────────────────────────────────

	/**
	 * Troca o telefone do cliente. Os pedidos do número antigo passam para o
	 * novo. Se o número novo já tiver cadastro, os dois viram um só (este
	 * cadastro fica, com os pedidos e endereços dos dois).
	 *
	 * @return array{orders:int, merged:?int, old_key:string, new_key:string}
	 * @throws ValidationException telefone inválido
	 */
	public static function changePhone( int $customerId, string $newPhone ): array {
		$phone = Phone::normalize( $newPhone );
		$key   = Phone::key( $phone );
		if ( '' === $key || ! Phone::isValid( $phone ) ) {
			throw new ValidationException( array( 'phone' => 'Informe um telefone válido com DDD.' ) );
		}

		$result = DB::transaction(
			static function () use ( $customerId, $phone, $key ): array {
				$current = DB::query( 'customers' )->where( 'id', $customerId )->lockForUpdate()->first();
				if ( null === $current ) {
					throw HttpException::notFound( 'Cliente não encontrado. Ele pode ter sido juntado a outro cadastro.' );
				}

				$oldKey = (string) $current['phone_key'];
				$now    = DB::now();

				// Mesmo número escrito de outro jeito: só ajusta a forma gravada.
				if ( $oldKey === $key ) {
					DB::query( 'customers' )->where( 'id', $customerId )->update(
						array(
							'phone'      => $phone,
							'updated_at' => $now,
						)
					);
					$orders = DB::query( 'orders' )->where( 'customer_phone_key', $oldKey )->update( array( 'customer_phone' => $phone ) );
					return array(
						'orders'  => $orders,
						'merged'  => null,
						'old_key' => $oldKey,
						'new_key' => $key,
					);
				}

				$extra = array();
				$other = DB::query( 'customers' )->where( 'phone_key', $key )->lockForUpdate()->first();
				if ( null !== $other ) {
					// O número novo já tem cadastro: junta os dois neste.
					DB::query( 'customer_addresses' )->where( 'customer_id', (int) $other['id'] )->update( array( 'customer_id' => $customerId, 'is_default' => 0 ) );
					DB::query( 'orders' )->where( 'customer_id', (int) $other['id'] )->update( array( 'customer_id' => $customerId ) );

					$notes = trim( implode( "\n\n", array_filter( array( trim( (string) $current['notes'] ), trim( (string) $other['notes'] ) ) ) ) );
					$extra = array(
						'notes'   => '' !== $notes ? mb_substr( $notes, 0, self::NOTES_MAX ) : null,
						'email'   => ! empty( $current['email'] ) ? $current['email'] : ( $other['email'] ?? null ),
						'user_id' => ! empty( $current['user_id'] ) ? $current['user_id'] : ( $other['user_id'] ?? null ),
					);
					$extra['email_confirmed'] = (int) ( ( ! empty( $current['email'] ) ? $current : $other )['email_confirmed'] ?? 0 );
					if ( '' === trim( (string) $current['name'] ) && '' !== trim( (string) $other['name'] ) ) {
						$extra['name'] = $other['name'];
					}

					DB::query( 'customers' )->where( 'id', (int) $other['id'] )->delete();
				}

				DB::query( 'customers' )->where( 'id', $customerId )->update(
					array(
						'phone'      => $phone,
						'phone_key'  => $key,
						'updated_at' => $now,
					) + $extra
				);

				$orders = DB::query( 'orders' )->where( 'customer_phone_key', $oldKey )->update(
					array(
						'customer_phone'     => $phone,
						'customer_phone_key' => $key,
						'customer_id'        => $customerId,
					)
				);

				// O limite "por cliente" dos cupons acompanha o cliente.
				$usages = array_map( 'intval', DB::query( 'coupon_usages' )->where( 'customer_phone_key', $oldKey )->pluck( 'id' ) );
				if ( ! empty( $usages ) ) {
					DB::query( 'coupon_usages' )->whereIn( 'id', $usages )->update( array( 'customer_phone_key' => $key ) );
				}

				return array(
					'orders'  => $orders,
					'merged'  => null !== $other ? (int) $other['id'] : null,
					'old_key' => $oldKey,
					'new_key' => $key,
				);
			}
		);

		Stats::refresh( $key );

		if ( $result['old_key'] !== $result['new_key'] ) {
			/**
			 * Telefone do cliente trocado no painel (pedidos e usos de cupom já
			 * foram para o número novo). O PRO move o saldo/cashback aqui.
			 *
			 * @param int      $customerId
			 * @param string   $oldKey      phone_key antigo
			 * @param string   $newKey      phone_key novo
			 * @param int|null $mergedId    cadastro do número novo que foi juntado a este (e apagado)
			 */
			do_action( 'drope_delivery_customer_phone_changed', $customerId, $result['old_key'], $result['new_key'], $result['merged'] );
		}

		return $result;
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/** Rua + número + complemento sem acento, caixa e pontuação ("R." = "Rua"). */
	private static function fingerprint( array $a ): string {
		$norm = static function ( $value ): string {
			$value = remove_accents( mb_strtolower( trim( (string) $value ) ) );
			$value = (string) preg_replace( '/[^a-z0-9]+/', ' ', $value );
			return trim( (string) preg_replace( '/\s+/', ' ', $value ) );
		};

		$street = (string) preg_replace( '/^(rua|r|avenida|av|travessa|tv|trav|alameda|al|estrada|estr|est|rodovia|rod|praca|pc|pca)\s+/', '', $norm( $a['street'] ?? '' ) );

		return $street . '|' . $norm( $a['number'] ?? '' ) . '|' . $norm( $a['complement'] ?? '' );
	}

	private static function coordinate( $value, float $max ): ?float {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		$value = round( (float) $value, 7 );
		return abs( $value ) <= $max ? $value : null;
	}
}
