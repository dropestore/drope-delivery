<?php
/**
 * Cliente da API do Drope CRM (https://dropecrm.com), o provedor de WhatsApp
 * do DROPE Delivery. Porte do DropeCrmClient do SaaS.
 *
 * O CRM cuida dos dois tipos de número:
 *   - API própria (conectada por QR Code ou código de pareamento) → "own"
 *   - API Oficial (Meta Cloud API)                                → "official"
 *
 * Uso:
 *   $crm = Client::make();                              // conta (aparelhos, recursos)
 *   $crm->withDevice( $deviceToken )->sendText( $phone, $text );  // aparelho (mensagens)
 *
 * Toda chamada devolve o mesmo formato:
 *   ['success' => bool, 'data' => mixed, 'status' => int, 'error' => ?string,
 *    'error_message' => ?string, 'retry_after' => ?int, 'meta' => array,
 *    'maybe_processed' => bool]
 *
 * success = true SÓ com HTTP 2xx e `success: true` no envelope do CRM.
 * maybe_processed = a chamada falhou, mas pode ter sido feita do outro lado
 * (tempo esgotado esperando a resposta, erro 500/502/504). Quem manda
 * mensagem não repete nesse caso: o cliente receberia duas vezes.
 *
 * Novas tentativas (proteção contra mensagem em dobro):
 *   - GET/PUT/DELETE repetem uma vez em falha de conexão ou 5xx.
 *   - POST nunca repete sozinho; só o 429 (o CRM garante que nada foi
 *     processado), uma vez, se a espera for curta.
 *
 * O token nunca vai para log nem para mensagem de erro.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Settings;
use DropeDelivery\Support\Http;

defined( 'ABSPATH' ) || exit;

final class Client {

	public const DEFAULT_BASE_URL = 'https://dropecrm.com';

	/** Nome do produto nos textos. */
	public const NAME = 'Drope CRM';

	/** Eventos do webhook que o plugin grátis usa (o PRO acrescenta os de mensagem). */
	public const WEBHOOK_EVENTS = array( 'connection', 'qr' );

	/** Espera máxima (s) feita na hora num 429 antes de devolver o erro. */
	private const INLINE_RATE_LIMIT_WAIT = 2;

	private string $baseUrl;
	private string $token;
	private ?string $deviceToken = null;
	private int $timeout;

	public function __construct( ?string $token = null, ?string $baseUrl = null, int $timeout = 8 ) {
		$this->token   = trim( null === $token ? Settings::secret( 'crm_token' ) : $token );
		$this->baseUrl = null === $baseUrl ? self::baseUrl() : rtrim( $baseUrl, '/' );
		$this->timeout = max( 2, min( 30, $timeout ) );
	}

	/** Cliente com o token salvo da loja. */
	public static function make( int $timeout = 8 ): self {
		return new self( null, null, $timeout );
	}

	/** Cliente já com o token do aparelho da loja (mensagens). */
	public static function forDevice( int $timeout = 8 ): self {
		return self::make( $timeout )->withDevice( Settings::secret( 'crm_device_token' ) );
	}

	/** A loja já colou o token da conta do Drope CRM? */
	public static function isConfigured(): bool {
		return Settings::hasSecret( 'crm_token' );
	}

	/**
	 * Endereço da API. Para testes ou ambiente próprio, defina
	 * DROPE_DELIVERY_CRM_URL no wp-config.php ou use o filtro. Só https.
	 */
	public static function baseUrl(): string {
		$url = defined( 'DROPE_DELIVERY_CRM_URL' ) ? (string) DROPE_DELIVERY_CRM_URL : self::DEFAULT_BASE_URL;

		/**
		 * Endereço da API do Drope CRM.
		 *
		 * @param string $url
		 */
		$url = (string) apply_filters( 'drope_delivery_crm_base_url', $url );
		$url = rtrim( trim( $url ), '/' );

		return str_starts_with( $url, 'https://' ) ? $url : self::DEFAULT_BASE_URL;
	}

	/** Cópia desta instância com o X-Device-Token (mensagens, contatos do aparelho). */
	public function withDevice( string $deviceToken ): self {
		$clone              = clone $this;
		$clone->deviceToken = trim( $deviceToken );
		return $clone;
	}

	public function withTimeout( int $seconds ): self {
		$clone          = clone $this;
		$clone->timeout = max( 2, min( 30, $seconds ) );
		return $clone;
	}

	// ── Conexão e descoberta ────────────────────────────────────────────────

	public function ping(): array {
		return $this->request( 'GET', '/api/ping' );
	}

	/**
	 * GET /api/capabilities: aparelhos da conta com provider_type
	 * (official|own), status, caps, features e plano.
	 */
	public function capabilities(): array {
		return $this->request( 'GET', '/api/capabilities' );
	}

	/**
	 * Resumo de UM aparelho tirado de /api/capabilities. Null se o aparelho
	 * não estiver na conta (ou o CRM não respondeu).
	 *
	 * @return array{provider_type:string, status:?string, connected:bool, phone:?string, caps:array, features:array, checked_at:string}|null
	 */
	public function deviceCapabilities( int $deviceId ): ?array {
		$r = $this->capabilities();
		if ( ! $r['success'] || ! is_array( $r['data'] ) ) {
			return null;
		}

		foreach ( (array) ( $r['data']['devices'] ?? array() ) as $device ) {
			if ( ! is_array( $device ) || (int) ( $device['id'] ?? 0 ) !== $deviceId ) {
				continue;
			}

			$type = (string) ( $device['provider_type'] ?? '' );
			$caps = array_values( array_filter( (array) ( $device['caps'] ?? array() ), 'is_string' ) );

			return array(
				'provider_type' => in_array( $type, array( 'official', 'own' ), true )
					? $type
					: ( in_array( 'official', $caps, true ) ? 'official' : 'own' ),
				'status'        => isset( $device['status'] ) ? (string) $device['status'] : null,
				'connected'     => (bool) ( $device['connected'] ?? false ),
				'phone'         => isset( $device['phone'] ) ? preg_replace( '/\D/', '', (string) $device['phone'] ) : null,
				'caps'          => $caps,
				'features'      => array_values( array_filter( (array) ( $device['features'] ?? array() ), 'is_string' ) ),
				'checked_at'    => gmdate( 'c' ),
			);
		}

		return null;
	}

	// ── Aparelhos ───────────────────────────────────────────────────────────

	public function listDevices(): array {
		return $this->request( 'GET', '/api/devices' );
	}

	public function getDevice( int $deviceId ): array {
		return $this->request( 'GET', '/api/devices/' . $deviceId );
	}

	/**
	 * POST /api/devices: só API própria (os da API Oficial são cadastrados no
	 * painel do CRM e vinculados aqui pelo token). Com telefone, o CRM já
	 * devolve o código de pareamento.
	 */
	public function createDevice( string $name, ?string $phone = null ): array {
		$body = array( 'name' => $name );
		if ( $phone ) {
			$body['phone'] = $phone;
		}
		return $this->request( 'POST', '/api/devices', $body );
	}

	/**
	 * POST /api/devices/{id}/connect: QR Code novo (~40 s) e, com telefone
	 * (DDI+DDD, só dígitos), o código de pareamento para conectar sem câmera.
	 */
	public function connectDevice( int $deviceId, ?string $phone = null ): array {
		$body = array();
		if ( $phone ) {
			$body['phone'] = $phone;
		}
		return $this->request( 'POST', '/api/devices/' . $deviceId . '/connect', $body );
	}

	public function deleteDevice( int $deviceId ): array {
		return $this->request( 'DELETE', '/api/devices/' . $deviceId );
	}

	/** GET /api/devices/me: o aparelho do X-Device-Token (use withDevice()). */
	public function getMyDevice(): array {
		return $this->request( 'GET', '/api/devices/me' );
	}

	// ── Webhook do aparelho ─────────────────────────────────────────────────

	public function getDeviceWebhook( int $deviceId ): array {
		return $this->request( 'GET', '/api/devices/' . $deviceId . '/webhook' );
	}

	/**
	 * Cria/atualiza o webhook. Na primeira vez o segredo HMAC vem em
	 * data.webhook.secret (só nessa resposta). Para trocar: DELETE + PUT.
	 *
	 * @param string[] $events
	 */
	public function putDeviceWebhook( int $deviceId, string $url, array $events = self::WEBHOOK_EVENTS, bool $active = true ): array {
		return $this->request(
			'PUT',
			'/api/devices/' . $deviceId . '/webhook',
			array(
				'url'    => $url,
				'events' => array_values( array_unique( array_map( 'strval', $events ) ) ),
				'active' => $active,
			)
		);
	}

	public function deleteDeviceWebhook( int $deviceId ): array {
		return $this->request( 'DELETE', '/api/devices/' . $deviceId . '/webhook' );
	}

	/** POST /api/devices/{id}/webhook/test: o CRM manda um evento de teste assinado. */
	public function testDeviceWebhook( int $deviceId, string $event = 'connection' ): array {
		return $this->request( 'POST', '/api/devices/' . $deviceId . '/webhook/test', array( 'event' => $event ) );
	}

	/** Últimas entregas do webhook (diagnóstico). */
	public function getWebhookDeliveries( int $deviceId, int $limit = 20 ): array {
		$limit = max( 1, min( 100, $limit ) );
		return $this->request( 'GET', '/api/devices/' . $deviceId . '/webhook/deliveries?limit=' . $limit );
	}

	// ── Mensagens (precisam do aparelho) ────────────────────────────────────

	/**
	 * POST /api/messages/text.
	 *
	 * @param array<string, mixed> $options track_id, linkPreview, delay…
	 */
	public function sendText( string $to, string $text, array $options = array() ): array {
		return $this->request(
			'POST',
			'/api/messages/text',
			array_merge(
				$options,
				array(
					'to'   => $to,
					'text' => $text,
				)
			)
		);
	}

	/** POST /api/messages/media. type: image|video|audio|document. */
	public function sendMedia( string $to, string $type, string $url, ?string $caption = null, ?string $filename = null, array $options = array() ): array {
		$payload = array(
			'to'   => $to,
			'type' => $type,
			'url'  => $url,
		);
		if ( null !== $caption ) {
			$payload['caption'] = $caption;
		}
		if ( null !== $filename ) {
			$payload['filename'] = $filename;
		}
		return $this->request( 'POST', '/api/messages/media', array_merge( $options, $payload ) );
	}

	/**
	 * POST /api/messages/buttons (1 a 3 botões). Aceita {label, action} (ação:
	 * URL, "call:+55…", "copy:…" ou texto de resposta) ou o formato do CRM.
	 *
	 * @param array<int, array<string, string>|string> $buttons
	 * @param array<string, mixed>                     $options footer, track_id…
	 */
	public function sendButtons( string $to, string $text, array $buttons, array $options = array() ): array {
		return $this->request(
			'POST',
			'/api/messages/buttons',
			array_merge(
				$options,
				array(
					'to'      => $to,
					'text'    => $text,
					'buttons' => array_values( array_map( array( self::class, 'toCrmButton' ), array_slice( $buttons, 0, 3 ) ) ),
				)
			)
		);
	}

	/**
	 * POST /api/messages/template: só API Oficial. Variáveis na ordem ({{1}}, {{2}}…).
	 *
	 * @param string|int $template nome ou id do modelo aprovado
	 * @param string[]   $variables
	 */
	public function sendTemplate( string $to, $template, array $variables = array(), array $options = array() ): array {
		$payload = array( 'to' => $to );
		if ( is_int( $template ) || ctype_digit( (string) $template ) ) {
			$payload['template_id'] = (int) $template;
		} else {
			$payload['template_name'] = (string) $template;
		}
		if ( ! empty( $variables ) ) {
			$payload['variables'] = array_values( array_map( 'strval', $variables ) );
		}
		return $this->request( 'POST', '/api/messages/template', array_merge( $options, $payload ) );
	}

	/**
	 * Botão no formato do CRM.
	 *
	 * @param array<string, mixed>|string $button
	 * @return array<string, string>
	 */
	public static function toCrmButton( $button ): array {
		if ( is_string( $button ) ) {
			return array(
				'type'  => 'reply',
				'title' => mb_substr( trim( $button ), 0, 20 ),
			);
		}

		if ( isset( $button['type'], $button['title'] ) ) {
			return array_map( 'strval', $button ); // já no formato do CRM.
		}

		$title  = mb_substr( trim( (string) ( $button['label'] ?? $button['title'] ?? 'Opção' ) ), 0, 20 );
		$action = trim( (string) ( $button['action'] ?? '' ) );

		if ( preg_match( '#^https?://#i', $action ) ) {
			return array(
				'type'  => 'url',
				'title' => $title,
				'url'   => $action,
			);
		}
		if ( str_starts_with( $action, 'call:' ) ) {
			return array(
				'type'  => 'call',
				'title' => $title,
				'phone' => (string) preg_replace( '/[^\d+]/', '', substr( $action, 5 ) ),
			);
		}
		if ( str_starts_with( $action, 'copy:' ) ) {
			return array(
				'type'  => 'copy',
				'title' => $title,
				'code'  => substr( $action, 5 ),
			);
		}

		return array(
			'type'  => 'reply',
			'title' => $title,
		);
	}

	// ── Contatos ────────────────────────────────────────────────────────────

	/**
	 * POST /api/contacts: cria ou completa um contato (201 criado / 200 já
	 * existia). Repetir é seguro. O aparelho vai no corpo.
	 *
	 * @param array<string, string> $fields campos personalizados {"Campo": "valor"}
	 */
	public function upsertContact( int $deviceId, string $phone, ?string $name = null, ?string $email = null, array $fields = array() ): array {
		$body = array(
			'device_id' => $deviceId,
			'phone'     => $phone,
		);
		if ( $name ) {
			$body['name'] = mb_substr( $name, 0, 120 );
		}
		if ( $email ) {
			$body['email'] = $email;
		}
		if ( ! empty( $fields ) ) {
			$body['fields'] = $fields;
		}
		return $this->request( 'POST', '/api/contacts', $body );
	}

	// ── Assinatura dos webhooks do CRM ──────────────────────────────────────

	/**
	 * Confere um webhook do CRM. Prefere o X-Drope-Signature-V2
	 * ("t=<unix>,v1=<hex>" = HMAC de "t.corpo", com janela anti-replay); sem
	 * ele, o X-Drope-Signature ("sha256=<hex>" do corpo) + X-Drope-Timestamp.
	 * Sempre sobre o corpo CRU e com hash_equals.
	 */
	public static function verifyWebhook( string $rawBody, ?string $signatureV2, ?string $signatureV1, ?string $timestamp, string $secret, int $skew = 300 ): bool {
		if ( '' === $secret ) {
			return false;
		}

		$signatureV2 = trim( (string) $signatureV2 );
		if ( '' !== $signatureV2 ) {
			$parts = array();
			foreach ( explode( ',', $signatureV2 ) as $pair ) {
				$kv              = array_pad( explode( '=', trim( $pair ), 2 ), 2, '' );
				$parts[ $kv[0] ] = $kv[1];
			}
			$t  = (string) ( $parts['t'] ?? '' );
			$v1 = (string) ( $parts['v1'] ?? '' );
			if ( '' === $t || ! ctype_digit( $t ) || '' === $v1 ) {
				return false;
			}
			if ( $skew > 0 && abs( time() - (int) $t ) > $skew ) {
				return false;
			}
			return hash_equals( hash_hmac( 'sha256', $t . '.' . $rawBody, $secret ), strtolower( $v1 ) );
		}

		if ( ! self::verifySignature( $rawBody, (string) $signatureV1, $secret ) ) {
			return false;
		}

		// O V1 não assina a hora: exige o X-Drope-Timestamp dentro da janela.
		$ts = (int) $timestamp;
		if ( $ts > 9999999999 ) {
			$ts = (int) floor( $ts / 1000 ); // veio em milissegundos.
		}
		return ! ( $skew > 0 && ( $ts <= 0 || abs( time() - $ts ) > $skew ) );
	}

	/** X-Drope-Signature: sha256=HEX(HMAC_SHA256(segredo, corpo)). */
	public static function verifySignature( string $rawBody, string $signatureHeader, string $secret ): bool {
		if ( '' === $secret || ! str_starts_with( $signatureHeader, 'sha256=' ) ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $rawBody, $secret ), strtolower( substr( $signatureHeader, 7 ) ) );
	}

	// ── Encanamento ─────────────────────────────────────────────────────────

	/**
	 * Chamada crua à API (o PRO usa para os endpoints de campanhas etc.).
	 *
	 * @param array{retry?:int, timeout?:int, headers?:array<string,string>} $options
	 * @return array{success:bool, data:mixed, status:int, error:?string, error_message:?string, retry_after:?int, meta:array, maybe_processed:bool}
	 */
	public function request( string $method, string $path, array $body = array(), array $options = array() ): array {
		$method = strtoupper( $method );

		if ( '' === $this->token ) {
			return self::failure( 0, 'NOT_CONFIGURED', 'Conecte a conta do ' . self::NAME . ' antes (cole o token da API na tela do WhatsApp).' );
		}

		$url     = $this->baseUrl . '/' . ltrim( $path, '/' );
		$retries = 'POST' === $method ? 0 : max( 0, min( 2, (int) ( $options['retry'] ?? 1 ) ) );
		$timeout = max( 2, min( 30, (int) ( $options['timeout'] ?? $this->timeout ) ) );

		$headers = array_merge(
			array(
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $this->token,
				'User-Agent'    => 'DropeDelivery-WordPress/' . ( defined( 'DROPE_DELIVERY_VERSION' ) ? DROPE_DELIVERY_VERSION : '3' ),
			),
			(array) ( $options['headers'] ?? array() )
		);
		if ( null !== $this->deviceToken && '' !== $this->deviceToken ) {
			$headers['X-Device-Token'] = $this->deviceToken;
		}

		$httpOptions = array(
			'headers' => $headers,
			'timeout' => $timeout,
		);
		if ( 'GET' !== $method ) {
			$httpOptions['json'] = empty( $body ) ? new \stdClass() : $body;
		}

		$rateLimitRetried = false;
		$attempt          = 0;

		while ( true ) {
			$raw    = Http::request( $method, $url, $httpOptions );
			$result = $this->normalize( $raw );

			// 429: o CRM garante que nada foi processado → repete 1x se a espera for curta.
			if ( 'RATE_LIMITED' === $result['error'] && ! $rateLimitRetried
				&& ( $result['retry_after'] ?? 99 ) <= self::INLINE_RATE_LIMIT_WAIT ) {
				$rateLimitRetried = true;
				sleep( max( 1, (int) $result['retry_after'] ) );
				continue;
			}

			// GET/PUT/DELETE são idempotentes: repete em falha de conexão e 5xx.
			$transient = ! $result['success'] && ( 0 === $result['status'] || $result['status'] >= 500 );
			if ( $transient && $attempt < $retries ) {
				++$attempt;
				usleep( 300000 );
				continue;
			}

			if ( ! $result['success'] ) {
				self::log( $method, $path, $result );
			}

			return $result;
		}
	}

	/**
	 * Padroniza o envelope do CRM ({success, data, error?, message?}).
	 *
	 * @param array{ok:bool, status:int, json:mixed, body:string, headers:array, error:string} $raw
	 */
	private function normalize( array $raw ): array {
		$status = (int) $raw['status'];

		if ( 0 === $status ) {
			$safe = self::isConnectError( (string) $raw['error'] );
			return self::failure(
				0,
				'CONNECTION_ERROR',
				$safe
					? 'Não foi possível falar com o ' . self::NAME . '. Tente novamente em instantes.'
					: 'O ' . self::NAME . ' demorou para responder. Tente novamente em instantes.',
				null,
				array(),
				! $safe
			);
		}

		$json = $raw['json'];

		if ( ! is_array( $json ) ) {
			return self::failure(
				$status,
				429 === $status ? 'RATE_LIMITED' : 'INVALID_RESPONSE',
				'Resposta inválida do ' . self::NAME . ' (HTTP ' . $status . ').',
				$this->retryAfter( $raw, array() ),
				array(),
				self::uncertainStatus( $status )
			);
		}

		if ( true === ( $json['success'] ?? false ) && $raw['ok'] ) {
			return array(
				'success'         => true,
				'data'            => $json['data'] ?? null,
				'status'          => $status,
				'error'           => null,
				'error_message'   => null,
				'retry_after'     => null,
				'meta'            => array_diff_key( $json, array_flip( array( 'success', 'data' ) ) ),
				'maybe_processed' => true,
			);
		}

		$code = (string) ( $json['error'] ?? ( 429 === $status ? 'RATE_LIMITED' : 'PROVIDER_ERROR' ) );
		$code = substr( (string) preg_replace( '/[^A-Z0-9_]/', '', strtoupper( $code ) ), 0, 60 );
		$code = '' !== $code ? $code : 'PROVIDER_ERROR';

		return array(
			'success'         => false,
			'data'            => $json['data'] ?? null,
			'status'          => $status,
			'error'           => $code,
			'error_message'   => $this->scrub( (string) ( $json['message'] ?? $code ) ),
			'retry_after'     => $this->retryAfter( $raw, $json ),
			'meta'            => array_diff_key( $json, array_flip( array( 'success', 'data', 'error', 'message' ) ) ),
			'maybe_processed' => self::uncertainStatus( $status ),
		);
	}

	/** 500/502/504 (ou 2xx sem envelope): o CRM pode ter feito. 429, 503 e 4xx: não fez. */
	private static function uncertainStatus( int $status ): bool {
		if ( 429 === $status || 503 === $status ) {
			return false;
		}
		return $status >= 500 || ( $status >= 200 && $status < 300 );
	}

	/**
	 * Falha antes de a chamada chegar ao CRM (DNS, conexão recusada, TLS, tempo
	 * esgotado para conectar)? Aí repetir é seguro. Tempo esgotado esperando a
	 * resposta ou conexão cortada no meio: o CRM pode ter recebido.
	 */
	public static function isConnectError( string $error ): bool {
		$e = strtolower( $error );
		if ( preg_match( '/curl error (\d+)/', $e, $m ) ) {
			$code = (int) $m[1];
			if ( 28 === $code ) {
				// "Connection timed out" / "Resolving timed out": nem conectou.
				// "Operation timed out ... bytes received": a chamada já tinha ido.
				return str_contains( $e, 'connection timed out' ) || str_contains( $e, 'resolving timed out' );
			}
			return in_array( $code, array( 1, 3, 5, 6, 7, 35, 45, 51, 53, 58, 59, 60, 77, 83, 90, 91 ), true );
		}
		foreach ( array( 'could not resolve', 'failed to connect', 'connection refused', 'name or service not known', 'ssl', 'certificate', 'a valid url was not provided', 'host is not allowed' ) as $needle ) {
			if ( str_contains( $e, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	private function retryAfter( array $raw, array $json ): ?int {
		$value = $json['retry_after'] ?? null;
		if ( null === $value ) {
			foreach ( (array) ( $raw['headers'] ?? array() ) as $name => $header ) {
				if ( 'retry-after' === strtolower( (string) $name ) ) {
					$value = is_array( $header ) ? reset( $header ) : $header;
				}
			}
		}
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return 429 === (int) $raw['status'] ? 5 : null;
		}
		return max( 1, min( 3600, (int) ceil( (float) $value ) ) );
	}

	/** Tira o token de qualquer texto que volte do CRM. */
	private function scrub( string $text ): string {
		foreach ( array( $this->token, (string) $this->deviceToken ) as $secret ) {
			if ( strlen( $secret ) >= 6 ) {
				$text = str_replace( $secret, '••••', $text );
			}
		}
		return mb_substr( wp_strip_all_tags( $text ), 0, 300 );
	}

	/**
	 * @return array{success:bool, data:mixed, status:int, error:string, error_message:string, retry_after:?int, meta:array, maybe_processed:bool}
	 */
	public static function failure( int $status, string $code, string $message, ?int $retryAfter = null, array $meta = array(), bool $maybeProcessed = false ): array {
		return array(
			'success'         => false,
			'data'            => null,
			'status'          => $status,
			'error'           => $code,
			'error_message'   => $message,
			'retry_after'     => $retryAfter,
			'meta'            => $meta,
			'maybe_processed' => $maybeProcessed,
		);
	}

	/** Só com WP_DEBUG: método, caminho e código (sem token, sem telefone, sem corpo). */
	private static function log( string $method, string $path, array $result ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}
		$path = (string) preg_replace( '/\?.*$/', '', $path );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( '[DROPE Delivery] Drope CRM %s %s: %d %s', $method, $path, (int) $result['status'], (string) $result['error'] ) );
	}
}
