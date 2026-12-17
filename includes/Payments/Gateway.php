<?php
/**
 * Base de um gateway de pagamento online. O grátis não traz nenhum: os
 * gateways são do PRO (DropeDeliveryPro\Gateways), que os registra pelo
 * filtro drope_delivery_payment_gateways.
 *
 * O gateway só conversa com o provedor e devolve pagamentos NORMALIZADOS.
 * Quem decide o que acontece com o pedido (pago, falhou, estorno...) é o
 * Payments\Reconciler, igual para todos os gateways.
 *
 * Pagamento normalizado (array):
 *   gateway            id() do gateway
 *   reference          id do pagamento no gateway (texto)
 *   status             pending | in_process | approved | rejected | cancelled | expired | refunded | charged_back | disputed
 *   gateway_status     status original do gateway
 *   status_detail      motivo/detalhe do gateway (texto curto)
 *   method             pix | card | other
 *   amount             valor cobrado em centavos
 *   refunded_amount    valor estornado em centavos
 *   currency           'BRL'
 *   external_reference referência gravada na criação (Payments\OrderBridge::externalReference)
 *   collector_id       conta que recebeu (texto) ou null
 *   live_mode          bool (false = pagamento de teste)
 *   paid_at            data da aprovação (ISO 8601) ou null
 *   expires_at         vencimento (ISO 8601) ou null
 *   qr_code            Pix copia e cola ('' se não for Pix)
 *   qr_code_base64     PNG do QR em base64 ou null
 *   ticket_url         página do pagamento no gateway ou null
 *   installments       parcelas (cartão) ou null
 *   card_brand         bandeira (cartão) ou null
 *   card_last4         final do cartão ou null
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

defined( 'ABSPATH' ) || exit;

abstract class Gateway {

	/** Identificador curto e estável (letras minúsculas: 'stripe', 'efi'...). Vai no pedido e no registro de cobranças. */
	abstract public function id(): string;

	/** Nome para o lojista e o cliente. */
	abstract public function label(): string;

	/** Credenciais preenchidas e gateway ligado nas configurações. */
	public function isConfigured(): bool {
		return false;
	}

	/** Gera cobrança Pix com confirmação automática. */
	public function supportsPix(): bool {
		return false;
	}

	/** Cobra cartão online. */
	public function supportsCard(): bool {
		return false;
	}

	/** O que a loja online precisa (nunca segredos): chave pública, parcelas... */
	public function publicConfig(): array {
		return array();
	}

	/**
	 * Cria uma cobrança Pix para o pedido (linha do banco).
	 *
	 * @param array $order   linha do banco (orders)
	 * @param array $options {attempt:int, expires_at:int (timestamp)}
	 * @return array pagamento normalizado (com qr_code)
	 * @throws PaymentException
	 */
	public function createPix( array $order, array $options ): array {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new PaymentException( sprintf( '%s não gera Pix.', $this->label() ), 'pix_unavailable', 422 );
	}

	/**
	 * Confere e limpa os dados do cartão que o navegador mandou para
	 * POST /store/orders/{token}/card (o formulário de cada gateway tem o seu
	 * formato: token de uso único, parcelas, pagador...). Devolva só o que
	 * chargeCard() usa: o valor nunca vem daqui (é sempre o total do pedido).
	 *
	 * @param array $input corpo da requisição (ou o objeto "card" dele)
	 * @return array dados prontos para chargeCard()
	 * @throws \DropeDelivery\Support\ValidationException dados inválidos (a rota responde 422 invalid_card)
	 * @throws PaymentException
	 */
	public function cardData( array $input ): array {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new PaymentException( sprintf( '%s não cobra cartão.', $this->label() ), 'card_unavailable', 422 );
	}

	/**
	 * Cobra o cartão (dados tokenizados no navegador).
	 *
	 * @param array $order linha do banco (orders)
	 * @param array $card  o que cardData() devolveu
	 * @return array pagamento normalizado
	 * @throws PaymentException
	 */
	public function chargeCard( array $order, array $card ): array {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new PaymentException( sprintf( '%s não cobra cartão.', $this->label() ), 'card_unavailable', 422 );
	}

	/**
	 * Estes dados são uma tentativa nova com um cartão? Com a loja pausada por
	 * muitas recusas (Payments\CardBreaker, teste de cartões), tentativa nova
	 * espera; a volta de uma cobrança já feita (ex.: Stripe depois da confirmação
	 * do banco, que só consulta o pagamento) responda false e segue.
	 *
	 * @param array $card o que cardData() devolveu
	 */
	public function cardAttempt( array $card ): bool {
		return true;
	}

	/**
	 * Consulta um pagamento no gateway. Null = não existe (ou não é desta conta).
	 * Funciona mesmo com o gateway desligado, se as credenciais ainda existem:
	 * pagamento já feito nunca se perde.
	 *
	 * @param int $timeout segundos (conferências no meio de outra requisição usam menos)
	 * @return array|null pagamento normalizado
	 * @throws PaymentException erro de comunicação (tente de novo depois)
	 */
	public function fetch( string $reference, int $timeout = 15 ): ?array {
		return null;
	}

	/**
	 * Estorna um pagamento aprovado (null = valor total).
	 *
	 * @return array pagamento normalizado depois do estorno
	 * @throws PaymentException
	 */
	public function refund( string $reference, ?int $amount = null ): array {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new PaymentException( sprintf( '%s não faz estorno pelo DROPE Delivery.', $this->label() ), 'refund_unavailable', 422 );
	}

	/**
	 * Cancela uma cobrança ainda não paga (Pix pendente, cartão em análise).
	 *
	 * @return array pagamento normalizado
	 * @throws PaymentException
	 */
	public function cancel( string $reference ): array {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new PaymentException( sprintf( '%s não cancela cobranças pelo DROPE Delivery.', $this->label() ), 'cancel_unavailable', 422 );
	}

	/**
	 * Conta que recebe os pagamentos (para conferir o recebedor), se conhecida.
	 */
	public function accountId(): ?string {
		return null;
	}

	/**
	 * Mensagem para o cliente sobre o resultado de um pagamento com cartão.
	 */
	public function cardMessage( array $payment ): string {
		switch ( $payment['status'] ?? '' ) {
			case 'approved':
				return 'Pagamento aprovado!';
			case 'pending':
			case 'in_process':
				return 'Seu pagamento está em análise. Avisaremos assim que for aprovado.';
			default:
				return 'Pagamento recusado pelo emissor do cartão. Confira os dados ou tente outro cartão.';
		}
	}

	/**
	 * Motivo de uma falha, em português simples (histórico do pedido).
	 */
	public function failureReason( array $payment ): string {
		switch ( $payment['status'] ?? '' ) {
			case 'expired':
				return 'Prazo para pagamento encerrado.';
			case 'cancelled':
				return 'Cobrança cancelada no ' . $this->label() . '.';
			default:
				return $this->cardMessage( $payment );
		}
	}
}
