<?php
/**
 * Avisos das extensões pelo WhatsApp (plano grátis, pelo Drope CRM).
 *
 * As extensões (Fidelidade, Cashback, Roleta, Raspadinha, Indicação, VIP...)
 * usam a mesma API do WhatsApp automático do PRO (docs/pro/whatsapp.md, "API
 * para extensões"):
 *
 *   filtro drope_delivery_whatsapp_automations          registra o aviso (texto padrão, atraso, variáveis...)
 *   ação   drope_delivery_whatsapp_schedule             agenda o aviso de um pedido
 *   filtro drope_delivery_whatsapp_automation_prepare   variáveis e telefone na hora do envio, ou um motivo para não enviar
 *
 * Sem o PRO (ou com a licença dele vencida), quem envia é o núcleo:
 *  - a loja liga e desliga, muda o texto e o atraso em WhatsApp e CRM ›
 *    Avisos das extensões (opção drope_delivery_crm_automations);
 *  - tudo pela fila (tarefa crm_automation), com o pedido lido de novo na hora;
 *  - uma mensagem por pedido e aviso: registro do núcleo com a chave
 *    order:{id}:auto:{aviso}, a mesma do PRO (nunca sai duas vezes, mesmo se
 *    o PRO voltar no meio do caminho);
 *  - aviso de marketing não vai para quem pediu SAIR (Crm\OptOut). Para o
 *    cliente conseguir sair pelo WhatsApp, o núcleo pede ao CRM as mensagens
 *    recebidas (messages.received) enquanto houver aviso de marketing.
 *
 * Com o WhatsApp automático do PRO ligado, o PRO cuida desses avisos (com os
 * modelos da API Oficial e o modo seguro) e o núcleo não agenda nada.
 *
 * Contrato: docs/contratos.md §8.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Modules;
use DropeDelivery\Database\DB;
use DropeDelivery\Jobs\Queue;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Automations {

	/** Tarefa da fila: drope_delivery_job_crm_automation. */
	public const JOB = 'crm_automation';

	/** O que a loja mudou: {aviso: {enabled, delay_minutes, template}}. */
	public const OPTION = 'drope_delivery_crm_automations';

	/** Tarefa da fila que pede ao CRM as mensagens recebidas (SAIR). */
	public const WEBHOOK_JOB = 'crm_automations_webhook_sync';

	/** Eventos + aparelho já pedidos ao CRM por esta parte. */
	public const WEBHOOK_OPTION = 'drope_delivery_crm_automations_webhook';

	/** Tamanho máximo do texto de um aviso (o mesmo do PRO). */
	public const TEMPLATE_MAX = 1000;

	/** Tentativas da fila: 30 s, 2 min, 8 min, 32 min. */
	private const ATTEMPTS = 5;

	/** Dados que a extensão manda ao agendar (JSON na fila). */
	private const DATA_MAX = 2000;

	/** Chaves do núcleo e do PRO: nunca são de extensão. */
	private const RESERVED = array(
		'order_new',
		'confirmation',
		'status',
		'auto_reply',
		'status_notice',
		'store_alert',
		'customer_confirmation',
		'contact',
		'test',
		'pix_reminder',
		'pix_expired',
		'merge_status',
		'skip_finished',
		'dine_in_quiet',
		'welcome',
		'away',
		'order_found',
		'not_found',
	);

	private static ?array $definitions = null;

	private static ?array $saved = null;

	public static function hooks(): void {
		add_action( 'drope_delivery_whatsapp_schedule', array( self::class, 'schedule' ), 10, 3 );
		add_action( 'drope_delivery_job_' . self::JOB, array( self::class, 'handle' ), 10, 2 );
		add_action( 'drope_delivery_job_failed', array( self::class, 'onJobFailed' ), 10, 2 );

		// SAIR pelo WhatsApp: as mensagens recebidas, enquanto houver aviso de marketing.
		add_filter( 'drope_delivery_crm_webhook_events', array( self::class, 'webhookEvents' ) );
		add_action( 'drope_delivery_job_' . self::WEBHOOK_JOB, array( self::class, 'syncWebhook' ), 10, 2 );
		add_action( 'drope_delivery_crm_status_changed', array( self::class, 'onCrmStatus' ) );
		add_action( 'drope_delivery_daily', array( self::class, 'maybeSyncWebhook' ) );
	}

	// ── Quem envia ──────────────────────────────────────────────────────────

	/**
	 * O WhatsApp automático do PRO está cuidando dos avisos (licença valendo)?
	 * Então o núcleo não agenda e a tela grátis não mostra os avisos.
	 */
	public static function proHandles(): bool {
		$pro = Modules::active( 'whatsapp' ) && has_action( 'drope_delivery_job_whatsapp_automation' );
		/**
		 * Quem envia os avisos das extensões: true = o WhatsApp automático do PRO.
		 *
		 * @param bool $pro
		 */
		return (bool) apply_filters( 'drope_delivery_whatsapp_automations_pro', $pro );
	}

	/**
	 * Para as telas das extensões: o aviso pode sair e onde a loja o muda.
	 *
	 * @return array{available:bool, connected:bool, owner:string, href:string, enabled:?bool}
	 */
	public static function status( string $key = '' ): array {
		$pro = self::proHandles();
		return array(
			'available' => true,
			'connected' => Connection::canSendMessages(),
			'owner'     => $pro ? 'pro' : 'core',
			'href'      => '/dashboard/whatsapp',
			'enabled'   => '' !== $key && ! $pro && null !== self::definition( $key ) ? self::enabled( $key ) : null,
		);
	}

	// ── Registro ────────────────────────────────────────────────────────────

	/**
	 * Avisos registrados pelas extensões.
	 *
	 * @return array<string, array{label:string, description:string, template:string, enabled:bool, delay:?array{default:int, min:int, max:int}, recipient:string, marketing:bool, variables:array<string, string>, samples:array<string, string>, module:?string}>
	 */
	public static function definitions(): array {
		if ( null !== self::$definitions ) {
			return self::$definitions;
		}

		/**
		 * Avisos de WhatsApp das extensões (os mesmos do PRO). Chave (2 a 30
		 * letras minúsculas, números e _, começando por letra) => definição:
		 *   label, description  nome e explicação na tela
		 *   template            texto padrão (variáveis, {spintax|variação}, ---BUTTONS---)
		 *   enabled             ligado por padrão? (padrão: true)
		 *   delay               array( 'default' => 5, 'min' => 0, 'max' => 1440 ) em minutos, ou null
		 *   recipient           customer (padrão) | store (WhatsApp da loja)
		 *   marketing           quem pediu SAIR não recebe (padrão: false)
		 *   variables           array( '{reward}' => 'Prêmio' ) mostradas no editor
		 *   sample              array( '{reward}' => 'Pizza grátis' ) exemplos para a prévia e o teste (opcional)
		 *   module              recurso da extensão (o aviso só aparece e sai com ele ativo)
		 *
		 * @param array $automations
		 */
		$list = (array) apply_filters( 'drope_delivery_whatsapp_automations', array() );
		$out  = array();
		foreach ( $list as $key => $definition ) {
			$key = (string) $key;
			if ( ! preg_match( '/^[a-z][a-z0-9_]{1,29}$/', $key ) || in_array( $key, self::RESERVED, true ) || str_starts_with( $key, 'status_' ) || ! is_array( $definition ) ) {
				continue;
			}
			$out[ $key ] = self::normalize( $definition );
		}

		// Extensões registram cedo; antes do init a lista ainda pode crescer.
		if ( did_action( 'init' ) ) {
			self::$definitions = $out;
		}
		return $out;
	}

	public static function definition( string $key ): ?array {
		return self::definitions()[ $key ] ?? null;
	}

	/** O recurso da extensão do aviso está ativo? */
	public static function available( array $definition ): bool {
		return null === $definition['module'] || Modules::active( (string) $definition['module'] );
	}

	/** Esquece as listas (testes, ou depois de uma extensão registrar tarde). */
	public static function flush(): void {
		self::$definitions = null;
		self::$saved       = null;
	}

	// ── O que a loja escolheu ───────────────────────────────────────────────

	public static function enabled( string $key ): bool {
		$def = self::definition( $key );
		if ( null === $def ) {
			return false;
		}
		$item = self::saved()[ $key ] ?? null;
		return is_array( $item ) && array_key_exists( 'enabled', $item ) ? (bool) $item['enabled'] : $def['enabled'];
	}

	public static function delayMinutes( string $key ): int {
		$def = self::definition( $key );
		if ( null === $def || ! is_array( $def['delay'] ) ) {
			return 0;
		}
		$item  = self::saved()[ $key ] ?? null;
		$value = is_array( $item ) ? filter_var( $item['delay_minutes'] ?? null, FILTER_VALIDATE_INT ) : false;
		return false === $value ? $def['delay']['default'] : max( $def['delay']['min'], min( $def['delay']['max'], (int) $value ) );
	}

	/** Texto mudado pela loja (null = segue o padrão da extensão). */
	public static function customTemplate( string $key ): ?string {
		$item = self::saved()[ $key ] ?? null;
		$text = is_array( $item ) ? ( $item['template'] ?? null ) : null;
		return is_string( $text ) && '' !== trim( $text ) ? $text : null;
	}

	/** Texto que sai (o da loja ou o padrão); null = vazio. */
	public static function template( string $key ): ?string {
		$def = self::definition( $key );
		if ( null === $def ) {
			return null;
		}
		$text = self::customTemplate( $key ) ?? $def['template'];
		return '' === trim( $text ) ? null : $text;
	}

	/**
	 * Grava o que a loja mudou (a tela já validou). Texto null ou igual ao
	 * padrão volta a seguir o padrão da extensão (que pode mudar numa versão nova).
	 *
	 * @param array<string, array{enabled?:bool, delay_minutes?:int, template?:?string}> $changes
	 */
	public static function save( array $changes ): void {
		$before = self::saved();
		$data   = $before;
		foreach ( $changes as $key => $change ) {
			$key = (string) $key;
			$def = self::definition( $key );
			if ( null === $def || ! is_array( $change ) ) {
				continue;
			}
			$item = is_array( $data[ $key ] ?? null ) ? $data[ $key ] : array();
			if ( array_key_exists( 'enabled', $change ) ) {
				$item['enabled'] = (bool) $change['enabled'];
			}
			if ( array_key_exists( 'delay_minutes', $change ) && is_array( $def['delay'] ) ) {
				$item['delay_minutes'] = max( $def['delay']['min'], min( $def['delay']['max'], (int) $change['delay_minutes'] ) );
			}
			if ( array_key_exists( 'template', $change ) ) {
				$text = is_string( $change['template'] ) ? mb_substr( str_replace( "\r\n", "\n", $change['template'] ), 0, self::TEMPLATE_MAX ) : '';
				if ( '' === trim( $text ) || trim( $text ) === trim( $def['template'] ) ) {
					unset( $item['template'] );
				} else {
					$item['template'] = $text;
				}
			}
			$data[ $key ] = $item;
		}

		update_option( self::OPTION, $data, false );
		self::$saved = null;

		/**
		 * Os avisos das extensões mudaram na tela WhatsApp e CRM (grátis).
		 *
		 * @param array $before {aviso: {enabled?, delay_minutes?, template?}}
		 * @param array $after
		 */
		do_action( 'drope_delivery_crm_automations_saved', $before, $data );
	}

	// ── Agendar ─────────────────────────────────────────────────────────────

	/**
	 * Agenda um aviso para um pedido (ação drope_delivery_whatsapp_schedule).
	 * Um por pedido e aviso. Nunca lança: quem chama está no fluxo do pedido.
	 *
	 * @param string $key
	 * @param int    $orderId
	 * @param array  $options {delay?: segundos (padrão: o da loja), data?: array}
	 */
	public static function schedule( $key, $orderId = 0, $options = array() ): bool {
		try {
			if ( self::proHandles() ) {
				return false; // o WhatsApp automático do PRO agenda
			}
			$key     = (string) $key;
			$orderId = (int) $orderId;
			$options = is_array( $options ) ? $options : array();
			$def     = self::definition( $key );
			if ( null === $def || $orderId <= 0 || ! self::ready( $key, $def ) ) {
				return false;
			}

			$delay = isset( $options['delay'] )
				? max( 0, (int) $options['delay'] )
				: ( is_array( $def['delay'] ) ? self::delayMinutes( $key ) * MINUTE_IN_SECONDS : 0 );
			$data  = is_array( $options['data'] ?? null ) ? $options['data'] : array();
			if ( strlen( (string) wp_json_encode( $data ) ) > self::DATA_MAX ) {
				$data = array();
			}

			$payload = array(
				'automation' => $key,
				'order_id'   => $orderId,
			);
			if ( ! empty( $data ) ) {
				$payload['data'] = $data;
			}
			return Queue::push(
				self::JOB,
				$payload,
				array(
					'delay'    => $delay,
					'unique'   => 'crm:auto:' . $key . ':' . $orderId,
					'attempts' => self::ATTEMPTS,
				)
			) > 0;
		} catch ( \Throwable $e ) {
			self::report( 'schedule', $e );
			return false;
		}
	}

	// ── Tarefa da fila ──────────────────────────────────────────────────────

	/**
	 * @param array $payload {automation, order_id, data?, manual?}
	 * @param array $job     linha da fila (attempts, max_attempts)
	 * @throws \RuntimeException para a fila tentar de novo.
	 */
	public static function handle( $payload, $job = array() ): void {
		$payload = is_array( $payload ) ? $payload : array();
		$job     = is_array( $job ) ? $job : array();
		$key     = (string) ( $payload['automation'] ?? '' );
		$orderId = (int) ( $payload['order_id'] ?? 0 );
		$manual  = ! empty( $payload['manual'] );
		$def     = self::definition( $key );
		if ( null === $def || $orderId <= 0 ) {
			return;
		}
		$rowKey = self::ledgerKey( $orderId, $key );

		if ( ! Connection::canSendMessages() ) {
			Ledger::skipIfOpen( $rowKey, 'DISABLED', 'Envio de mensagens desligado.' );
			return;
		}
		if ( ! self::available( $def ) ) {
			Ledger::skipIfOpen( $rowKey, 'MODULE_OFF', 'A extensão deste aviso foi desligada.' );
			return;
		}
		if ( ! $manual && ! self::enabled( $key ) ) {
			Ledger::skipIfOpen( $rowKey, 'DISABLED', 'Este aviso foi desligado antes do envio.' );
			return;
		}
		$template = self::template( $key );
		if ( null === $template ) {
			Ledger::skipIfOpen( $rowKey, 'EMPTY', 'O texto deste aviso está vazio.' );
			return;
		}
		$order = OrderData::load( $orderId );
		if ( null === $order || $order['gone'] ) {
			Ledger::skipIfOpen( $rowKey, 'ORDER_GONE', 'O pedido foi apagado ou juntado a outro.' );
			return;
		}

		$prepared = self::prepare( $key, $def, $order, is_array( $payload['data'] ?? null ) ? $payload['data'] : array() );
		if ( null !== $prepared['skip'] ) {
			// Nada para enviar (ex.: o prêmio já foi usado): sem linha nova no histórico.
			Ledger::skipIfOpen( $rowKey, $prepared['skip'][0], $prepared['skip'][1] );
			return;
		}

		Ledger::open( $rowKey, $key, $orderId, Phone::mask( $prepared['phone'] ) );
		if ( ! Ledger::claim( $rowKey ) ) {
			return; // já saiu, está saindo ou pode ter saído (pelo núcleo ou pelo PRO)
		}

		if ( $def['marketing'] && 'customer' === $def['recipient'] && OptOut::isOptedOut( $prepared['phone'] ) ) {
			Ledger::markSkipped( $rowKey, 'OPTED_OUT', 'O cliente pediu SAIR: não recebe mensagens de marketing.' );
			return;
		}

		$attempt   = max( 1, (int) ( $job['attempts'] ?? 1 ) );
		$max       = max( 1, (int) ( $job['max_attempts'] ?? self::ATTEMPTS ) );
		$attempted = false;
		try {
			$message = Templates::build( $template, $order, $prepared['extra'], 'auto:' . $key . ':' . $orderId, $key );
			if ( null === $message ) {
				Ledger::markSkipped( $rowKey, 'EMPTY', 'Mensagem vazia.' );
				return;
			}
			$attempted = true;
			$result    = Messenger::send(
				$prepared['phone'],
				$message['text'],
				$message['buttons'],
				array( 'track_id' => $rowKey )
			);
		} catch ( \Throwable $e ) {
			if ( $attempted ) {
				// O pedido HTTP pode ter saído: não repetir sozinho.
				Ledger::markUnknown( $rowKey, 'EXCEPTION', 'O envio foi interrompido por um erro; confira no WhatsApp antes de reenviar.' );
				self::report( 'send', $e );
				return;
			}
			if ( $attempt >= $max ) {
				Ledger::markFailed( $rowKey, 'EXCEPTION', 'Erro ao preparar a mensagem.' );
			} else {
				Ledger::markRetrying( $rowKey, 'EXCEPTION', 'Erro ao preparar a mensagem; tentando de novo.' );
			}
			throw $e;
		}

		self::settle( $rowKey, $result, $attempt, $max );
	}

	/** Tarefa esgotou as tentativas: o registro não fica "na fila". */
	public static function onJobFailed( $job, $e = null ): void {
		if ( ! is_array( $job ) || self::JOB !== ( $job['hook'] ?? '' ) ) {
			return;
		}
		$payload = DB::json( $job['payload'] ?? '', array() );
		$key     = (string) ( $payload['automation'] ?? '' );
		$orderId = (int) ( $payload['order_id'] ?? 0 );
		if ( '' === $key || $orderId <= 0 ) {
			return;
		}
		$rowKey = self::ledgerKey( $orderId, $key );
		$row    = Ledger::find( $rowKey );
		if ( $row && in_array( $row['status'], array( 'pending', 'retrying' ), true ) ) {
			Ledger::markFailed( $rowKey, (string) ( $row['error_code'] ?? 'FAILED' ), (string) ( $row['error_message'] ?? 'Não foi possível enviar.' ) );
		}
	}

	// ── SAIR pelo WhatsApp ──────────────────────────────────────────────────

	/**
	 * O núcleo manda aviso de marketing para clientes? Então quem responde SAIR
	 * precisa ser ouvido (o PRO, quando cuida, já pede as mensagens).
	 */
	public static function needsInbound(): bool {
		if ( self::proHandles() ) {
			return false;
		}
		foreach ( self::definitions() as $def ) {
			if ( $def['marketing'] && 'customer' === $def['recipient'] && self::available( $def ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Filtro drope_delivery_crm_webhook_events.
	 *
	 * @param mixed $events
	 */
	public static function webhookEvents( $events ): array {
		$events = is_array( $events ) ? $events : array();
		try {
			if ( self::needsInbound() ) {
				$events[] = 'messages.received';
			}
		} catch ( \Throwable $e ) {
			self::report( 'events', $e );
		}
		return array_values( array_unique( $events ) );
	}

	/** Eventos pedidos hoje + aparelho (muda se um dos dois mudar). */
	public static function webhookSignature(): string {
		return md5( implode( ',', Webhook::events() ) . '|' . Connection::deviceId() );
	}

	/** O CRM já manda as mensagens recebidas para cá? */
	public static function webhookReady(): bool {
		return get_option( self::WEBHOOK_OPTION ) === self::webhookSignature();
	}

	/**
	 * Pede ao CRM as mensagens recebidas, se faltar. Nunca na hora: vai pela
	 * fila (abrir uma tela não espera o CRM). Nunca lança.
	 */
	public static function maybeSyncWebhook(): void {
		try {
			if ( ! self::needsInbound() || ! Connection::hasDevice() || ! Device::webhookReachable() || self::webhookReady() ) {
				return;
			}
			Queue::push(
				self::WEBHOOK_JOB,
				array(),
				array(
					'unique'   => 'crm:auto:webhook-sync',
					'attempts' => 3,
				)
			);
		} catch ( \Throwable $e ) {
			self::report( 'webhook', $e );
		}
	}

	/** Aparelho conectou (ou mudou): confere os eventos. @param mixed $status */
	public static function onCrmStatus( $status = '' ): void {
		if ( 'connected' === $status ) {
			self::maybeSyncWebhook();
		}
	}

	/**
	 * Tarefa da fila.
	 *
	 * @throws \RuntimeException para a fila tentar de novo.
	 */
	public static function syncWebhook( $payload = array(), $job = array() ): void {
		if ( ! Connection::hasDevice() || ! self::needsInbound() || self::webhookReady() ) {
			return;
		}
		if ( ! Device::ensureWebhook( false ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new \RuntimeException( 'Não foi possível atualizar o webhook do ' . Client::NAME . '.' );
		}
		update_option( self::WEBHOOK_OPTION, self::webhookSignature(), false );
	}

	// ── Painel ──────────────────────────────────────────────────────────────

	/** Chaves dos avisos no histórico "Últimos envios" do núcleo (nenhuma quando o PRO cuida). */
	public static function historyKinds(): array {
		return self::proHandles() ? array() : array_keys( self::definitions() );
	}

	public static function label( string $key ): ?string {
		$def = self::definition( $key );
		return null !== $def ? $def['label'] : null;
	}

	/**
	 * Reenvio pela loja (a linha do registro já foi reaberta). O aviso é
	 * montado de novo com o pedido de agora.
	 */
	public static function requeue( array $row ): bool {
		$key     = (string) ( $row['kind'] ?? '' );
		$orderId = (int) ( $row['order_id'] ?? 0 );
		if ( null === self::definition( $key ) || $orderId <= 0 ) {
			return false;
		}
		return Queue::push(
			self::JOB,
			array(
				'automation' => $key,
				'order_id'   => $orderId,
				'manual'     => true,
			),
			array(
				// Chave nova a cada reenvio (a do envio original pode estar presa como falha na fila).
				'unique'   => 'crm:auto-resend:' . (int) ( $row['id'] ?? 0 ) . ':' . time(),
				'attempts' => 3,
			)
		) > 0;
	}

	/**
	 * Tela WhatsApp e CRM: os avisos das extensões ativas. null = o WhatsApp
	 * automático do PRO cuida deles (a tela do PRO mostra).
	 *
	 * @return array{items: list<array>, samples: array<string, string>}|null
	 */
	public static function panel(): ?array {
		if ( self::proHandles() ) {
			return null;
		}
		$items = array();
		foreach ( self::definitions() as $key => $def ) {
			if ( ! self::available( $def ) ) {
				continue;
			}
			$samples   = self::samples( $def );
			$variables = array();
			foreach ( $def['variables'] as $variable => $label ) {
				$variables[] = array(
					'key'    => $variable,
					'label'  => $label,
					'sample' => $samples[ $variable ] ?? '',
				);
			}
			$items[] = array(
				'key'              => $key,
				'label'            => $def['label'],
				'description'      => $def['description'],
				'enabled'          => self::enabled( $key ),
				'template'         => self::customTemplate( $key ) ?? $def['template'],
				'default_template' => $def['template'],
				'customized'       => null !== self::customTemplate( $key ),
				'delay'            => is_array( $def['delay'] ) ? array(
					'value' => self::delayMinutes( $key ),
					'min'   => $def['delay']['min'],
					'max'   => $def['delay']['max'],
				) : null,
				'recipient'        => $def['recipient'],
				'marketing'        => $def['marketing'],
				'variables'        => $variables,
			);
		}

		// Valores do pedido de exemplo (prévia na tela igual à do envio).
		$values = array();
		foreach ( Templates::variables( OrderData::sample() ) as $variable => $value ) {
			$values[ (string) $variable ] = (string) $value;
		}
		return array(
			'items'   => $items,
			'samples' => $values,
		);
	}

	/**
	 * Mensagem de teste de um aviso para o WhatsApp da loja (painel; sai na hora).
	 *
	 * @param string|null $template texto ainda não salvo (o da tela); null = o salvo
	 * @return array{ok:bool, message:string}
	 */
	public static function sendTest( string $key, ?string $template = null ): array {
		$def = self::definition( $key );
		if ( null === $def || ! self::available( $def ) ) {
			return array(
				'ok'      => false,
				'message' => 'Aviso não encontrado.',
			);
		}
		if ( ! Connection::hasDevice() ) {
			return array(
				'ok'      => false,
				'message' => 'Conecte o WhatsApp da loja primeiro.',
			);
		}
		$phone = Connection::storePhone();
		if ( '' === $phone ) {
			return array(
				'ok'      => false,
				'message' => 'Cadastre o WhatsApp da loja em Configurações › Dados da loja para receber o teste.',
			);
		}
		if ( null !== $template ) {
			$template = mb_substr( str_replace( "\r\n", "\n", $template ), 0, self::TEMPLATE_MAX );
			$template = '' === trim( $template ) ? null : $template;
		} else {
			$template = self::template( $key );
		}
		$message = null !== $template ? Templates::build( $template, OrderData::sample(), self::samples( $def ), 'test:' . $key, $key ) : null;
		if ( null === $message ) {
			return array(
				'ok'      => false,
				'message' => 'O texto deste aviso está vazio.',
			);
		}

		$rowKey = 'test:' . gmdate( 'YmdHis' ) . ':' . wp_generate_password( 6, false, false );
		Ledger::open( $rowKey, Ledger::KIND_TEST, null, Phone::mask( $phone ) );
		Ledger::claim( $rowKey );

		$result = Messenger::send(
			$phone,
			"🧪 *Mensagem de teste*\n\n" . $message['text'],
			$message['buttons'],
			array(
				'track_id' => 'test:auto:' . $key,
				'throttle' => false,
				'timeout'  => 12,
			)
		);

		$code = (string) ( $result['error'] ?? $result['skipped'] ?? '' );
		switch ( Messenger::outcome( $result ) ) {
			case 'sent':
				Ledger::markSent( $rowKey, $result['message_id'] ?? null );
				return array(
					'ok'      => true,
					'message' => 'Teste enviado para ' . Phone::format( $phone ) . '. Confira no WhatsApp.',
				);
			case 'unknown':
				Ledger::markUnknown( $rowKey, $code, Messenger::describe( $result ) );
				return array(
					'ok'      => false,
					'message' => 'Sem confirmação do ' . Client::NAME . '. Confira no WhatsApp da loja antes de tentar de novo.',
				);
			default:
				Ledger::markFailed( $rowKey, $code, Messenger::describe( $result ) );
				return array(
					'ok'      => false,
					'message' => 'Não foi possível enviar o teste: ' . Messenger::describe( $result ),
				);
		}
	}

	// ── Internos ────────────────────────────────────────────────────────────

	public static function ledgerKey( int $orderId, string $key ): string {
		return 'order:' . $orderId . ':auto:' . $key;
	}

	/** O aviso pode ser agendado agora (envio, recurso, aviso e texto ligados)? */
	private static function ready( string $key, array $def ): bool {
		return Connection::canSendMessages() && self::available( $def ) && self::enabled( $key ) && null !== self::template( $key );
	}

	private static function saved(): array {
		if ( null === self::$saved ) {
			$raw         = get_option( self::OPTION, array() );
			self::$saved = is_array( $raw ) ? $raw : array();
		}
		return self::$saved;
	}

	/**
	 * Destinatário e variáveis na hora do envio (o pedido pode ter mudado).
	 *
	 * @return array{phone:string, extra:array<string, string>, skip:?array{0:string, 1:string}}
	 */
	private static function prepare( string $key, array $def, array $order, array $data ): array {
		$out = array(
			'phone' => 'store' === $def['recipient'] ? Connection::storePhone() : (string) $order['customer_phone'],
			'extra' => array(),
			'skip'  => null,
		);

		/**
		 * Prepara um aviso de extensão na hora do envio: telefone, variáveis
		 * extras ({reward}...) ou um motivo para não enviar. O mesmo filtro do
		 * WhatsApp automático do PRO.
		 *
		 * @param array  $prepared {phone, extra: array<'{variavel}', texto>, skip: null|[código, mensagem]}
		 * @param string $key      chave do aviso
		 * @param array  $order    pedido normalizado (Crm\OrderData)
		 * @param array  $data     o que a extensão mandou ao agendar
		 */
		$filtered = apply_filters( 'drope_delivery_whatsapp_automation_prepare', $out, $key, $order, $data );
		if ( is_array( $filtered ) ) {
			$out['phone'] = (string) ( $filtered['phone'] ?? $out['phone'] );
			$out['extra'] = array_map( 'strval', array_filter( (array) ( $filtered['extra'] ?? array() ), 'is_scalar' ) );
			$skip         = $filtered['skip'] ?? null;
			$out['skip']  = is_array( $skip ) ? array( (string) ( $skip[0] ?? 'SKIPPED' ), (string) ( $skip[1] ?? 'Não enviada.' ) ) : null;
		}

		if ( null === $out['skip'] && null === Messenger::toE164( $out['phone'] ) ) {
			$out['skip'] = 'store' === $def['recipient']
				? array( 'NO_STORE_PHONE', 'Cadastre o WhatsApp da loja em Configurações › Dados da loja.' )
				: array( 'invalid_phone', 'O pedido não tem um WhatsApp válido do cliente.' );
		}
		return $out;
	}

	/** Resultado do envio no registro (passageiro → exceção para a fila tentar de novo). */
	private static function settle( string $rowKey, array $result, int $attempt, int $max ): void {
		$code = (string) ( $result['error'] ?? $result['skipped'] ?? '' );
		switch ( Messenger::outcome( $result ) ) {
			case 'sent':
				Ledger::markSent( $rowKey, $result['message_id'] ?? null );
				return;

			case 'unknown':
				Ledger::markUnknown( $rowKey, $code, 'Sem confirmação do ' . Client::NAME . ': ' . Messenger::describe( $result ) . ' Confira no WhatsApp antes de reenviar.' );
				return;

			case 'final':
				if ( ! empty( $result['skipped'] ) ) {
					Ledger::markSkipped( $rowKey, $code, Messenger::describe( $result ) );
				} else {
					Ledger::markFailed( $rowKey, $code, Messenger::describe( $result ) );
				}
				return;
		}

		if ( $attempt >= $max ) {
			Ledger::markFailed( $rowKey, $code, Messenger::describe( $result ) );
		} else {
			Ledger::markRetrying( $rowKey, $code, Messenger::describe( $result ) );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new \RuntimeException( Client::NAME . ': ' . $code . ' — ' . Messenger::describe( $result ) );
	}

	/** Exemplos das variáveis do aviso (os da extensão ou o nome da variável). */
	private static function samples( array $def ): array {
		$out = array();
		foreach ( $def['variables'] as $variable => $label ) {
			$out[ $variable ] = $def['samples'][ $variable ] ?? '[' . $label . ']';
		}
		return $out;
	}

	private static function normalize( array $def ): array {
		$delay = null;
		if ( is_array( $def['delay'] ?? null ) ) {
			$min   = max( 0, (int) ( $def['delay']['min'] ?? 0 ) );
			$max   = max( $min, (int) ( $def['delay']['max'] ?? $min ) );
			$delay = array(
				'default' => max( $min, min( $max, (int) ( $def['delay']['default'] ?? $min ) ) ),
				'min'     => $min,
				'max'     => $max,
			);
		}
		$variables = array();
		foreach ( (array) ( $def['variables'] ?? array() ) as $variable => $label ) {
			if ( preg_match( '/^\{[a-z0-9_]{1,40}\}$/', (string) $variable ) ) {
				$variables[ (string) $variable ] = mb_substr( wp_strip_all_tags( (string) $label ), 0, 80 );
			}
		}
		$samples = array();
		foreach ( (array) ( $def['sample'] ?? array() ) as $variable => $value ) {
			if ( isset( $variables[ (string) $variable ] ) && is_scalar( $value ) ) {
				// Frases que entram coladas no texto (" Ele vale até...") guardam o espaço das pontas.
				$raw   = (string) $value;
				$clean = wp_strip_all_tags( $raw );
				if ( '' !== $clean ) {
					$clean = ( preg_match( '/^\s/u', $raw ) ? ' ' : '' ) . $clean . ( preg_match( '/\s$/u', $raw ) ? ' ' : '' );
				}
				$samples[ (string) $variable ] = mb_substr( $clean, 0, 200 );
			}
		}
		return array(
			'label'       => mb_substr( wp_strip_all_tags( (string) ( $def['label'] ?? 'Aviso' ) ), 0, 80 ),
			'description' => mb_substr( wp_strip_all_tags( (string) ( $def['description'] ?? '' ) ), 0, 200 ),
			'template'    => mb_substr( (string) ( $def['template'] ?? '' ), 0, self::TEMPLATE_MAX ),
			'enabled'     => (bool) ( $def['enabled'] ?? true ),
			'delay'       => $delay,
			'recipient'   => 'store' === ( $def['recipient'] ?? 'customer' ) ? 'store' : 'customer',
			'marketing'   => (bool) ( $def['marketing'] ?? false ),
			'variables'   => $variables,
			'samples'     => $samples,
			'module'      => isset( $def['module'] ) && '' !== (string) $def['module'] ? sanitize_key( (string) $def['module'] ) : null,
		);
	}

	private static function report( string $where, \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- só com WP_DEBUG; sem dados do cliente.
			error_log( sprintf( '[DROPE Delivery] Avisos das extensões %s: %s', $where, $e->getMessage() ) );
		}
	}
}
