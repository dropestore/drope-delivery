<?php
/**
 * Conta e aparelho do WhatsApp no Drope CRM (o que a tela do WhatsApp faz):
 * conectar a conta (token da API), criar o aparelho e mostrar o QR Code ou o
 * código de pareamento, vincular um aparelho que já existe (API Oficial),
 * desconectar e cadastrar o webhook deste site.
 *
 * Porte do Dashboard\WhatsAppController do SaaS; aqui cada loja usa a
 * própria conta do CRM (no SaaS a conta era da plataforma).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Settings;
use DropeDelivery\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class Device {

	private const SNAPSHOT_KEY = 'drope_delivery_crm_device';
	private const PAIRING_KEY  = 'drope_delivery_crm_pairing';
	private const WEBHOOK_KEY  = 'drope_delivery_crm_webhook';

	/** Conectado: lê o CRM no máximo a cada 30 s. Pareando: sempre ao vivo. */
	private const SNAPSHOT_SECONDS = 30;

	/** QR/código pedidos agora (o CRM troca o QR a cada ~40 s). */
	private const PAIRING_SECONDS = 45;

	private const WEBHOOK_SECONDS = 60;

	/** Tipo de API e recursos do aparelho: relidos a cada 12 h. */
	private const CAPABILITIES_TTL = 43200;

	private const AUTH_ERRORS = array( 'UNAUTHENTICATED', 'INVALID_TOKEN', 'UNAUTHORIZED', 'TOKEN_EXPIRED', 'TOKEN_REVOKED' );

	// ── Conta ───────────────────────────────────────────────────────────────

	/**
	 * Confere o token da API no CRM (GET /api/ping) e guarda cifrado.
	 *
	 * @return array{ok:bool, type:string, message:string}
	 */
	public static function connectAccount( string $token ): array {
		$token = trim( $token );
		if ( strlen( $token ) < 20 || strlen( $token ) > 500 || preg_match( '/\s/', $token ) ) {
			return self::fail( 'Token inválido. Copie o token da API no ' . Client::NAME . ' e cole aqui, inteiro.' );
		}
		if ( ! RateLimiter::hit( 'crm-account:' . get_current_user_id(), 10, 10 * MINUTE_IN_SECONDS ) ) {
			return self::fail( 'Muitas tentativas. Aguarde alguns minutos e tente de novo.' );
		}

		$r = ( new Client( $token, null, 10 ) )->ping();
		if ( ! $r['success'] ) {
			if ( 401 === (int) $r['status'] || in_array( (string) $r['error'], self::AUTH_ERRORS, true ) ) {
				return self::fail( 'O ' . Client::NAME . ' recusou este token. Confira se copiou o token inteiro, em Chaves de API no ' . Client::NAME . '.' );
			}
			return self::fail( self::errorMessage( $r, 'Não foi possível conferir o token' ) );
		}

		$client     = is_array( $r['data'] ) && is_array( $r['data']['client'] ?? null ) ? $r['data']['client'] : array();
		$name       = mb_substr( trim( wp_strip_all_tags( (string) ( $client['name'] ?? '' ) ) ), 0, 120 );
		$firstTime  = ! Connection::hasAccount();
		$wasInvalid = Connection::isInvalid();

		Settings::setSecret( 'crm_token', $token );
		Connection::update(
			array(
				'account_name'       => $name,
				'account_checked_at' => gmdate( 'c' ),
			)
		);
		if ( $wasInvalid ) {
			Connection::update(
				array(
					'status'    => null,
					'status_ms' => 0,
				)
			);
		}
		if ( $firstTime && ! Connection::hasDevice() ) {
			Settings::update( array( 'crm_enabled' => true ) );
		}
		self::forgetSnapshot();

		return self::ok(
			'Conta do ' . Client::NAME . ' conectada' . ( '' !== $name ? ' (' . $name . ')' : '' ) . '.'
			. ( Connection::hasDevice() ? '' : ' Agora conecte o WhatsApp da loja.' )
		);
	}

	/** Desliga a conta: tira o webhook, apaga o aparelho criado aqui e esquece os tokens. */
	public static function disconnectAccount(): array {
		if ( Connection::deviceId() > 0 ) {
			self::remove();
		}
		Contacts::stopBackfill();
		Connection::forgetAll();
		self::forgetSnapshot();
		return self::ok( 'Conta do ' . Client::NAME . ' desconectada desta loja.' );
	}

	// ── Aparelho ────────────────────────────────────────────────────────────

	/**
	 * Cria um aparelho de API própria. Com telefone, o CRM já devolve o
	 * código de pareamento (conectar sem escanear o QR).
	 */
	public static function create( string $phoneRaw = '' ): array {
		if ( ! Connection::hasAccount() ) {
			return self::fail( 'Conecte a conta do ' . Client::NAME . ' primeiro.' );
		}
		if ( Connection::deviceId() > 0 ) {
			return self::fail( 'Já existe um dispositivo nesta loja. Remova o atual antes de criar outro.' );
		}
		$phone = self::pairingPhone( $phoneRaw );
		if ( '' !== trim( $phoneRaw ) && null === $phone ) {
			return self::fail( 'Telefone inválido. Informe com DDD, ex.: (82) 99999-0000.' );
		}
		if ( ! RateLimiter::hit( 'crm-lock:create', 1, 30 ) ) {
			return self::fail( 'Já estamos criando o dispositivo. Aguarde alguns segundos.' );
		}

		try {
			$r = Client::make( 15 )->createDevice( self::deviceName(), $phone );
			if ( ! $r['success'] ) {
				return self::fail( self::errorMessage( $r, 'Erro ao criar dispositivo' ) );
			}

			$device = is_array( $r['data'] ) ? $r['data'] : array();
			if ( isset( $device['device'] ) && is_array( $device['device'] ) ) {
				$device = array_merge( $device['device'], array_diff_key( $device, array( 'device' => 1 ) ) );
			}
			$deviceId = (int) ( $device['id'] ?? 0 );
			$token    = (string) ( $device['token'] ?? '' );
			if ( $deviceId <= 0 || '' === $token ) {
				return self::fail( 'Resposta inválida do ' . Client::NAME . ' (faltam id ou token).' );
			}

			Settings::setSecret( 'crm_device_token', $token );
			Settings::setSecret( 'crm_webhook_secret', null );
			Settings::update( array( 'crm_device_id' => (string) $deviceId ) );
			Connection::update(
				array(
					'provider'     => 'own',
					'origin'       => 'created',
					'phone'        => '',
					'profile_name' => '',
					'features'     => array(),
					'checked_at'   => null,
					'status'       => null,
					'status_ms'    => 0,
				)
			);
			Connection::markStatus( 'connected' === ( $device['status'] ?? '' ) ? 'connected' : 'connecting' );

			self::refreshCapabilities( 'created' );
			$webhook = self::ensureWebhook();

			if ( ! empty( $device['pairing_code'] ) || ! empty( $device['qr_code'] ) ) {
				self::rememberPairing( $device['qr_code'] ?? null, $device['pairing_code'] ?? null );
			}
		} finally {
			RateLimiter::clear( 'crm-lock:create' );
		}

		$message = null !== $phone
			? 'Dispositivo criado! Use o código de pareamento ou escaneie o QR Code.'
			: 'Dispositivo criado! Escaneie o QR Code para conectar.';
		if ( ! $webhook && self::webhookReachable() ) {
			return self::warn( $message . ' O webhook não foi registrado: use "Reconfigurar" no painel.' );
		}
		return self::ok( $message );
	}

	/** QR Code novo (~40 s) e, com telefone, o código de pareamento. Só API própria. */
	public static function connect( string $phoneRaw = '' ): array {
		if ( ! Connection::hasDevice() ) {
			return self::fail( 'Crie um dispositivo antes de conectar.' );
		}
		if ( Connection::isOfficial() ) {
			return self::fail( 'Dispositivos da API Oficial são conectados no painel do ' . Client::NAME . '.' );
		}
		$phone = self::pairingPhone( $phoneRaw );
		if ( '' !== trim( $phoneRaw ) && null === $phone ) {
			return self::fail( 'Telefone inválido. Informe com DDD, ex.: (82) 99999-0000.' );
		}
		if ( ! RateLimiter::hit( 'crm-connect', 12, MINUTE_IN_SECONDS ) ) {
			return self::fail( 'Muitas tentativas. Aguarde um minuto e gere o QR Code de novo.' );
		}

		$r = Client::make( 15 )->connectDevice( Connection::deviceId(), $phone );
		if ( ! $r['success'] ) {
			return self::fail( self::errorMessage( $r, 'Não foi possível gerar o QR Code' ) );
		}

		$data = is_array( $r['data'] ) ? $r['data'] : array();
		self::rememberPairing( $data['qr_code'] ?? null, $data['pairing_code'] ?? null );
		Connection::markStatus( 'connecting' );

		return self::ok(
			null !== $phone && ! empty( $data['pairing_code'] )
				? 'Código de pareamento gerado. Digite-o no WhatsApp do celular.'
				: 'QR Code gerado. Escaneie em até 40 segundos.'
		);
	}

	/**
	 * Vincula um aparelho que JÁ existe no CRM pelo token dele (é o caminho da
	 * API Oficial e de quem já tem um número lá). O token prova a posse: o
	 * CRM só resolve aparelhos da mesma conta.
	 */
	public static function link( string $deviceToken ): array {
		$deviceToken = trim( $deviceToken );
		if ( strlen( $deviceToken ) < 20 || strlen( $deviceToken ) > 1000 || preg_match( '/\s/', $deviceToken ) ) {
			return self::fail( 'Token do dispositivo inválido. Copie o token no painel do ' . Client::NAME . '.' );
		}
		if ( ! Connection::hasAccount() ) {
			return self::fail( 'Conecte a conta do ' . Client::NAME . ' primeiro.' );
		}
		if ( Connection::deviceId() > 0 ) {
			return self::fail( 'Já existe um dispositivo vinculado. Remova o atual antes de vincular outro.' );
		}
		if ( ! RateLimiter::hit( 'crm-link:' . get_current_user_id(), 10, 10 * MINUTE_IN_SECONDS ) ) {
			return self::fail( 'Muitas tentativas. Aguarde alguns minutos e tente de novo.' );
		}

		$r = Client::make( 10 )->withDevice( $deviceToken )->getMyDevice();
		if ( ! $r['success'] ) {
			switch ( (string) $r['error'] ) {
				case 'INVALID_DEVICE_TOKEN':
					return self::fail( 'Token inválido ou o dispositivo não pertence à sua conta no ' . Client::NAME . '.' );
				case 'DEVICE_OFFLINE':
					return self::fail( 'O dispositivo está desconectado. Conecte-o no painel do ' . Client::NAME . ' e tente novamente.' );
			}
			return self::fail( self::errorMessage( $r, 'Falha ao validar o token' ) );
		}

		$data     = is_array( $r['data'] ) ? $r['data'] : array();
		$device   = is_array( $data['device'] ?? null ) ? $data['device'] : $data;
		$deviceId = (int) ( $device['id'] ?? 0 );
		if ( $deviceId <= 0 ) {
			return self::fail( 'Resposta inválida do ' . Client::NAME . '.' );
		}

		$providerRaw = strtolower( (string) ( $device['provider'] ?? '' ) );
		$official    = str_contains( $providerRaw, 'official' ) || str_contains( $providerRaw, 'meta' ) || str_contains( $providerRaw, 'cloud' );
		$connected   = (bool) ( $device['connected'] ?? false ) || 'connected' === ( $device['status'] ?? '' );

		Settings::setSecret( 'crm_device_token', $deviceToken );
		Settings::setSecret( 'crm_webhook_secret', null );
		Settings::update( array( 'crm_device_id' => (string) $deviceId ) );
		Connection::update(
			array(
				'provider'     => $official ? 'official' : 'own',
				'origin'       => 'linked',
				'phone'        => (string) preg_replace( '/\D/', '', (string) ( $device['profile_number'] ?? '' ) ),
				'profile_name' => mb_substr( wp_strip_all_tags( (string) ( $device['profile_name'] ?? '' ) ), 0, 120 ),
				'features'     => array(),
				'checked_at'   => null,
				'status'       => null,
				'status_ms'    => 0,
			)
		);
		Connection::markStatus( $connected ? 'connected' : 'connecting' );
		self::refreshCapabilities( 'linked' );

		// Reaponta o webhook para cá (troca o segredo: não sabemos o anterior).
		$webhook = self::ensureWebhook( true );

		$label   = Connection::isOfficial() ? 'API Oficial' : 'API própria';
		$name    = trim( (string) ( $device['profile_name'] ?? $device['name'] ?? '' ) );
		$message = sprintf( 'Dispositivo "%s" (%s) vinculado com sucesso.', '' !== $name ? mb_substr( wp_strip_all_tags( $name ), 0, 60 ) : 'dispositivo', $label );
		if ( ! $webhook && self::webhookReachable() ) {
			return self::warn( 'Dispositivo vinculado, mas o webhook não foi registrado. Use "Reconfigurar".' );
		}
		return self::ok( $message );
	}

	/**
	 * Desconecta o WhatsApp desta loja. Só apaga no CRM o aparelho que foi
	 * criado aqui; um aparelho vinculado (ex.: API Oficial) é só desvinculado.
	 */
	public static function remove(): array {
		$deviceId = Connection::deviceId();
		if ( $deviceId > 0 && Connection::hasAccount() ) {
			$crm = Client::make( 8 );
			// Melhor esforço: os dados locais são limpos de qualquer forma.
			$crm->deleteDeviceWebhook( $deviceId );
			if ( 'created' === Connection::get( 'origin', 'created' ) ) {
				$crm->deleteDevice( $deviceId );
			}
		}
		Contacts::stopBackfill();
		Connection::forgetDevice();
		self::forgetSnapshot();
		return self::ok( 'WhatsApp desconectado desta loja.' );
	}

	/** Força a releitura do aparelho, do tipo de API e da conta. */
	public static function refresh(): array {
		if ( ! Connection::hasAccount() ) {
			return self::fail( 'Conecte a conta do ' . Client::NAME . ' primeiro.' );
		}
		if ( Connection::isInvalid() ) {
			$r = Client::make( 8 )->ping();
			if ( ! $r['success'] ) {
				return self::fail( self::errorMessage( $r, 'O ' . Client::NAME . ' ainda recusa o token da conta' ) );
			}
			Connection::update(
				array(
					'status'    => null,
					'status_ms' => 0,
				)
			);
		}
		self::forgetSnapshot();
		if ( Connection::deviceId() > 0 ) {
			self::refreshCapabilities();
		}
		return self::ok( 'Status atualizado.' );
	}

	/**
	 * Estado do aparelho para a tela (formato do SaaS).
	 *
	 * @return array{status:string, profile:?array, qr:?string, pair:?string}
	 */
	public static function snapshot(): array {
		$empty = array(
			'status'  => 'not_connected',
			'profile' => null,
			'qr'      => null,
			'pair'    => null,
		);
		if ( ! Connection::hasAccount() || Connection::deviceId() <= 0 ) {
			return $empty;
		}
		if ( Connection::isInvalid() ) {
			return array_merge( $empty, array( 'status' => 'error' ) );
		}

		$cached = get_transient( self::SNAPSHOT_KEY );
		if ( is_array( $cached ) && isset( $cached['status'] ) ) {
			return $cached;
		}

		$r = Client::make( 8 )->getDevice( Connection::deviceId() );
		if ( ! $r['success'] ) {
			if ( 'NOT_FOUND' === $r['error'] || 404 === (int) $r['status'] ) {
				return array_merge( $empty, array( 'status' => 'missing' ) );
			}
			if ( 401 === (int) $r['status'] && in_array( (string) $r['error'], self::AUTH_ERRORS, true ) ) {
				Connection::markStatus( 'invalid' );
			}
			return array_merge( $empty, array( 'status' => 'error' ) );
		}

		$d = is_array( $r['data'] ) ? $r['data'] : array();
		if ( isset( $d['device'] ) && is_array( $d['device'] ) ) {
			$d = $d['device'];
		}
		$connected = (bool) ( $d['connected'] ?? false ) || 'connected' === ( $d['status'] ?? '' );
		$pairing   = get_transient( self::PAIRING_KEY );
		$pairing   = is_array( $pairing ) ? $pairing : array();
		$phone     = (string) preg_replace( '/\D/', '', (string) ( $d['profile_number'] ?? '' ) );
		$name      = mb_substr( trim( wp_strip_all_tags( (string) ( $d['profile_name'] ?? '' ) ) ), 0, 120 );

		$snapshot = array(
			'status'  => $connected ? 'connected' : 'waiting_scan',
			'profile' => array(
				'profileName'   => '' !== $name ? $name : null,
				'profilePicUrl' => self::safeImage( (string) ( $d['profile_picture'] ?? '' ), false ),
				'owner'         => '' !== $phone ? $phone : null,
			),
			'qr'      => $connected ? null : self::safeImage( (string) ( ( $d['qr_code'] ?? '' ) ?: ( $pairing['qr'] ?? '' ) ), true ),
			'pair'    => $connected ? null : self::safePair( (string) ( ( $d['pairing_code'] ?? '' ) ?: ( $pairing['pair'] ?? '' ) ) ),
		);

		// Espelha o estado (usado pelos envios e pelo resumo da tela).
		$status = $connected ? 'connected' : 'connecting';
		if ( Connection::get( 'status' ) !== $status ) {
			Connection::markStatus( $status );
		}
		$mirror = array();
		if ( '' !== $phone && Connection::get( 'phone' ) !== $phone ) {
			$mirror['phone'] = $phone;
		}
		if ( '' !== $name && Connection::get( 'profile_name' ) !== $name ) {
			$mirror['profile_name'] = $name;
		}
		if ( ! empty( $mirror ) ) {
			Connection::update( $mirror );
		}

		if ( $connected ) {
			delete_transient( self::PAIRING_KEY );
			set_transient( self::SNAPSHOT_KEY, $snapshot, self::SNAPSHOT_SECONDS );
			self::refreshCapabilitiesIfStale();
		}

		return $snapshot;
	}

	public static function forgetSnapshot(): void {
		delete_transient( self::SNAPSHOT_KEY );
		delete_transient( self::WEBHOOK_KEY );
	}

	// ── Webhook ─────────────────────────────────────────────────────────────

	/** O CRM consegue chamar este site? (filtro para túneis e testes). */
	public static function webhookReachable(): bool {
		/**
		 * Este site recebe chamadas do Drope CRM? (endereços locais não recebem)
		 *
		 * @param bool $reachable
		 */
		return (bool) apply_filters( 'drope_delivery_crm_webhook_reachable', Connection::webhookReachable() );
	}

	/**
	 * Garante o webhook do aparelho apontando para este site, com os eventos
	 * certos e um segredo conhecido. $rotate força DELETE + PUT (o CRM só
	 * mostra o segredo na criação).
	 */
	public static function ensureWebhook( bool $rotate = false ): bool {
		$deviceId = Connection::deviceId();
		if ( $deviceId <= 0 || ! Connection::hasAccount() || ! self::webhookReachable() ) {
			return false;
		}

		$crm    = Client::make( 10 );
		$url    = Connection::webhookUrl();
		$events = Webhook::events();

		if ( $rotate ) {
			$crm->deleteDeviceWebhook( $deviceId );
		}

		$put = static function () use ( $crm, $deviceId, $url, &$events ): array {
			$r = $crm->putDeviceWebhook( $deviceId, $url, $events );
			// Evento fora do plano → nada salvo; tenta só com o básico.
			if ( ! $r['success'] && 'FEATURE_NOT_IN_PLAN' === $r['error'] && $events !== Client::WEBHOOK_EVENTS ) {
				$events = Client::WEBHOOK_EVENTS;
				$r      = $crm->putDeviceWebhook( $deviceId, $url, $events );
			}
			return $r;
		};

		$r = $put();
		if ( ! $r['success'] ) {
			return false;
		}

		$secret = self::webhookSecret( $r );
		// Já existia e não sabemos o segredo: troca.
		if ( '' === $secret && ! Settings::hasSecret( 'crm_webhook_secret' ) ) {
			$crm->deleteDeviceWebhook( $deviceId );
			$r      = $put();
			$secret = $r['success'] ? self::webhookSecret( $r ) : '';
		}
		if ( '' !== $secret ) {
			Settings::setSecret( 'crm_webhook_secret', $secret );
		}
		delete_transient( self::WEBHOOK_KEY );

		return Settings::hasSecret( 'crm_webhook_secret' );
	}

	/**
	 * Saúde do webhook no CRM (ativo, URL, últimas entregas).
	 *
	 * @return array|null
	 */
	public static function webhookHealth(): ?array {
		$deviceId = Connection::deviceId();
		if ( $deviceId <= 0 || ! Connection::hasAccount() ) {
			return null;
		}

		$cached = get_transient( self::WEBHOOK_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$expected = Connection::webhookUrl();
		$crm      = Client::make( 8 );
		$r        = $crm->getDeviceWebhook( $deviceId );
		if ( ! $r['success'] ) {
			$health = array(
				'active'          => false,
				'url'             => null,
				'events'          => array(),
				'last_success_at' => null,
				'last_failure_at' => null,
				'last_error'      => 'NOT_FOUND' === $r['error'] ? 'Webhook não cadastrado.' : null,
				'url_matches'     => false,
				'deliveries'      => array(),
				'reachable'       => self::webhookReachable(),
				'unavailable'     => 'NOT_FOUND' !== $r['error'],
			);
		} else {
			$w = is_array( $r['data'] ) && is_array( $r['data']['webhook'] ?? null ) ? $r['data']['webhook'] : array();
			$d = $crm->getWebhookDeliveries( $deviceId, 5 );

			$deliveries = array();
			if ( $d['success'] && is_array( $d['data'] ) ) {
				foreach ( array_slice( (array) ( $d['data']['items'] ?? array() ), 0, 5 ) as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					$deliveries[] = array(
						'event'        => isset( $item['event'] ) ? mb_substr( (string) $item['event'], 0, 60 ) : null,
						'status'       => isset( $item['status'] ) ? mb_substr( (string) $item['status'], 0, 30 ) : null,
						'status_label' => isset( $item['status_label'] ) ? mb_substr( (string) $item['status_label'], 0, 60 ) : null,
						'http_status'  => isset( $item['http_status'] ) ? (int) $item['http_status'] : null,
						'error'        => isset( $item['error'] ) ? mb_substr( wp_strip_all_tags( (string) $item['error'] ), 0, 200 ) : null,
						'at'           => $item['created_at'] ?? ( $item['delivered_at'] ?? null ),
					);
				}
			}

			$health = array(
				'active'          => (bool) ( $w['active'] ?? false ),
				'url'             => isset( $w['url'] ) ? esc_url_raw( (string) $w['url'] ) : null,
				'events'          => array_values( array_map( 'strval', (array) ( $w['events'] ?? array() ) ) ),
				'last_success_at' => $w['last_success_at'] ?? null,
				'last_failure_at' => $w['last_failure_at'] ?? null,
				'last_error'      => isset( $w['last_error'] ) ? mb_substr( wp_strip_all_tags( (string) $w['last_error'] ), 0, 300 ) : null,
				'url_matches'     => ( $w['url'] ?? null ) === $expected,
				'deliveries'      => $deliveries,
				'reachable'       => self::webhookReachable(),
				'unavailable'     => false,
			);
		}

		set_transient( self::WEBHOOK_KEY, $health, self::WEBHOOK_SECONDS );
		return $health;
	}

	/** Pede ao CRM um evento de teste assinado (aparece nas últimas entregas). */
	public static function testWebhook(): array {
		if ( Connection::deviceId() <= 0 ) {
			return self::fail( 'Conecte um dispositivo antes de testar.' );
		}
		if ( ! RateLimiter::hit( 'crm-webhook-test', 6, MINUTE_IN_SECONDS ) ) {
			return self::fail( 'Muitos testes seguidos. Aguarde um minuto.' );
		}
		$r = Client::make( 10 )->testDeviceWebhook( Connection::deviceId() );
		delete_transient( self::WEBHOOK_KEY );
		return $r['success']
			? self::ok( 'Evento de teste enviado. Atualize em alguns segundos para ver a entrega.' )
			: self::fail( self::errorMessage( $r, 'Falha ao enviar o teste' ) );
	}

	/** Recadastra o webhook trocando o segredo. */
	public static function reconfigureWebhook(): array {
		if ( Connection::deviceId() <= 0 ) {
			return self::fail( 'Conecte um dispositivo antes de configurar o webhook.' );
		}
		if ( ! self::webhookReachable() ) {
			return self::fail( 'Este site está num endereço local (' . wp_parse_url( home_url(), PHP_URL_HOST ) . '): o ' . Client::NAME . ' não consegue chamá-lo. No site publicado o webhook é configurado sozinho.' );
		}
		if ( ! RateLimiter::hit( 'crm-webhook-rotate', 5, MINUTE_IN_SECONDS ) ) {
			return self::fail( 'Muitas tentativas. Aguarde um minuto.' );
		}
		return self::ensureWebhook( true )
			? self::ok( 'Webhook reconfigurado.' )
			: self::fail( 'Falha ao configurar o webhook no ' . Client::NAME . '. Tente novamente em alguns segundos.' );
	}

	// ── Tipo de API ─────────────────────────────────────────────────────────

	/**
	 * @return array{type:?string, label:string, features:array, origin:?string}
	 */
	public static function provider(): array {
		if ( Connection::deviceId() <= 0 ) {
			return array(
				'type'     => null,
				'label'    => '',
				'features' => array(),
				'origin'   => null,
			);
		}
		$official = Connection::isOfficial();
		return array(
			'type'     => $official ? 'official' : 'own',
			'label'    => $official ? 'API Oficial (Meta)' : 'API não oficial (QR Code)',
			'features' => array_values( array_map( 'strval', (array) Connection::get( 'features', array() ) ) ),
			'origin'   => Connection::get( 'origin' ),
		);
	}

	/** Lê /api/capabilities e guarda o tipo (official|own), recursos e telefone. */
	public static function refreshCapabilities( ?string $origin = null ): void {
		$deviceId = Connection::deviceId();
		if ( $deviceId <= 0 ) {
			return;
		}
		$caps = Client::make( 8 )->deviceCapabilities( $deviceId );
		if ( null === $caps ) {
			return;
		}
		$update = array(
			'provider'   => $caps['provider_type'],
			'features'   => $caps['features'],
			'checked_at' => $caps['checked_at'],
			'origin'     => $origin ?? Connection::get( 'origin', 'created' ),
		);
		if ( ! empty( $caps['phone'] ) ) {
			$update['phone'] = (string) $caps['phone'];
		}
		Connection::update( $update );
		if ( $caps['connected'] ) {
			Connection::markStatus( 'connected' );
		}
	}

	// ── Mensagens de erro ───────────────────────────────────────────────────

	/** Erro do CRM em português (mesmos textos do SaaS). */
	public static function errorMessage( array $r, string $prefix ): string {
		switch ( (string) ( $r['error'] ?? '' ) ) {
			case 'NOT_CONFIGURED':
				return 'Conecte a conta do ' . Client::NAME . ' primeiro (cole o token da API).';
			case 'UNAUTHENTICATED':
			case 'INVALID_TOKEN':
			case 'UNAUTHORIZED':
			case 'TOKEN_EXPIRED':
			case 'TOKEN_REVOKED':
				return 'O ' . Client::NAME . ' recusou o token da conta. Cole um token novo.';
			case 'PLAN_REQUIRED':
			case 'API_NOT_AVAILABLE_FOR_PLAN':
				return 'O plano da conta no ' . Client::NAME . ' não inclui acesso à API.';
			case 'FEATURE_NOT_IN_PLAN':
				return 'O plano da conta no ' . Client::NAME . ' não inclui este recurso.';
			case 'DEVICE_LIMIT_REACHED':
				return 'Limite de dispositivos do plano do ' . Client::NAME . ' atingido.';
			case 'TRIAL_FORBIDDEN':
			case 'TRIAL_LIMIT':
				return 'A conta do ' . Client::NAME . ' está no período de teste, que não libera este recurso.';
			case 'UNSUPPORTED_FEATURE':
				return 'Este recurso não está disponível para o tipo deste dispositivo.';
			case 'RATE_LIMITED':
				return 'Muitas chamadas agora. Tente de novo em ' . (int) ( $r['retry_after'] ?? 5 ) . ' s.';
			case 'CONNECTION_ERROR':
				return 'Não foi possível falar com o ' . Client::NAME . '. Tente novamente em instantes.';
		}
		$message = trim( (string) ( $r['error_message'] ?? '' ) );
		return $prefix . ': ' . ( '' !== $message ? rtrim( $message, '.' ) : 'erro desconhecido' ) . '.';
	}

	// ── Internos ────────────────────────────────────────────────────────────

	private static function rememberPairing( $qr, $pair ): void {
		set_transient(
			self::PAIRING_KEY,
			array(
				'qr'   => self::safeImage( (string) $qr, true ),
				'pair' => self::safePair( (string) $pair ),
			),
			self::PAIRING_SECONDS
		);
		delete_transient( self::SNAPSHOT_KEY );
	}

	private static function refreshCapabilitiesIfStale(): void {
		$checked = (string) Connection::get( 'checked_at', '' );
		$time    = '' !== $checked ? strtotime( $checked ) : 0;
		if ( ! $time || $time < time() - self::CAPABILITIES_TTL ) {
			self::refreshCapabilities();
		}
	}

	private static function pairingPhone( string $raw ): ?string {
		return '' === trim( $raw ) ? null : Messenger::toE164( $raw );
	}

	/** Nome do aparelho no CRM ("drope-pizzaria-do-ze"). */
	private static function deviceName(): string {
		$slug = substr( sanitize_title( Settings::storeName() ), 0, 40 );
		if ( '' === $slug ) {
			$slug = substr( sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), 0, 40 );
		}
		return 'drope-' . ( '' !== $slug ? $slug : 'delivery' );
	}

	/**
	 * Imagem vinda do CRM: data:image/... ou https. Com $allowRaw, aceita o
	 * texto cru do QR (a tela desenha o QR Code).
	 */
	private static function safeImage( string $value, bool $allowRaw ): ?string {
		$value = trim( $value );
		if ( '' === $value || strlen( $value ) > 400000 ) {
			return null;
		}
		if ( preg_match( '#^data:image/(png|jpe?g|gif|webp|svg\+xml);base64,[A-Za-z0-9+/=\s]+$#', $value ) ) {
			return $value;
		}
		if ( str_starts_with( $value, 'https://' ) ) {
			$url = esc_url_raw( $value, array( 'https' ) );
			return '' !== $url ? $url : null;
		}
		if ( $allowRaw && strlen( $value ) <= 2000 && preg_match( '/^[\x21-\x7E]+$/', $value ) ) {
			return $value;
		}
		return null;
	}

	private static function safePair( string $value ): ?string {
		$value = strtoupper( trim( $value ) );
		return preg_match( '/^[A-Z0-9-]{4,16}$/', $value ) ? $value : null;
	}

	private static function webhookSecret( array $r ): string {
		$data = is_array( $r['data'] ) ? $r['data'] : array();
		$hook = is_array( $data['webhook'] ?? null ) ? $data['webhook'] : $data;
		return trim( (string) ( $hook['secret'] ?? '' ) );
	}

	private static function ok( string $message ): array {
		return array(
			'ok'      => true,
			'type'    => 'success',
			'message' => $message,
		);
	}

	private static function warn( string $message ): array {
		return array(
			'ok'      => true,
			'type'    => 'warning',
			'message' => $message,
		);
	}

	private static function fail( string $message ): array {
		return array(
			'ok'      => false,
			'type'    => 'error',
			'message' => $message,
		);
	}
}
