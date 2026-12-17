<?php
/**
 * Registro de envios ao Drope CRM (tabela drope_crm_messages).
 *
 * Cada mensagem tem uma chave única por pedido e tipo ("order:12:store",
 * "order:12:customer"); cada contato, uma por telefone. É o que garante que
 * a mesma mensagem não sai duas vezes, venha o evento quantas vezes vier
 * (pedido criado, pago, mudou de etapa, nova tentativa da fila...):
 *
 *   pending   na fila
 *   sending   alguém pegou para enviar (reserva atômica)
 *   retrying  não saiu e nada foi enviado; a fila tenta de novo
 *   sent      enviado (nunca mais sai)
 *   unknown   pode ter saído (tempo esgotado, erro 500): não repete sozinho;
 *             a loja pode reenviar pelo painel
 *   failed    não saiu (recusado ou tentativas esgotadas)
 *   skipped   não era para sair (pedido cancelado, sem número...)
 *
 * Também é o histórico "Últimos envios" da tela do WhatsApp.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class Ledger {

	public const TABLE = 'crm_messages';

	public const KIND_STORE    = 'store_alert';
	public const KIND_CUSTOMER = 'customer_confirmation';
	public const KIND_CONTACT  = 'contact';
	public const KIND_TEST     = 'test';

	/** "sending" parado há mais que isso = o processo morreu no meio. */
	private const STALE_SENDING_SECONDS = 300;

	/** Guardar o histórico por quanto tempo. */
	private const KEEP_DAYS = 90;

	public static function orderKey( string $kind, int $orderId ): string {
		$suffix = self::KIND_STORE === $kind ? 'store' : 'customer';
		return 'order:' . $orderId . ':' . $suffix;
	}

	/** Chave do contato sem o número em claro. */
	public static function contactKey( string $phoneE164 ): string {
		return 'contact:' . substr( hash( 'sha256', 'crm-contact|' . $phoneE164 ), 0, 40 );
	}

	/**
	 * Abre o registro (se ainda não existe) e devolve a linha atual.
	 * Atômico: dois processos ao mesmo tempo ficam com a mesma linha.
	 */
	public static function open( string $key, string $kind, ?int $orderId = null, string $recipient = '' ): array {
		$now = DB::now();
		DB::statement(
			sprintf(
				'INSERT IGNORE INTO `%s` (`dedupe_key`, `kind`, `order_id`, `recipient`, `status`, `attempts`, `created_at`, `updated_at`) VALUES (%s, %s, %s, %s, %s, 0, %s, %s)',
				DB::table( self::TABLE ),
				DB::literal( $key ),
				DB::literal( $kind ),
				DB::literal( $orderId ),
				DB::literal( mb_substr( $recipient, 0, 40 ) ),
				DB::literal( 'pending' ),
				DB::literal( $now ),
				DB::literal( $now )
			)
		);
		return self::find( $key ) ?? array();
	}

	public static function find( string $key ): ?array {
		return DB::query( self::TABLE )->where( 'dedupe_key', $key )->first();
	}

	/** @param string[] $keys */
	public static function findMany( array $keys ): array {
		if ( empty( $keys ) ) {
			return array();
		}
		$rows = DB::query( self::TABLE )->whereIn( 'dedupe_key', array_values( $keys ) )->get();
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['dedupe_key'] ] = $row;
		}
		return $out;
	}

	/**
	 * Reserva o envio para este processo. Só pega o que está na fila, em nova
	 * tentativa ou falhou de vez (nova tentativa pedida pela loja). Quem
	 * achou "sending" velho marca como "unknown": o processo anterior pode
	 * ter enviado antes de morrer.
	 */
	public static function claim( string $key ): bool {
		$table = DB::table( self::TABLE );
		$now   = DB::now();
		$stale = gmdate( 'Y-m-d H:i:s', time() - self::STALE_SENDING_SECONDS );

		DB::statement(
			sprintf(
				"UPDATE `%s` SET `status` = 'unknown', `error_code` = 'INTERRUPTED', `error_message` = %s, `updated_at` = %s WHERE `dedupe_key` = %s AND `status` = 'sending' AND `claimed_at` < %s",
				$table,
				DB::literal( 'O envio foi interrompido no meio; confira no WhatsApp antes de reenviar.' ),
				DB::literal( $now ),
				DB::literal( $key ),
				DB::literal( $stale )
			)
		);

		$affected = DB::statement(
			sprintf(
				"UPDATE `%s` SET `status` = 'sending', `claimed_at` = %s, `attempts` = `attempts` + 1, `updated_at` = %s WHERE `dedupe_key` = %s AND `status` IN ('pending', 'retrying', 'failed')",
				$table,
				DB::literal( $now ),
				DB::literal( $now ),
				DB::literal( $key )
			)
		);

		return $affected > 0;
	}

	public static function markSent( string $key, ?string $messageId = null ): void {
		self::set(
			$key,
			array(
				'status'        => 'sent',
				'message_id'    => null !== $messageId ? mb_substr( $messageId, 0, 120 ) : null,
				'error_code'    => null,
				'error_message' => null,
				'sent_at'       => DB::now(),
			)
		);
	}

	public static function markRetrying( string $key, string $code, string $message ): void {
		self::set( $key, self::error( 'retrying', $code, $message ) );
	}

	public static function markFailed( string $key, string $code, string $message ): void {
		self::set( $key, self::error( 'failed', $code, $message ) );
	}

	public static function markUnknown( string $key, string $code, string $message ): void {
		self::set( $key, self::error( 'unknown', $code, $message ) );
	}

	public static function markSkipped( string $key, string $code, string $message ): void {
		self::set( $key, self::error( 'skipped', $code, $message ) );
	}

	/** Pula só o que ainda não saiu nem está saindo (na fila ou em nova tentativa). */
	public static function skipIfOpen( string $key, string $code, string $message ): void {
		DB::query( self::TABLE )
			->where( 'dedupe_key', $key )
			->whereIn( 'status', array( 'pending', 'retrying' ) )
			->update( self::error( 'skipped', $code, $message ) + array( 'updated_at' => DB::now() ) );
	}

	/** Volta para a fila (ex.: o pedido ainda espera o pagamento online). */
	public static function release( string $key ): void {
		DB::query( self::TABLE )->where( 'dedupe_key', $key )->where( 'status', 'sending' )->update(
			array(
				'status'     => 'pending',
				'attempts'   => 0,
				'updated_at' => DB::now(),
			)
		);
	}

	/**
	 * Reenvio pedido pela loja: só o que não saiu com certeza (failed, unknown,
	 * skipped). Devolve a linha reaberta ou null.
	 */
	public static function reopen( int $id ): ?array {
		$row = DB::query( self::TABLE )->where( 'id', $id )->first();
		if ( ! $row || ! in_array( (string) $row['status'], array( 'failed', 'unknown', 'skipped' ), true ) ) {
			return null;
		}
		DB::query( self::TABLE )->where( 'id', $id )->whereIn( 'status', array( 'failed', 'unknown', 'skipped' ) )->update(
			array(
				'status'        => 'pending',
				'attempts'      => 0,
				'error_code'    => null,
				'error_message' => null,
				'updated_at'    => DB::now(),
			)
		);
		return DB::query( self::TABLE )->where( 'id', $id )->first();
	}

	/** Contato salvo há mais de 30 dias: pode salvar de novo (nome novo etc.). */
	public static function reopenStaleContact( string $key, int $days = 30 ): void {
		DB::query( self::TABLE )
			->where( 'dedupe_key', $key )
			->whereIn( 'status', array( 'sent', 'failed', 'skipped' ) )
			->where( 'updated_at', '<', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) )
			->update(
				array(
					'status'     => 'pending',
					'attempts'   => 0,
					'updated_at' => DB::now(),
				)
			);
	}

	/**
	 * Últimas mensagens (sem os contatos) para o painel.
	 *
	 * @param string[] $extraKinds tipos a mais (avisos das extensões, Crm\Automations)
	 */
	public static function recent( int $limit = 15, array $extraKinds = array() ): array {
		$kinds = array_merge( array( self::KIND_STORE, self::KIND_CUSTOMER, self::KIND_TEST ), array_values( array_map( 'strval', $extraKinds ) ) );
		return DB::query( self::TABLE )
			->whereIn( 'kind', $kinds )
			->orderBy( 'id', 'desc' )
			->limit( max( 1, min( 50, $limit ) ) )
			->get();
	}

	/** Números para o painel (últimos 30 dias). */
	public static function stats(): array {
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$rows  = DB::query( self::TABLE )
			->select( 'kind', 'status' )
			->selectRaw( 'COUNT(*) AS total' )
			->where( 'updated_at', '>=', $since )
			->groupBy( 'kind', 'status' )
			->get();

		$out = array(
			'messages_sent'   => 0,
			'messages_failed' => 0,
			'contacts_saved'  => 0,
		);
		foreach ( $rows as $row ) {
			$total = (int) $row['total'];
			if ( self::KIND_CONTACT === $row['kind'] ) {
				if ( 'sent' === $row['status'] ) {
					$out['contacts_saved'] += $total;
				}
				continue;
			}
			if ( 'sent' === $row['status'] ) {
				$out['messages_sent'] += $total;
			} elseif ( in_array( $row['status'], array( 'failed', 'unknown' ), true ) ) {
				$out['messages_failed'] += $total;
			}
		}
		return $out;
	}

	/** Limpeza diária. */
	public static function prune(): void {
		DB::query( self::TABLE )
			->where( 'created_at', '<', gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) )
			->whereNotIn( 'kind', array( self::KIND_CONTACT ) )
			->delete();
		// Contatos: a linha é o "já salvo"; some depois de 1 ano sem pedido.
		DB::query( self::TABLE )
			->where( 'kind', self::KIND_CONTACT )
			->where( 'updated_at', '<', gmdate( 'Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS ) )
			->delete();
	}

	// ── Internos ────────────────────────────────────────────────────────────

	private static function error( string $status, string $code, string $message ): array {
		return array(
			'status'        => $status,
			'error_code'    => '' !== $code ? substr( (string) preg_replace( '/[^A-Za-z0-9_]/', '', $code ), 0, 60 ) : null,
			'error_message' => '' !== $message ? mb_substr( wp_strip_all_tags( $message ), 0, 250 ) : null,
		);
	}

	private static function set( string $key, array $data ): void {
		$data['updated_at'] = DB::now();
		DB::query( self::TABLE )->where( 'dedupe_key', $key )->update( $data );
	}
}
