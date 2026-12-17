<?php
/**
 * Dados públicos da loja para a vitrine (GET /store/config e o "boot" da
 * página). Nada de segredo, nada de dado de cliente.
 *
 *   {
 *     name, description, url, logo:?string, initial, whatsapp, phone, email, address:{line, city, state, cep},
 *     colors:{primary, contrast, text}, display:{mode:'grid'|'cards', columns:1-4},
 *     welcome_message, show_powered_by,
 *     status:{is_open, accepts_orders, closed_hint, force_status, closes_at, opens_at, opens_label, always_open, closed_message}
 *            (accepts_orders: aberta, ou fechada aceitando pedido pelo filtro drope_delivery_store_closed_orders),
 *     hours: list<{day, label, today:bool, slots: list<"18:00 às 23:00">}>,
 *     order:{modes:list<'delivery'|'pickup'|'dine_in'>, minimum:int, delivery_minutes, pickup_minutes,
 *            observations:bool, disposables:bool, require_email:bool},
 *     payments:{methods: list<{key, label, group:'now'|'delivery', hint}>, card_brands, card_surcharge:{type, value},
 *               pix_online, card_online, pix_manual, public_key:?string, max_installments, sdk_url:?string},
 *     delivery: Delivery\Fees::publicConfig() (ou o básico da taxa fixa),
 *     promotions: list<{code, headline, summary, type, format, amount, min_order, valid_until, first_order, remaining, category}>,
 *     welcome:?{title, message, parts: list<{text, strong:bool}>, code, discount, until:?string} (Boas-vindas: Storefront\Welcome),
 *     social: list<{key, label, url, color, icon}>,
 *     stages: list<{slug, name, color, role, is_default, is_terminal, is_cancellation, is_in_delivery, scope}>
 *             (as etapas do pedido na ordem do fluxo: o acompanhamento monta os passos com elas),
 *     pwa:{enabled, name, short_name}
 *   }
 *
 * O que vem das configurações fica em cache (grupo store, derrubado em toda
 * gravação); horário, entrega, promoções, boas-vindas e pagamentos são lidos a cada vez
 * (cada área tem o seu cache).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Cache;
use DropeDelivery\Core\Hook;
use DropeDelivery\Core\Settings;
use DropeDelivery\Store\Hours;
use DropeDelivery\Support\Date;

defined( 'ABSPATH' ) || exit;

final class StoreConfig {

	/** Rótulos das formas de pagamento (os mesmos do checkout do SaaS). */
	public const METHODS = array(
		'pix'              => array( 'Pix', 'now' ),
		'credit_card'      => array( 'Cartão de crédito', 'now' ),
		'debit_card'       => array( 'Cartão de débito', 'now' ),
		'pix_on_delivery'  => array( 'Pix na entrega', 'delivery' ),
		'cash'             => array( 'Dinheiro', 'delivery' ),
		'card_on_delivery' => array( 'Cartão na entrega', 'delivery' ),
	);

	private static ?array $memo = null;

	public static function get(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		$base = Cache::remember( 'store', 'storefront_config', DAY_IN_SECONDS, array( self::class, 'build' ) );
		$base = is_array( $base ) ? $base : self::build();

		$base['status']     = self::status();
		$base['hours']      = self::hours();
		$base['delivery']   = self::delivery();
		$base['payments']   = self::payments( $base['order']['modes'] ?? array() );
		$base['promotions'] = self::promotions();
		$base['welcome']    = Welcome::forStore();
		$base['stages']     = self::stages();
		// Depende da licença do PRO: decidido a cada página, fora do cache.
		$base['show_powered_by'] = PoweredBy::shows();

		/**
		 * Dados públicos da loja enviados para a vitrine (sem segredos).
		 *
		 * @param array $config
		 */
		return self::$memo = (array) Hook::filter( 'drope_delivery_storefront_config', $base );
	}

	/** Esquece o que foi lido nesta requisição (testes). */
	public static function flush(): void {
		self::$memo = null;
	}

	/**
	 * As etapas do pedido da loja, na ordem do fluxo (as do sistema e as que o
	 * dono criou no PRO), para o acompanhamento montar a barra de passos e
	 * escolher o desenho de cada etapa pelo papel dela (role, marcas), como o
	 * OrderScene do SaaS. Iguais para todos (nada de pedido aqui); o slug é
	 * único e liga a etapa do pedido (publicView) a esta lista. Lidas a cada vez:
	 * Statuses tem o próprio cache, e mexer nas etapas limpa a página da loja.
	 *
	 * @return list<array{slug: string, name: string, color: string, role: ?string, is_default: bool, is_terminal: bool, is_cancellation: bool, is_in_delivery: bool, scope: string}>
	 */
	public static function stages(): array {
		if ( ! class_exists( \DropeDelivery\Orders\Statuses::class ) ) {
			return array();
		}
		$out = array();
		foreach ( \DropeDelivery\Orders\Statuses::ordered() as $status ) {
			$out[] = array(
				'slug'            => (string) $status['slug'],
				'name'            => (string) $status['name'],
				'color'           => (string) $status['color'],
				'role'            => $status['role'] ?? null,
				'is_default'      => (bool) $status['is_default'],
				'is_terminal'     => (bool) $status['is_terminal'],
				'is_cancellation' => (bool) $status['is_cancellation'],
				'is_in_delivery'  => (bool) $status['is_in_delivery'],
				'scope'           => (string) ( $status['order_type_scope'] ?? \DropeDelivery\Orders\Statuses::SCOPE_ANY ),
			);
		}
		return $out;
	}

	/** Parte que só depende das configurações (vai para o cache). */
	public static function build(): array {
		$name    = Settings::storeName();
		$primary = Color::hex( Settings::string( 'primary_color' ), '#FF7E01' );
		$columns = max( 1, min( 4, Settings::int( 'product_columns', 2 ) ) );
		$mode    = Settings::string( 'menu_display_mode', 'cards' );
		$modes   = array_values( array_intersect( array( 'delivery', 'pickup', 'dine_in' ), (array) Settings::get( 'operation_modes', array() ) ) );

		return array(
			'name'            => $name,
			'description'     => Settings::string( 'description' ),
			'url'             => Urls::store(),
			'logo'            => self::logo(),
			'initial'         => mb_strtoupper( mb_substr( trim( $name ), 0, 1 ) ),
			'whatsapp'        => preg_replace( '/\D+/', '', Settings::string( 'whatsapp' ) ),
			'phone'           => Settings::string( 'phone' ),
			'email'           => Settings::string( 'email' ),
			'address'         => array(
				'line'  => Settings::string( 'address' ),
				'city'  => Settings::string( 'city' ),
				'state' => Settings::string( 'state' ),
				'cep'   => Settings::string( 'cep' ),
			),
			'colors'          => array(
				'primary'  => $primary,
				'contrast' => Color::readableOn( $primary ),
				'text'     => Color::textOnWhite( $primary ),
			),
			'display'         => array(
				'mode'    => in_array( $mode, array( 'grid', 'cards' ), true ) ? $mode : 'cards',
				'columns' => $columns,
			),
			'welcome_message' => Settings::string( 'welcome_message' ),
			'order'           => array(
				// Sem tipo marcado a loja aceita entrega e retirada (como no SaaS).
				'modes'            => array() !== $modes ? $modes : array( 'delivery', 'pickup' ),
				'minimum'          => max( 0, Settings::int( 'minimum_order_value' ) ),
				'delivery_minutes' => max( 0, Settings::int( 'estimated_delivery_minutes', 45 ) ),
				'pickup_minutes'   => max( 0, Settings::int( 'estimated_pickup_minutes', 20 ) ),
				'observations'     => Settings::bool( 'order_observations' ),
				'disposables'      => Settings::bool( 'disposable_items_prompt' ),
				'require_email'    => Settings::bool( 'require_customer_email' ),
			),
			'social'          => self::social(),
			'pwa'             => array(
				'enabled'    => Settings::bool( 'pwa_enabled' ),
				'name'       => Settings::string( 'pwa_name' ) ?: $name,
				'short_name' => Settings::string( 'pwa_short_name' ) ?: mb_substr( $name, 0, 12 ),
				'icon'       => Settings::string( 'pwa_icon_192_url' ) ?: ( self::logo() ?? '' ),
			),
		);
	}

	/** Logo (URL do tamanho médio do anexo, ou a URL gravada). */
	public static function logo(): ?string {
		$id = Settings::int( 'logo_id' );
		if ( $id > 0 ) {
			$url = wp_get_attachment_image_url( $id, 'thumbnail' );
			if ( $url ) {
				return (string) $url;
			}
		}
		$url = Settings::string( 'logo_url' );
		return '' !== $url ? $url : null;
	}

	/** Situação agora (aberta/fechada) com o texto "abre amanhã às 11h". */
	public static function status(): array {
		$status = Hours::status();
		$open   = (bool) $status['is_open'];
		$hint   = null;
		if ( ! $open ) {
			/**
			 * A loja fechada ainda recebe pedidos? (ex.: pedidos agendados do PRO)
			 * Devolva o texto curto que a vitrine põe depois do "Loja fechada"
			 * (ex.: "Agende seu pedido!"; '' = sem texto) para liberar o checkout
			 * com a loja fechada; null (padrão) = fechada não recebe pedido.
			 * O pedido continua passando pelas regras do servidor (Placement).
			 *
			 * @param string|null $hint
			 * @param array       $status Store\Hours::status()
			 */
			$hint = Hook::filter( 'drope_delivery_store_closed_orders', null, $status );
			$hint = is_string( $hint ) ? trim( $hint ) : null;
		}
		return array(
			'is_open'        => $open,
			'accepts_orders' => $open || null !== $hint,
			'closed_hint'    => null !== $hint && '' !== $hint ? $hint : null,
			'force_status'   => $status['force_status'],
			'closes_at'      => $status['closes_at'],
			'opens_at'       => $status['opens_at'],
			'opens_label'    => self::opensLabel( $status['opens_at'] ),
			'always_open'    => (bool) $status['always_open'],
			'closed_message' => Settings::string( 'closed_message' ),
		);
	}

	/** "hoje às 18h" | "amanhã às 11h30" | "sexta às 18h" | null. */
	public static function opensLabel( ?string $iso ): ?string {
		if ( null === $iso || '' === $iso ) {
			return null;
		}
		try {
			$open = ( new \DateTimeImmutable( $iso ) )->setTimezone( Date::tz() );
		} catch ( \Exception $e ) {
			return null;
		}
		$today = Date::now()->setTimezone( Date::tz() )->setTime( 0, 0 );
		$days  = (int) $today->diff( $open->setTime( 0, 0 ) )->format( '%r%a' );
		$time  = '00' === $open->format( 'i' ) ? $open->format( 'G' ) . 'h' : $open->format( 'G' ) . 'h' . $open->format( 'i' );

		if ( $days <= 0 ) {
			return 'hoje às ' . $time;
		}
		if ( 1 === $days ) {
			return 'amanhã às ' . $time;
		}
		$names = array( 'domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado' );
		return $names[ (int) $open->format( 'w' ) ] . ' às ' . $time;
	}

	/**
	 * Horários da semana para o perfil. Fechar às 23:59 é fechar à meia-noite
	 * (Store\Hours): mostra 00:00; das 00:00 à meia-noite vira "24 horas".
	 */
	public static function hours(): array {
		$today = strtolower( Date::now()->setTimezone( Date::tz() )->format( 'l' ) );
		$out   = array();
		foreach ( Hours::schedule() as $day => $slots ) {
			$out[] = array(
				'day'   => $day,
				'label' => Hours::LABELS[ $day ] ?? $day,
				'today' => $day === $today,
				'slots' => array_map(
					static function ( array $s ): string {
						$close = Hours::END_OF_DAY === $s['close'] ? '00:00' : $s['close'];
						return '00:00' === $s['open'] && '00:00' === $close ? '24 horas' : $s['open'] . ' às ' . $close;
					},
					$slots
				),
			);
		}
		return $out;
	}

	/** Entrega (do módulo de Entrega; sem ele, a taxa fixa das configurações). */
	public static function delivery(): array {
		$fees = '\DropeDelivery\Delivery\Fees';
		if ( class_exists( $fees ) && method_exists( $fees, 'publicConfig' ) ) {
			try {
				$config = $fees::publicConfig();
				if ( is_array( $config ) ) {
					return $config;
				}
			} catch ( \Throwable $e ) {
				// Cai no básico abaixo.
			}
		}
		$free = Settings::int( 'free_delivery_above' );
		return array(
			'mode'                     => 'fixed',
			'delivery_enabled'         => true,
			'fixed_fee'                => max( 0, Settings::int( 'delivery_fee_fixed' ) ),
			'free_above'               => $free > 0 ? $free : null,
			'minimum_order'            => max( 0, Settings::int( 'minimum_order_value' ) ),
			'estimated_minutes'        => Settings::int( 'estimated_delivery_minutes', 45 ),
			'pickup_estimated_minutes' => Settings::int( 'estimated_pickup_minutes', 20 ),
			'bairros'                  => array(),
			'requires_cep'             => false,
			'requires_bairro'          => false,
			'cep_lookup'               => false,
		);
	}

	/**
	 * Formas de pagamento que a vitrine mostra (a palavra final é do motor de
	 * pedidos, na cotação: Quote::payment_methods).
	 */
	public static function payments( array $modes = array() ): array {
		$caps    = self::capabilities();
		$allowed = self::allowedMethods( $caps );

		$methods = array();
		foreach ( self::METHODS as $key => [ $label, $group ] ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				continue;
			}
			$hint = '';
			if ( 'pix' === $key ) {
				if ( ! empty( $caps['pix_online'] ) ) {
					$hint = 'Aprovação na hora';
				} elseif ( ! empty( $caps['pix_manual'] ) ) {
					$hint = 'Pague com a chave Pix da loja';
				} else {
					$hint = 'A loja confirma o pagamento';
				}
			} elseif ( 'credit_card' === $key || 'debit_card' === $key ) {
				$hint = 'Pague agora com segurança';
			}
			$methods[] = array(
				'key'   => $key,
				'label' => $label,
				'group' => $group,
				'hint'  => $hint,
			);
		}

		/**
		 * Formas de pagamento mostradas na vitrine (antes da cotação).
		 *
		 * @param array $methods list<{key, label, group, hint}>
		 */
		$methods = (array) Hook::filter( 'drope_delivery_storefront_payment_methods', $methods );

		$type = Settings::string( 'card_surcharge_type', 'none' );

		return array(
			'methods'          => array_values( $methods ),
			'card_brands'      => array_values( array_filter( array_map( 'strval', (array) Settings::get( 'card_brands', array() ) ) ) ),
			'card_surcharge'   => array(
				'type'  => in_array( $type, array( 'fixed', 'percent' ), true ) ? $type : 'none',
				'value' => Settings::int( 'card_surcharge_value' ),
			),
			'pix_online'       => ! empty( $caps['pix_online'] ),
			'card_online'      => ! empty( $caps['card_online'] ),
			'pix_manual'       => ! empty( $caps['pix_manual'] ),
			'public_key'       => isset( $caps['public_key'] ) && is_string( $caps['public_key'] ) && '' !== $caps['public_key'] ? $caps['public_key'] : null,
			'max_installments' => max( 1, (int) ( $caps['max_installments'] ?? 1 ) ),
			'sdk_url'          => isset( $caps['sdk_url'] ) && is_string( $caps['sdk_url'] ) ? $caps['sdk_url'] : null,
		);
	}

	/**
	 * Formas aceitas no canal web: a mesma regra da cotação (Orders\Placement),
	 * para a vitrine nunca oferecer o que o pedido recusaria.
	 */
	private static function allowedMethods( array $caps ): array {
		$placement = '\DropeDelivery\Orders\Placement';
		if ( class_exists( $placement ) && method_exists( $placement, 'allowedPaymentMethods' ) ) {
			try {
				return array_values( array_map( 'strval', (array) $placement::allowedPaymentMethods( array( 'channel' => 'web' ) ) ) );
			} catch ( \Throwable $e ) {
				// Sem o motor de pedidos: regra local abaixo.
				unset( $e );
			}
		}
		$allowed = array();
		foreach ( (array) Settings::get( 'payment_methods', array() ) as $key => $on ) {
			if ( ! is_string( $key ) || ! $on ) {
				continue;
			}
			if ( ( 'credit_card' === $key || 'debit_card' === $key ) && empty( $caps['card_online'] ) ) {
				continue;
			}
			$allowed[] = $key;
		}
		return $allowed;
	}

	/** O que os gateways permitem (área de Pagamentos), sem segredos. */
	private static function capabilities(): array {
		$gateways = '\DropeDelivery\Payments\Gateways';
		if ( class_exists( $gateways ) && method_exists( $gateways, 'capabilities' ) ) {
			try {
				$caps = $gateways::capabilities();
				if ( is_array( $caps ) ) {
					return array_intersect_key(
						$caps,
						array_flip( array( 'pix_online', 'card_online', 'pix_manual', 'public_key', 'max_installments', 'pix_expiration_minutes', 'sdk_url' ) )
					);
				}
			} catch ( \Throwable $e ) {
				return array();
			}
		}
		return array();
	}

	/** Cupons públicos ativos (vitrine "Promoções"). */
	public static function promotions(): array {
		$service = '\DropeDelivery\Coupons\CouponService';
		if ( ! class_exists( $service ) || ! method_exists( $service, 'publicList' ) ) {
			return array();
		}
		try {
			$list = $service::publicList();
		} catch ( \Throwable $e ) {
			return array();
		}
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $c ) {
			if ( ! is_array( $c ) || empty( $c['code'] ) ) {
				continue;
			}
			$out[] = array(
				'code'        => (string) $c['code'],
				'headline'    => isset( $c['headline'] ) ? (string) $c['headline'] : '',
				'summary'     => isset( $c['summary'] ) ? (string) $c['summary'] : '',
				'type'        => isset( $c['type'] ) ? (string) $c['type'] : '',
				'format'      => isset( $c['format'] ) ? (string) $c['format'] : '',
				'amount'      => isset( $c['amount'] ) ? (int) $c['amount'] : 0,
				'min_order'   => isset( $c['min_order_value'] ) ? (int) $c['min_order_value'] : 0,
				'valid_until' => isset( $c['valid_until'] ) && '' !== (string) $c['valid_until'] ? (string) $c['valid_until'] : null,
				'first_order' => ! empty( $c['first_order_only'] ),
				'remaining'   => isset( $c['remaining'] ) ? (int) $c['remaining'] : null,
				'category'    => isset( $c['category']['name'] ) ? (string) $c['category']['name'] : null,
			);
		}
		return $out;
	}

	/**
	 * Capa do perfil (Store\ProfileCover, da área Loja), só para o HTML do
	 * servidor (o SVG é grande: não vai no JSON).
	 *
	 * @return array{kind:string, svg?:string, src?:string, srcset?:?string, width?:int, position?:int}|null
	 */
	public static function cover(): ?array {
		$cover = '\DropeDelivery\Store\ProfileCover';
		if ( ! class_exists( $cover ) || ! method_exists( $cover, 'forDisplay' ) ) {
			return null;
		}
		$data = Cache::remember(
			'store',
			'storefront_cover',
			DAY_IN_SECONDS,
			static function () use ( $cover ): array {
				try {
					$data = $cover::forDisplay( 'dd-cover', 'class="dd-cover__art" preserveAspectRatio="xMidYMid slice" aria-hidden="true" focusable="false"' );
				} catch ( \Throwable $e ) {
					$data = null;
				}
				return is_array( $data ) ? $data : array();
			}
		);
		return is_array( $data ) && array() !== $data ? $data : null;
	}

	/** Redes sociais (Store\SocialLinks, da área Loja). */
	public static function social(): array {
		$social = '\DropeDelivery\Store\SocialLinks';
		if ( ! class_exists( $social ) || ! method_exists( $social, 'forDisplay' ) ) {
			return array();
		}
		try {
			$links = $social::forDisplay();
		} catch ( \Throwable $e ) {
			return array();
		}
		return is_array( $links ) ? array_values( $links ) : array();
	}
}
