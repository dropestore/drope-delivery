<?php
/**
 * Clientes da loja como contatos no Drope CRM (POST /api/contacts), para a
 * loja atender e segmentar lá. Como no SaaS: na primeira vez por telefone
 * (de novo só depois de 30 dias), com os campos Origem e Loja; plano sem o
 * recurso → não insiste por 24 h.
 *
 * Também envia os clientes que já existiam (botão no painel), aos poucos:
 * 25 por minuto, bem abaixo do limite da conta (120 pedidos por minuto).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Jobs\Queue;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Contacts {

	/** Tarefa da fila: um contato (drope_delivery_job_crm_contact). */
	public const JOB = 'crm_contact';

	/** Tarefa da fila: clientes antigos, um lote por vez (drope_delivery_job_crm_contacts_backfill). */
	public const JOB_BACKFILL = 'crm_contacts_backfill';

	/** Salvo há menos que isso: não manda de novo. */
	private const RESYNC_DAYS = 30;

	/** Plano/escopo sem contatos: pausa por 24 h. */
	private const OFF_CODES = array( 'FEATURE_NOT_IN_PLAN', 'INSUFFICIENT_SCOPE', 'TRIAL_FORBIDDEN', 'PLAN_REQUIRED', 'API_NOT_AVAILABLE_FOR_PLAN' );

	/** Erros em que tentar de novo resolve. */
	private const RETRYABLE = array( 'RATE_LIMITED', 'CONNECTION_ERROR', 'SERVICE_UNAVAILABLE', 'PROVIDER_ERROR', 'INVALID_RESPONSE' );

	private const BACKFILL_CHUNK = 25;

	public static function hooks(): void {
		add_action( 'drope_delivery_job_' . self::JOB, array( self::class, 'handle' ), 10, 2 );
		add_action( 'drope_delivery_job_' . self::JOB_BACKFILL, array( self::class, 'backfillChunk' ), 10, 2 );
	}

	/**
	 * Enfileira o contato do cliente do pedido.
	 *
	 * @return bool entrou na fila agora
	 */
	public static function queue( string $phone, string $name, ?int $orderId = null ): bool {
		if ( ! Connection::canSyncContacts() ) {
			return false;
		}
		$e164 = Messenger::toE164( $phone );
		if ( null === $e164 ) {
			return false;
		}

		$key = Ledger::contactKey( $e164 );
		Ledger::reopenStaleContact( $key, self::RESYNC_DAYS );
		$row    = Ledger::open( $key, Ledger::KIND_CONTACT, $orderId, Phone::mask( $e164 ) );
		$status = (string) ( $row['status'] ?? '' );

		// Já salvo (30 dias), na fila ou saindo agora.
		if ( in_array( $status, array( 'sent', 'sending', 'retrying' ), true ) ) {
			return false;
		}
		// Falhou ou foi pulado antes: este pedido tenta de novo (o contato é "upsert": repetir não duplica).
		if ( in_array( $status, array( 'failed', 'skipped', 'unknown' ), true ) ) {
			DB::query( Ledger::TABLE )->where( 'dedupe_key', $key )->update(
				array(
					'status'     => 'pending',
					'attempts'   => 0,
					'updated_at' => DB::now(),
				)
			);
		}

		Queue::push(
			self::JOB,
			array(
				'key'   => $key,
				'phone' => $e164,
				'name'  => mb_substr( trim( $name ), 0, 120 ),
			),
			array(
				'unique'   => 'crm:' . $key,
				'attempts' => 3,
			)
		);
		return true;
	}

	/**
	 * Tarefa: salva um contato.
	 *
	 * @param array $payload {key, phone, name}
	 * @param array $job
	 * @throws \RuntimeException para a fila tentar de novo.
	 */
	public static function handle( $payload, $job = array() ): void {
		$payload = is_array( $payload ) ? $payload : array();
		$key     = (string) ( $payload['key'] ?? '' );
		$phone   = (string) ( $payload['phone'] ?? '' );
		if ( '' === $key || null === Messenger::toE164( $phone ) || ! Ledger::claim( $key ) ) {
			return;
		}

		if ( ! Connection::canSyncContacts() ) {
			Ledger::markSkipped( $key, 'DISABLED', 'Salvar clientes no ' . Client::NAME . ' está desligado.' );
			return;
		}

		$result = self::upsert( $phone, (string) ( $payload['name'] ?? '' ) );
		if ( $result['success'] ) {
			Ledger::markSent( $key );
			return;
		}

		$code    = (string) $result['error'];
		$message = self::describe( $result );
		if ( in_array( $code, self::OFF_CODES, true ) ) {
			Ledger::markSkipped( $key, $code, $message );
			return;
		}

		$attempt = max( 1, (int) ( $job['attempts'] ?? 1 ) );
		$max     = max( 1, (int) ( $job['max_attempts'] ?? 3 ) );
		if ( self::retryable( $result ) && $attempt < $max ) {
			Ledger::markRetrying( $key, $code, $message );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new \RuntimeException( 'Drope CRM (contato): ' . $code . ' — ' . $message );
		}
		Ledger::markFailed( $key, $code, $message );
	}

	// ── Clientes que já existiam ────────────────────────────────────────────

	/**
	 * Começa a enviar os clientes já cadastrados.
	 *
	 * @return string|null erro em português ou null
	 */
	public static function startBackfill(): ?string {
		if ( ! Connection::canSyncContacts() ) {
			return (int) Connection::get( 'contacts_off_until', 0 ) > time()
				? 'O plano da sua conta no ' . Client::NAME . ' não inclui contatos. Tente de novo amanhã.'
				: 'Conecte o WhatsApp e ligue "Salvar clientes no ' . Client::NAME . '" primeiro.';
		}
		$current = Connection::get( 'backfill' );
		if ( is_array( $current ) && ! empty( $current['running'] ) ) {
			return null;
		}

		$total = DB::query( 'customers' )->where( 'phone', '!=', '' )->count();
		Connection::update(
			array(
				'backfill' => array(
					'running'     => true,
					'after_id'    => 0,
					'total'       => $total,
					'done'        => 0,
					'sent'        => 0,
					'skipped'     => 0,
					'failed'      => 0,
					'error'       => null,
					'started_at'  => gmdate( 'c' ),
					'finished_at' => null,
				),
			)
		);
		Queue::push( self::JOB_BACKFILL, array(), array( 'unique' => 'crm:backfill' ) );
		return null;
	}

	public static function stopBackfill(): void {
		$state = Connection::get( 'backfill' );
		if ( is_array( $state ) && ! empty( $state['running'] ) ) {
			$state['running']     = false;
			$state['finished_at'] = gmdate( 'c' );
			Connection::update( array( 'backfill' => $state ) );
		}
	}

	/** Progresso para o painel. */
	public static function backfillState(): ?array {
		$state = Connection::get( 'backfill' );
		if ( ! is_array( $state ) ) {
			return null;
		}
		return array(
			'running'     => ! empty( $state['running'] ),
			'total'       => (int) ( $state['total'] ?? 0 ),
			'done'        => (int) ( $state['done'] ?? 0 ),
			'sent'        => (int) ( $state['sent'] ?? 0 ),
			'skipped'     => (int) ( $state['skipped'] ?? 0 ),
			'failed'      => (int) ( $state['failed'] ?? 0 ),
			'error'       => isset( $state['error'] ) && '' !== $state['error'] ? (string) $state['error'] : null,
			'started_at'  => $state['started_at'] ?? null,
			'finished_at' => $state['finished_at'] ?? null,
		);
	}

	/**
	 * Tarefa: um lote de clientes antigos. Agenda o próximo lote para daqui a
	 * 1 minuto até acabar.
	 */
	public static function backfillChunk( $payload = array(), $job = array() ): void {
		$state = Connection::get( 'backfill' );
		if ( ! is_array( $state ) || empty( $state['running'] ) ) {
			return;
		}
		if ( ! Connection::canSyncContacts() ) {
			self::finishBackfill( $state, (int) Connection::get( 'contacts_off_until', 0 ) > time() ? 'O plano da conta no ' . Client::NAME . ' não inclui contatos.' : 'Parado: o WhatsApp foi desconectado ou o envio de clientes foi desligado.' );
			return;
		}

		$rows = DB::query( 'customers' )
			->select( 'id', 'phone', 'name', 'crm_synced_at' )
			->where( 'id', '>', (int) ( $state['after_id'] ?? 0 ) )
			->orderBy( 'id' )
			->limit( self::BACKFILL_CHUNK )
			->get();

		$recent = gmdate( 'Y-m-d H:i:s', time() - self::RESYNC_DAYS * DAY_IN_SECONDS );
		foreach ( $rows as $customer ) {
			$e164 = Messenger::toE164( (string) $customer['phone'] );
			if ( null === $e164 || ( ! empty( $customer['crm_synced_at'] ) && $customer['crm_synced_at'] >= $recent ) ) {
				++$state['skipped'];
				++$state['done'];
				$state['after_id'] = (int) $customer['id'];
				continue;
			}

			$result = self::upsert( $e164, (string) $customer['name'] );
			$code   = (string) ( $result['error'] ?? '' );

			if ( ! $result['success'] && in_array( $code, self::OFF_CODES, true ) ) {
				self::finishBackfill( $state, self::describe( $result ) );
				return;
			}
			if ( ! $result['success'] && self::retryable( $result ) ) {
				// Para aqui e continua deste cliente mais tarde.
				Connection::update( array( 'backfill' => $state ) );
				$wait = 'RATE_LIMITED' === $code ? max( 60, (int) ( $result['retry_after'] ?? 60 ) ) : 120;
				Queue::push( self::JOB_BACKFILL, array(), array( 'unique' => 'crm:backfill:' . time(), 'delay' => $wait ) );
				return;
			}
			if ( ! $result['success'] && in_array( $code, array( 'UNAUTHENTICATED', 'INVALID_TOKEN', 'UNAUTHORIZED', 'NOT_CONFIGURED' ), true ) ) {
				self::finishBackfill( $state, self::describe( $result ) );
				return;
			}

			if ( $result['success'] ) {
				++$state['sent'];
				Ledger::open( Ledger::contactKey( $e164 ), Ledger::KIND_CONTACT, null, Phone::mask( $e164 ) );
				Ledger::markSent( Ledger::contactKey( $e164 ) );
			} else {
				++$state['failed'];
			}
			++$state['done'];
			$state['after_id'] = (int) $customer['id'];
		}

		if ( count( $rows ) < self::BACKFILL_CHUNK ) {
			self::finishBackfill( $state, null );
			return;
		}

		Connection::update( array( 'backfill' => $state ) );
		Queue::push( self::JOB_BACKFILL, array(), array( 'unique' => 'crm:backfill:' . time(), 'delay' => MINUTE_IN_SECONDS ) );
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/**
	 * Cria ou atualiza o contato no CRM e marca o cliente como enviado.
	 */
	private static function upsert( string $e164, string $name ): array {
		$name   = trim( $name );
		$result = Client::make( 10 )->upsertContact(
			Connection::deviceId(),
			$e164,
			'' !== $name ? $name : null,
			null,
			array(
				'Origem' => 'DROPE Delivery',
				'Loja'   => Settings::storeName(),
			)
		);

		$code = (string) ( $result['error'] ?? '' );
		if ( $result['success'] ) {
			$phoneKey = Phone::key( $e164 );
			if ( '' !== $phoneKey ) {
				DB::query( 'customers' )->where( 'phone_key', $phoneKey )->update( array( 'crm_synced_at' => DB::now() ) );
			}
		} elseif ( in_array( $code, self::OFF_CODES, true ) ) {
			Connection::update( array( 'contacts_off_until' => time() + DAY_IN_SECONDS ) );
		} elseif ( 401 === (int) $result['status'] && in_array( $code, array( 'UNAUTHENTICATED', 'INVALID_TOKEN', 'UNAUTHORIZED' ), true ) ) {
			Connection::markStatus( 'invalid' );
		}
		return $result;
	}

	private static function retryable( array $result ): bool {
		$status = (int) ( $result['status'] ?? 0 );
		return in_array( (string) ( $result['error'] ?? '' ), self::RETRYABLE, true ) || 0 === $status || $status >= 500;
	}

	private static function describe( array $result ): string {
		$code = (string) ( $result['error'] ?? '' );
		if ( in_array( $code, self::OFF_CODES, true ) ) {
			return 'O plano da conta no ' . Client::NAME . ' não inclui contatos (tentamos de novo amanhã).';
		}
		return Messenger::describe(
			array(
				'error'         => $code,
				'error_message' => $result['error_message'] ?? null,
			)
		);
	}

	private static function finishBackfill( array $state, ?string $error ): void {
		$state['running']     = false;
		$state['error']       = $error;
		$state['finished_at'] = gmdate( 'c' );
		Connection::update( array( 'backfill' => $state ) );
	}
}
