<?php
/**
 * Integração com o Drope CRM (plano grátis): conta e WhatsApp da loja,
 * aviso de pedido novo para a loja, confirmação para o cliente, avisos das
 * extensões (Crm\Automations) e clientes salvos como contatos no CRM.
 *
 * Contrato: docs/contratos.md §8.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Crm\Controllers\WhatsAppController;
use DropeDelivery\Http\Panel\Router;

defined( 'ABSPATH' ) || exit;

final class Provider {

	public static function register(): void {
		add_action( 'drope_delivery_panel_routes', array( self::class, 'routes' ) );

		Notifications::hooks();
		Automations::hooks();
		Contacts::hooks();
		Webhook::hooks();
		OptOut::hooks();
		add_action( 'drope_delivery_panel_routes', array( Controllers\OptOutController::class, 'routes' ) );

		add_action( 'drope_delivery_daily', array( Ledger::class, 'prune' ) );
	}

	public static function routes( Router $r ): void {
		$r->group(
			array(
				'prefix' => '/dashboard',
				'can'    => Capabilities::MANAGE,
				'module' => 'crm',
			),
			static function ( Router $r ): void {
				$r->get( '/whatsapp', array( WhatsAppController::class, 'index' ) );
				$r->get( '/whatsapp/status', array( WhatsAppController::class, 'status' ) );

				// Conta do Drope CRM (token da API da loja).
				$r->post( '/whatsapp/account', array( WhatsAppController::class, 'connectAccount' ) );
				$r->delete( '/whatsapp/account', array( WhatsAppController::class, 'disconnectAccount' ) );

				// Aparelho (mesmos caminhos do SaaS).
				$r->post( '/whatsapp/create', array( WhatsAppController::class, 'create' ) );
				$r->post( '/whatsapp/connect', array( WhatsAppController::class, 'connect' ) );
				$r->post( '/whatsapp/link', array( WhatsAppController::class, 'link' ) );
				$r->post( '/whatsapp/refresh', array( WhatsAppController::class, 'refresh' ) );
				$r->delete( '/whatsapp', array( WhatsAppController::class, 'destroy' ) );
				$r->post( '/whatsapp/webhook/reconfigure', array( WhatsAppController::class, 'reconfigureWebhook' ) );
				$r->post( '/whatsapp/webhook/test', array( WhatsAppController::class, 'testWebhook' ) );

				// Opções.
				$r->post( '/whatsapp/toggle', array( WhatsAppController::class, 'toggle' ) );
				$r->post( '/whatsapp/contact-sync', array( WhatsAppController::class, 'toggleContactSync' ) );
				$r->patch( '/whatsapp/notifications', array( WhatsAppController::class, 'updateNotifications' ) );
				$r->patch( '/whatsapp/extension-notices', array( WhatsAppController::class, 'updateAutomations' ) );
				$r->post( '/whatsapp/extension-notices/test', array( WhatsAppController::class, 'testAutomation' ) );

				// Mensagens e contatos.
				$r->post( '/whatsapp/test-message', array( WhatsAppController::class, 'testMessage' ) );
				$r->post( '/whatsapp/messages/{message}/resend', array( WhatsAppController::class, 'resend' ) )->whereNumber( 'message' );
				$r->post( '/whatsapp/contacts/backfill', array( WhatsAppController::class, 'startBackfill' ) );
				$r->delete( '/whatsapp/contacts/backfill', array( WhatsAppController::class, 'stopBackfill' ) );
			}
		);
	}
}
