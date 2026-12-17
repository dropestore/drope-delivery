<?php
/**
 * Textos das mensagens de WhatsApp (porte do TemplateResolver do SaaS).
 *
 * Mesmas variáveis e mesmo jeito do SaaS: {order_number}, {items_list},
 * {total}..., variação {Oi|Olá} (spintax) e botões depois de "---BUTTONS---"
 * (rótulo|ação, até 3).
 *
 * O grátis manda dois textos:
 *  - aviso de pedido novo para a loja (o "order_new" do SaaS);
 *  - confirmação do pedido para o cliente (o aviso de etapa do SaaS com o
 *    resumo do pedido e o link de acompanhamento).
 * Modelos editáveis e um aviso por etapa são do PRO (filtro
 * drope_delivery_crm_template).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Crm;

use DropeDelivery\Core\Settings;
use DropeDelivery\Storefront\Urls;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class Templates {

	/** Aviso de pedido novo para o WhatsApp da loja (igual ao SaaS). */
	public const ORDER_NEW = "*Pedido nº {order_number}*\n\n*Itens:*\n{items_list}\n\n{observations}\n\n*Pagamento:* {payment_method}\n\n*Tipo:* {order_type}\n{estimated_time}\n\n*Total: {total}*\n\n{Bom trabalho|Novo pedido chegou|Pedido recebido}!";

	/** Aviso de etapa para o cliente (igual ao SaaS; o PRO usa em cada etapa). */
	public const STATUS = "*Pedido nº {order_number}*\n\nStatus: *{status}*\n\nLoja: {store_name}\n\n{Obrigado pela preferência|Agradecemos pela preferência}, {customer_name}!";

	/** Confirmação do pedido para o cliente: o aviso de etapa + o resumo do pedido + o link. */
	public const CONFIRMATION = "*Pedido nº {order_number}*\n\nStatus: *{status}*\n\n*Itens:*\n{items_list}\n\n{observations}\n\n*Pagamento:* {payment_method}\n\n*Tipo:* {order_type}\n{estimated_time}\n\n*Total: {total}*\n\nAcompanhe seu pedido: {tracking_url}\n\nLoja: {store_name}\n\n{Obrigado pela preferência|Agradecemos pela preferência}, {customer_name}!";

	/** Variáveis de link: a linha some quando não há link. */
	private const OPTIONAL_LINE_VARS = array( '{tracking_url}', '{payment_url}', '{review_url}', '{store_url}', '{pix_code}' );

	private const WEEKDAYS = array( 'domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado' );

	/**
	 * Texto (já resolvido) de um tipo de mensagem para um pedido.
	 *
	 * @param string $key 'order_new' (loja) | 'confirmation' (cliente) | 'status' (cliente, PRO)
	 * @return array{text:string, buttons:array<int, array{label:string, action:string}>}|null null = desligado
	 */
	public static function render( string $key, array $order, array $extra = array() ): ?array {
		$defaults = array(
			'order_new'    => self::ORDER_NEW,
			'confirmation' => self::CONFIRMATION,
			'status'       => self::STATUS,
		);

		/**
		 * Texto de uma mensagem antes das variáveis (o PRO troca pelos modelos da loja).
		 * Devolva '' para não mandar.
		 *
		 * @param string $template
		 * @param string $key   order_new | confirmation | status
		 * @param array  $order pedido normalizado (Crm\OrderData)
		 */
		$template = (string) apply_filters( 'drope_delivery_crm_template', $defaults[ $key ] ?? '', $key, $order );
		if ( '' === trim( $template ) || str_starts_with( $template, '__DISABLED__' ) ) {
			return null;
		}

		return self::build( $template, $order, $extra, $key . ':' . ( $order['id'] ?? 0 ), $key );
	}

	/**
	 * Mensagem pronta (texto e botões) de um texto qualquer, com as variáveis
	 * do pedido: a do render() e a dos avisos das extensões (Crm\Automations).
	 *
	 * @param array<string, string> $extra variáveis extras, têm prioridade
	 * @param string                $seed  mesma escolha de spintax a cada tentativa do mesmo envio
	 * @param string                $key   tipo da mensagem (vai para o filtro drope_delivery_crm_message)
	 * @return array{text:string, buttons:array<int, array{label:string, action:string}>}|null null = vazia
	 */
	public static function build( string $template, array $order, array $extra = array(), string $seed = '', string $key = '' ): ?array {
		$parsed = self::parse( $template );
		$text   = self::resolve( $parsed['text'], $order, $extra, $seed );

		$buttons = array();
		foreach ( $parsed['buttons'] as $b ) {
			$label  = self::resolve( $b['label'], $order, $extra, $seed );
			$action = self::resolve( $b['action'], $order, $extra, $seed );
			if ( '' !== $label ) {
				$buttons[] = array(
					'label'  => $label,
					'action' => $action,
				);
			}
		}

		/**
		 * Mensagem pronta (texto e botões), antes do envio.
		 *
		 * @param array  $message {text, buttons}
		 * @param string $key
		 * @param array  $order
		 */
		$message = apply_filters(
			'drope_delivery_crm_message',
			array(
				'text'    => $text,
				'buttons' => $buttons,
			),
			$key,
			$order
		);

		return is_array( $message ) && '' !== trim( (string) ( $message['text'] ?? '' ) )
			? array(
				'text'    => (string) $message['text'],
				'buttons' => array_values( (array) ( $message['buttons'] ?? array() ) ),
			)
			: null;
	}

	/**
	 * Separa os botões: "texto\n---BUTTONS---\nrótulo|ação\n...".
	 *
	 * @return array{text:string, buttons:array<int, array{label:string, action:string}>}
	 */
	public static function parse( string $template ): array {
		if ( ! str_contains( $template, '---BUTTONS---' ) ) {
			return array(
				'text'    => $template,
				'buttons' => array(),
			);
		}
		list( $text, $section ) = explode( '---BUTTONS---', $template, 2 );
		$buttons                = array();
		foreach ( explode( "\n", trim( $section ) ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			list( $label, $action ) = array_pad( explode( '|', $line, 2 ), 2, '' );
			$buttons[]              = array(
				'label'  => trim( $label ),
				'action' => trim( $action ),
			);
			if ( count( $buttons ) >= 3 ) {
				break;
			}
		}
		return array(
			'text'    => trim( $text ),
			'buttons' => $buttons,
		);
	}

	/**
	 * Troca as variáveis, resolve o spintax e limpa linhas vazias.
	 *
	 * @param array<string, string> $extra variáveis extras ({reason}...), têm prioridade
	 * @param string                $seed  mesma escolha de spintax a cada tentativa do mesmo envio
	 */
	public static function resolve( string $template, array $order, array $extra = array(), string $seed = '' ): string {
		$vars = array_merge( self::variables( $order ), $extra );

		// Linha com link vazio some inteira ("Acompanhe seu pedido: " sem link).
		$lines = array();
		foreach ( explode( "\n", self::stripIconVariables( $template ) ) as $line ) {
			$linkVars = array_filter( self::OPTIONAL_LINE_VARS, static fn ( string $v ): bool => str_contains( $line, $v ) );
			if ( ! empty( $linkVars ) ) {
				$filled = array_filter( $linkVars, static fn ( string $v ): bool => '' !== (string) ( $vars[ $v ] ?? '' ) );
				if ( empty( $filled ) ) {
					continue;
				}
			}
			$lines[] = $line;
		}

		$message = str_replace( array_keys( $vars ), array_map( 'strval', array_values( $vars ) ), implode( "\n", $lines ) );
		$message = self::resolveSpintax( $message, $seed );
		$message = (string) preg_replace( "/[ \t]+\n/", "\n", $message );
		$message = (string) preg_replace( "/\n{3,}/", "\n\n", $message );

		return trim( $message );
	}

	/** Todas as variáveis de um pedido. */
	public static function variables( array $order ): array {
		$name = self::displayName( (string) ( $order['customer_name'] ?? '' ) );
		$url  = self::trackingUrl( $order );

		$storePhone = trim( Settings::string( 'whatsapp' ) );
		if ( '' === $storePhone ) {
			$storePhone = trim( Settings::string( 'phone' ) );
		}

		return array(
			'{order_number}'        => (string) ( $order['number'] ?? '' ),
			'{customer_name}'       => $name ?? 'Cliente',
			'{customer_first_name}' => self::firstName( $name ) ?? 'Cliente',
			'{customer_phone}'      => Phone::format( (string) ( $order['customer_phone'] ?? '' ) ),
			'{total}'               => Money::format( (int) ( $order['total'] ?? 0 ) ),
			'{subtotal}'            => Money::format( (int) ( $order['subtotal'] ?? 0 ) ),
			'{delivery_fee}'        => Money::format( (int) ( $order['delivery_fee'] ?? 0 ) ),
			'{discount}'            => Money::format( (int) ( $order['discount'] ?? 0 ) ),
			'{status}'              => (string) ( $order['status']['name'] ?? '' ),
			'{store_name}'          => Settings::storeName(),
			'{store_phone}'         => '' !== $storePhone ? Phone::format( $storePhone ) : '',
			'{store_url}'           => Settings::storeUrl(),
			'{reason}'              => '',
			'{payment_method}'      => self::paymentLabel( (string) ( $order['payment_method'] ?? '' ) ),
			'{order_type}'          => self::orderTypeLabel( (string) ( $order['type'] ?? '' ) ),
			'{items_list}'          => self::itemsList( (array) ( $order['items'] ?? array() ) ),
			'{items_summary}'       => self::itemsSummary( (array) ( $order['items'] ?? array() ) ),
			'{observations}'        => '' !== trim( (string) ( $order['observations'] ?? '' ) ) ? 'Observação: (' . trim( (string) $order['observations'] ) . ')' : '',
			'{tracking_url}'        => $url,
			'{payment_url}'         => $url,
			'{review_url}'          => '',
			'{pix_code}'            => '',
			'{estimated_time}'      => self::estimatedTime( $order ),
			'{scheduled_for}'       => ! empty( $order['scheduled_for'] ) ? self::scheduleLabel( (string) $order['scheduled_for'] ) : '',
		);
	}

	/**
	 * Link de acompanhamento do pedido: o que o motor informar; senão o mesmo
	 * link que a loja mostra ao cliente depois do pedido (Storefront\Urls:
	 * página "Acompanhar pedido" ou a loja, com ?pedido=<token>). Esse link já
	 * passa pelo filtro drope_delivery_tracking_url; vazio = a linha some.
	 */
	public static function trackingUrl( array $order ): string {
		$url = (string) ( $order['tracking_url'] ?? '' );
		if ( '' === $url ) {
			$token = (string) ( $order['token'] ?? '' );
			if ( '' === $token ) {
				return '';
			}
			$url = Urls::tracking( $token );
		}
		return '' !== $url ? esc_url_raw( $url ) : '';
	}

	/**
	 * Nome para exibir: nome em CAIXA ALTA (comum no PDV) vira "Joao Silva".
	 */
	public static function displayName( ?string $name ): ?string {
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return null;
		}
		if ( mb_strtoupper( $name ) === $name && preg_match( '/\p{Lu}/u', $name ) ) {
			$name = mb_convert_case( mb_strtolower( $name ), MB_CASE_TITLE );
		}
		return $name;
	}

	/** Nome da forma de pagamento nas mensagens: o mesmo do painel (filtro drope_delivery_payment_method_label). */
	public static function paymentLabel( string $method ): string {
		return \DropeDelivery\Orders\PaymentMethods::label( $method );
	}

	public static function orderTypeLabel( string $type ): string {
		switch ( $type ) {
			case 'delivery':
				return 'Entrega';
			case 'pickup':
				return 'Retirada no local';
			case 'dine_in':
				return 'Consumir no local';
		}
		return $type;
	}

	/** {payment_icon} e {order_type_icon} de modelos antigos somem (o sistema não usa emoji). */
	public static function stripIconVariables( string $template ): string {
		return (string) preg_replace( '/\{(?:payment_icon|order_type_icon)\}[ \t]?/', '', $template );
	}

	// ── Internos ────────────────────────────────────────────────────────────

	private static function firstName( ?string $full ): ?string {
		if ( null === $full ) {
			return null;
		}
		$parts = preg_split( '/\s+/', trim( $full ) );
		$first = trim( (string) ( $parts[0] ?? '' ) );
		return '' !== $first ? $first : null;
	}

	/** "• 2x X-Tudo" + adicionais e observação de cada item (igual ao SaaS). */
	private static function itemsList( array $items ): string {
		$lines = array();
		foreach ( $items as $item ) {
			$lines[] = '• ' . (int) ( $item['quantity'] ?? 1 ) . 'x ' . (string) ( $item['name'] ?? 'Item' );
			foreach ( (array) ( $item['extras'] ?? array() ) as $extra ) {
				$qty     = (int) ( $extra['quantity'] ?? 1 );
				$lines[] = '      ' . ( $qty > 1 ? $qty . 'x ' : '' ) . (string) ( $extra['name'] ?? '' );
			}
			if ( '' !== trim( (string) ( $item['observations'] ?? '' ) ) ) {
				$lines[] = '      _Obs: ' . trim( (string) $item['observations'] ) . '_';
			}
		}
		return implode( "\n", $lines );
	}

	/** "3 itens: 2x X-Tudo, Coca-Cola 2 L" (igual ao SaaS). */
	private static function itemsSummary( array $items ): string {
		if ( empty( $items ) ) {
			return '';
		}
		$total = 0;
		$names = array();
		foreach ( $items as $item ) {
			$qty    = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			$total += $qty;
			if ( count( $names ) < 2 ) {
				$names[] = ( $qty > 1 ? $qty . 'x ' : '' ) . (string) ( $item['name'] ?? 'Item' );
			}
		}
		$word  = static fn ( int $n ): string => 1 === $n ? 'item' : 'itens';
		$shown = implode( ', ', $names );
		$more  = count( $items ) - count( $names );
		if ( $more > 0 ) {
			$shown .= ' +' . $more . ' ' . $word( $more );
		}
		return $total . ' ' . $word( $total ) . ': ' . $shown;
	}

	/** "(Estimativa: entre 45~50 minutos)" ou "(Agendado para sábado, 19/12, às 19:30)". */
	private static function estimatedTime( array $order ): string {
		if ( ! empty( $order['scheduled_for'] ) ) {
			return '(Agendado para ' . self::scheduleLabel( (string) $order['scheduled_for'] ) . ')';
		}
		$minutes = $order['estimated_minutes'] ?? null;
		if ( null === $minutes ) {
			$minutes = in_array( (string) ( $order['type'] ?? '' ), array( 'pickup', 'dine_in' ), true )
				? Settings::int( 'estimated_pickup_minutes' )
				: Settings::int( 'estimated_delivery_minutes' );
		}
		$minutes = (int) $minutes;
		return $minutes > 0 ? '(Estimativa: entre ' . $minutes . '~' . ( $minutes + 5 ) . ' minutos)' : '';
	}

	/** "hoje, 19/12, às 19:30" / "amanhã, ..." / "sábado, 19/12, às 19:30" (horário da loja). */
	private static function scheduleLabel( string $utc ): string {
		$at = Date::fromDb( $utc );
		if ( ! $at ) {
			return '';
		}
		$today = Date::now()->setTime( 0, 0 );
		$days  = (int) $today->diff( $at->setTime( 0, 0 ) )->format( '%r%a' );
		$day   = 0 === $days ? 'hoje' : ( 1 === $days ? 'amanhã' : self::WEEKDAYS[ (int) $at->format( 'w' ) ] );
		return $day . ', ' . $at->format( 'd/m' ) . ', às ' . $at->format( 'H:i' );
	}

	/** {opção 1|opção 2}: uma das opções (a mesma em cada nova tentativa do mesmo envio). */
	private static function resolveSpintax( string $text, string $seed ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/\{([^{}]*\|[^{}]*)\}/',
			static function ( array $m ) use ( $seed, &$i ): string {
				$options = explode( '|', $m[1] );
				$pick    = '' !== $seed ? abs( crc32( $seed . ':' . $i ) ) % count( $options ) : array_rand( $options );
				++$i;
				return $options[ $pick ];
			},
			$text
		);
	}
}
