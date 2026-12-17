<?php
/**
 * Saldo dos clientes: a API estável para as extensões (Cashback, Roleta,
 * Raspadinha, Indicação, VIP...). Documentada em docs/contratos.md, "Saldo".
 *
 * Quem dá saldo são as extensões, sempre por aqui: o núcleo guarda o razão
 * (Wallet\Ledger), usa o saldo no pedido (dentro da transação, Wallet\Checkout)
 * e devolve quando o pedido é cancelado, vence ou é excluído (Wallet\Lifecycle).
 *
 * Telefone: qualquer formato aceito por Support\Phone (o saldo é do
 * Phone::key, os 11 últimos dígitos). Dinheiro sempre em centavos.
 * Datas que voltam: ISO 8601 no fuso da loja.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class Wallet {

	/**
	 * Dá um crédito. Idempotente por origem + referência: chamar de novo com a
	 * mesma referência devolve o mesmo crédito (created = false) e não soma nada.
	 *
	 * @param array $args {
	 *     phone:            string  telefone do cliente (obrigatório)
	 *     amount:           int     centavos, 1 a Ledger::MAX_AMOUNT (obrigatório)
	 *     origin:           string  Origins (cashback, wheel, scratch, referral, vip, manual, refund ou registrada no filtro)
	 *     reference?:       string  até 100 caracteres; ex.: "order:123", "spin:9f2c". Sem ela, não há idempotência
	 *     reason?:          string  texto para o cliente e o lojista (até 190)
	 *     order_id?:        int     pedido que gerou o crédito
	 *     expires_in_days?: int     validade em dias (1 a 3650) a partir de agora
	 *     expires_at?:      string|\DateTimeInterface  data de validade (texto sem fuso = horário da loja)
	 *     created_by?:      int     usuário do painel que deu (crédito à mão)
	 *     meta?:            array   dados da extensão (até 8 KB em JSON)
	 * }
	 * @return array{credit: array, created: bool} crédito no formato de Ledger::format()
	 * @throws \InvalidArgumentException dado inválido (mensagem pronta para a tela)
	 */
	public static function credit( array $args ): array {
		return Ledger::credit( $args );
	}

	/**
	 * Saldo que o cliente pode usar agora: sem vencidos, sem revogados e sem as
	 * origens desligadas (ex.: cashback com a extensão desligada).
	 *
	 * @param string[]|null $origins só estas origens (null = todas as que valem)
	 */
	public static function balance( string $phone, ?array $origins = null ): int {
		return Ledger::balance( $phone, $origins );
	}

	/**
	 * Saldo que vale agora, por origem: ['cashback' => 1250, 'manual' => 500].
	 *
	 * @return array<string, int>
	 */
	public static function balances( string $phone ): array {
		return Ledger::balances( $phone );
	}

	/**
	 * Saldo guardado de origens desligadas (não aparece nem pode ser usado até a
	 * origem voltar; a validade continua correndo).
	 *
	 * @return array<string, int>
	 */
	public static function onHold( string $phone ): array {
		return Ledger::onHold( $phone );
	}

	/**
	 * Saldo de vários clientes de uma vez (listas: uma consulta).
	 *
	 * @param string[]      $phoneKeys Phone::key de cada cliente
	 * @param string[]|null $origins
	 * @return array<string, int> phone_key → centavos (quem não tem saldo não aparece)
	 */
	public static function balancesFor( array $phoneKeys, ?array $origins = null ): array {
		return Ledger::balancesFor( $phoneKeys, $origins );
	}

	/**
	 * Resumo para telas: {balance, by_origin, on_hold, next_expiry: {amount, at}|null, has_any}.
	 */
	public static function summary( string $phone ): array {
		return array(
			'balance'     => Ledger::balance( $phone ),
			'by_origin'   => Ledger::balances( $phone ),
			'on_hold'     => Ledger::onHold( $phone ),
			'next_expiry' => Ledger::nextExpiry( $phone ),
			'has_any'     => Ledger::hasAny( $phone ),
		);
	}

	/** O próximo vencimento com saldo (soma o que vence no mesmo dia): {amount, at} ou null. */
	public static function nextExpiry( string $phone ): ?array {
		return Ledger::nextExpiry( $phone );
	}

	/** O cliente já teve algum crédito? */
	public static function hasAny( string $phone ): bool {
		return Ledger::hasAny( $phone );
	}

	/**
	 * Créditos do cliente, os mais novos primeiro.
	 *
	 * @param array $args {status?: string|string[] (active|used|expired|revoked), origin?: string, limit?: int (até 200)}
	 * @return list<array>
	 */
	public static function credits( string $phone, array $args = array() ): array {
		return Ledger::credits( $phone, $args );
	}

	/**
	 * Extrato (o mais novo primeiro): {data: list<movimento>, has_more: bool}.
	 * Movimento: {id, credit_id, type (credit|debit|refund|expire|revoke), amount (com sinal),
	 * title, note, origin, origin_label, order_id, order_number, expires_at, user_id, user_name, created_at}.
	 * Próxima página: $beforeId = id do último movimento recebido.
	 */
	public static function movements( string $phone, int $limit = 20, int $beforeId = 0 ): array {
		return Ledger::movements( $phone, $limit, $beforeId );
	}

	public static function find( int $creditId ): ?array {
		return Ledger::find( $creditId );
	}

	public static function findByReference( string $origin, string $reference ): ?array {
		return Ledger::findByReference( $origin, $reference );
	}

	/**
	 * Revoga o que sobra de um crédito (o usado fica usado). Crédito sem saldo → null.
	 * Fica no extrato como "Revogado", com quem e o motivo. O crédito que volta traz
	 * revoked_amount: os centavos que saíram do saldo.
	 */
	public static function revoke( int $creditId, ?int $userId = null, string $reason = '' ): ?array {
		return Ledger::revoke( $creditId, $userId, $reason );
	}

	/** Revoga pelo par origem + referência (ex.: o cashback de um pedido cancelado). */
	public static function revokeReference( string $origin, string $reference, ?int $userId = null, string $reason = '' ): ?array {
		$credit = Ledger::findByReference( $origin, $reference );
		return null !== $credit ? Ledger::revoke( (int) $credit['id'], $userId, $reason ) : null;
	}

	/**
	 * O que um pedido usou de saldo e ainda não voltou: list<{credit_id, origin, amount}>.
	 */
	public static function orderUsage( int $orderId ): array {
		return Ledger::orderUsage( $orderId );
	}

	/**
	 * Créditos de uma origem que nasceram de pedidos (ex.: o cashback de cada
	 * pedido), numa consulta só: pedido → créditos, o mais novo primeiro.
	 *
	 * @param int[] $orderIds até 500
	 * @return array<int, list<array>> créditos no formato de Ledger::format()
	 */
	public static function creditsForOrders( string $origin, array $orderIds ): array {
		return Ledger::creditsForOrders( $origin, $orderIds );
	}

	/**
	 * Os créditos mais novos de uma origem, de todos os clientes (ex.: a tela do
	 * programa de cashback). Cada um traz também customer_id e customer_name.
	 *
	 * @param int $limit até 50
	 * @return list<array>
	 */
	public static function recent( string $origin, int $limit = 10 ): array {
		return Ledger::recent( $origin, $limit );
	}

	/**
	 * Números de uma origem: {given, given_count, used, expired, revoked, outstanding, customers}.
	 * Período no fuso da loja (null = desde sempre). "used" já desconta o que voltou de pedidos cancelados.
	 */
	public static function stats( string $origin, ?\DateTimeInterface $from = null, ?\DateTimeInterface $to = null ): array {
		$utc = new \DateTimeZone( 'UTC' );
		return Ledger::stats(
			$origin,
			null !== $from ? \DateTimeImmutable::createFromInterface( $from )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) : null,
			null !== $to ? \DateTimeImmutable::createFromInterface( $to )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) : null
		);
	}

	/**
	 * Origens conhecidas: chave => {label, module?}.
	 *
	 * @return array<string, array>
	 */
	public static function origins(): array {
		return Origins::all();
	}

	/** A origem vale agora (o módulo dela está ligado e nenhuma extensão a desligou)? */
	public static function originActive( string $origin ): bool {
		return Origins::active( $origin );
	}

	/** Data de validade em ISO (fuso da loja) daqui a N dias, para prévias ("vale até"). */
	public static function expiryPreview( int $days ): ?string {
		if ( $days < 1 ) {
			return null;
		}
		return Date::iso( gmdate( 'Y-m-d H:i:s', time() + min( Ledger::MAX_DAYS, $days ) * DAY_IN_SECONDS ) );
	}
}
