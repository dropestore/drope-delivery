<?php
/**
 * Envio de WhatsApp da loja pelo Drope CRM (porte do WhatsAppMessenger do SaaS).
 *
 *  API própria (QR Code) → texto e botões a qualquer momento.
 *  API Oficial (Meta)    → texto livre só dentro da janela de 24 h do
 *    cliente; fora dela, só modelo aprovado (os modelos são do PRO). Botões
 *    que não são de resposta viram linhas no texto.
 *
 * Erros do CRM tratados aqui: DEVICE_OFFLINE / INVALID_DEVICE_TOKEN marcam o
 * aparelho como desconectado; UNSUPPORTED_FEATURE nos botões cai para texto.
 * Limite local de envios por minuto (a API do CRM aceita 120/min por conta).
 *
 * Resultado: {sent, via, skipped, error, error_message, retry_after,
 * message_id, maybe_processed}. Use outcome() para saber o que fazer com uma
 * falha (tentar de novo, não repetir, desistir).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class Messenger {

	/** Margem abaixo do limite de 120/min da conta no CRM. */
	public const ACCOUNT_BUDGET_PER_MINUTE = 110;

	/** Limite do texto de mensagem com botões no WhatsApp. */
	public const INTERACTIVE_TEXT_MAX = 1024;

	/** Limite de um texto simples (o WhatsApp aceita até 4096). */
	public const TEXT_MAX = 4096;

	/** Erros em que nada foi enviado e tentar mais tarde resolve. */
	private const RETRYABLE = array( 'RATE_LIMITED', 'CONNECTION_ERROR', 'DEVICE_OFFLINE', 'SERVICE_UNAVAILABLE', 'PROVIDER_ERROR', 'INVALID_RESPONSE' );

	/**
	 * @param array<int, array{label:string, action:string}> $buttons
	 * @param array{track_id?:string, throttle?:bool, footer?:string, timeout?:int} $opts
	 *   track_id  identificador do envio no CRM (ex.: "order:12:customer")
	 *   throttle  aplica o limite local da conta (tarefas: true; ações do painel: false)
	 * @return array{sent:bool, via:?string, skipped:?string, error:?string, error_message:?string, retry_after:?int, message_id:?string, maybe_processed:bool}
	 */
	public static function send( string $phone, string $text, array $buttons = array(), array $opts = array() ): array {
		if ( ! Connection::hasDevice() ) {
			return self::skipped( 'no_device' );
		}

		$to = self::toE164( $phone );
		if ( null === $to ) {
			return self::skipped( 'invalid_phone' );
		}

		$text = trim( $text );
		if ( '' === $text ) {
			return self::skipped( 'empty' );
		}

		if ( ( $opts['throttle'] ?? true ) && ! RateLimiter::hit( 'crm:account-sends', self::ACCOUNT_BUDGET_PER_MINUTE, MINUTE_IN_SECONDS ) ) {
			return self::result( false, null, null, 'RATE_LIMITED', 'Limite local de envios por minuto.', 60 );
		}

		$crm   = Client::forDevice( (int) ( $opts['timeout'] ?? 15 ) );
		$extra = array();
		if ( ! empty( $opts['track_id'] ) ) {
			$extra['track_id'] = mb_substr( (string) $opts['track_id'], 0, 120 );
		}

		if ( Connection::isOfficial() ) {
			list( $text, $buttons ) = self::adaptForOfficial( $text, $buttons );
		}

		if ( ! empty( $buttons ) && mb_strlen( $text ) <= self::INTERACTIVE_TEXT_MAX ) {
			$footer = trim( (string) ( $opts['footer'] ?? '' ) );
			$r      = $crm->sendButtons( $to, $text, $buttons, '' !== $footer ? $extra + array( 'footer' => mb_substr( $footer, 0, 60 ) ) : $extra );
			if ( ! $r['success'] && 'UNSUPPORTED_FEATURE' === ( $r['error'] ?? '' ) ) {
				return self::finish( $crm->sendText( $to, self::limit( self::inlineButtons( $text, $buttons ) ), $extra ), 'text' );
			}
			return self::finish( $r, 'buttons' );
		}

		if ( ! empty( $buttons ) ) {
			$text = self::inlineButtons( $text, $buttons );
		}

		return self::finish( $crm->sendText( $to, self::limit( $text ), $extra ), 'text' );
	}

	/**
	 * DDI+DDD+número, só dígitos. Número brasileiro sem DDI (10/11 dígitos)
	 * ganha o 55. Null se não parecer telefone.
	 */
	public static function toE164( string $phone ): ?string {
		$d = ltrim( (string) preg_replace( '/\D/', '', $phone ), '0' );
		if ( in_array( strlen( $d ), array( 10, 11 ), true ) ) {
			$d = '55' . $d;
		}
		$len = strlen( $d );
		return ( $len >= 12 && $len <= 15 ) ? $d : null;
	}

	/**
	 * API Oficial só aceita botões de resposta: os outros viram linhas no texto.
	 *
	 * @return array{0:string, 1:array<int, array{label:string, action:string}>}
	 */
	public static function adaptForOfficial( string $text, array $buttons ): array {
		$reply = array();
		$lines = array();
		foreach ( $buttons as $b ) {
			$crm = Client::toCrmButton( $b );
			switch ( $crm['type'] ) {
				case 'url':
					$lines[] = $crm['title'] . ': ' . $crm['url'];
					break;
				case 'call':
					$lines[] = $crm['title'] . ': ' . $crm['phone'];
					break;
				case 'copy':
					$lines[] = $crm['title'] . ': ' . $crm['code'];
					break;
				default:
					$reply[] = $b;
			}
		}

		if ( ! empty( $lines ) ) {
			$text = rtrim( $text ) . "\n\n" . implode( "\n", $lines );
		}

		return array( $text, $reply );
	}

	/**
	 * O que fazer com um envio que não saiu:
	 *  - 'retry'   nada foi enviado; tentar mais tarde resolve (limite, conexão, aparelho offline);
	 *  - 'unknown' pode ter sido enviado (tempo esgotado, erro 500): não repetir sozinho;
	 *  - 'final'   recusado (número inválido, conta sem permissão...): tentar de novo não adianta.
	 */
	public static function outcome( array $result ): string {
		if ( ! empty( $result['sent'] ) ) {
			return 'sent';
		}
		if ( ! empty( $result['skipped'] ) ) {
			return 'final';
		}
		if ( ! empty( $result['maybe_processed'] ) ) {
			return 'unknown';
		}
		return in_array( (string) ( $result['error'] ?? '' ), self::RETRYABLE, true ) ? 'retry' : 'final';
	}

	/** Mensagem curta, em português, para o histórico de envios. */
	public static function describe( array $result ): string {
		$code = (string) ( $result['skipped'] ?? $result['error'] ?? '' );
		switch ( $code ) {
			case 'no_device':
				return 'O WhatsApp da loja não está conectado.';
			case 'invalid_phone':
				return 'Número de WhatsApp inválido.';
			case 'empty':
				return 'Mensagem vazia.';
			case 'NOT_CONFIGURED':
				return 'A conta do ' . Client::NAME . ' não está conectada.';
			case 'DEVICE_OFFLINE':
				return 'O WhatsApp da loja está desconectado do celular.';
			case 'INVALID_DEVICE_TOKEN':
				return 'O aparelho não existe mais no ' . Client::NAME . '. Conecte o WhatsApp de novo.';
			case 'UNAUTHENTICATED':
			case 'INVALID_TOKEN':
			case 'UNAUTHORIZED':
				return 'O ' . Client::NAME . ' recusou o token da conta. Cole um token novo.';
			case 'RATE_LIMITED':
				return 'Muitos envios agora; vamos tentar de novo em instantes.';
			case 'CONNECTION_ERROR':
				return (string) ( $result['error_message'] ?? 'Sem resposta do ' . Client::NAME . '.' );
			case 'FEATURE_NOT_IN_PLAN':
			case 'PLAN_REQUIRED':
			case 'API_NOT_AVAILABLE_FOR_PLAN':
				return 'O plano da conta no ' . Client::NAME . ' não inclui este recurso.';
			case 'OFFICIAL_TEMPLATE_REQUIRED':
			case 'TEMPLATE_REQUIRED':
			case 'OUTSIDE_WINDOW':
			case 'WINDOW_CLOSED':
				return 'API Oficial: fora da janela de 24 h só vão modelos aprovados (recurso do PRO).';
		}
		$message = trim( (string) ( $result['error_message'] ?? '' ) );
		return '' !== $message ? mb_substr( $message, 0, 250 ) : 'Não foi possível enviar.';
	}

	// ── Internos ────────────────────────────────────────────────────────────

	private static function inlineButtons( string $text, array $buttons ): string {
		list( $text ) = self::adaptForOfficial( $text, $buttons );
		return $text;
	}

	private static function limit( string $text ): string {
		return mb_strlen( $text ) > self::TEXT_MAX ? rtrim( mb_substr( $text, 0, self::TEXT_MAX - 1 ) ) . '…' : $text;
	}

	private static function finish( array $r, string $via ): array {
		if ( $r['success'] ) {
			$data = is_array( $r['data'] ) ? $r['data'] : array();
			$id   = $data['message_id'] ?? $data['id'] ?? null;
			return self::result( true, $via, null, null, null, null, is_scalar( $id ) ? mb_substr( (string) $id, 0, 120 ) : null, true );
		}

		$code = (string) ( $r['error'] ?? 'PROVIDER_ERROR' );

		if ( 'DEVICE_OFFLINE' === $code ) {
			Connection::markStatus( 'disconnected' );
		} elseif ( 'INVALID_DEVICE_TOKEN' === $code ) {
			Connection::markStatus( 'disconnected' );
		} elseif ( 401 === (int) $r['status'] && in_array( $code, array( 'UNAUTHENTICATED', 'INVALID_TOKEN', 'UNAUTHORIZED' ), true ) ) {
			Connection::markStatus( 'invalid' );
		}

		// 503 sem código próprio: indisponível, nada foi processado.
		if ( 503 === (int) $r['status'] && 'PROVIDER_ERROR' === $code ) {
			$code = 'SERVICE_UNAVAILABLE';
		}

		return self::result( false, $via, null, $code, $r['error_message'] ?? null, $r['retry_after'] ?? null, null, (bool) ( $r['maybe_processed'] ?? false ) );
	}

	private static function skipped( string $reason ): array {
		return self::result( false, null, $reason );
	}

	private static function result( bool $sent, ?string $via, ?string $skipped, ?string $error = null, ?string $message = null, ?int $retryAfter = null, ?string $messageId = null, bool $maybeProcessed = false ): array {
		return array(
			'sent'            => $sent,
			'via'             => $via,
			'skipped'         => $skipped,
			'error'           => $error,
			'error_message'   => $message,
			'retry_after'     => $retryAfter,
			'message_id'      => $messageId,
			'maybe_processed' => $maybeProcessed,
		);
	}
}
