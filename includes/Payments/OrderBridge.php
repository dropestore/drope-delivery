<?php
/**
 * Ponte entre Pagamentos e o motor de pedidos.
 *
 * Lê pedidos e chama o motor SÓ pelo contrato (docs/contratos.md §1):
 * Orders\Orders::find/findByToken, Orders\OrderService::markPaid/paymentFailed/paymentReversed.
 * Grava no pedido apenas o que é desta área (payment_gateway,
 * payment_reference, payment_expires_at) e eventos de pagamento no histórico
 * (order_events, ações "payment_*").
 *
 * Também guarda a trava por pedido (GET_LOCK do MySQL) que impede duas
 * cobranças ao mesmo tempo para o mesmo pedido.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

use DropeDelivery\Database\DB;
use DropeDelivery\Support\Crypto;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class OrderBridge {

	/** Prefixo da referência externa enviada ao gateway: drope-{id}-{assinatura}. */
	private const REF_PREFIX = 'drope-';

	// ── Leitura ─────────────────────────────────────────────────────────────

	/** Linha atual do banco a partir de um pedido (formatado ou cru): id, token ou order_token. */
	public static function row( array $order ): ?array {
		$id = (int) ( $order['id'] ?? 0 );
		if ( $id > 0 ) {
			return self::find( $id );
		}
		$token = (string) ( $order['token'] ?? $order['order_token'] ?? '' );
		return '' !== $token ? self::findByToken( $token ) : null;
	}

	public static function find( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		if ( class_exists( \DropeDelivery\Orders\Orders::class ) ) {
			return \DropeDelivery\Orders\Orders::find( $id );
		}
		return DB::query( 'orders' )->find( $id );
	}

	public static function findByToken( string $token ): ?array {
		$token = strtolower( trim( $token ) );
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $token ) ) {
			return null;
		}
		if ( class_exists( \DropeDelivery\Orders\Orders::class ) ) {
			return \DropeDelivery\Orders\Orders::findByToken( $token );
		}
		return DB::query( 'orders' )->where( 'token', $token )->whereNull( 'deleted_at' )->first();
	}

	/** Pedido cuja cobrança atual é esta (índice payment_ref). */
	public static function findByPaymentReference( string $gateway, string $reference ): ?array {
		if ( '' === $reference ) {
			return null;
		}
		$rows = DB::query( 'orders' )->where( 'payment_reference', $reference )->limit( 5 )->get();
		foreach ( $rows as $row ) {
			// Pedido importado do 2.2.1 pode não ter o gateway gravado.
			if ( '' === (string) ( $row['payment_gateway'] ?? '' ) || $gateway === (string) $row['payment_gateway'] ) {
				return $row;
			}
		}
		return null;
	}

	public static function isPaid( array $row ): bool {
		return 'paid' === (string) ( $row['payment_status'] ?? '' );
	}

	/** Cancelado, apagado ou juntado a outro pedido: não recebe mais pagamento. */
	public static function isClosedForPayment( array $row ): bool {
		if ( ! empty( $row['deleted_at'] ) || ! empty( $row['merged_into_id'] ) || ! empty( $row['cancelled_at'] ) ) {
			return true;
		}
		if ( class_exists( \DropeDelivery\Orders\Orders::class ) && method_exists( \DropeDelivery\Orders\Orders::class, 'isCancelled' ) ) {
			return \DropeDelivery\Orders\Orders::isCancelled( $row );
		}
		$status = DB::query( 'order_statuses' )->find( (int) ( $row['status_id'] ?? 0 ) );
		return null !== $status && ! empty( $status['is_cancellation'] );
	}

	/** E-mail do cliente do pedido (cadastro de clientes), se houver. */
	public static function customerEmail( array $row ): string {
		$id = (int) ( $row['customer_id'] ?? 0 );
		if ( $id <= 0 ) {
			return '';
		}
		$email = (string) DB::query( 'customers' )->where( 'id', $id )->value( 'email' );
		return is_email( $email ) ? $email : '';
	}

	/** Itens do pedido (para o antifraude do gateway). */
	public static function items( int $orderId, int $limit = 30 ): array {
		return DB::query( 'order_items' )->where( 'order_id', $orderId )->orderBy( 'id' )->limit( $limit )->get();
	}

	// ── Referência externa (vai para o gateway) ────────────────────────────

	/**
	 * "drope-{id}-{assinatura}": identifica o pedido no gateway sem expor o
	 * token do acompanhamento, e não confunde com pagamentos de outros
	 * sistemas da mesma conta (uma loja WooCommerce, por exemplo).
	 */
	public static function externalReference( array $row ): string {
		$id = (int) $row['id'];
		return self::REF_PREFIX . $id . '-' . self::referenceSignature( $id, (string) $row['token'] );
	}

	/** Pedido de uma referência externa nossa (assinatura conferida). */
	public static function fromExternalReference( string $reference ): ?array {
		if ( ! preg_match( '/^' . preg_quote( self::REF_PREFIX, '/' ) . '(\d{1,20})-([a-f0-9]{12})$/', $reference, $m ) ) {
			return null;
		}
		$row = self::find( (int) $m[1] );
		if ( null === $row || ! hash_equals( self::referenceSignature( (int) $row['id'], (string) $row['token'] ), $m[2] ) ) {
			return null;
		}
		return $row;
	}

	/** É uma referência no nosso formato (mesmo que de outro pedido)? */
	public static function isOurReference( string $reference ): bool {
		return (bool) preg_match( '/^' . preg_quote( self::REF_PREFIX, '/' ) . '\d{1,20}-[a-f0-9]{12}$/', $reference );
	}

	private static function referenceSignature( int $id, string $token ): string {
		return substr( Crypto::sign( 'order:' . $id . ':' . strtolower( $token ), 'payments' ), 0, 12 );
	}

	// ── Escrita (só o que é desta área) ─────────────────────────────────────

	/**
	 * Cobrança atual do pedido (contrato: Pagamentos grava payment_gateway,
	 * payment_reference e payment_expires_at).
	 *
	 * @param string|null|false $expiresAtUtc 'Y-m-d H:i:s' UTC; false = não mexe.
	 */
	public static function setCurrentCharge( int $orderId, string $gateway, string $reference, $expiresAtUtc = false ): void {
		$data = array(
			'payment_gateway'   => substr( $gateway, 0, 30 ),
			'payment_reference' => substr( $reference, 0, 120 ),
			'updated_at'        => DB::now(),
		);
		if ( false !== $expiresAtUtc ) {
			// Pedido que já entrou na loja (pagamento desfeito, novo Pix) não ganha prazo:
			// voltaria a "esperando pagamento online", sumiria do gestor e venceria.
			$row = self::find( $orderId );
			if ( null === $row || empty( $row['entered_flow_at'] ) ) {
				$data['payment_expires_at'] = $expiresAtUtc;
			}
		}
		DB::query( 'orders' )->where( 'id', $orderId )->update( $data );
	}

	/**
	 * Evento de pagamento no histórico do pedido (aparece no painel).
	 *
	 * @param string $action payment_* (até 40 letras)
	 */
	public static function event( int $orderId, string $action, string $description, array $meta = array(), ?int $userId = null ): void {
		if ( $orderId <= 0 ) {
			return;
		}
		try {
			DB::query( 'order_events' )->insert(
				array(
					'order_id'    => $orderId,
					'action'      => substr( sanitize_key( $action ), 0, 40 ),
					'description' => mb_substr( $description, 0, 500 ),
					'meta'        => empty( $meta ) ? null : wp_json_encode( $meta ),
					'user_id'     => $userId && $userId > 0 ? $userId : null,
					'created_at'  => DB::now(),
				)
			);
		} catch ( \Throwable $e ) {
			self::log( 'Não foi possível gravar o evento "' . $action . '" do pedido ' . $orderId . ': ' . $e->getMessage() );
		}

		/**
		 * Evento de pagamento registrado no pedido.
		 *
		 * @param int    $orderId
		 * @param string $action
		 * @param array  $meta
		 */
		do_action( 'drope_delivery_payment_event', $orderId, $action, $meta );
	}

	// ── Motor de pedidos (contrato) ─────────────────────────────────────────

	/**
	 * Marca o pedido como pago (o motor confere o valor e é idempotente).
	 *
	 * @param array $payment {gateway, reference, amount, paid_at?}
	 * @throws PaymentException o motor ainda não existe (a tarefa tenta de novo depois)
	 */
	public static function markPaid( int $orderId, array $payment ): bool {
		if ( ! class_exists( \DropeDelivery\Orders\OrderService::class ) || ! method_exists( \DropeDelivery\Orders\OrderService::class, 'markPaid' ) ) {
			throw new PaymentException( 'O motor de pedidos não está disponível para confirmar o pagamento.', 'orders_unavailable', 503 );
		}
		return (bool) \DropeDelivery\Orders\OrderService::markPaid( $orderId, $payment );
	}

	/**
	 * Avisa o motor que a cobrança atual falhou (recusada/cancelada no gateway).
	 *
	 * @param array $info {gateway, reference, reason}
	 */
	public static function paymentFailed( int $orderId, array $info ): void {
		if ( class_exists( \DropeDelivery\Orders\OrderService::class ) && method_exists( \DropeDelivery\Orders\OrderService::class, 'paymentFailed' ) ) {
			\DropeDelivery\Orders\OrderService::paymentFailed( $orderId, $info );
			return;
		}
		self::event( $orderId, 'payment_failed', 'Pagamento não aprovado: ' . ( $info['reason'] ?? '' ), $info );
	}

	/**
	 * Pagamento desfeito no gateway, fora do DROPE Delivery (estorno total ou
	 * parcial, contestação, disputa ou o fim dela): o motor deixa o pedido como no
	 * estorno pela loja. Sem o motor, só o aviso no histórico.
	 *
	 * @param array $info {kind, gateway, reference, amount, paying, description, meta}
	 */
	public static function paymentReversed( int $orderId, array $info ): void {
		if ( class_exists( \DropeDelivery\Orders\OrderService::class ) && method_exists( \DropeDelivery\Orders\OrderService::class, 'paymentReversed' ) ) {
			\DropeDelivery\Orders\OrderService::paymentReversed( $orderId, $info );
			return;
		}
		self::event( $orderId, 'payment_' . (string) ( $info['kind'] ?? 'reversed' ), (string) ( $info['description'] ?? '' ), (array) ( $info['meta'] ?? array() ) );
	}

	// ── Trava por pedido ────────────────────────────────────────────────────

	/** Trava (MySQL GET_LOCK) para não cobrar o mesmo pedido duas vezes ao mesmo tempo. */
	public static function lock( int $orderId, int $waitSeconds = 0 ): bool {
		$wpdb = DB::wpdb();
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lockName( $orderId ), max( 0, $waitSeconds ) ) );
		// Banco sem GET_LOCK (null): segue sem trava; as chaves de idempotência ainda protegem.
		return null === $got || '1' === (string) $got;
	}

	public static function unlock( int $orderId ): void {
		$wpdb = DB::wpdb();
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lockName( $orderId ) ) );
	}

	private static function lockName( int $orderId ): string {
		return 'dd_pay_' . substr( md5( DB::wpdb()->prefix . '|' . DB_NAME ), 0, 10 ) . '_' . $orderId;
	}

	// ── Utilidades ──────────────────────────────────────────────────────────

	/** Data ISO (com fuso) → 'Y-m-d H:i:s' UTC para o banco. */
	public static function utc( ?string $iso ): ?string {
		if ( null === $iso || '' === $iso ) {
			return null;
		}
		try {
			return ( new \DateTimeImmutable( $iso ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/** Data UTC do banco → ISO 8601 no fuso da loja. */
	public static function iso( ?string $utc ): ?string {
		return Date::iso( $utc );
	}

	public static function log( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DROPE Delivery] Pagamentos: ' . $message );
		}
	}
}
