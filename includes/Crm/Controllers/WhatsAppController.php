<?php
/**
 * Tela "WhatsApp e CRM" (/dashboard/whatsapp), versão grátis.
 *
 * Mesmos caminhos e props do SaaS (Dashboard\WhatsAppController) para a
 * conexão do WhatsApp; a conta do Drope CRM é da própria loja (token da API).
 * Mensagens por etapa, modelos, respostas automáticas, campanhas e o
 * atendente IA são do PRO e aparecem bloqueados na tela.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm\Controllers;

use DropeDelivery\Core\Settings;
use DropeDelivery\Crm\Automations;
use DropeDelivery\Crm\Client;
use DropeDelivery\Crm\Connection;
use DropeDelivery\Crm\Contacts;
use DropeDelivery\Crm\Device;
use DropeDelivery\Crm\Ledger;
use DropeDelivery\Crm\Notifications;
use DropeDelivery\Crm\OrderData;
use DropeDelivery\Crm\Templates;
use DropeDelivery\Database\DB;
use DropeDelivery\Http\Panel\Lazy;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\RateLimiter;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class WhatsAppController {

	public static function index( Request $request ): Response {
		// Aviso de marketing das extensões: o CRM precisa mandar as mensagens recebidas (SAIR). Pela fila.
		Automations::maybeSyncWebhook();

		$snapshot = null;
		$device   = static function () use ( &$snapshot ): array {
			if ( null === $snapshot ) {
				$snapshot = Device::snapshot();
			}
			return $snapshot;
		};

		return Response::page(
			'Owner/WhatsApp/Index',
			array(
				'crmConfigured'     => Connection::hasAccount(),
				// Depois da leitura do aparelho: ela descobre se o CRM passou a recusar o token.
				'account'           => static function () use ( $device ): ?array {
					if ( Connection::deviceId() > 0 ) {
						$device();
					}
					return self::account();
				},
				'crmUrl'            => Client::baseUrl(),
				'hasDevice'         => Connection::deviceId() > 0,
				'deviceStatus'      => static fn () => $device()['status'],
				'deviceProfile'     => static fn () => $device()['profile'],
				'qrCode'            => static fn () => $device()['qr'],
				'pairCode'          => static fn () => $device()['pair'],
				'provider'          => static fn () => Device::provider(),
				'webhookConfigured' => Settings::hasSecret( 'crm_webhook_secret' ),
				'webhookReachable'  => Device::webhookReachable(),
				'whatsappEnabled'   => Settings::bool( 'crm_enabled' ),
				'contactSync'       => Settings::bool( 'crm_sync_contacts' ),
				'notifyStore'       => Settings::bool( 'crm_notify_store' ),
				'notifyCustomer'    => Settings::bool( 'crm_notify_customer' ),
				'storeWhatsapp'     => self::storeWhatsapp(),
				'previews'          => static fn () => self::previews(),
				// Avisos das extensões (Cashback, Fidelidade, Roleta...): null = o WhatsApp automático do PRO cuida deles.
				'automations'       => static fn () => Automations::panel(),
				'contactsPausedUntil' => static fn () => self::contactsPausedUntil(),
				'backfill'          => static fn () => Contacts::backfillState(),
				'customersCount'    => static fn () => DB::query( 'customers' )->where( 'phone', '!=', '' )->count(),
				// Carregadas depois (nomes em minúsculas: recarga parcial).
				'webhook'           => Lazy::defer( static fn () => Device::webhookHealth() ),
				'history'           => Lazy::defer( static fn () => Notifications::history( 15 ) ),
				'stats'             => Lazy::defer( static fn () => Ledger::stats() ),
			)
		);
	}

	/** Estado do aparelho em JSON (a tela consulta a cada 5 s enquanto pareia). */
	public static function status( Request $request ): Response {
		$snapshot = Device::snapshot();
		return Response::json(
			array(
				'hasDevice'     => Connection::deviceId() > 0,
				'deviceStatus'  => $snapshot['status'],
				'deviceProfile' => $snapshot['profile'],
				'qrCode'        => $snapshot['qr'],
				'pairCode'      => $snapshot['pair'],
				'provider'      => Device::provider(),
			)
		);
	}

	// ── Conta do Drope CRM ──────────────────────────────────────────────────

	public static function connectAccount( Request $request ): Response {
		$data = $request->validate(
			array( 'token' => 'required|string|min:20|max:500' ),
			array( 'token' => 'token da API' )
		);
		return self::reply( Device::connectAccount( (string) $data['token'] ) );
	}

	public static function disconnectAccount( Request $request ): Response {
		return self::reply( Device::disconnectAccount() );
	}

	// ── Aparelho (mesmos caminhos do SaaS) ──────────────────────────────────

	public static function create( Request $request ): Response {
		$data = $request->validate( array( 'phone' => 'nullable|string|max:25' ) );
		if ( ! self::throttle( 'create', 5 ) ) {
			return self::tooMany();
		}
		return self::reply( Device::create( (string) ( $data['phone'] ?? '' ) ) );
	}

	public static function connect( Request $request ): Response {
		$data = $request->validate( array( 'phone' => 'nullable|string|max:25' ) );
		if ( ! self::throttle( 'connect', 10 ) ) {
			return self::tooMany();
		}
		return self::reply( Device::connect( (string) ( $data['phone'] ?? '' ) ) );
	}

	public static function link( Request $request ): Response {
		$data = $request->validate(
			// Token do aparelho (~40) ou token de acesso da Meta (~400).
			array( 'device_token' => 'required|string|min:20|max:1000' ),
			array( 'device_token' => 'token do dispositivo' )
		);
		if ( ! self::throttle( 'link', 10 ) ) {
			return self::tooMany();
		}
		return self::reply( Device::link( (string) $data['device_token'] ) );
	}

	public static function destroy( Request $request ): Response {
		return self::reply( Device::remove() );
	}

	public static function refresh( Request $request ): Response {
		if ( ! self::throttle( 'refresh', 10 ) ) {
			return self::tooMany();
		}
		return self::reply( Device::refresh() );
	}

	public static function reconfigureWebhook( Request $request ): Response {
		return self::reply( Device::reconfigureWebhook() );
	}

	public static function testWebhook( Request $request ): Response {
		return self::reply( Device::testWebhook() );
	}

	// ── Opções ──────────────────────────────────────────────────────────────

	/** Liga/desliga o envio de mensagens (chave geral, como no SaaS). */
	public static function toggle( Request $request ): Response {
		$next = ! Settings::bool( 'crm_enabled' );
		Settings::update( array( 'crm_enabled' => $next ) );
		return Response::back()->with( 'success', 'WhatsApp ' . ( $next ? 'ativado' : 'desativado' ) . '.' );
	}

	public static function toggleContactSync( Request $request ): Response {
		$next = ! Settings::bool( 'crm_sync_contacts' );
		Settings::update( array( 'crm_sync_contacts' => $next ) );
		if ( ! $next ) {
			Contacts::stopBackfill();
		}
		return Response::back()->with(
			'success',
			$next
				? 'Clientes novos serão salvos como contatos no ' . Client::NAME . '.'
				: 'Sincronização de contatos com o ' . Client::NAME . ' desligada.'
		);
	}

	/** Avisos do plano grátis: loja (pedido novo) e cliente (confirmação). */
	public static function updateNotifications( Request $request ): Response {
		$data   = $request->validate(
			array(
				'notify_store'    => 'nullable|boolean',
				'notify_customer' => 'nullable|boolean',
			)
		);
		$update = array();
		if ( $request->has( 'notify_store' ) ) {
			$update['crm_notify_store'] = (bool) $data['notify_store'];
		}
		if ( $request->has( 'notify_customer' ) ) {
			$update['crm_notify_customer'] = (bool) $data['notify_customer'];
		}
		if ( empty( $update ) ) {
			return Response::back();
		}
		Settings::update( $update );
		return Response::back()->with( 'success', 'Avisos atualizados.' );
	}

	/**
	 * Avisos das extensões: {automations: {aviso: {enabled?, delay_minutes?, template?}}}.
	 * template null = volta ao texto padrão da extensão.
	 */
	public static function updateAutomations( Request $request ): Response {
		if ( Automations::proHandles() ) {
			return Response::back()->with( 'error', 'Com o WhatsApp automático do PRO, estes avisos se editam na parte do PRO, mais abaixo.' );
		}
		if ( ! self::throttle( 'automations', 30 ) ) {
			return self::tooMany();
		}
		$input = $request->input( 'automations' );
		if ( ! is_array( $input ) || empty( $input ) || count( $input ) > 50 ) {
			throw ValidationException::with( 'automations', 'Nada para salvar.' );
		}

		$changes = array();
		$errors  = array();
		foreach ( $input as $key => $change ) {
			$key = (string) $key;
			$def = Automations::definition( $key );
			if ( null === $def || ! Automations::available( $def ) || ! is_array( $change ) ) {
				$errors[ "automations.{$key}" ] = 'Este aviso não existe mais. Atualize a página.';
				continue;
			}
			$item = array();
			if ( array_key_exists( 'enabled', $change ) ) {
				$enabled = filter_var( $change['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				if ( null === $enabled ) {
					$errors[ "automations.{$key}.enabled" ] = 'Escolha ligado ou desligado.';
					continue;
				}
				$item['enabled'] = $enabled;
			}
			if ( array_key_exists( 'delay_minutes', $change ) && is_array( $def['delay'] ) ) {
				$delay = filter_var( $change['delay_minutes'], FILTER_VALIDATE_INT );
				if ( false === $delay || $delay < $def['delay']['min'] || $delay > $def['delay']['max'] ) {
					$errors[ "automations.{$key}.delay_minutes" ] = sprintf( 'Use de %d a %d minutos.', $def['delay']['min'], $def['delay']['max'] );
					continue;
				}
				$item['delay_minutes'] = $delay;
			}
			if ( array_key_exists( 'template', $change ) ) {
				$text = $change['template'];
				if ( null !== $text && ! is_string( $text ) ) {
					$errors[ "automations.{$key}.template" ] = 'Texto inválido.';
					continue;
				}
				if ( is_string( $text ) ) {
					if ( '' === trim( $text ) ) {
						$errors[ "automations.{$key}.template" ] = 'Escreva a mensagem ou use "Voltar ao texto padrão".';
						continue;
					}
					if ( mb_strlen( $text ) > Automations::TEMPLATE_MAX ) {
						$errors[ "automations.{$key}.template" ] = sprintf( 'Use no máximo %d caracteres.', Automations::TEMPLATE_MAX );
						continue;
					}
				}
				$item['template'] = $text;
			}
			if ( ! empty( $item ) ) {
				$changes[ $key ] = $item;
			}
		}
		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors );
		}

		Automations::save( $changes );
		return Response::back()->with( 'success', 'Avisos salvos.' );
	}

	/** Manda o exemplo de um aviso de extensão para o WhatsApp da loja. */
	public static function testAutomation( Request $request ): Response {
		$data = $request->validate( array( 'key' => 'required|string|max:30' ) );
		if ( Automations::proHandles() ) {
			return Response::back()->with( 'error', 'Com o WhatsApp automático do PRO, o teste fica na parte do PRO.' );
		}
		if ( ! self::throttle( 'test-message', 5 ) ) {
			return self::tooMany();
		}
		// Texto ainda não salvo (o da tela): testa o que a loja está vendo.
		$template = $request->input( 'template' );
		if ( null !== $template && ( ! is_string( $template ) || mb_strlen( $template ) > Automations::TEMPLATE_MAX ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( 'automations.' . sanitize_key( (string) $data['key'] ) . '.template', sprintf( 'Use no máximo %d caracteres.', Automations::TEMPLATE_MAX ) );
		}
		$result = Automations::sendTest( (string) $data['key'], is_string( $template ) ? $template : null );
		return Response::back()->with( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	// ── Mensagens ───────────────────────────────────────────────────────────

	/** Manda a mensagem de exemplo para o WhatsApp da loja. */
	public static function testMessage( Request $request ): Response {
		$data = $request->validate( array( 'kind' => 'required|in:store,customer' ) );
		if ( ! self::throttle( 'test-message', 5 ) ) {
			return self::tooMany();
		}
		$result = Notifications::sendTest( (string) $data['kind'] );
		return Response::back()->with( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	public static function resend( Request $request ): Response {
		if ( ! self::throttle( 'resend', 20 ) ) {
			return self::tooMany();
		}
		$error = Notifications::resend( (int) $request->param( 'message' ) );
		return null === $error
			? Response::back()->with( 'success', 'Mensagem na fila para reenviar. Atualize em alguns segundos.' )
			: Response::back()->with( 'error', $error );
	}

	// ── Clientes antigos ────────────────────────────────────────────────────

	public static function startBackfill( Request $request ): Response {
		if ( ! self::throttle( 'backfill', 3 ) ) {
			return self::tooMany();
		}
		$error = Contacts::startBackfill();
		return null === $error
			? Response::back()->with( 'success', 'Enviando os clientes para o ' . Client::NAME . ' aos poucos (25 por minuto). Pode sair desta tela.' )
			: Response::back()->with( 'error', $error );
	}

	public static function stopBackfill( Request $request ): Response {
		Contacts::stopBackfill();
		return Response::back()->with( 'success', 'Envio dos clientes antigos parado.' );
	}

	// ── Internos ────────────────────────────────────────────────────────────

	private static function account(): ?array {
		if ( ! Connection::hasAccount() ) {
			return null;
		}
		$hint = Settings::secretHints( array( 'crm_token' ) )['crm_token'] ?? array();
		return array(
			'name'       => (string) Connection::get( 'account_name', '' ),
			'hint'       => (string) ( $hint['hint'] ?? '' ),
			'invalid'    => Connection::isInvalid(),
			'checked_at' => Connection::get( 'account_checked_at' ),
		);
	}

	private static function storeWhatsapp(): array {
		$raw = trim( Settings::string( 'whatsapp' ) );
		return array(
			'set'       => '' !== $raw,
			'valid'     => '' !== $raw && Phone::isValid( $raw ),
			'formatted' => '' !== $raw ? Phone::format( $raw ) : '',
		);
	}

	/** Como ficam as mensagens (pedido de exemplo, textos padrão do SaaS). */
	private static function previews(): array {
		$sample = OrderData::sample();
		$store  = Templates::render( 'order_new', $sample );
		$client = Templates::render( 'confirmation', $sample );
		return array(
			'store'    => null !== $store ? $store['text'] : null,
			'customer' => null !== $client ? $client['text'] : null,
		);
	}

	private static function contactsPausedUntil(): ?string {
		$until = (int) Connection::get( 'contacts_off_until', 0 );
		return $until > time() ? gmdate( 'c', $until ) : null;
	}

	private static function reply( array $result ): Response {
		$type = in_array( $result['type'] ?? '', array( 'success', 'warning', 'error' ), true ) ? $result['type'] : ( ! empty( $result['ok'] ) ? 'success' : 'error' );
		return Response::back()->with( $type, (string) $result['message'] );
	}

	private static function throttle( string $action, int $perMinute ): bool {
		return RateLimiter::hit( 'crm-panel:' . $action . ':' . get_current_user_id(), $perMinute, MINUTE_IN_SECONDS );
	}

	private static function tooMany(): Response {
		return Response::back()->with( 'error', 'Muitas tentativas seguidas. Aguarde um minuto.' );
	}
}
