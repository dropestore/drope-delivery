<?php
/**
 * Quem não quer receber promoções pelo WhatsApp (SAIR / VOLTAR).
 *
 * Tabela drope_marketing_opt_outs, uma linha por telefone (E.164 só com
 * dígitos, como Support\Phone::normalize), com a data, a origem e quem mudou.
 * Vale só para MARKETING (campanhas, automações de marketing): os avisos do
 * pedido continuam chegando.
 *
 *   opted_out_at  pediu para sair (NULL = recebe promoções)
 *   opted_in_at   voltou a receber
 *   source        whatsapp (SAIR/VOLTAR), panel (ficha do cliente), import
 *
 * Leitura sempre pela chave do telefone (phone_key, últimos 11 dígitos), a
 * mesma de customers e orders: dá para cruzar com o público numa consulta.
 *
 * Mensagens recebidas (evento messages.received do Drope CRM, assinado por
 * quem precisa dele: PRO, Campanhas): SAIR, PARAR, PARE, STOP, DESCADASTRAR
 * ou "NÃO QUERO RECEBER" descadastram na hora; VOLTAR ou "QUERO RECEBER" de
 * quem tinha saído voltam. O cliente recebe a confirmação pela fila, uma vez
 * só por mensagem (registro de envios, Ledger). Quem trata as outras
 * mensagens (o PRO) pergunta handled() e não responde de novo.
 *
 * Contrato: docs/contratos.md §8.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Database\Query;
use DropeDelivery\Jobs\Queue;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class OptOut {

	public const TABLE = 'marketing_opt_outs';

	/** Tarefa da fila que manda a confirmação: drope_delivery_job_crm_opt_out_reply. */
	public const JOB = 'crm_opt_out_reply';

	/** Tipo no registro de envios (crm_messages). */
	public const KIND = 'opt_out';

	public const SOURCE_WHATSAPP = 'whatsapp';
	public const SOURCE_PANEL    = 'panel';
	public const SOURCE_IMPORT   = 'import';

	/** As mesmas palavras do SaaS (e do PRO até a versão 1). */
	public const OUT_WORDS = array( 'sair', 'parar', 'pare', 'stop', 'descadastrar', 'nao quero receber' );
	public const IN_WORDS  = array( 'voltar', 'quero receber' );

	private const KEYWORD_MAX = 25;
	private const TEXT_MAX    = 1000;
	private const ATTEMPTS    = 3;

	public static function hooks(): void {
		// Antes do PRO (10): a palavra-chave já está tratada quando ele olhar.
		add_action( 'drope_delivery_crm_webhook', array( self::class, 'onWebhook' ), 5, 2 );
		add_action( 'drope_delivery_job_' . self::JOB, array( self::class, 'reply' ), 10, 2 );
		add_action( 'drope_delivery_job_failed', array( self::class, 'onJobFailed' ), 10, 2 );
		add_filter( 'drope_delivery_customer_profile', array( self::class, 'profile' ), 10, 2 );
	}

	// ── Consulta ────────────────────────────────────────────────────────────

	public static function isOptedOut( string $phone ): bool {
		$key = Phone::key( $phone );
		return '' !== $key && self::isOptedOutKey( $key );
	}

	/** Pela chave do telefone (Phone::key). */
	public static function isOptedOutKey( string $phoneKey ): bool {
		return '' !== $phoneKey && DB::query( self::TABLE )->where( 'phone_key', $phoneKey )->whereNotNull( 'opted_out_at' )->exists();
	}

	/** Data (UTC) em que pediu para sair, ou null. */
	public static function optedOutAtKey( string $phoneKey ): ?string {
		if ( '' === $phoneKey ) {
			return null;
		}
		$at = DB::query( self::TABLE )->where( 'phone_key', $phoneKey )->whereNotNull( 'opted_out_at' )->orderBy( 'opted_out_at', 'asc' )->value( 'opted_out_at' );
		return ! empty( $at ) ? (string) $at : null;
	}

	/**
	 * Situação do telefone (null: nunca pediu nada).
	 *
	 * @return array{phone:string, phone_key:string, opted_out:bool, opted_out_at:?string, opted_in_at:?string, source:string, user_id:?int, updated_at:string}|null
	 */
	public static function find( string $phone ): ?array {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return null;
		}
		$row = DB::query( self::TABLE )
			->where( 'phone_key', $key )
			->orderByRaw( 'opted_out_at IS NULL' )
			->orderBy( 'updated_at', 'desc' )
			->first();
		if ( null === $row ) {
			return null;
		}
		return array(
			'phone'        => (string) $row['phone'],
			'phone_key'    => (string) $row['phone_key'],
			'opted_out'    => ! empty( $row['opted_out_at'] ),
			'opted_out_at' => ! empty( $row['opted_out_at'] ) ? (string) $row['opted_out_at'] : null,
			'opted_in_at'  => ! empty( $row['opted_in_at'] ) ? (string) $row['opted_in_at'] : null,
			'source'       => (string) $row['source'],
			'user_id'      => ! empty( $row['user_id'] ) ? (int) $row['user_id'] : null,
			'updated_at'   => (string) $row['updated_at'],
		);
	}

	/** Quantos telefones estão fora das promoções agora. */
	public static function count(): int {
		$row = DB::query( self::TABLE )->whereNotNull( 'opted_out_at' )->selectRaw( 'COUNT(DISTINCT phone_key) AS total' )->first();
		return (int) ( $row['total'] ?? 0 );
	}

	/**
	 * Tira do resultado quem não quer promoções (NOT EXISTS pelo índice).
	 *
	 * @param string $phoneKeyColumn coluna com a chave do telefone, ex.: o.customer_phone_key
	 */
	public static function excludeFrom( Query $query, string $phoneKeyColumn ): Query {
		$table  = DB::table( self::TABLE );
		$column = DB::identifier( $phoneKeyColumn );
		return $query->whereRaw( "NOT EXISTS (SELECT 1 FROM `{$table}` mo WHERE mo.phone_key = {$column} AND mo.opted_out_at IS NOT NULL)" );
	}

	// ── Mudança ─────────────────────────────────────────────────────────────

	/**
	 * Descadastra das promoções.
	 *
	 * @return bool mudou agora (false: já estava fora ou telefone inválido)
	 */
	public static function optOut( string $phone, string $source = self::SOURCE_PANEL, ?int $userId = null ): bool {
		$e164 = Phone::normalize( $phone );
		$key  = Phone::key( $phone );
		if ( strlen( $e164 ) < 8 || strlen( $e164 ) > 15 || '' === $key || self::isOptedOutKey( $key ) ) {
			return false;
		}

		$now    = DB::now();
		$source = self::source( $source );
		DB::query( self::TABLE )->upsert(
			array(
				'phone'        => $e164,
				'phone_key'    => $key,
				'opted_out_at' => $now,
				'opted_in_at'  => null,
				'source'       => $source,
				'user_id'      => $userId,
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( 'phone_key', 'opted_out_at', 'opted_in_at', 'source', 'user_id', 'updated_at' )
		);

		/**
		 * O cliente não quer mais receber promoções pelo WhatsApp.
		 *
		 * @param string   $phone  E.164 (só dígitos)
		 * @param string   $source whatsapp | panel | import
		 * @param int|null $userId quem mudou no painel
		 */
		do_action( 'drope_delivery_marketing_opted_out', $e164, $source, $userId );
		return true;
	}

	/**
	 * Volta a receber promoções.
	 *
	 * @return bool mudou agora (false: não estava fora)
	 */
	public static function optIn( string $phone, string $source = self::SOURCE_PANEL, ?int $userId = null ): bool {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return false;
		}

		$now     = DB::now();
		$source  = self::source( $source );
		$changed = DB::query( self::TABLE )
			->where( 'phone_key', $key )
			->whereNotNull( 'opted_out_at' )
			->update(
				array(
					'opted_out_at' => null,
					'opted_in_at'  => $now,
					'source'       => $source,
					'user_id'      => $userId,
					'updated_at'   => $now,
				)
			);
		if ( $changed <= 0 ) {
			return false;
		}

		/**
		 * O cliente voltou a receber promoções pelo WhatsApp.
		 *
		 * @param string   $phone  E.164 (só dígitos)
		 * @param string   $source whatsapp | panel | import
		 * @param int|null $userId quem mudou no painel
		 */
		do_action( 'drope_delivery_marketing_opted_in', Phone::normalize( $phone ), $source, $userId );
		return true;
	}

	// ── Mensagens recebidas ─────────────────────────────────────────────────

	/** Palavra-chave sem acento, minúscula, só letras e espaços. */
	public static function normalizeKeyword( string $text ): string {
		$t = mb_strtolower( trim( $text ) );
		$t = strtr(
			$t,
			array(
				'ã' => 'a',
				'á' => 'a',
				'â' => 'a',
				'à' => 'a',
				'é' => 'e',
				'ê' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ô' => 'o',
				'õ' => 'o',
				'ú' => 'u',
				'ç' => 'c',
			)
		);
		$t = (string) preg_replace( '/[^a-z ]+/', '', $t );
		return trim( (string) preg_replace( '/\s+/', ' ', $t ) );
	}

	/** 'out' (SAIR e variações), 'in' (VOLTAR e variações) ou null. */
	public static function keyword( string $text ): ?string {
		$word = self::normalizeKeyword( $text );
		if ( '' === $word || mb_strlen( $word ) > self::KEYWORD_MAX ) {
			return null;
		}
		if ( in_array( $word, self::OUT_WORDS, true ) ) {
			return 'out';
		}
		if ( in_array( $word, self::IN_WORDS, true ) ) {
			return 'in';
		}
		return null;
	}

	/**
	 * Evento do CRM já conferido pelo núcleo.
	 *
	 * @param string $event
	 * @param array  $payload
	 */
	public static function onWebhook( $event, $payload = array() ): void {
		if ( 'messages.received' !== (string) $event || ! is_array( $payload ) ) {
			return;
		}
		$data = is_array( $payload['data'] ?? null ) ? $payload['data'] : array();
		if ( ! empty( $data['from_me'] ) || ! empty( $data['is_group'] ) ) {
			return;
		}

		self::handleMessage(
			array(
				'id'   => isset( $data['id'] ) && is_scalar( $data['id'] ) ? mb_substr( (string) $data['id'], 0, 191 ) : '',
				'from' => (string) preg_replace( '/\D/', '', (string) ( $data['from'] ?? '' ) ),
				'at'   => (int) ( $payload['timestamp_ms'] ?? 0 ),
				'text' => mb_substr( is_scalar( $data['text'] ?? null ) ? (string) $data['text'] : '', 0, self::TEXT_MAX ),
			)
		);
	}

	/**
	 * Aplica SAIR / VOLTAR de uma mensagem recebida e põe a confirmação na fila.
	 *
	 * @param array $message {id, from, at, text}
	 * @return bool a mensagem era SAIR/VOLTAR e foi tratada
	 */
	public static function handleMessage( array $message ): bool {
		$from = (string) preg_replace( '/\D/', '', (string) ( $message['from'] ?? '' ) );
		if ( strlen( $from ) < 10 || strlen( $from ) > 15 ) {
			return false;
		}

		$kind = self::keyword( (string) ( $message['text'] ?? '' ) );
		if ( 'out' === $kind ) {
			// SAIR sempre confirma, mesmo de quem já tinha saído.
			self::optOut( $from, self::SOURCE_WHATSAPP );
		} elseif ( 'in' === $kind && self::isOptedOut( $from ) ) {
			self::optIn( $from, self::SOURCE_WHATSAPP );
		} else {
			return false;
		}

		$key = self::messageKey( $message );
		$row = Ledger::open( $key, self::KIND, null, Phone::mask( $from ) );
		if ( 'pending' === ( $row['status'] ?? '' ) ) {
			Queue::push(
				self::JOB,
				array(
					'key'   => $key,
					'phone' => $from,
					'kind'  => $kind,
				),
				array(
					'unique'   => $key,
					'attempts' => self::ATTEMPTS,
				)
			);
		}
		return true;
	}

	/**
	 * Esta mensagem recebida já foi tratada aqui (SAIR/VOLTAR)? Quem responde
	 * as mensagens (o PRO) pula as que voltarem true.
	 *
	 * @param array $message {id, from, at, text}
	 */
	public static function handled( array $message ): bool {
		return null !== Ledger::find( self::messageKey( $message ) );
	}

	/** Texto da confirmação. */
	public static function confirmation( string $kind ): string {
		$store = Settings::storeName();
		return 'out' === $kind
			? "Pronto! Você não vai mais receber promoções da *{$store}* por aqui. Os avisos dos seus pedidos continuam chegando normalmente.\n\nSe mudar de ideia, é só responder *VOLTAR*."
			: "Que bom te ver de volta! Você voltará a receber as novidades da *{$store}*.";
	}

	/**
	 * Manda a confirmação (tarefa da fila).
	 *
	 * @param array $payload {key, phone, kind}
	 * @param array $job     linha da fila (attempts, max_attempts)
	 * @throws \RuntimeException para a fila tentar de novo.
	 */
	public static function reply( $payload, $job = array() ): void {
		$payload = is_array( $payload ) ? $payload : array();
		$job     = is_array( $job ) ? $job : array();
		$key     = (string) ( $payload['key'] ?? '' );
		$row     = '' !== $key ? Ledger::find( $key ) : null;
		if ( null === $row || self::KIND !== $row['kind'] ) {
			return;
		}

		if ( ! Connection::canSendMessages() ) {
			if ( in_array( (string) $row['status'], array( 'pending', 'retrying' ), true ) ) {
				Ledger::markSkipped( $key, 'DISABLED', 'O envio de mensagens do WhatsApp está desligado.' );
			}
			return;
		}

		if ( ! Ledger::claim( $key ) ) {
			return;
		}

		$attempt = max( 1, (int) ( $job['attempts'] ?? 1 ) );
		$max     = max( 1, (int) ( $job['max_attempts'] ?? self::ATTEMPTS ) );

		try {
			$result = Messenger::send(
				(string) ( $payload['phone'] ?? '' ),
				self::confirmation( 'in' === ( $payload['kind'] ?? '' ) ? 'in' : 'out' ),
				array(),
				array( 'track_id' => substr( $key, 0, 30 ) )
			);
		} catch ( \Throwable $e ) {
			Ledger::markUnknown( $key, 'EXCEPTION', 'O envio foi interrompido por um erro; confira no WhatsApp.' );
			return;
		}

		$code = (string) ( $result['error'] ?? $result['skipped'] ?? '' );
		switch ( Messenger::outcome( $result ) ) {
			case 'sent':
				Ledger::markSent( $key, $result['message_id'] ?? null );
				return;

			case 'unknown':
				Ledger::markUnknown( $key, $code, 'Sem confirmação do ' . Client::NAME . ': ' . Messenger::describe( $result ) );
				return;

			case 'final':
				if ( ! empty( $result['skipped'] ) ) {
					Ledger::markSkipped( $key, $code, Messenger::describe( $result ) );
				} else {
					Ledger::markFailed( $key, $code, Messenger::describe( $result ) );
				}
				return;
		}

		if ( $attempt >= $max ) {
			Ledger::markFailed( $key, $code, Messenger::describe( $result ) );
		} else {
			Ledger::markRetrying( $key, $code, Messenger::describe( $result ) );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new \RuntimeException( Client::NAME . ': ' . $code . ' — ' . Messenger::describe( $result ) );
	}

	/** Tarefa esgotou as tentativas: o registro não fica "enviando". */
	public static function onJobFailed( $job, $e = null ): void {
		if ( ! is_array( $job ) || self::JOB !== ( $job['hook'] ?? '' ) ) {
			return;
		}
		$payload = DB::json( $job['payload'] ?? null );
		$key     = is_array( $payload ) ? (string) ( $payload['key'] ?? '' ) : '';
		$row     = '' !== $key ? Ledger::find( $key ) : null;
		if ( null !== $row && in_array( (string) $row['status'], array( 'pending', 'sending', 'retrying' ), true ) ) {
			Ledger::markFailed( $key, (string) ( $row['error_code'] ?? 'FAILED' ), (string) ( $row['error_message'] ?? 'Não foi possível enviar a confirmação.' ) );
		}
	}

	// ── Ficha do cliente ────────────────────────────────────────────────────

	/**
	 * customer.marketing na ficha do cliente (filtro drope_delivery_customer_profile).
	 *
	 * @param array $customer
	 * @param array $row      linha de customers
	 */
	public static function profile( $customer, $row = array() ): array {
		$customer = is_array( $customer ) ? $customer : array();
		$row      = is_array( $row ) ? $row : array();
		$phone    = (string) ( $row['phone'] ?? $customer['phone'] ?? '' );

		$customer['marketing'] = self::describe( $phone );
		return $customer;
	}

	/** Situação para o painel. */
	public static function describe( string $phone ): array {
		$state = '' !== $phone ? self::find( $phone ) : null;
		$by    = null;
		if ( ! empty( $state['user_id'] ) ) {
			$user = get_userdata( (int) $state['user_id'] );
			$by   = $user ? (string) $user->display_name : null;
		}
		return array(
			'opted_out'    => (bool) ( $state['opted_out'] ?? false ),
			'opted_out_at' => Date::iso( $state['opted_out_at'] ?? null ),
			'opted_in_at'  => Date::iso( $state['opted_in_at'] ?? null ),
			'source'       => $state['source'] ?? null,
			'source_label' => null !== $state ? self::sourceLabel( (string) $state['source'] ) : null,
			'by'           => $by,
			'valid_phone'  => null !== Messenger::toE164( $phone ),
		);
	}

	public static function sourceLabel( string $source ): string {
		switch ( $source ) {
			case self::SOURCE_WHATSAPP:
				return 'pelo WhatsApp';
			case self::SOURCE_PANEL:
				return 'pelo painel';
			case self::SOURCE_IMPORT:
				return 'importado';
			default:
				return $source;
		}
	}

	// ── Migração ────────────────────────────────────────────────────────────

	/**
	 * Uma vez só (Schema 3): quem pediu SAIR no PRO (coluna opted_out_at de
	 * drope_whatsapp_conversations) vem para esta tabela. A coluna do PRO
	 * fica só como histórico.
	 */
	public static function importLegacy(): void {
		$wpdb   = DB::wpdb();
		$legacy = DB::table( 'whatsapp_conversations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $legacy !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $legacy ) ) ) ) {
			return;
		}

		$lastId = 0;
		do {
			$rows = DB::query( 'whatsapp_conversations' )
				->select( 'id', 'phone_key', 'opted_out_at' )
				->whereNotNull( 'opted_out_at' )
				->where( 'id', '>', $lastId )
				->orderBy( 'id', 'asc' )
				->limit( 500 )
				->get();
			if ( empty( $rows ) ) {
				break;
			}
			$lastId = (int) end( $rows )['id'];

			$keys   = array_values( array_filter( array_map( static fn ( array $r ): string => (string) $r['phone_key'], $rows ) ) );
			$phones = empty( $keys ) ? array() : DB::query( 'customers' )->whereIn( 'phone_key', $keys )->pluck( 'phone', 'phone_key' );

			$now = DB::now();
			foreach ( $rows as $r ) {
				$key = (string) $r['phone_key'];
				if ( '' === $key ) {
					continue;
				}
				// O PRO só guardava a chave: o número inteiro vem do cadastro do cliente.
				$phone = isset( $phones[ $key ] ) ? Phone::normalize( (string) $phones[ $key ] ) : self::phoneFromKey( $key );
				if ( Phone::key( $phone ) !== $key ) {
					$phone = $key;
				}
				DB::statement(
					sprintf(
						'INSERT IGNORE INTO `%s` (`phone`, `phone_key`, `opted_out_at`, `source`, `created_at`, `updated_at`) VALUES (%s, %s, %s, %s, %s, %s)',
						DB::table( self::TABLE ),
						DB::literal( $phone ),
						DB::literal( $key ),
						DB::literal( (string) $r['opted_out_at'] ),
						DB::literal( self::SOURCE_WHATSAPP ),
						DB::literal( $now ),
						DB::literal( $now )
					)
				);
			}
		} while ( count( $rows ) === 500 );
	}

	/** Celular brasileiro pela chave (DDD + 9 + 8 dígitos): recoloca o 55. */
	private static function phoneFromKey( string $key ): string {
		return ( 11 === strlen( $key ) && '9' === $key[2] ) ? '55' . $key : $key;
	}

	// ── Internos ────────────────────────────────────────────────────────────

	private static function source( string $source ): string {
		$source = substr( sanitize_key( $source ), 0, 20 );
		return '' !== $source ? $source : self::SOURCE_PANEL;
	}

	/** Chave da confirmação no registro de envios (sem o número em claro). */
	private static function messageKey( array $message ): string {
		$id  = (string) ( $message['id'] ?? '' );
		$ref = '' !== $id
			? 'id:' . $id
			: 'm:' . (string) preg_replace( '/\D/', '', (string) ( $message['from'] ?? '' ) ) . ':' . (int) ( $message['at'] ?? 0 ) . ':' . md5( (string) ( $message['text'] ?? '' ) );
		return 'optout:' . substr( hash( 'sha256', $ref ), 0, 40 );
	}
}
