<?php
/**
 * Estado da ligação da loja com o Drope CRM: conta (token), aparelho do
 * WhatsApp (id + token) e o que o CRM contou por último (conectado ou não,
 * número, tipo de API).
 *
 * Onde fica cada coisa:
 *  - Settings (opção da loja): crm_enabled, crm_device_id, crm_sync_contacts,
 *    crm_notify_store, crm_notify_customer.
 *  - Segredos cifrados: crm_token, crm_device_token, crm_webhook_secret.
 *  - Esta opção (drope_delivery_crm_state, sem autoload): o estado que muda
 *    sozinho (webhook "connection", QR...). Fica fora das configurações para
 *    não limpar o cache da loja a cada aviso do CRM.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Settings;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Connection {

	public const STATE_OPTION = 'drope_delivery_crm_state';

	/** Rota pública (REST) que recebe os avisos do CRM. */
	public const WEBHOOK_ROUTE = '/webhooks/crm';

	/** @var array<int, array<string, mixed>> */
	private static array $memo = array();

	/** Estado padrão (nada conectado). */
	private static function defaults(): array {
		return array(
			// Conta.
			'account_name'       => '',
			'account_checked_at' => null,
			// Aparelho.
			'status'             => null,  // connected | connecting | disconnected | invalid
			'status_at'          => null,  // ISO (UTC) do último estado aplicado
			'status_ms'          => 0,     // hora do evento do CRM (ordem dos webhooks)
			'phone'              => '',    // número do aparelho (dígitos)
			'profile_name'       => '',
			'provider'           => null,  // own | official
			'origin'             => null,  // created (criado aqui) | linked (vinculado pelo token)
			'features'           => array(),
			'checked_at'         => null,
			// Contatos.
			'contacts_off_until' => 0,     // plano sem contatos: não insiste até esta hora
			'backfill'           => null,  // {running, after_id, sent, skipped, failed, total, started_at, finished_at}
		);
	}

	public static function state(): array {
		$blog = get_current_blog_id();
		if ( ! isset( self::$memo[ $blog ] ) ) {
			$stored              = get_option( self::STATE_OPTION, array() );
			self::$memo[ $blog ] = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$memo[ $blog ];
	}

	/** @param mixed $default */
	public static function get( string $key, $default = null ) {
		$state = self::state();
		return array_key_exists( $key, $state ) && null !== $state[ $key ] ? $state[ $key ] : $default;
	}

	public static function update( array $values ): void {
		$stored = get_option( self::STATE_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $values as $key => $value ) {
			if ( array_key_exists( (string) $key, self::defaults() ) ) {
				$stored[ (string) $key ] = $value;
			}
		}
		if ( false === get_option( self::STATE_OPTION, false ) ) {
			add_option( self::STATE_OPTION, $stored, '', false );
		} else {
			update_option( self::STATE_OPTION, $stored, false );
		}
		self::$memo = array();
	}

	/** Esquece o aparelho (mantém a conta). */
	public static function forgetDevice(): void {
		Settings::setSecret( 'crm_device_token', null );
		Settings::setSecret( 'crm_webhook_secret', null );
		Settings::update( array( 'crm_device_id' => '' ) );
		Device::forgetSnapshot();
		self::update(
			array(
				'status'       => null,
				'status_at'    => null,
				'status_ms'    => 0,
				'phone'        => '',
				'profile_name' => '',
				'provider'     => null,
				'origin'       => null,
				'features'     => array(),
				'checked_at'   => null,
			)
		);
	}

	/** Desliga tudo (conta e aparelho). */
	public static function forgetAll(): void {
		self::forgetDevice();
		Settings::setSecret( 'crm_token', null );
		Settings::update( array( 'crm_enabled' => false ) );
		delete_option( self::STATE_OPTION );
		self::$memo = array();
	}

	// ── Perguntas rápidas ───────────────────────────────────────────────────

	public static function hasAccount(): bool {
		return Client::isConfigured();
	}

	public static function deviceId(): int {
		$id = Settings::get( 'crm_device_id', '' );
		return is_numeric( $id ) ? (int) $id : 0;
	}

	public static function hasDevice(): bool {
		return self::hasAccount() && self::deviceId() > 0 && Settings::hasSecret( 'crm_device_token' );
	}

	public static function isOfficial(): bool {
		return 'official' === self::get( 'provider' );
	}

	/** O token da conta foi recusado pelo CRM (trocado ou apagado lá)? */
	public static function isInvalid(): bool {
		return 'invalid' === self::get( 'status' );
	}

	/** Pode mandar mensagens agora (conta + aparelho + chave geral ligada). */
	public static function canSendMessages(): bool {
		return self::hasDevice() && Settings::bool( 'crm_enabled' ) && ! self::isInvalid();
	}

	/** Pode salvar contatos agora. */
	public static function canSyncContacts(): bool {
		return self::hasDevice() && Settings::bool( 'crm_sync_contacts' ) && ! self::isInvalid()
			&& (int) self::get( 'contacts_off_until', 0 ) < time();
	}

	/**
	 * Aplica um estado do aparelho. Eventos fora de ordem (mais antigos que o
	 * último aplicado) são ignorados.
	 *
	 * @param int $eventMs hora do evento no CRM (ms); 0 = agora
	 */
	public static function markStatus( string $status, int $eventMs = 0, array $extra = array() ): bool {
		if ( ! in_array( $status, array( 'connected', 'connecting', 'disconnected', 'invalid' ), true ) ) {
			return false;
		}
		$nowMs = (int) floor( microtime( true ) * 1000 );
		if ( $eventMs <= 0 || $eventMs > $nowMs + 60000 ) {
			$eventMs = $nowMs;
		}
		if ( $eventMs < (int) self::get( 'status_ms', 0 ) ) {
			return false;
		}
		$changed = self::get( 'status' ) !== $status;
		self::update(
			array_merge(
				$extra,
				array(
					'status'    => $status,
					'status_ms' => $eventMs,
					'status_at' => gmdate( 'c', (int) floor( $eventMs / 1000 ) ),
				)
			)
		);
		if ( $changed ) {
			/**
			 * O WhatsApp da loja mudou de estado no Drope CRM.
			 *
			 * @param string $status connected | connecting | disconnected | invalid
			 */
			do_action( 'drope_delivery_crm_status_changed', $status );
		}
		return true;
	}

	/** Endereço do webhook deste site (cada site da rede tem o seu). */
	public static function webhookUrl(): string {
		return rest_url( \DropeDelivery\Http\Rest\RestApi::NS . self::WEBHOOK_ROUTE );
	}

	/**
	 * O CRM consegue chegar neste site? (localhost, .test, .local e IPs
	 * internos não recebem avisos de fora).
	 */
	public static function webhookReachable(): bool {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host || 'localhost' === $host ) {
			return false;
		}
		foreach ( array( '.test', '.local', '.localhost', '.lan', '.internal', '.example', '.invalid' ) as $tld ) {
			if ( str_ends_with( $host, $tld ) ) {
				return false;
			}
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return true;
	}

	/** Número de avisos de pedido da loja (Configurações › Dados da loja › WhatsApp). */
	public static function storePhone(): string {
		$raw = trim( Settings::string( 'whatsapp' ) );
		return '' !== $raw ? Phone::normalize( $raw ) : '';
	}

	public static function flush(): void {
		self::$memo = array();
	}
}
