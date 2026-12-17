<?php
/**
 * Avisos de pedido pelo WhatsApp (Drope CRM):
 *  - para a loja: "Pedido nº 123 ... Bom trabalho!" (crm_notify_store);
 *  - para o cliente: a confirmação do pedido (crm_notify_customer).
 *
 * O gancho do pedido só ENFILEIRA (rápido, nunca derruba o checkout); a
 * tarefa da fila faz o envio. Cada mensagem tem uma linha no registro
 * (Ledger) com chave única por pedido: o mesmo aviso nunca sai duas vezes,
 * venha o gancho quantas vezes vier. Falha passageira (limite, conexão,
 * celular offline) → exceção → a fila tenta de novo com espera. Resultado
 * incerto (tempo esgotado, erro 500) não é repetido sozinho: fica "não
 * confirmado" e a loja decide se reenvia pelo painel.
 *
 * As mensagens por etapa do pedido, modelos e respostas automáticas são do
 * DROPE Delivery PRO (módulo "whatsapp").
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Jobs\Queue;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Notifications {

	/** Tarefa da fila: drope_delivery_job_crm_message. */
	public const JOB = 'crm_message';

	/** Tentativas da fila: 30 s, 2 min, 8 min, 32 min. */
	private const ATTEMPTS = 5;

	/** Mudança de etapa logo depois do pedido: confere se o aviso já foi enfileirado. */
	private const CATCH_UP_SECONDS = 900;

	/** Depois disso na fila, o aviso perdeu o sentido (filtro drope_delivery_crm_message_max_age). */
	private const MAX_AGE_SECONDS = 3600;

	public static function hooks(): void {
		// Prioridade baixa (5): roda antes de outros ouvintes que possam falhar.
		add_action( 'drope_delivery_order_created', array( self::class, 'onOrderCreated' ), 5, 2 );
		add_action( 'drope_delivery_order_status_changed', array( self::class, 'onStatusChanged' ), 5, 4 );
		add_action( 'drope_delivery_job_' . self::JOB, array( self::class, 'handle' ), 10, 2 );
		add_action( 'drope_delivery_job_failed', array( self::class, 'onJobFailed' ), 10, 2 );
	}

	// ── Ganchos do pedido ───────────────────────────────────────────────────

	/**
	 * Pedido entrou no fluxo da loja (na hora ou depois do pagamento online).
	 *
	 * @param int|string $orderId
	 * @param array      $order pedido formatado (Orders::format)
	 */
	public static function onOrderCreated( $orderId, $order = array() ): void {
		try {
			self::queueOrder( (int) $orderId, is_array( $order ) ? $order : array() );
		} catch ( \Throwable $e ) {
			self::report( 'order_created', $e );
		}
	}

	/**
	 * Etapa mudou. No plano grátis não há aviso por etapa (é do PRO), então:
	 *  - cancelado: o que ainda não saiu não sai mais;
	 *  - pedido recente sem aviso enfileirado (o gancho de pedido novo foi
	 *    interrompido por outro plugin): enfileira agora. O registro garante
	 *    que nada sai duas vezes.
	 *
	 * @param int|string $orderId
	 * @param array      $order
	 * @param array      $from
	 * @param array      $to
	 */
	public static function onStatusChanged( $orderId, $order = array(), $from = array(), $to = array() ): void {
		try {
			$orderId = (int) $orderId;
			$to      = is_array( $to ) ? $to : array();
			if ( ! empty( $to['is_cancellation'] ) ) {
				self::skipQueued( $orderId, 'ORDER_CANCELLED', 'Pedido cancelado antes do envio.' );
				return;
			}

			$data    = OrderData::normalize( is_array( $order ) ? $order : array() );
			$created = null !== $data['created_at'] ? strtotime( $data['created_at'] . ' UTC' ) : 0;
			if ( $created < time() - self::CATCH_UP_SECONDS ) {
				return;
			}
			$known = Ledger::findMany( array( Ledger::orderKey( Ledger::KIND_STORE, $orderId ), Ledger::orderKey( Ledger::KIND_CUSTOMER, $orderId ) ) );
			if ( empty( $known ) ) {
				self::queueOrder( $orderId, is_array( $order ) ? $order : array() );
			}
		} catch ( \Throwable $e ) {
			self::report( 'order_status_changed', $e );
		}
	}

	/**
	 * Enfileira os avisos do pedido (loja, cliente) e o contato do cliente.
	 *
	 * @return array{store:bool, customer:bool, contact:bool} o que entrou na fila agora
	 */
	public static function queueOrder( int $orderId, array $order = array() ): array {
		$queued = array(
			'store'    => false,
			'customer' => false,
			'contact'  => false,
		);
		if ( $orderId <= 0 || ! Connection::hasDevice() ) {
			return $queued;
		}

		$data = ! empty( $order ) ? OrderData::normalize( $order ) : OrderData::load( $orderId );
		if ( null === $data || $data['cancelled'] || $data['gone'] || OrderData::awaitingOnlinePayment( $data ) ) {
			// Esperando o pagamento online: o gancho de pedido novo vem de novo quando pagar.
			return $queued;
		}

		if ( Connection::canSendMessages() ) {
			$storePhone = Connection::storePhone();
			if ( Settings::bool( 'crm_notify_store' ) && '' !== $storePhone && self::allowed( Ledger::KIND_STORE, $data ) ) {
				$queued['store'] = self::push( Ledger::orderKey( Ledger::KIND_STORE, $orderId ), Ledger::KIND_STORE, $orderId, $storePhone );
			}

			$customerPhone = (string) $data['customer_phone'];
			if ( Settings::bool( 'crm_notify_customer' ) && null !== Messenger::toE164( $customerPhone ) && self::allowed( Ledger::KIND_CUSTOMER, $data ) ) {
				$queued['customer'] = self::push( Ledger::orderKey( Ledger::KIND_CUSTOMER, $orderId ), Ledger::KIND_CUSTOMER, $orderId, $customerPhone );
			}
		}

		if ( '' !== $data['customer_phone'] ) {
			$queued['contact'] = Contacts::queue( (string) $data['customer_phone'], (string) $data['customer_name'], $orderId );
		}

		return $queued;
	}

	// ── Tarefa da fila ──────────────────────────────────────────────────────

	/**
	 * Envia uma mensagem do registro.
	 *
	 * @param array $payload {key, manual?}
	 * @param array $job     linha da fila (attempts, max_attempts)
	 * @throws \RuntimeException para a fila tentar de novo.
	 */
	public static function handle( $payload, $job = array() ): void {
		$payload = is_array( $payload ) ? $payload : array();
		$key     = (string) ( $payload['key'] ?? '' );
		$manual  = ! empty( $payload['manual'] );
		$row     = '' !== $key ? Ledger::find( $key ) : null;
		if ( null === $row || ! in_array( $row['kind'], array( Ledger::KIND_STORE, Ledger::KIND_CUSTOMER ), true ) ) {
			return;
		}

		// Reserva: se já saiu, está saindo ou pode ter saído, para aqui.
		if ( ! Ledger::claim( $key ) ) {
			return;
		}

		$attempt   = max( 1, (int) ( $job['attempts'] ?? 1 ) );
		$max       = max( 1, (int) ( $job['max_attempts'] ?? self::ATTEMPTS ) );
		$attempted = false;

		try {
			$message = self::build( $row, $manual );
			if ( isset( $message['skip'] ) ) {
				Ledger::markSkipped( $key, $message['skip'][0], $message['skip'][1] );
				return;
			}

			$attempted = true;
			$result    = Messenger::send(
				$message['phone'],
				$message['text'],
				$message['buttons'],
				array( 'track_id' => $message['track_id'] )
			);
		} catch ( \Throwable $e ) {
			if ( $attempted ) {
				// O pedido HTTP pode ter saído: não repetir sozinho.
				Ledger::markUnknown( $key, 'EXCEPTION', 'O envio foi interrompido por um erro; confira no WhatsApp antes de reenviar.' );
				self::report( 'send', $e );
				return;
			}
			if ( $attempt >= $max ) {
				Ledger::markFailed( $key, 'EXCEPTION', 'Erro ao preparar a mensagem.' );
			} else {
				Ledger::markRetrying( $key, 'EXCEPTION', 'Erro ao preparar a mensagem; tentando de novo.' );
			}
			throw $e;
		}

		$code = (string) ( $result['error'] ?? $result['skipped'] ?? '' );
		switch ( Messenger::outcome( $result ) ) {
			case 'sent':
				Ledger::markSent( $key, $result['message_id'] ?? null );
				return;

			case 'unknown':
				Ledger::markUnknown( $key, $code, 'Sem confirmação do ' . Client::NAME . ': ' . Messenger::describe( $result ) . ' Confira no WhatsApp antes de reenviar.' );
				return;

			case 'final':
				if ( ! empty( $result['skipped'] ) ) {
					Ledger::markSkipped( $key, $code, Messenger::describe( $result ) );
				} else {
					Ledger::markFailed( $key, $code, Messenger::describe( $result ) );
				}
				return;
		}

		// Passageiro: a fila tenta de novo (30 s, 2 min, 8 min, 32 min).
		if ( $attempt >= $max ) {
			Ledger::markFailed( $key, $code, Messenger::describe( $result ) );
		} else {
			Ledger::markRetrying( $key, $code, Messenger::describe( $result ) );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new \RuntimeException( 'Drope CRM: ' . $code . ' — ' . Messenger::describe( $result ) );
	}

	/** Tarefa esgotou as tentativas: o registro não fica "enviando". */
	public static function onJobFailed( $job, $e = null ): void {
		if ( ! is_array( $job ) || self::JOB !== ( $job['hook'] ?? '' ) ) {
			return;
		}
		$payload = DB::json( $job['payload'] ?? '', array() );
		$key     = (string) ( $payload['key'] ?? '' );
		$row     = '' !== $key ? Ledger::find( $key ) : null;
		if ( $row && in_array( $row['status'], array( 'pending', 'retrying' ), true ) ) {
			Ledger::markFailed( $key, (string) ( $row['error_code'] ?? 'FAILED' ), (string) ( $row['error_message'] ?? 'Não foi possível enviar.' ) );
		}
	}

	// ── Painel ──────────────────────────────────────────────────────────────

	/**
	 * Reenvio pedido pela loja (só o que não saiu com certeza).
	 *
	 * @return string|null erro em português ou null
	 */
	public static function resend( int $id ): ?string {
		if ( ! Connection::canSendMessages() ) {
			return 'Conecte o WhatsApp e ligue os envios antes de reenviar.';
		}
		$row = Ledger::reopen( $id );
		if ( null === $row ) {
			return 'Esta mensagem já foi enviada ou não pode ser reenviada.';
		}
		// Aviso de extensão (Cashback ganho, prêmio...): montado de novo com o pedido de agora.
		if ( in_array( (string) $row['kind'], Automations::historyKinds(), true ) ) {
			if ( ! Automations::requeue( $row ) ) {
				Ledger::markSkipped( (string) $row['dedupe_key'], 'NOT_RESENDABLE', 'Este aviso não pôde voltar para a fila.' );
				return 'Este aviso não pôde voltar para a fila. Tente de novo em instantes.';
			}
			return null;
		}
		if ( ! in_array( $row['kind'], array( Ledger::KIND_STORE, Ledger::KIND_CUSTOMER ), true ) ) {
			Ledger::markSkipped( (string) $row['dedupe_key'], 'NOT_RESENDABLE', 'Mensagem de teste: use "Enviar teste" de novo.' );
			return 'Mensagens de teste não são reenviadas. Use "Enviar teste" de novo.';
		}
		Queue::push(
			self::JOB,
			array(
				'key'    => (string) $row['dedupe_key'],
				'manual' => true,
			),
			array(
				// Chave nova a cada reenvio (a do envio original pode estar presa como falha na fila).
				'unique'   => 'crm:resend:' . (int) $row['id'] . ':' . time(),
				'attempts' => 3,
			)
		);
		return null;
	}

	/**
	 * Mensagem de teste para o número da loja (painel; sai na hora, sem fila).
	 *
	 * @param string $kind store|customer (qual texto usar)
	 * @return array{ok:bool, message:string}
	 */
	public static function sendTest( string $kind ): array {
		if ( ! Connection::hasDevice() ) {
			return array(
				'ok'      => false,
				'message' => 'Conecte o WhatsApp da loja primeiro.',
			);
		}
		$phone = Connection::storePhone();
		if ( '' === $phone ) {
			return array(
				'ok'      => false,
				'message' => 'Cadastre o WhatsApp da loja em Configurações › Dados da loja para receber o teste.',
			);
		}

		$template = 'customer' === $kind ? 'confirmation' : 'order_new';
		$rendered = Templates::render( $template, OrderData::sample() );
		if ( null === $rendered ) {
			return array(
				'ok'      => false,
				'message' => 'Esta mensagem está desligada.',
			);
		}

		$key = 'test:' . gmdate( 'YmdHis' ) . ':' . wp_generate_password( 6, false, false );
		Ledger::open( $key, Ledger::KIND_TEST, null, Phone::mask( $phone ) );
		Ledger::claim( $key );

		$result = Messenger::send(
			$phone,
			"🧪 *Mensagem de teste*\n\n" . $rendered['text'],
			$rendered['buttons'],
			array(
				'track_id' => 'test:' . ( 'customer' === $kind ? 'customer' : 'store' ),
				'throttle' => false,
				'timeout'  => 12,
			)
		);

		$code = (string) ( $result['error'] ?? $result['skipped'] ?? '' );
		switch ( Messenger::outcome( $result ) ) {
			case 'sent':
				Ledger::markSent( $key, $result['message_id'] ?? null );
				return array(
					'ok'      => true,
					'message' => 'Teste enviado para ' . Phone::format( $phone ) . '. Confira no WhatsApp.',
				);
			case 'unknown':
				Ledger::markUnknown( $key, $code, Messenger::describe( $result ) );
				return array(
					'ok'      => false,
					'message' => 'O ' . Client::NAME . ' não confirmou o envio. Confira no WhatsApp: a mensagem pode ter chegado.',
				);
			default:
				Ledger::markFailed( $key, $code, Messenger::describe( $result ) );
				return array(
					'ok'      => false,
					'message' => Messenger::describe( $result ),
				);
		}
	}

	/**
	 * Histórico "Últimos envios" do painel.
	 *
	 * @return list<array>
	 */
	public static function history( int $limit = 15 ): array {
		$notices = Automations::historyKinds();
		$rows    = Ledger::recent( $limit, $notices );
		$ids    = array_values( array_unique( array_filter( array_map( static fn ( array $r ): int => (int) $r['order_id'], $rows ) ) ) );
		$orders = array();
		if ( ! empty( $ids ) ) {
			foreach ( DB::query( 'orders' )->select( 'id', 'order_number' )->whereIn( 'id', $ids )->get() as $o ) {
				$orders[ (int) $o['id'] ] = (int) $o['order_number'];
			}
		}

		return array_map(
			static function ( array $r ) use ( $orders, $notices ): array {
				$orderId = (int) $r['order_id'];
				$notice  = in_array( (string) $r['kind'], $notices, true );
				return array(
					'id'           => (int) $r['id'],
					'kind'         => $notice ? 'automation' : (string) $r['kind'],
					// Aviso de extensão: o nome dele ("Cashback ganho"...).
					'label'        => $notice ? Automations::label( (string) $r['kind'] ) : null,
					'order_id'     => $orderId > 0 ? $orderId : null,
					'order_number' => $orders[ $orderId ] ?? null,
					'recipient'    => (string) $r['recipient'],
					'status'       => (string) $r['status'],
					'attempts'     => (int) $r['attempts'],
					'error'        => null !== $r['error_message'] && '' !== $r['error_message'] ? (string) $r['error_message'] : null,
					'can_resend'   => in_array( (string) $r['status'], array( 'failed', 'unknown', 'skipped' ), true )
						&& ( $notice || in_array( (string) $r['kind'], array( Ledger::KIND_STORE, Ledger::KIND_CUSTOMER ), true ) )
						&& $orderId > 0,
					'created_at'   => \DropeDelivery\Support\Date::iso( (string) $r['created_at'] ),
					'sent_at'      => \DropeDelivery\Support\Date::iso( $r['sent_at'] ?? null ),
				);
			},
			$rows
		);
	}

	// ── Internos ────────────────────────────────────────────────────────────

	/**
	 * Monta a mensagem com o pedido lido agora (pode ter sido cancelado,
	 * apagado ou ter mudado depois de entrar na fila).
	 *
	 * @return array{phone:string, text:string, buttons:array, track_id:string}|array{skip:array{0:string, 1:string}}
	 */
	private static function build( array $row, bool $manual ): array {
		$kind    = (string) $row['kind'];
		$orderId = (int) $row['order_id'];

		if ( ! Connection::canSendMessages() ) {
			if ( ! Connection::hasDevice() ) {
				$why = 'O WhatsApp da loja não está conectado.';
			} elseif ( Connection::isInvalid() ) {
				$why = 'O ' . Client::NAME . ' recusou o token da conta. Cole um token novo na tela WhatsApp e CRM.';
			} else {
				$why = 'Envio de mensagens desligado.';
			}
			return array( 'skip' => array( 'DISABLED', $why ) );
		}
		if ( ! $manual ) {
			$setting = Ledger::KIND_STORE === $kind ? 'crm_notify_store' : 'crm_notify_customer';
			if ( ! Settings::bool( $setting ) ) {
				return array( 'skip' => array( 'DISABLED', 'Este aviso foi desligado antes do envio.' ) );
			}
		}

		$order = OrderData::load( $orderId );
		if ( null === $order || $order['gone'] ) {
			return array( 'skip' => array( 'ORDER_GONE', 'O pedido foi apagado ou juntado a outro.' ) );
		}
		if ( $order['cancelled'] ) {
			return array( 'skip' => array( 'ORDER_CANCELLED', 'Pedido cancelado antes do envio.' ) );
		}

		if ( ! $manual ) {
			$maxAge = (int) apply_filters( 'drope_delivery_crm_message_max_age', self::MAX_AGE_SECONDS, $kind, $order );
			$since  = max(
				null !== $order['created_at'] ? (int) strtotime( $order['created_at'] . ' UTC' ) : 0,
				null !== $order['paid_at'] ? (int) strtotime( $order['paid_at'] . ' UTC' ) : 0
			);
			if ( $maxAge > 0 && $since > 0 && $since < time() - $maxAge ) {
				return array( 'skip' => array( 'TOO_OLD', 'O aviso ficou tempo demais na fila e não foi enviado (o pedido já tinha andado).' ) );
			}
		}

		if ( Ledger::KIND_STORE === $kind ) {
			$phone    = Connection::storePhone();
			$template = 'order_new';
			$track    = 'order:' . $orderId . ':owner';
			if ( '' === $phone ) {
				return array( 'skip' => array( 'NO_STORE_PHONE', 'Cadastre o WhatsApp da loja em Configurações › Dados da loja.' ) );
			}
		} else {
			$phone    = (string) $order['customer_phone'];
			$template = 'confirmation';
			$track    = 'order:' . $orderId . ':customer';
			if ( null === Messenger::toE164( $phone ) ) {
				return array( 'skip' => array( 'invalid_phone', 'O pedido não tem um WhatsApp válido do cliente.' ) );
			}
		}

		if ( ! self::allowed( $kind, $order ) ) {
			return array( 'skip' => array( 'DISABLED', 'Outro módulo cuida deste aviso.' ) );
		}

		$rendered = Templates::render( $template, $order );
		if ( null === $rendered ) {
			return array( 'skip' => array( 'DISABLED', 'Esta mensagem está desligada.' ) );
		}

		return array(
			'phone'    => $phone,
			'text'     => $rendered['text'],
			'buttons'  => $rendered['buttons'],
			'track_id' => $track,
		);
	}

	/**
	 * Abre o registro e põe na fila (uma vez por pedido e tipo).
	 */
	private static function push( string $key, string $kind, int $orderId, string $phone ): bool {
		if ( null !== Ledger::find( $key ) ) {
			return false;
		}
		$row = Ledger::open( $key, $kind, $orderId, Phone::mask( $phone ) );
		if ( 'pending' !== ( $row['status'] ?? '' ) ) {
			return false;
		}
		Queue::push(
			self::JOB,
			array( 'key' => $key ),
			array(
				'unique'   => 'crm:' . $key,
				'attempts' => self::ATTEMPTS,
			)
		);
		return true;
	}

	/**
	 * Outro módulo (ex.: WhatsApp automático do PRO) pode assumir um aviso.
	 */
	private static function allowed( string $kind, array $order ): bool {
		/**
		 * Mandar este aviso pelo plano grátis?
		 *
		 * @param bool   $send
		 * @param string $kind  store_alert | customer_confirmation
		 * @param array  $order pedido normalizado (OrderData)
		 */
		return (bool) apply_filters( 'drope_delivery_crm_send_order_message', true, $kind, $order );
	}

	/** Pedido cancelado: o que ainda está na fila não sai mais. */
	private static function skipQueued( int $orderId, string $code, string $message ): void {
		if ( $orderId <= 0 ) {
			return;
		}
		DB::query( Ledger::TABLE )
			->where( 'order_id', $orderId )
			->whereIn( 'kind', array( Ledger::KIND_STORE, Ledger::KIND_CUSTOMER ) )
			->whereIn( 'status', array( 'pending', 'retrying' ) )
			->update(
				array(
					'status'        => 'skipped',
					'error_code'    => $code,
					'error_message' => $message,
					'updated_at'    => DB::now(),
				)
			);
	}

	private static function report( string $where, \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- só com WP_DEBUG; sem dados do cliente.
			error_log( sprintf( '[DROPE Delivery] CRM %s: %s', $where, $e->getMessage() ) );
		}
	}
}
