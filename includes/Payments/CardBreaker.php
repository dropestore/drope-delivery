<?php
/**
 * Proteção contra teste de cartões (card testing): um disjuntor por loja.
 *
 * Quem tem uma lista de cartões roubados testa um por um num checkout
 * qualquer. Os limites por IP e por pedido (Payments\Http\StoreController)
 * não seguram quem troca de IP e faz pedidos novos; aqui a conta é da loja
 * toda. Conta só a recusa do cartão pelo gateway (pagamento "rejected", ou o
 * gateway recusando os dados do cartão: card_invalid). Erro do gateway (fora
 * do ar, 5xx, credencial), falha de rede do cliente e dado inválido barrado
 * antes do gateway não contam. A mesma cobrança conta uma vez só (volta da
 * confirmação do banco repetida).
 *
 * Passou do teto na janela: o cartão online fica pausado por um tempo nesta
 * loja. O checkout deixa de oferecer cartão online (Orders\Placement), o
 * POST /card responde 423 card_paused com uma mensagem que oferece as outras
 * formas, e a volta da confirmação do banco (Gateway::cardAttempt false)
 * continua. Pix, pagamento na entrega e o cartão registrado no balcão (PDV)
 * seguem normais. O dono vê o aviso no Início do painel e pode liberar antes
 * (resume); o Histórico do PRO registra a pausa e a liberação.
 *
 * Padrão: mais de 60 recusas em 1 hora pausam por 1 hora, se elas forem pelo
 * menos 80% dos cartões da janela. A segunda conta protege a loja movimentada:
 * banco e antifraude recusam muito cartão bom (20 a 40% é comum), e só a conta
 * absoluta pausaria o cartão no pico de uma loja com 200 cartões por hora. No
 * teste de cartões quase tudo é recusado. Outra pausa nas 24 horas seguintes
 * dobra o tempo (até 24 horas). Filtro drope_delivery_card_breaker.
 *
 *   CardBreaker::settings()        {max_declines, window, pause, min_share} (max_declines 0 = desligado)
 *   CardBreaker::paused()          estado da pausa em vigor, ou null
 *   CardBreaker::assertOpen()      lança PaymentException card_paused (423) se pausado
 *   CardBreaker::decline( $gw )    conta uma recusa; passou do teto, pausa
 *   CardBreaker::resume( $userId ) libera antes da hora (o dono, pelo painel)
 *
 * Ações: drope_delivery_card_paused ( array $state ), drope_delivery_card_resumed
 * ( array $state, int $userId ). $state = {since, until (timestamps), declines,
 * window, pause, trips, gateway}.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Payments;

use DropeDelivery\Database\DB;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class CardBreaker {

	/** Estado da última pausa (opção do site: cada loja da rede tem a sua). */
	public const OPTION = 'drope_delivery_card_pause';

	/** Código do erro (POST /card e a cotação do pedido). */
	public const CODE = 'card_paused';

	/** Para o cliente, no POST /card (o pedido já foi feito com cartão). */
	public const MESSAGE = 'Por segurança, o pagamento com cartão online está pausado nesta loja por alguns minutos. Faça o pedido de novo com Pix ou outra forma de pagamento, ou fale com a loja.';

	/** Para o cliente, no checkout (escolheu cartão numa página antiga). */
	public const CHECKOUT_MESSAGE = 'O pagamento com cartão online está pausado nesta loja por alguns minutos. Escolha Pix ou outra forma de pagamento.';

	private const DEFAULTS = array(
		'max_declines' => 60,
		'window'       => HOUR_IN_SECONDS,
		'pause'        => HOUR_IN_SECONDS,
		'min_share'    => 80,
	);

	/** Cobranças mais novas que a conta da proporção olha (pelo id, sem varrer a tabela). */
	private const SHARE_SAMPLE = 5000;

	/**
	 * Teto, janela e pausa (segundos) e a parte mínima de recusas (%). max_declines 0 = desligado.
	 *
	 * @return array{max_declines:int, window:int, pause:int, min_share:int}
	 */
	public static function settings(): array {
		/**
		 * Disjuntor do cartão online (teste de cartões): quantas recusas de cartão,
		 * somando todos os pedidos da loja, dentro da janela (segundos), pausam o
		 * cartão online, e por quanto tempo (segundos; outra pausa em 24 h dobra,
		 * até 24 h). max_declines 0 desliga. min_share (0 a 100): passado o teto, só
		 * pausa se as recusas forem pelo menos esta parte dos cartões da janela (0 = só o
		 * teto). Padrão: mais de 60 recusas em 1 hora, 80% ou mais dos cartões, pausam por 1 hora.
		 *
		 * @param array{max_declines:int, window:int, pause:int, min_share:int} $settings
		 */
		$s = apply_filters( 'drope_delivery_card_breaker', self::DEFAULTS );
		$s = is_array( $s ) ? $s : self::DEFAULTS;

		return array(
			'max_declines' => max( 0, (int) ( $s['max_declines'] ?? self::DEFAULTS['max_declines'] ) ),
			'window'       => min( DAY_IN_SECONDS, max( 60, (int) ( $s['window'] ?? self::DEFAULTS['window'] ) ) ),
			'pause'        => min( DAY_IN_SECONDS, max( 60, (int) ( $s['pause'] ?? self::DEFAULTS['pause'] ) ) ),
			'min_share'    => min( 100, max( 0, (int) ( $s['min_share'] ?? self::DEFAULTS['min_share'] ) ) ),
		);
	}

	/**
	 * A pausa em vigor, ou null (sem pausa, já venceu ou o disjuntor está desligado).
	 *
	 * @return array{since:int, until:int, declines:int, window:int, pause:int, trips:int, gateway:string}|null
	 */
	public static function paused(): ?array {
		if ( self::settings()['max_declines'] <= 0 ) {
			return null;
		}
		$state = self::state();
		return null !== $state && $state['until'] > time() ? $state : null;
	}

	/**
	 * Cartão online liberado agora? Pausado → PaymentException card_paused (423):
	 * a mensagem oferece as outras formas de pagamento.
	 *
	 * @throws PaymentException
	 */
	public static function assertOpen(): void {
		if ( null !== self::paused() ) {
			throw new PaymentException( self::MESSAGE, self::CODE, 423 );
		}
	}

	/** O erro do gateway é a recusa do cartão (conta no disjuntor)? Erro de rede ou do gateway não é. */
	public static function isDecline( \Throwable $e ): bool {
		return $e instanceof PaymentException
			&& in_array( $e->errorCode(), array( 'card_invalid', 'card_declined' ), true )
			&& ! $e->isRetryable();
	}

	/**
	 * Conta uma recusa de cartão (Gateways::chargeCard). Passou do teto na
	 * janela e quase todo cartão está sendo recusado: pausa o cartão online.
	 * Devolve true se pausou agora.
	 */
	public static function decline( string $gateway ): bool {
		$s = self::settings();
		if ( $s['max_declines'] <= 0 ) {
			return false;
		}
		$declines = RateLimiter::tally( self::counterKey( $s ), $s['window'] );
		if ( $declines <= $s['max_declines'] || null !== self::paused() ) {
			return false;
		}
		// Loja movimentada: as recusas de todo dia passam do teto, mas a maioria dos cartões é
		// aprovada. Cada recusa a mais confere de novo: num ataque, a parte das recusas só cresce.
		if ( $s['min_share'] > 0 && $declines * 100 < $s['min_share'] * ( $declines + self::approvedCards( $s['window'] ) ) ) {
			return false;
		}
		return self::trip( $gateway, $s, $declines );
	}

	/**
	 * O dono libera o cartão online antes da hora (aviso do Início do painel).
	 * A contagem recomeça do zero. Devolve false se não havia pausa.
	 */
	public static function resume( int $userId = 0 ): bool {
		$state = self::paused();
		if ( null === $state ) {
			return false;
		}
		$now            = time();
		$state['until'] = $now;
		update_option( self::OPTION, $state, true );
		self::reset();

		/**
		 * O cartão online foi liberado antes do fim da pausa (pelo painel).
		 *
		 * @param array $state  a pausa (until = agora)
		 * @param int   $userId quem liberou
		 */
		do_action( 'drope_delivery_card_resumed', $state, $userId );
		return true;
	}

	/** Zera a contagem de recusas e a trava da pausa (resume; testes). A pausa em vigor não muda. */
	public static function reset(): void {
		$s = self::settings();
		RateLimiter::clear( self::counterKey( $s ) );
		RateLimiter::clear( self::tripKey( $s ) );
	}

	/**
	 * Para o aviso do painel: a pausa em vigor com os textos prontos, ou null.
	 *
	 * @return array{since:string, until:string, minutes_left:int, declines:int, window_minutes:int, trips:int}|null
	 */
	public static function notice(): ?array {
		$state = self::paused();
		if ( null === $state ) {
			return null;
		}
		return array(
			'since'          => (string) Date::iso( gmdate( 'Y-m-d H:i:s', $state['since'] ) ),
			'until'          => (string) Date::iso( gmdate( 'Y-m-d H:i:s', $state['until'] ) ),
			'minutes_left'   => max( 1, (int) ceil( ( $state['until'] - time() ) / 60 ) ),
			'declines'       => $state['declines'],
			'window_minutes' => max( 1, (int) round( $state['window'] / 60 ) ),
			'trips'          => $state['trips'],
		);
	}

	// ── Interno ─────────────────────────────────────────────────────────────

	/**
	 * Cartões online aprovados na loja nos últimos segundos (devolvido depois também
	 * conta: o banco aprovou). Lê só as cobranças mais novas, pelo id.
	 */
	private static function approvedCards( int $seconds ): int {
		$table = DB::table( 'payments' );
		return (int) DB::wpdb()->get_var(
			DB::wpdb()->prepare(
				"SELECT COUNT(*) FROM ( SELECT `status`, `method`, `created_at` FROM %i ORDER BY `id` DESC LIMIT %d ) AS t
				WHERE t.`method` = 'card' AND t.`status` IN ('approved', 'refunded', 'charged_back', 'disputed') AND t.`created_at` >= %s",
				$table,
				self::SHARE_SAMPLE,
				gmdate( 'Y-m-d H:i:s', time() - $seconds )
			)
		);
	}

	/** @param array{max_declines:int, window:int, pause:int, min_share:int} $s */
	private static function trip( string $gateway, array $s, int $declines ): bool {
		// Duas recusas ao mesmo tempo passando do teto: só uma pausa (contador atômico).
		if ( ! RateLimiter::hit( self::tripKey( $s ), 1, 60 ) ) {
			return false;
		}

		$now   = time();
		$prev  = self::state();
		$trips = null !== $prev && $prev['since'] > $now - DAY_IN_SECONDS ? $prev['trips'] + 1 : 1;
		$pause = (int) min( DAY_IN_SECONDS, $s['pause'] * ( 2 ** min( 10, $trips - 1 ) ) );

		$state = array(
			'since'    => $now,
			'until'    => $now + $pause,
			'declines' => $declines,
			'window'   => $s['window'],
			'pause'    => $pause,
			'trips'    => $trips,
			'gateway'  => sanitize_key( $gateway ),
		);
		// Autoload: o checkout confere a pausa em toda cotação.
		update_option( self::OPTION, $state, true );
		RateLimiter::clear( self::counterKey( $s ) );

		OrderBridge::log(
			sprintf(
				'Cartão online pausado por %d min: %d cartões recusados em %d min (possível teste de cartões).',
				(int) round( $pause / 60 ),
				$state['declines'],
				(int) round( $s['window'] / 60 )
			)
		);

		/**
		 * O cartão online foi pausado nesta loja: muitas recusas de cartão em pouco
		 * tempo (possível teste de cartões roubados). Pix e as outras formas seguem.
		 *
		 * @param array $state {since, until, declines, window, pause, trips, gateway}
		 */
		do_action( 'drope_delivery_card_paused', $state );
		return true;
	}

	/** @return array{since:int, until:int, declines:int, window:int, pause:int, trips:int, gateway:string}|null */
	private static function state(): ?array {
		$raw = get_option( self::OPTION, null );
		if ( ! is_array( $raw ) || empty( $raw['until'] ) ) {
			return null;
		}
		return array(
			'since'    => (int) ( $raw['since'] ?? 0 ),
			'until'    => (int) $raw['until'],
			'declines' => (int) ( $raw['declines'] ?? 0 ),
			'window'   => (int) ( $raw['window'] ?? self::DEFAULTS['window'] ),
			'pause'    => (int) ( $raw['pause'] ?? self::DEFAULTS['pause'] ),
			'trips'    => max( 1, (int) ( $raw['trips'] ?? 1 ) ),
			'gateway'  => (string) ( $raw['gateway'] ?? '' ),
		);
	}

	/** A janela entra na chave: mudar a janela (filtro) recomeça a contagem. */
	private static function counterKey( array $s ): string {
		return 'card-declines:store:' . (int) $s['window'];
	}

	private static function tripKey( array $s ): string {
		return 'card-declines:trip:' . (int) $s['window'];
	}
}
