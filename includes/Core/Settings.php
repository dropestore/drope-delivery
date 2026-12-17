<?php
/**
 * Configurações da loja.
 *
 * Duas opções por site:
 *  - drope_delivery_settings  (carregada junto com o WordPress, sem segredos)
 *  - drope_delivery_secrets   (não carregada automaticamente, tudo cifrado)
 *
 * Segredos (tokens de gateway, chave Pix, token do CRM...) nunca voltam para o
 * navegador: o painel recebe só "está preenchido" e os últimos 4 caracteres.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

use DropeDelivery\Support\Crypto;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION         = 'drope_delivery_settings';
	public const SECRETS_OPTION = 'drope_delivery_secrets';

	/** Segredos conhecidos (o painel mostra mascarado). Extensões somam pelo filtro (o PRO: as credenciais dos gateways). */
	public const SECRETS = array(
		'pix_key',
		'crm_token',
		'crm_device_token',
		'crm_webhook_secret',
	);

	/** @var array<int, array<string, mixed>> cache por site (multisite troca de site) */
	private static array $cache = array();

	/** @var array<int, array<string, string>> */
	private static array $secrets = array();

	public static function hooks(): void {
		// Outro processo (ou outro site da rede) mudou a opção: esquece o cache.
		add_action( 'update_option_' . self::OPTION, array( self::class, 'flush' ) );
		add_action( 'add_option_' . self::OPTION, array( self::class, 'flush' ) );
		add_action( 'update_option_' . self::SECRETS_OPTION, array( self::class, 'flush' ) );
		add_action( 'add_option_' . self::SECRETS_OPTION, array( self::class, 'flush' ) );
		add_action( 'switch_blog', array( self::class, 'flush' ) );
	}

	/** Valores padrão (loja recém-instalada). */
	public static function defaults(): array {
		$defaults = array(
			// Dados da loja.
			'name'                       => (string) get_bloginfo( 'name' ),
			'description'                => '',
			'logo_id'                    => 0,
			'logo_url'                   => '',
			'favicon_id'                 => 0,
			'favicon_url'                => '',
			'whatsapp'                   => '',
			'phone'                      => '',
			'email'                      => (string) get_option( 'admin_email' ),
			'address'                    => '',
			'cep'                        => '',
			'city'                       => '',
			'state'                      => '',

			// Aparência da loja online.
			'primary_color'              => '#FF7E01',
			'secondary_color'            => '#1A1A1A',
			'product_columns'            => 2,
			'menu_display_mode'          => 'cards',
			// Capa do perfil (Store\ProfileCover): modelo pronto ou foto (anexo da biblioteca).
			'profile_cover'              => array(
				'type'           => 'template',
				'template'       => 'lanches',
				'photo_id'       => 0,
				'photo'          => '',
				'photo_width'    => 0,
				'photo_sm'       => '',
				'photo_sm_width' => 0,
				'position'       => 50,
			),
			'welcome_message'            => '',
			// Selo "Feito com DROPE Delivery" na loja: o grátis mostra sempre; com o PRO, só se ligar (Storefront\PoweredBy).
			'show_powered_by'            => false,

			// Pedidos.
			'operation_modes'            => array( 'delivery', 'pickup' ),
			'minimum_order_value'        => 0,
			'disposable_items_prompt'    => false,
			'uses_tables'                => false,
			'estimated_delivery_minutes' => 45,
			'estimated_pickup_minutes'   => 20,
			'order_observations'         => true,
			'require_customer_email'     => false,

			// Horários.
			'business_hours'             => array(
				'monday'    => array(),
				'tuesday'   => array(),
				'wednesday' => array(),
				'thursday'  => array(),
				'friday'    => array(),
				'saturday'  => array(),
				'sunday'    => array(),
			),
			'close_order_buffer_minutes' => 0,
			'force_status'               => null,
			'closed_message'             => '',

			// Entrega (grátis: taxa fixa, por bairro ou por faixa de CEP).
			'delivery_pricing_mode'      => 'fixed',
			'delivery_fee_fixed'         => 0,
			'free_delivery_above'        => 0,

			// Formas de pagamento.
			'payment_methods'            => array(
				'cash'             => true,
				'card_on_delivery' => true,
				'pix_on_delivery'  => false,
				'pix'              => false,
				'credit_card'      => false,
			),
			'card_brands'                => array( 'Visa', 'Mastercard', 'Elo' ),
			'pix_key_type'               => 'random',
			'pix_beneficiary'            => '',
			'pix_city'                   => '',
			'card_surcharge_type'        => 'none',
			'card_surcharge_value'       => 0,

			// Drope CRM.
			'crm_enabled'                => false,
			'crm_device_id'              => '',
			'crm_sync_contacts'          => true,
			'crm_notify_store'           => true,
			'crm_notify_customer'        => true,

			// Painel.
			'sound_enabled'              => true,

			// Impressão do pedido (manual é grátis; a automática é do PRO).
			'printer_settings'           => array(
				'paper_width'      => 80,
				'font_size'        => 12,
				'show_service_fee' => false,
			),

			// Divulgação.
			'social_links'               => array(),
			'seo_title'                  => '',
			'seo_description'            => '',
			'seo_keywords'               => '',
			'seo_og_image_id'            => 0,
			'seo_og_image_url'           => '',

			// Aplicativo (PWA).
			'pwa_enabled'                => true,
			'pwa_name'                   => '',
			'pwa_short_name'             => '',
			'pwa_description'            => '',
			'pwa_theme_color'            => '#FF7E01',
			'pwa_background_color'       => '#FFFFFF',
			'pwa_icon_192_id'            => 0,
			'pwa_icon_192_url'           => '',
			'pwa_icon_512_id'            => 0,
			'pwa_icon_512_url'           => '',
			'pwa_display'                => 'standalone',
			'pwa_orientation'            => 'any',
			'pwa_categories'             => 'food,delivery',

			// Páginas criadas pelo assistente.
			'pages'                      => array(
				'store' => 0,
				'track' => 0,
			),
		);

		/**
		 * Padrões das configurações (extensões acrescentam as suas).
		 *
		 * Registre o filtro até drope_delivery_init: o cache das configurações é
		 * refeito logo depois desse gancho, então os padrões entram em tudo o que
		 * a requisição ler dali em diante.
		 *
		 * @param array $defaults
		 */
		return (array) apply_filters( 'drope_delivery_settings_defaults', $defaults );
	}

	/** Todas as configurações (padrões + salvas). */
	public static function all(): array {
		$blog = get_current_blog_id();
		if ( ! isset( self::$cache[ $blog ] ) ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();

			$merged = self::defaults();
			foreach ( $stored as $key => $value ) {
				// Grupos (arrays associativos) completam com os padrões; listas trocam inteiras.
				if ( is_array( $value ) && isset( $merged[ $key ] ) && is_array( $merged[ $key ] ) && ! \DropeDelivery\Support\Arr::isList( $merged[ $key ] ) && ! \DropeDelivery\Support\Arr::isList( $value ) ) {
					$merged[ $key ] = array_merge( $merged[ $key ], $value );
				} else {
					$merged[ $key ] = $value;
				}
			}
			self::$cache[ $blog ] = $merged;
		}
		return self::$cache[ $blog ];
	}

	/**
	 * Uma configuração. Aceita grupo.chave ("payment_methods.pix").
	 *
	 * @param mixed $default
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = self::all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		if ( str_contains( $key, '.' ) ) {
			$value = $all;
			foreach ( explode( '.', $key ) as $part ) {
				if ( ! is_array( $value ) || ! array_key_exists( $part, $value ) ) {
					return $default;
				}
				$value = $value[ $part ];
			}
			return $value;
		}
		return $default;
	}

	public static function bool( string $key ): bool {
		return (bool) self::get( $key, false );
	}

	public static function int( string $key, int $default = 0 ): int {
		$value = self::get( $key, $default );
		return is_numeric( $value ) ? (int) $value : $default;
	}

	public static function string( string $key, string $default = '' ): string {
		$value = self::get( $key, $default );
		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * Salva valores (mescla com os atuais). Valores já validados por quem chama.
	 */
	public static function update( array $values ): void {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$before = self::all();

		foreach ( $values as $key => $value ) {
			if ( in_array( $key, self::secretKeys(), true ) ) {
				continue; // segredos só por setSecret().
			}
			$stored[ (string) $key ] = $value;
		}

		update_option( self::OPTION, $stored, true );
		self::flush();

		/**
		 * Configurações salvas.
		 *
		 * @param array $values  o que mudou
		 * @param array $before  todas, antes
		 */
		do_action( 'drope_delivery_settings_updated', $values, $before );
		Cache::bump( 'store' );
	}

	// ── Segredos ────────────────────────────────────────────────────────────

	/** @return string[] */
	public static function secretKeys(): array {
		return array_values( array_unique( (array) apply_filters( 'drope_delivery_secret_keys', self::SECRETS ) ) );
	}

	private static function secrets(): array {
		$blog = get_current_blog_id();
		if ( ! isset( self::$secrets[ $blog ] ) ) {
			$stored                 = get_option( self::SECRETS_OPTION, array() );
			self::$secrets[ $blog ] = is_array( $stored ) ? $stored : array();
		}
		return self::$secrets[ $blog ];
	}

	/** Segredo decifrado (vazio se não houver). */
	public static function secret( string $key ): string {
		$all = self::secrets();
		return isset( $all[ $key ] ) ? Crypto::decrypt( (string) $all[ $key ] ) : '';
	}

	public static function hasSecret( string $key ): bool {
		$all = self::secrets();
		return ! empty( $all[ $key ] );
	}

	/** Grava (cifrado) ou apaga (null ou vazio) um segredo. */
	public static function setSecret( string $key, ?string $value ): void {
		$stored = get_option( self::SECRETS_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		if ( null === $value || '' === trim( $value ) ) {
			unset( $stored[ $key ] );
		} else {
			$stored[ $key ] = Crypto::encrypt( trim( $value ) );
		}

		if ( false === get_option( self::SECRETS_OPTION, false ) ) {
			add_option( self::SECRETS_OPTION, $stored, '', false );
		} else {
			update_option( self::SECRETS_OPTION, $stored, false );
		}
		self::flush();
	}

	/** Para o painel: { chave: { set: bool, hint: "••••a1b2" } }. */
	public static function secretHints( array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$value       = self::secret( $key );
			$out[ $key ] = array(
				'set'  => '' !== $value,
				'hint' => Crypto::mask( $value ),
			);
		}
		return $out;
	}

	public static function flush(): void {
		self::$cache   = array();
		self::$secrets = array();
	}

	// ── Atalhos usados em vários lugares ────────────────────────────────────

	public static function storeName(): string {
		$name = trim( self::string( 'name' ) );
		return '' !== $name ? $name : (string) get_bloginfo( 'name' );
	}

	/** Endereço da loja online (página criada pelo assistente) ou o início do site. */
	public static function storeUrl(): string {
		$page = (int) self::get( 'pages.store', 0 );
		if ( $page > 0 && 'publish' === get_post_status( $page ) ) {
			$url = get_permalink( $page );
			if ( $url ) {
				return $url;
			}
		}
		return home_url( '/' );
	}
}
