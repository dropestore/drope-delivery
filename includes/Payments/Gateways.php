<?php
/**
 * Pagamentos online: registro de gateways e as operações do contrato
 * (docs/contratos.md §5) que o motor de pedidos e a loja online chamam.
 *
 *   Gateways::capabilities()            o que a loja oferece (sem segredos)
 *   Gateways::startPix( $order )        cobrança Pix online (o motor chama depois do commit)
 *   Gateways::renewPix( $row )          "Gerar novo código" (rota /store/orders/{token}/pix)
 *   Gateways::cardData( $input )        confere os dados do cartão (formato do gateway)
 *   Gateways::chargeCard( $order, $d )  cartão com o token do navegador
 *   Gateways::refund( $order )          estorno (o motor chama ao cancelar pedido pago)
 *   Gateways::pixFor( $order )          Pix para mostrar de novo (online ou da chave da loja)
 *
 * Gateways: o grátis não traz nenhum (sem eles a loja oferece o Pix com a
 * chave da loja e o pagamento na entrega). O PRO registra os seus pelo
 * filtro drope_delivery_payment_gateways e diz qual cobra o Pix e qual
 * cobra o cartão pelo filtro drope_delivery_payment_gateway_for. Sem
 * escolha, vale a ordem do array: o primeiro configurado que faz Pix cobra
 * o Pix, o primeiro configurado que faz cartão cobra o cartão.
 *
 * Cobranças abertas de um gateway que saiu (PRO desativado ou licença
 * vencida) ficam no registro: o Pix já gerado continua na tela do cliente
 * até o prazo, ninguém consulta o gateway e o pedido vence no prazo normal.
 * Com o gateway de volta, a consulta periódica (Reconciler::poll) confere
 * as abertas dos últimos 30 dias: pagamento que chegou no meio do caminho
 * reabre o pedido (regra do motor).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

use DropeDelivery\Core\Settings;
use DropeDelivery\Support\Money;

defined( 'ABSPATH' ) || exit;

final class Gateways {

	/** Quantos Pix um pedido pode gerar (o primeiro + novos depois de vencer). */
	public const MAX_PIX_PER_ORDER = 5;

	/** Pedido mais velho que isto não gera Pix novo (faça outro pedido). */
	private const PIX_MAX_ORDER_AGE = DAY_IN_SECONDS;

	/** @var array<int, array<string, Gateway>> por site */
	private static array $gateways = array();

	/** Último erro do startPix (o motor o engole; a rota de "novo Pix" mostra ao cliente). */
	private static ?PaymentException $lastError = null;

	// ── Registro ────────────────────────────────────────────────────────────

	/** @return array<string, Gateway> */
	public static function all(): array {
		$blog = get_current_blog_id();
		if ( ! isset( self::$gateways[ $blog ] ) ) {
			/**
			 * Gateways de pagamento online, na ordem de preferência (o grátis
			 * não traz nenhum). O PRO acrescenta os seus:
			 * $gateways['stripe'] = new StripeGateway().
			 *
			 * @param array<string, Gateway> $gateways
			 */
			$list = (array) apply_filters( 'drope_delivery_payment_gateways', array() );

			$valid = array();
			foreach ( $list as $gateway ) {
				if ( $gateway instanceof Gateway && '' !== $gateway->id() ) {
					$valid[ $gateway->id() ] = $gateway;
				}
			}
			self::$gateways[ $blog ] = $valid;
		}
		return self::$gateways[ $blog ];
	}

	/**
	 * Nome do gateway com a contração certa: named( 'stripe', 'Stripe', 'no' ) → "na Stripe";
	 * named( 'mercadopago', 'Mercado Pago', 'pelo' ) → "pelo Mercado Pago". Passe a forma
	 * masculina (no, do, pelo, o, ao). Femininos por padrão: Stripe e Efí; gateways de
	 * extensões entram pelo filtro drope_delivery_gateway_feminine (lista de ids).
	 */
	public static function named( string $id, string $label, string $masculine ): string {
		$feminine = in_array( $id, (array) apply_filters( 'drope_delivery_gateway_feminine', array( 'stripe', 'efi' ) ), true );
		$forms    = array(
			'no'   => 'na',
			'do'   => 'da',
			'pelo' => 'pela',
			'o'    => 'a',
			'ao'   => 'à',
		);
		return ( $feminine ? ( $forms[ $masculine ] ?? $masculine ) : $masculine ) . ' ' . $label;
	}

	public static function get( string $id ): ?Gateway {
		return self::all()[ $id ] ?? null;
	}

	/** Gateway que cobra o Pix online (null = só Pix manual). */
	public static function pixGateway(): ?Gateway {
		return self::pick( 'pix' );
	}

	/** Gateway que cobra cartão online. */
	public static function cardGateway(): ?Gateway {
		return self::pick( 'card' );
	}

	/**
	 * O escolhido para a forma (pix | card), se estiver configurado e fizer a
	 * forma; senão o primeiro configurado que faz.
	 */
	private static function pick( string $method ): ?Gateway {
		$fits = static fn ( Gateway $g ): bool => $g->isConfigured() && ( 'pix' === $method ? $g->supportsPix() : $g->supportsCard() );

		/**
		 * Qual gateway cobra cada forma de pagamento online (o PRO responde
		 * com a escolha do lojista). Vazio, ou um que não está pronto, = o
		 * primeiro configurado que faz a forma, na ordem do registro.
		 *
		 * @param string $id     id do gateway ('' = sem preferência)
		 * @param string $method 'pix' ou 'card'
		 */
		$preferred = (string) apply_filters( 'drope_delivery_payment_gateway_for', '', $method );
		$chosen    = '' !== $preferred ? self::get( $preferred ) : null;
		if ( null !== $chosen && $fits( $chosen ) ) {
			return $chosen;
		}
		foreach ( self::all() as $gateway ) {
			if ( $fits( $gateway ) ) {
				return $gateway;
			}
		}
		return null;
	}

	/**
	 * Gateway dos pedidos online sem gateway gravado (feitos no 2.2.1, que
	 * só tinha um). '' = nenhum registrado responde por eles.
	 */
	public static function legacyId(): string {
		/**
		 * Id do gateway dos pedidos online antigos, sem gateway gravado.
		 *
		 * @param string $id
		 */
		$id = (string) apply_filters( 'drope_delivery_payment_legacy_gateway', '' );
		return null !== self::get( $id ) ? $id : '';
	}

	/** Esquece os gateways carregados (testes, troca de site). */
	public static function flush(): void {
		self::$gateways = array();
	}

	/** Último erro de startPix nesta requisição (para mostrar ao cliente). */
	public static function lastError(): ?PaymentException {
		return self::$lastError;
	}

	// ── O que a loja oferece ────────────────────────────────────────────────

	/**
	 * Pagamento online disponível agora (para a loja online e o motor).
	 * Público: nunca leva segredos.
	 *
	 * @return array{pix_online:bool, card_online:bool, pix_manual:bool, pix_on_delivery:bool, pix_key:bool,
	 *               gateway:?string, pix_gateway:?string, card_gateway:?string, public_key:?string,
	 *               max_installments:int, pix_expiration_minutes:int, sdk_url:?string, test_mode:bool, gateways:array}
	 */
	public static function capabilities(): array {
		$methods = (array) Settings::get( 'payment_methods', array() );
		$pix     = self::pixGateway();
		$card    = self::cardGateway();
		$static  = null !== StaticPix::store();
		$config  = $card ? $card->publicConfig() : ( $pix ? $pix->publicConfig() : array() );

		$gateways = array();
		foreach ( self::all() as $id => $gateway ) {
			$configured      = $gateway->isConfigured();
			$gateways[ $id ] = array(
				'label'      => $gateway->label(),
				'configured' => $configured,
				'pix'        => $configured && $gateway->supportsPix(),
				'card'       => $configured && $gateway->supportsCard(),
			);
		}

		$pixOnline  = ! empty( $methods['pix'] ) && null !== $pix;
		$cardOnline = ( ! empty( $methods['credit_card'] ) || ! empty( $methods['debit_card'] ) ) && null !== $card;

		$caps = array(
			'pix_online'             => $pixOnline,
			'card_online'            => $cardOnline,
			// Teste de cartões: cartão online pausado por um tempo (CardBreaker). O balcão continua registrando cartão.
			'card_paused'            => $cardOnline && null !== CardBreaker::paused(),
			'pix_manual'             => ! empty( $methods['pix'] ) && null === $pix && $static,
			'pix_on_delivery'        => ! empty( $methods['pix_on_delivery'] ),
			'pix_key'                => $static,
			// Quem cobra: o do Pix, senão o do cartão (o motor grava pix_gateway ou card_gateway, conforme a forma).
			'gateway'                => $pix ? $pix->id() : ( $card ? $card->id() : null ),
			'pix_gateway'            => $pix ? $pix->id() : null,
			'card_gateway'           => $card ? $card->id() : null,
			'public_key'             => $card ? ( $config['public_key'] ?? null ) : null,
			'max_installments'       => max( 1, min( 24, (int) ( $config['max_installments'] ?? 1 ) ) ),
			'pix_expiration_minutes' => $pix && method_exists( $pix, 'pixMinutes' ) ? (int) $pix->pixMinutes() : 30,
			'sdk_url'                => $card ? ( $config['sdk_url'] ?? null ) : null,
			'test_mode'              => (bool) ( $config['test_mode'] ?? false ),
			'gateways'               => $gateways,
		);

		/**
		 * Pagamento online disponível (vai para a loja online: sem segredos!).
		 *
		 * @param array $caps
		 */
		return (array) apply_filters( 'drope_delivery_payment_capabilities', $caps );
	}

	// ── Pix online ──────────────────────────────────────────────────────────

	/**
	 * Cobrança Pix online do pedido. Chamado pelo motor DEPOIS do commit
	 * (Orders\Placement::startPix, que guarda o resultado em orders.meta.pix).
	 * Idempotente: se o pedido já tem um Pix válido, devolve o mesmo.
	 *
	 * @return array{type:string, gateway:string, reference:string, qr_code:string, qr_code_base64:?string, ticket_url:?string, expires_at:?string, amount:int}
	 * @throws PaymentException
	 */
	public static function startPix( array $order ): array {
		self::$lastError = null;
		try {
			$row = OrderBridge::row( $order );
			if ( null === $row ) {
				throw new PaymentException( 'Pedido não encontrado.', 'order_not_found', 404 );
			}
			$result = self::ensurePix( $row );
			if ( $result['paid'] || null === $result['pix'] ) {
				throw new PaymentException( 'Este pedido já está pago.', 'already_paid', 409 );
			}
			return $result['pix'];
		} catch ( PaymentException $e ) {
			self::$lastError = $e;
			throw $e;
		}
	}

	/**
	 * "Gerar novo código" (rota /store/orders/{token}/pix): devolve o Pix ainda
	 * válido, confere no gateway os que estão vencendo (podem ter sido pagos
	 * agora) e só então gera outro, pelo motor (Placement::startPix guarda o
	 * novo código no pedido).
	 *
	 * @param array $row linha do banco
	 * @return array{paid:bool, pix:?array}
	 * @throws PaymentException
	 */
	public static function renewPix( array $row ): array {
		if ( OrderBridge::isPaid( $row ) ) {
			return array( 'paid' => true, 'pix' => null );
		}
		self::assertPayable( $row, array( 'pix' ), 'Este pedido não é pago com Pix online.' );
		if ( empty( $row['payment_expires_at'] ) && empty( $row['payment_gateway'] ) ) {
			throw new PaymentException( 'Este pedido é pago com o Pix da loja: o código não vence.', 'pix_manual', 422 );
		}

		$valid = Charges::validPix( $row, 60 );
		if ( null !== $valid ) {
			return array( 'paid' => false, 'pix' => self::pixData( $valid ) );
		}
		if ( self::paidMeanwhile( $row, 'renew', 0 ) ) {
			return array( 'paid' => true, 'pix' => null );
		}
		if ( null === self::pixGateway() ) {
			throw new PaymentException( 'O Pix online não está disponível nesta loja agora. Fale com a loja.', 'pix_unavailable', 422 );
		}
		self::assertCanCreatePix( $row );

		if ( class_exists( \DropeDelivery\Orders\Placement::class ) && method_exists( \DropeDelivery\Orders\Placement::class, 'startPix' ) ) {
			$pix = \DropeDelivery\Orders\Placement::startPix( $row );
			if ( ! is_array( $pix ) || empty( $pix['qr_code'] ) ) {
				$error = self::$lastError;
				if ( null !== $error && 'already_paid' === $error->errorCode() ) {
					return array( 'paid' => true, 'pix' => null );
				}
				throw $error ?? new PaymentException( 'Não foi possível gerar o Pix agora. Tente de novo em instantes.', 'gateway_unavailable', 502 );
			}
			return array( 'paid' => false, 'pix' => $pix );
		}

		return self::ensurePix( $row );
	}

	/**
	 * Garante um Pix válido para o pedido: devolve o atual, confere o que está
	 * vencendo (pode ter sido pago no último segundo) ou gera um novo.
	 *
	 * @param array $row linha do banco
	 * @return array{paid:bool, pix:?array}
	 * @throws PaymentException
	 */
	public static function ensurePix( array $row ): array {
		if ( OrderBridge::isPaid( $row ) ) {
			return array( 'paid' => true, 'pix' => null );
		}
		self::assertPayable( $row, array( 'pix' ), 'Este pedido não é pago com Pix online.' );

		$gateway = self::pixGateway();
		if ( null === $gateway ) {
			throw new PaymentException( 'O Pix online não está disponível nesta loja agora. Escolha outra forma de pagamento.', 'pix_unavailable', 422 );
		}

		$orderId = (int) $row['id'];
		if ( ! OrderBridge::lock( $orderId, 10 ) ) {
			throw new PaymentException( 'Estamos gerando o Pix deste pedido. Tente de novo em instantes.', 'busy', 409 );
		}

		try {
			$row = OrderBridge::find( $orderId ) ?? $row;
			if ( OrderBridge::isPaid( $row ) ) {
				return array( 'paid' => true, 'pix' => null );
			}
			self::assertPayable( $row, array( 'pix' ), 'Este pedido não é pago com Pix online.' );

			// 1. Pix atual ainda vale: o mesmo código.
			$valid = Charges::validPix( $row, 60 );
			if ( null !== $valid && $valid['gateway'] === $gateway->id() ) {
				return array( 'paid' => false, 'pix' => self::pixData( $valid ) );
			}

			// 2. Pix vencendo ainda aberto: pode ter sido pago agora.
			if ( self::paidMeanwhile( $row, 'renew', 20 ) ) {
				return array( 'paid' => true, 'pix' => null );
			}

			// 3. Novo Pix.
			self::assertCanCreatePix( $row );
			$created = Charges::countFor( $orderId, 'pix' );
			$minutes = method_exists( $gateway, 'pixMinutes' ) ? (int) $gateway->pixMinutes() : 30;
			$expires = time() + $minutes * MINUTE_IN_SECONDS + 30;
			$payment = $gateway->createPix(
				$row,
				array(
					'attempt'    => $created + 1,
					'expires_at' => $expires,
				)
			);

			$charge    = Charges::record( $orderId, $payment );
			$expiresDb = OrderBridge::utc( $payment['expires_at'] ?? null ) ?? gmdate( 'Y-m-d H:i:s', $expires );
			OrderBridge::setCurrentCharge( $orderId, $gateway->id(), (string) $payment['reference'], $expiresDb );

			OrderBridge::event(
				$orderId,
				'payment_pix_created',
				sprintf(
					'%s gerado no %s: %s, vence às %s.',
					$created > 0 ? 'Novo Pix' : 'Pix',
					$gateway->label(),
					Money::format( (int) $payment['amount'] ),
					wp_date( 'H:i', (int) strtotime( $expiresDb . ' UTC' ) )
				),
				array(
					'gateway'    => $gateway->id(),
					'reference'  => (string) $payment['reference'],
					'amount'     => (int) $payment['amount'],
					'expires_at' => OrderBridge::iso( $expiresDb ),
				)
			);

			return array(
				'paid' => false,
				'pix'  => self::pixData( $charge, $payment ),
			);
		} finally {
			OrderBridge::unlock( $orderId );
		}
	}

	/**
	 * Confere no gateway os Pix ainda abertos do pedido (vencendo ou vencidos):
	 * true se um deles foi pago.
	 *
	 * @param int $skipCheckedWithin não consulta de novo o que foi conferido há menos de N segundos
	 * @throws PaymentException
	 */
	private static function paidMeanwhile( array $row, string $source, int $skipCheckedWithin ): bool {
		foreach ( array_slice( Charges::openForOrder( (int) $row['id'] ), 0, 3 ) as $open ) {
			if ( 'pix' !== $open['method'] ) {
				continue;
			}
			if ( $skipCheckedWithin > 0 && time() - (int) strtotime( $open['checked_at'] . ' UTC' ) < $skipCheckedWithin ) {
				continue;
			}
			$result = Reconciler::check( (string) $open['gateway'], (string) $open['reference'], $source, 8 );
			if ( in_array( $result['result'], array( 'paid', 'paid_after_cancel', 'already_paid' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Limites para gerar mais um Pix no mesmo pedido.
	 *
	 * @throws PaymentException
	 */
	private static function assertCanCreatePix( array $row ): void {
		$created = Charges::countFor( (int) $row['id'], 'pix' );
		if ( $created >= self::MAX_PIX_PER_ORDER ) {
			throw new PaymentException( 'Este pedido já gerou códigos Pix demais. Faça um novo pedido.', 'pix_limit', 422 );
		}
		$createdAt = strtotime( (string) $row['created_at'] . ' UTC' );
		if ( $created > 0 && $createdAt && $createdAt < time() - self::PIX_MAX_ORDER_AGE ) {
			throw new PaymentException( 'Este pedido é antigo demais para gerar um novo Pix. Faça um novo pedido.', 'order_expired', 409 );
		}
	}

	/**
	 * Pix para mostrar ao cliente (acompanhamento, "aguardando pagamento"):
	 * o Pix online válido ou o Pix da chave da loja. Null = nada a mostrar
	 * (pago, cancelado, Pix online vencido ou forma de pagamento sem Pix).
	 */
	public static function pixFor( array $order ): ?array {
		$row = ( isset( $order['id'], $order['token'] ) && array_key_exists( 'payment_reference', $order ) ) ? $order : OrderBridge::row( $order );
		if ( null === $row || OrderBridge::isPaid( $row ) || OrderBridge::isClosedForPayment( $row ) ) {
			return null;
		}
		if ( 'pix' === (string) $row['payment_method'] && ( ! empty( $row['payment_expires_at'] ) || ! empty( $row['payment_gateway'] ) ) ) {
			return self::publicPix( $row );
		}
		return StaticPix::forOrder( $row );
	}

	/**
	 * Pix online do acompanhamento enquanto o pedido espera o pagamento:
	 *   - o Pix atual (com o prazo);
	 *   - vencido ou cancelado no gateway: o último, com o prazo já passado
	 *     (a loja mostra "Tempo expirado" e o botão de gerar outro);
	 *   - nenhum gerado (o gateway falhou ao fechar o pedido): sem código e
	 *     unavailable=true (a loja oferece gerar o código);
	 *   - pagamento aprovado ou em análise (o pedido ainda não foi marcado
	 *     pago, ex.: valor diferente): null, para o cliente não pagar de novo.
	 * Só depende do banco (resposta estável para o ETag).
	 */
	private static function publicPix( array $row ): ?array {
		$charge = Charges::latestPix( (int) $row['id'] );
		if ( null === $charge || '' === (string) $charge['qr_code'] ) {
			return array(
				'type'        => 'pix_online',
				'qr_code'     => null,
				'expires_at'  => null,
				'amount'      => (int) $row['total'],
				'unavailable' => true,
			);
		}

		$status = (string) $charge['status'];
		if ( in_array( $status, array( 'approved', 'in_process', 'authorized' ), true ) ) {
			return null;
		}

		$pix = self::pixData( $charge );
		if ( 'pending' !== $status ) {
			// Este código não paga mais: o prazo acaba quando ele mudou de status (datas UTC do banco).
			$until             = (string) ( $charge['expires_at'] ?? '' );
			$changed           = (string) $charge['updated_at'];
			$pix['expires_at'] = OrderBridge::iso( ( '' !== $until && $until <= $changed ) ? $until : $changed );
		}
		return $pix;
	}

	/** Formato do Pix online devolvido à loja. */
	private static function pixData( array $charge, ?array $payment = null ): array {
		return array(
			'type'           => 'pix_online',
			'gateway'        => (string) $charge['gateway'],
			'reference'      => (string) $charge['reference'],
			'qr_code'        => (string) $charge['qr_code'],
			'qr_code_base64' => $payment['qr_code_base64'] ?? null,
			'ticket_url'     => ! empty( $charge['ticket_url'] ) ? (string) $charge['ticket_url'] : null,
			'expires_at'     => OrderBridge::iso( $charge['expires_at'] ?? null ),
			'amount'         => (int) $charge['amount'],
		);
	}

	// ── Cartão ──────────────────────────────────────────────────────────────

	/**
	 * Dados do cartão que o navegador mandou, conferidos pelo gateway que
	 * cobra o cartão (cada formulário tem o seu formato).
	 *
	 * @param array $input corpo da requisição (ou o objeto "card" dele)
	 * @throws \DropeDelivery\Support\ValidationException dados inválidos
	 * @throws PaymentException sem cartão online nesta loja agora
	 */
	public static function cardData( array $input ): array {
		$gateway = self::cardGateway();
		if ( null === $gateway ) {
			throw new PaymentException( 'O pagamento com cartão online não está disponível nesta loja agora. Fale com a loja.', 'card_unavailable', 422 );
		}
		return $gateway->cardData( $input );
	}

	/**
	 * Cobra o cartão (token de uso único gerado no navegador pelo formulário
	 * do gateway; os dados já passaram por cardData()).
	 * Aprovado → OrderService::markPaid (pelo Reconciler, que confere o valor).
	 * Recusado → OrderService::paymentFailed; o pedido continua esperando e o
	 * cliente pode tentar outro cartão.
	 *
	 * @param array $cardData o que Gateway::cardData() devolveu
	 * @return array{status:string, message:string, reference:?string, paid:bool}
	 * @throws PaymentException
	 */
	public static function chargeCard( array $order, array $cardData ): array {
		$row = OrderBridge::row( $order );
		if ( null === $row ) {
			throw new PaymentException( 'Pedido não encontrado.', 'order_not_found', 404 );
		}
		if ( OrderBridge::isPaid( $row ) ) {
			return self::alreadyPaid( $row );
		}
		self::assertPayable( $row, array( 'credit_card', 'debit_card' ), 'Este pedido não aceita pagamento com cartão.' );

		$gateway = self::cardGateway();
		if ( null === $gateway ) {
			throw new PaymentException( 'O pagamento com cartão online não está disponível nesta loja agora. Fale com a loja.', 'card_unavailable', 422 );
		}
		// Muitas recusas na loja (teste de cartões): cartão novo espera a pausa; a volta da confirmação do banco segue.
		if ( $gateway->cardAttempt( $cardData ) ) {
			CardBreaker::assertOpen();
		}

		$orderId = (int) $row['id'];
		if ( ! OrderBridge::lock( $orderId, 0 ) ) {
			throw new PaymentException( 'Já estamos processando um pagamento deste pedido. Aguarde alguns segundos.', 'busy', 409 );
		}

		try {
			$row = OrderBridge::find( $orderId ) ?? $row;
			if ( OrderBridge::isPaid( $row ) ) {
				return self::alreadyPaid( $row );
			}
			self::assertPayable( $row, array( 'credit_card', 'debit_card' ), 'Este pedido não aceita pagamento com cartão.' );

			try {
				$payment = $gateway->chargeCard( $row, $cardData );
			} catch ( PaymentException $e ) {
				// O gateway recusou os dados do cartão: conta no disjuntor (erro de rede ou do gateway não).
				if ( CardBreaker::isDecline( $e ) ) {
					CardBreaker::decline( $gateway->id() );
				}
				throw $e;
			}
			$charge = Charges::record( $orderId, $payment );
			OrderBridge::setCurrentCharge( $orderId, $gateway->id(), (string) $payment['reference'] );

			$status  = self::cardStatus( (string) $payment['status'] );
			$message = $gateway->cardMessage( $payment );
			$paid    = false;

			if ( 'approved' === $status ) {
				try {
					$result = Reconciler::apply( $gateway, $payment, 'card', $charge );
					$code   = (string) $result['result'];
					$paid   = in_array( $code, array( 'paid', 'already_paid' ), true );
					if ( in_array( $code, array( 'paid_after_cancel', 'after_cancel' ), true ) ) {
						$message = 'Pagamento aprovado, mas este pedido foi cancelado pela loja. Fale com a loja para receber o valor de volta.';
					} elseif ( 'duplicate' === $code ) {
						$message = 'Este pedido já estava pago. Fale com a loja para receber de volta o valor cobrado em dobro.';
					} elseif ( ! $paid ) {
						$message = 'Pagamento aprovado. A loja vai conferir e confirmar o seu pedido.';
					}
				} catch ( \Throwable $e ) {
					// Cobrado, mas o motor não confirmou agora: a fila confere de novo (nunca perde o pagamento).
					OrderBridge::log( 'Cartão aprovado no pedido ' . $orderId . ', confirmação adiada: ' . $e->getMessage() );
					Reconciler::queueCheck( $gateway->id(), (string) $payment['reference'], 'card', 30 );
					$message = 'Pagamento aprovado! Estamos confirmando o seu pedido.';
				}
			} elseif ( 'in_process' === $status ) {
				OrderBridge::event(
					$orderId,
					'payment_card_review',
					'Pagamento com cartão em análise ' . self::named( $gateway->id(), $gateway->label(), 'no' ) . '. O pedido entra assim que for aprovado.',
					Reconciler::meta( $payment )
				);
			} else {
				Charges::markApplied( (int) $charge['id'], (string) $payment['status'] );
				OrderBridge::paymentFailed(
					$orderId,
					array(
						'gateway'   => $gateway->id(),
						'reference' => (string) $payment['reference'],
						'reason'    => $gateway->failureReason( $payment ),
						'status'    => (string) $payment['status'],
					)
				);
				// Cartão recusado conta no disjuntor da loja, uma vez por cobrança (a mesma volta repetida não).
				if ( 'rejected' === (string) $payment['status'] && 'rejected' !== ( $charge['previous_status'] ?? null ) ) {
					CardBreaker::decline( $gateway->id() );
				}
			}

			return array(
				'status'    => $status,
				'message'   => $message,
				'reference' => (string) $payment['reference'],
				'paid'      => $paid,
			);
		} finally {
			OrderBridge::unlock( $orderId );
		}
	}

	private static function alreadyPaid( array $row ): array {
		return array(
			'status'    => 'approved',
			'message'   => 'Este pedido já está pago.',
			'reference' => '' !== (string) ( $row['payment_reference'] ?? '' ) ? (string) $row['payment_reference'] : null,
			'paid'      => true,
		);
	}

	/** Status comum → resposta do cartão: approved | in_process | rejected. */
	private static function cardStatus( string $status ): string {
		if ( 'approved' === $status ) {
			return 'approved';
		}
		return in_array( $status, array( 'pending', 'in_process' ), true ) ? 'in_process' : 'rejected';
	}

	// ── Estorno ─────────────────────────────────────────────────────────────

	/**
	 * Estorna o pagamento online do pedido. Quem chama é o motor
	 * (OrderService::refund, ao cancelar com reembolso): voltando sem erro, ele
	 * marca o pedido como estornado e registra no histórico.
	 *
	 * @param int|null $amount centavos (null = o que falta estornar)
	 * @return array{ok:bool, status:string, message:string, amount:int, reference:string}
	 * @throws PaymentException o gateway não estornou (o motor registra e avisa a loja)
	 */
	public static function refund( array $order, ?int $amount = null ): array {
		$row = OrderBridge::row( $order );
		if ( null === $row ) {
			throw new PaymentException( 'Pedido não encontrado.', 'order_not_found', 404 );
		}
		$orderId = (int) $row['id'];
		$charge  = Charges::approvedFor( $row );

		// Pago antes do registro de cobranças (2.2.1) ou com o aviso perdido: consulta a cobrança atual.
		$gatewayId = '' !== (string) $row['payment_gateway'] ? (string) $row['payment_gateway'] : self::legacyId();
		if ( null === $charge && '' !== (string) $row['payment_reference'] && '' !== $gatewayId ) {
			$check     = Reconciler::check( $gatewayId, (string) $row['payment_reference'], 'refund' );
			$found     = ! empty( $check['charge_id'] ) ? Charges::findById( (int) $check['charge_id'] ) : null;
			if ( null !== $found && (int) $found['order_id'] === $orderId && in_array( $found['status'], array( 'approved', 'refunded', 'charged_back', 'disputed' ), true ) ) {
				$charge = $found;
			}
		}
		if ( null === $charge ) {
			throw new PaymentException( 'Não encontramos o pagamento online deste pedido.', 'payment_not_found', 404 );
		}

		$reference = (string) $charge['reference'];
		if ( 'refunded' === $charge['status'] ) {
			Charges::markApplied( (int) $charge['id'], 'refunded' );
			return self::refundResult( 'refunded', 'Este pagamento já estava estornado.', (int) $charge['refunded_amount'], $reference );
		}
		if ( in_array( $charge['status'], array( 'charged_back', 'disputed' ), true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw self::contested( $charge );
		}

		$gateway = self::get( (string) $charge['gateway'] );
		if ( null === $gateway ) {
			throw new PaymentException( 'O gateway deste pagamento não está ativo nesta loja (Pagamento online do DROPE Delivery PRO).', 'refund_unavailable', 422 );
		}

		if ( ! OrderBridge::lock( $orderId, 10 ) ) {
			throw new PaymentException( 'Há outra operação de pagamento em andamento neste pedido. Tente de novo em instantes.', 'busy', 409 );
		}
		try {
			// Com a trava, a cobrança de agora: um aviso do gateway (estorno ou contestação
			// feitos fora) pode ter acabado de mudá-la.
			$charge = Charges::findById( (int) $charge['id'] ) ?? $charge;
			if ( 'refunded' === $charge['status'] ) {
				return self::refundResult( 'refunded', 'Este pagamento já estava estornado.', (int) $charge['refunded_amount'], $reference );
			}
			if ( in_array( $charge['status'], array( 'charged_back', 'disputed' ), true ) ) {
				throw self::contested( $charge );
			}

			$remaining = (int) $charge['amount'] - (int) $charge['refunded_amount'];
			if ( null !== $amount && ( $amount <= 0 || $amount >= $remaining ) ) {
				$amount = null; // estorno do que falta.
			}

			$payment = $gateway->refund( $reference, $amount );
			// Registra ainda com a trava: o aviso do gateway sobre este estorno (que espera
			// a mesma trava no Reconciler) acha o estorno registrado e não vira um segundo.
			$charge = Charges::record( $orderId, $payment );
			Charges::markApplied( (int) $charge['id'], 'refunded' === $payment['status'] ? 'refunded' : 'approved' );
		} finally {
			OrderBridge::unlock( $orderId );
		}

		// Estornado AGORA (contrato do gancho abaixo): o parcial pedido ou o que faltava,
		// nunca o acumulado (um total depois de um parcial não conta o parcial de novo).
		$refunded = null === $amount ? $remaining : $amount;

		/**
		 * Estorno feito pelo DROPE Delivery no gateway.
		 *
		 * @param int   $orderId
		 * @param array $payment  pagamento normalizado depois do estorno
		 * @param int   $refunded centavos estornados agora
		 */
		do_action( 'drope_delivery_payment_refunded', $orderId, $payment, $refunded );

		return self::refundResult(
			'refunded' === $payment['status'] ? 'refunded' : 'partially_refunded',
			sprintf( 'Estorno de %s feito %s.', Money::format( $refunded ), self::named( $gateway->id(), $gateway->label(), 'no' ) ),
			$refunded,
			$reference
		);
	}

	/**
	 * Estorno recusado: o cliente contestou a compra no cartão (o dinheiro já voltou
	 * para ele) ou abriu uma disputa (o gateway não aceita estorno enquanto corre).
	 * Código payment_contested (409): a loja não tem o que fazer aqui.
	 */
	private static function contested( array $charge ): PaymentException {
		$id      = (string) $charge['gateway'];
		$gateway = self::get( $id );
		$panel   = self::named( $id, null !== $gateway ? $gateway->label() : $id, 'do' );
		return new PaymentException(
			'charged_back' === $charge['status']
				? 'Este pagamento foi contestado no cartão (chargeback): o dinheiro já voltou ao cliente. Se o pedido foi entregue, responda a contestação pelo painel ' . $panel . '.'
				: 'Este pagamento está em disputa e não pode ser estornado enquanto ela corre. Responda a disputa pelo painel ' . $panel . '.',
			'payment_contested',
			409
		);
	}

	private static function refundResult( string $status, string $message, int $amount, string $reference ): array {
		return array(
			'ok'        => true,
			'status'    => $status,
			'message'   => $message,
			'amount'    => $amount,
			'reference' => $reference,
		);
	}

	// ── Regras comuns ───────────────────────────────────────────────────────

	/**
	 * O pedido aceita pagamento online desta forma?
	 *
	 * @param string[] $methods
	 * @throws PaymentException
	 */
	private static function assertPayable( array $row, array $methods, string $wrongMethod ): void {
		if ( ! in_array( (string) $row['payment_method'], $methods, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new PaymentException( $wrongMethod, 'invalid_method', 422 );
		}
		if ( OrderBridge::isClosedForPayment( $row ) ) {
			throw new PaymentException( 'Este pedido foi cancelado. Faça um novo pedido.', 'order_cancelled', 409 );
		}
		if ( ! in_array( (string) $row['payment_status'], array( 'pending', 'failed' ), true ) ) {
			throw new PaymentException( 'Este pedido não aceita mais pagamento. Faça um novo pedido.', 'order_closed', 409 );
		}
		if ( (int) $row['total'] <= 0 ) {
			throw new PaymentException( 'Este pedido não tem valor a pagar.', 'nothing_to_pay', 422 );
		}
		// Cartão com o prazo vencido: o motor vai cancelar o pedido (Pix gera um novo código).
		if ( 'pix' !== (string) $row['payment_method'] && ! empty( $row['payment_expires_at'] ) && strtotime( (string) $row['payment_expires_at'] . ' UTC' ) < time() - 30 ) {
			throw new PaymentException( 'O tempo para pagar este pedido terminou. Faça um novo pedido.', 'payment_expired', 409 );
		}
	}
}
