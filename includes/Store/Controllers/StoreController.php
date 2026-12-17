<?php
/**
 * Painel › Configurações da loja (porte do StoreController e do
 * UpdateStoreRequest do SaaS, sem o que é só do SaaS: plano, domínio,
 * endereço da loja, várias lojas).
 *
 *   GET   /dashboard/store   tela (Owner/Store/Index)
 *   PATCH /dashboard/store   salva (só os campos enviados)
 *
 * Cada campo do SaaS virou uma chave de Settings. Segredos (a chave Pix) vão
 * por Settings::setSecret e voltam para a tela só como {set, hint}. Em branco
 * = manter o atual.
 *
 * Extensões (PRO) somam campos pelos filtros
 * "drope_delivery_store_settings_props" e "drope_delivery_store_settings_save"
 * (segredos delas também, veja update()). O Pagamento online (gateways,
 * credenciais e webhooks) é do PRO: aqui ficam só as formas de pagamento e a
 * regra de que Pix e cartão online precisam de uma conta conectada
 * (filtro "drope_delivery_store_online_methods_ready").
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Store\Controllers;

use DropeDelivery\Core\Modules;
use DropeDelivery\Core\Settings;
use DropeDelivery\Delivery\Fees;
use DropeDelivery\Delivery\Zones;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Payments\Gateways;
use DropeDelivery\Payments\Reconciler;
use DropeDelivery\Store\PixKey;
use DropeDelivery\Store\ProfileCover;
use DropeDelivery\Store\SocialLinks;
use DropeDelivery\Storefront\PoweredBy;
use DropeDelivery\Support\Media;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class StoreController {

	/** Como o cliente recebe o pedido. */
	public const OPERATION_MODES = array( 'delivery', 'pickup', 'dine_in' );

	/** Pix e cartão pela internet: só com uma conta de pagamento conectada. */
	public const ONLINE_METHODS = array( 'pix', 'credit_card' );

	/** Bandeiras que a loja aceita na maquininha (o cliente vê na finalização). */
	public const CARD_BRANDS = array( 'Visa', 'Mastercard', 'Elo', 'Hipercard', 'American Express', 'Diners Club', 'Alelo', 'Pluxee', 'VR', 'Ticket' );

	public const STATES = array( 'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO' );

	/** Segredos que a tela mostra mascarados. */
	public const SECRETS = array( 'pix_key' );

	private const MB = 1048576;

	/**
	 * Imagens da tela: campo do arquivo => [chave do id, chave do endereço,
	 * tamanho do WordPress, limite em bytes, campo "remover"].
	 */
	private const IMAGES = array(
		'logo_file'         => array( 'logo_id', 'logo_url', 'medium', 2 * self::MB, 'remove_logo' ),
		'favicon_file'      => array( 'favicon_id', 'favicon_url', 'full', 1 * self::MB, 'remove_favicon' ),
		'seo_og_image_file' => array( 'seo_og_image_id', 'seo_og_image_url', 'full', 2 * self::MB, 'remove_seo_og_image' ),
		'pwa_icon_192_file' => array( 'pwa_icon_192_id', 'pwa_icon_192_url', 'full', 1 * self::MB, 'remove_pwa_icon_192' ),
		'pwa_icon_512_file' => array( 'pwa_icon_512_id', 'pwa_icon_512_url', 'full', 2 * self::MB, 'remove_pwa_icon_512' ),
	);

	/** Campos de cada grupo que marcam o passo do "Primeiros passos" como revisado. */
	private const PAYMENT_KEYS  = array( 'payment_methods', 'card_brands', 'pix_key_type', 'pix_key', 'remove_pix_key', 'pix_beneficiary', 'pix_city', 'card_surcharge_type', 'card_surcharge_value', 'gateways' );
	private const DELIVERY_KEYS = array( 'delivery_pricing_mode', 'delivery_fee_fixed', 'free_delivery_above', 'estimated_delivery_minutes', 'estimated_pickup_minutes' );

	public function index( Request $request ): Response {
		return Response::page(
			'Owner/Store/Index',
			array(
				'store'         => self::props(),
				'secrets'       => Settings::secretHints( self::SECRETS ),
				'deliveryZones' => static fn () => Zones::forPanel(),
				'options'       => array(
					'card_brands'    => self::CARD_BRANDS,
					'delivery_modes' => Fees::modes(),
					'max_upload'     => (int) wp_max_upload_size(),
					'timezone'       => wp_timezone_string(),
				),
				// Passos dos "Primeiros passos" já conferidos (a tela oferece "Está tudo certo").
				'reviewed'      => array(
					'payments' => (bool) get_option( 'drope_delivery_payments_reviewed' ),
					'delivery' => (bool) get_option( 'drope_delivery_delivery_reviewed' ),
				),
			)
		);
	}

	/**
	 * Configurações no formato da tela (sem segredos).
	 */
	public static function props(): array {
		$s       = Settings::all();
		$methods = array_keys( array_filter( (array) ( $s['payment_methods'] ?? array() ) ) );
		$printer = (array) ( $s['printer_settings'] ?? array() );
		$page    = (int) ( $s['pages']['store'] ?? 0 );

		$storePage = null;
		if ( $page > 0 && 'publish' === get_post_status( $page ) ) {
			$storePage = array(
				'id'       => $page,
				'title'    => get_the_title( $page ),
				'edit_url' => current_user_can( 'edit_post', $page ) ? (string) get_edit_post_link( $page, 'raw' ) : null,
			);
		}

		$store = array(
			// Sua loja.
			'name'                       => (string) $s['name'],
			'description'                => (string) $s['description'],
			'whatsapp'                   => '' !== (string) $s['whatsapp'] ? Phone::format( (string) $s['whatsapp'] ) : '',
			'email'                      => (string) $s['email'],
			'address'                    => (string) $s['address'],
			'cep'                        => (string) ( Zones::formatCep( (string) $s['cep'] ) ?? '' ),
			'city'                       => (string) $s['city'],
			'state'                      => (string) $s['state'],
			'logo'                       => self::imageUrl( $s['logo_id'] ?? 0, 'medium', (string) ( $s['logo_url'] ?? '' ) ),
			'favicon'                    => self::imageUrl( $s['favicon_id'] ?? 0, 'full', (string) ( $s['favicon_url'] ?? '' ) ),
			'store_url'                  => Settings::storeUrl(),
			'store_page'                 => $storePage,

			// Aparência.
			'primary_color'              => (string) $s['primary_color'],
			'secondary_color'            => (string) $s['secondary_color'],
			'product_columns'            => max( 1, min( 4, (int) $s['product_columns'] ) ),
			'menu_display_mode'          => 'grid' === $s['menu_display_mode'] ? 'grid' : 'cards',
			'show_powered_by'            => (bool) $s['show_powered_by'],
			'powered_by_required'        => PoweredBy::required(),
			'profile_cover'              => ProfileCover::settings(),

			// Pedidos.
			'operation_modes'            => array_values( array_intersect( self::OPERATION_MODES, (array) $s['operation_modes'] ) ),
			'minimum_order_value'        => max( 0, (int) $s['minimum_order_value'] ),
			'disposable_items_prompt'    => (bool) $s['disposable_items_prompt'],
			'uses_tables'                => (bool) ( $s['uses_tables'] ?? false ),

			// Entrega.
			'delivery_pricing_mode'      => Fees::mode(),
			'delivery_fee_fixed'         => max( 0, (int) $s['delivery_fee_fixed'] ),
			'free_delivery_above'        => max( 0, (int) $s['free_delivery_above'] ),
			'estimated_delivery_minutes' => max( 1, (int) $s['estimated_delivery_minutes'] ),
			'estimated_pickup_minutes'   => max( 1, (int) $s['estimated_pickup_minutes'] ),

			// Formas de pagamento.
			'payment_methods'            => array_values( array_intersect( self::paymentMethodKeys(), $methods ) ),
			'card_brands'                => array_values( array_intersect( self::CARD_BRANDS, (array) $s['card_brands'] ) ),
			'pix_key_type'               => in_array( $s['pix_key_type'], PixKey::TYPES, true ) ? (string) $s['pix_key_type'] : 'random',
			'pix_beneficiary'            => (string) $s['pix_beneficiary'],
			'pix_city'                   => (string) $s['pix_city'],
			'card_surcharge_type'        => in_array( $s['card_surcharge_type'], array( 'none', 'fixed', 'percent' ), true ) ? (string) $s['card_surcharge_type'] : 'none',
			'card_surcharge_value'       => max( 0, (int) $s['card_surcharge_value'] ),

			// Pagamento online (os gateways e a tela deles são do PRO).
			// Pix e cartão online podem ser ligados agora? (há conta de pagamento conectada)
			'online_ready'               => self::onlineReady(),
			// Cobranças abertas de um gateway que saiu (PRO desativado ou licença vencida).
			'online_orphans'             => Reconciler::orphans(),

			// Impressão.
			'printer_settings'           => array(
				'paper_width'      => in_array( (int) ( $printer['paper_width'] ?? 80 ), array( 56, 76, 80 ), true ) ? (int) $printer['paper_width'] : 80,
				'font_size'        => max( 8, min( 48, (int) ( $printer['font_size'] ?? 12 ) ) ),
				'show_service_fee' => (bool) ( $printer['show_service_fee'] ?? false ),
			),

			// Google e redes sociais.
			'social_links'               => SocialLinks::inputValues( (array) $s['social_links'] ),
			'seo_title'                  => (string) $s['seo_title'],
			'seo_description'            => (string) $s['seo_description'],
			'seo_keywords'               => (string) $s['seo_keywords'],
			'seo_og_image'               => self::imageUrl( $s['seo_og_image_id'] ?? 0, 'full', (string) ( $s['seo_og_image_url'] ?? '' ) ),

			// Aplicativo (PWA).
			'pwa_enabled'                => (bool) $s['pwa_enabled'],
			'pwa_name'                   => (string) $s['pwa_name'],
			'pwa_short_name'             => (string) $s['pwa_short_name'],
			'pwa_description'            => (string) $s['pwa_description'],
			'pwa_theme_color'            => (string) $s['pwa_theme_color'],
			'pwa_background_color'       => (string) $s['pwa_background_color'],
			'pwa_icon_192'               => self::imageUrl( $s['pwa_icon_192_id'] ?? 0, 'full', (string) ( $s['pwa_icon_192_url'] ?? '' ) ),
			'pwa_icon_512'               => self::imageUrl( $s['pwa_icon_512_id'] ?? 0, 'full', (string) ( $s['pwa_icon_512_url'] ?? '' ) ),
			'pwa_display'                => (string) $s['pwa_display'],
			'pwa_orientation'            => (string) $s['pwa_orientation'],
			'pwa_categories'             => (string) $s['pwa_categories'],
		);

		/**
		 * Configurações enviadas à tela Configurações da loja (extensões
		 * somam as delas; nunca coloque segredos aqui).
		 *
		 * @param array $store
		 */
		return (array) apply_filters( 'drope_delivery_store_settings_props', $store );
	}

	public function update( Request $request ): Response {
		$data    = $request->validate( self::rules(), self::labels() );
		$current = Settings::all();
		$values  = array();
		$secrets = array();
		$errors  = array();

		// ── Campos simples ──────────────────────────────────────────────────
		$strings = array( 'name', 'description', 'email', 'address', 'city', 'menu_display_mode', 'seo_title', 'seo_description', 'seo_keywords', 'pix_key_type', 'pix_beneficiary', 'pix_city', 'card_surcharge_type', 'pwa_name', 'pwa_short_name', 'pwa_description', 'pwa_display', 'pwa_orientation', 'pwa_categories' );
		foreach ( $strings as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$values[ $key ] = (string) ( $data[ $key ] ?? '' );
			}
		}

		$ints = array( 'product_columns', 'minimum_order_value', 'delivery_fee_fixed', 'free_delivery_above', 'estimated_delivery_minutes', 'estimated_pickup_minutes', 'card_surcharge_value' );
		foreach ( $ints as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$values[ $key ] = max( 0, (int) ( $data[ $key ] ?? 0 ) );
			}
		}

		foreach ( array( 'disposable_items_prompt', 'show_powered_by', 'pwa_enabled' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$values[ $key ] = (bool) $data[ $key ];
			}
		}
		// Mesas são do PRO: sem o recurso, o valor não muda.
		if ( array_key_exists( 'uses_tables', $data ) && Modules::active( 'tables' ) ) {
			$values['uses_tables'] = (bool) $data['uses_tables'];
		}

		foreach ( array( 'primary_color', 'secondary_color', 'pwa_theme_color', 'pwa_background_color' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$values[ $key ] = self::hex6( (string) $data[ $key ] );
			}
		}

		if ( array_key_exists( 'whatsapp', $data ) ) {
			$values['whatsapp'] = (string) ( $data['whatsapp'] ?? '' );
		}

		if ( array_key_exists( 'cep', $data ) ) {
			$raw = trim( (string) ( $data['cep'] ?? '' ) );
			$cep = Zones::cleanCep( $raw );
			if ( '' !== $raw && null === $cep ) {
				$errors['cep'] = 'Informe um CEP válido.';
			}
			$values['cep'] = (string) $cep;
		}

		if ( array_key_exists( 'state', $data ) ) {
			$state = strtoupper( (string) ( $data['state'] ?? '' ) );
			if ( '' !== $state && ! in_array( $state, self::STATES, true ) ) {
				$errors['state'] = 'Use a sigla do estado, como SP.';
			}
			$values['state'] = $state;
		}

		// ── Pedidos ─────────────────────────────────────────────────────────
		if ( array_key_exists( 'operation_modes', $data ) ) {
			$modes = array_values( array_intersect( self::OPERATION_MODES, (array) ( $data['operation_modes'] ?? array() ) ) );
			if ( empty( $modes ) ) {
				$errors['operation_modes'] = 'Marque pelo menos uma opção para os clientes conseguirem fazer pedidos.';
			}
			$values['operation_modes'] = $modes;
		}

		// ── Entrega ─────────────────────────────────────────────────────────
		if ( array_key_exists( 'delivery_pricing_mode', $data ) ) {
			$mode = Fees::canonicalMode( (string) $data['delivery_pricing_mode'] );
			if ( ! in_array( $mode, Fees::modes(), true ) ) {
				$errors['delivery_pricing_mode'] = 'Escolha como a taxa de entrega é calculada.';
			}
			$values['delivery_pricing_mode'] = $mode;
		}

		// ── Chave Pix (Pix na entrega) ───────────────────────────────────────
		$pixType  = (string) ( $values['pix_key_type'] ?? $current['pix_key_type'] );
		$newPix   = trim( (string) ( $data['pix_key'] ?? '' ) );
		$savedPix = Settings::secret( 'pix_key' );
		if ( '' !== $newPix ) {
			try {
				$secrets['pix_key'] = PixKey::normalize( $pixType, $newPix );
			} catch ( \InvalidArgumentException $e ) {
				$errors['pix_key'] = $e->getMessage();
			}
		} elseif ( ! empty( $data['remove_pix_key'] ) ) {
			$secrets['pix_key'] = null;
		} elseif ( '' !== $savedPix && $pixType !== $current['pix_key_type'] && ! PixKey::isValid( $pixType, $savedPix ) ) {
			$errors['pix_key'] = 'A chave salva não combina com o tipo escolhido. Digite a chave de novo.';
		}
		$pixKey = array_key_exists( 'pix_key', $secrets ) ? (string) $secrets['pix_key'] : $savedPix;

		// ── Formas de pagamento ─────────────────────────────────────────────
		$map          = array();
		$savedMethods = (array) $current['payment_methods'];
		foreach ( self::paymentMethodKeys() as $key ) {
			$map[ $key ] = array_key_exists( 'payment_methods', $data )
				? in_array( $key, (array) ( $data['payment_methods'] ?? array() ), true )
				: ! empty( $savedMethods[ $key ] );
		}

		// Pix e cartão online só com uma conta de pagamento pronta (com o que vai
		// ser salvo agora). Sem nenhum gateway registrado (PRO desativado ou
		// licença vencida), o que já estava ligado fica como está: a loja deixa
		// de oferecer (Gateways::capabilities) e volta sozinha com o gateway.
		// Só contam os gateways que cobram o Pix ou o cartão online do núcleo: os de
		// uma extensão com forma própria (ex.: `wc_*` do WooCommerce, supportsPix e
		// supportsCard falsos) não tornam o Pix e o cartão online possíveis.
		$ready      = self::onlineReady( $values, $request );
		$gatewaysOn = array() !== array_filter(
			Gateways::all(),
			static fn ( $gateway ): bool => $gateway->supportsPix() || $gateway->supportsCard()
		);

		$paymentsTouched = array_key_exists( 'payment_methods', $data );
		foreach ( self::ONLINE_METHODS as $method ) {
			if ( empty( $map[ $method ] ) || ! empty( $ready[ $method ] ) ) {
				continue;
			}
			if ( empty( $savedMethods[ $method ] ) ) {
				// Ligando agora, sem conta pronta.
				$errors['payment_methods'] = $gatewaysOn
					? 'Para ligar o Pix online e o cartão online, conecte uma conta de pagamento em “Pagamento online”.'
					: 'O Pix online e o cartão online precisam do Pagamento online do DROPE Delivery PRO.';
			} elseif ( $gatewaysOn ) {
				$map[ $method ]  = false; // a conta saiu: desliga.
				$paymentsTouched = true;
			}
		}
		if ( $paymentsTouched ) {
			if ( ! in_array( true, $map, true ) && ! isset( $errors['payment_methods'] ) ) {
				$errors['payment_methods'] = 'Ligue pelo menos uma forma de pagamento.';
			}
			$values['payment_methods'] = $map;
		}
		if ( ( $paymentsTouched || array_key_exists( 'pix_key_type', $data ) || ! empty( $data['remove_pix_key'] ) ) && ! empty( $map['pix_on_delivery'] ) && '' === $pixKey && ! isset( $errors['pix_key'] ) ) {
			$errors['pix_key'] = 'Preencha a chave Pix para usar o Pix na entrega.';
		}

		if ( array_key_exists( 'card_brands', $data ) ) {
			$values['card_brands'] = array_values( array_intersect( self::CARD_BRANDS, (array) ( $data['card_brands'] ?? array() ) ) );
		}

		if ( array_key_exists( 'card_surcharge_type', $values ) || array_key_exists( 'card_surcharge_value', $values ) ) {
			$type  = (string) ( $values['card_surcharge_type'] ?? $current['card_surcharge_type'] );
			$value = (int) ( $values['card_surcharge_value'] ?? $current['card_surcharge_value'] );
			if ( 'none' === $type ) {
				$values['card_surcharge_value'] = 0;
			} elseif ( $value <= 0 ) {
				$errors['card_surcharge_value'] = 'Informe o valor da taxa (ou escolha “Sem taxa”).';
			} elseif ( 'percent' === $type && $value > 10000 ) {
				$errors['card_surcharge_value'] = 'O máximo é 100%.';
			}
		}

		// ── Impressão ───────────────────────────────────────────────────────
		if ( isset( $data['printer_settings'] ) && is_array( $data['printer_settings'] ) ) {
			$printer                    = array_merge( (array) $current['printer_settings'], $data['printer_settings'] );
			$values['printer_settings'] = array(
				'paper_width'      => (int) $printer['paper_width'],
				'font_size'        => (int) $printer['font_size'],
				'show_service_fee' => (bool) $printer['show_service_fee'],
			);
		}

		// ── Redes sociais ───────────────────────────────────────────────────
		if ( array_key_exists( 'social_links', $data ) ) {
			try {
				$values['social_links'] = SocialLinks::merge( (array) $current['social_links'], (array) ( $data['social_links'] ?? array() ) );
			} catch ( ValidationException $e ) {
				$errors += $e->errors();
			}
		}

		// ── Capa do perfil (confere antes de enviar a foto) ──────────────────
		$coverInput = isset( $data['profile_cover'] ) && is_array( $data['profile_cover'] ) ? $data['profile_cover'] : null;
		$coverFile  = $request->file( 'profile_cover_photo' );
		if ( null !== $coverInput ) {
			$saved = ProfileCover::settings();
			$type  = (string) ( $coverInput['type'] ?? $saved['type'] );
			if ( 'template' === $type && ! array_key_exists( (string) ( $coverInput['template'] ?? $saved['template'] ), ProfileCover::templates() ) ) {
				$errors['profile_cover.template'] = 'Escolha um dos modelos de capa.';
			}
			if ( 'photo' === $type && null === $coverFile && null === $saved['photo'] ) {
				$errors['profile_cover_photo'] = 'Envie uma foto para a capa.';
			}
		}

		/**
		 * Valores a salvar nas Configurações da loja. Extensões validam e
		 * somam os campos delas (lance ValidationException para recusar).
		 *
		 * Segredo de extensão (chave registrada no filtro
		 * drope_delivery_secret_keys) pode vir em $values: vai cifrado por
		 * Settings::setSecret, só se o resto estiver certo (null ou '' apaga).
		 *
		 * @param array   $values  chave => valor
		 * @param Request $request formulário enviado
		 */
		try {
			$values = (array) apply_filters( 'drope_delivery_store_settings_save', $values, $request );
		} catch ( ValidationException $e ) {
			$errors += $e->errors();
		}
		foreach ( array_diff( Settings::secretKeys(), self::SECRETS ) as $key ) {
			if ( array_key_exists( $key, $values ) ) {
				$secrets[ $key ] = null === $values[ $key ] ? null : (string) $values[ $key ];
				unset( $values[ $key ] );
			}
		}

		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors );
		}

		// ── Imagens (por último: só sobe arquivo com o resto certo) ──────────
		foreach ( self::IMAGES as $fileKey => $image ) {
			list( $idKey, $urlKey, $size, $maxBytes, $removeKey ) = $image;

			$file = $request->file( $fileKey );
			if ( null !== $file ) {
				$isFavicon = 'favicon_file' === $fileKey;
				$mimes     = $isFavicon ? Media::IMAGE_MIMES + array( 'ico' => 'image/x-icon' ) : Media::IMAGE_MIMES;
				if ( $isFavicon ) {
					add_filter( 'getimagesize_mimes_to_exts', array( self::class, 'icoMimes' ) );
				}
				try {
					$id = Media::upload( $file, $fileKey, $mimes, $maxBytes );
				} finally {
					if ( $isFavicon ) {
						remove_filter( 'getimagesize_mimes_to_exts', array( self::class, 'icoMimes' ) );
					}
				}

				$values[ $idKey ]  = $id;
				$values[ $urlKey ] = (string) self::imageUrl( $id, $size );
			} elseif ( ! empty( $data[ $removeKey ] ) ) {
				$values[ $idKey ]  = 0;
				$values[ $urlKey ] = '';
			}
		}

		if ( null !== $coverInput || null !== $coverFile ) {
			$photoId = null;
			if ( null !== $coverFile ) {
				$photoId = Media::upload(
					$coverFile,
					'profile_cover_photo',
					array(
						'jpg|jpeg|jpe' => 'image/jpeg',
						'png'          => 'image/png',
						'webp'         => 'image/webp',
					),
					ProfileCover::MAX_PHOTO_BYTES
				);
			}
			$values['profile_cover'] = ProfileCover::merge( $coverInput ?? array(), $photoId );
		}

		// ── Grava ───────────────────────────────────────────────────────────
		foreach ( $secrets as $key => $value ) {
			Settings::setSecret( $key, $value );
		}
		if ( ! empty( $values ) ) {
			Settings::update( $values );
		}

		if ( array_intersect( self::PAYMENT_KEYS, array_keys( $request->all() ) ) ) {
			update_option( 'drope_delivery_payments_reviewed', 1, true );
		}
		if ( array_intersect( self::DELIVERY_KEYS, array_keys( $data ) ) ) {
			update_option( 'drope_delivery_delivery_reviewed', 1, true );
		}

		return Response::back()->with( 'success', 'Configurações salvas com sucesso!' );
	}

	/** Formas de pagamento conhecidas (as do núcleo + as que extensões somam nos padrões). */
	public static function paymentMethodKeys(): array {
		$defaults = Settings::defaults();
		return array_map( 'strval', array_keys( (array) ( $defaults['payment_methods'] ?? array() ) ) );
	}

	/**
	 * Pix e cartão online podem ficar ligados? Fora do salvamento, o estado de
	 * agora (há gateway configurado que faz a forma); no salvamento, o PRO
	 * responde com o que vai ser salvo (ex.: credenciais coladas agora).
	 *
	 * @param array        $values  o que vai ser salvo (vazio fora do salvamento)
	 * @param Request|null $request formulário enviado (null fora do salvamento)
	 * @return array{pix: bool, credit_card: bool}
	 */
	public static function onlineReady( array $values = array(), ?Request $request = null ): array {
		/**
		 * Pix e cartão online podem ser ligados? (true quando o gateway que
		 * cobra a forma está conectado).
		 *
		 * @param array<string, bool> $ready   { pix: bool, credit_card: bool }
		 * @param array               $values  o que vai ser salvo
		 * @param Request|null        $request formulário enviado (null fora do salvamento)
		 */
		$ready = (array) apply_filters(
			'drope_delivery_store_online_methods_ready',
			array(
				'pix'         => null !== Gateways::pixGateway(),
				'credit_card' => null !== Gateways::cardGateway(),
			),
			$values,
			$request
		);

		return array(
			'pix'         => ! empty( $ready['pix'] ),
			'credit_card' => ! empty( $ready['credit_card'] ),
		);
	}

	/** Regras de validação (UpdateStoreRequest do SaaS). Tudo opcional: só valida o que veio. */
	private static function rules(): array {
		$hex = 'regex:/^#([0-9a-f]{3}|[0-9a-f]{6})$/i';

		$rules = array(
			'name'                              => 'sometimes|required|string|min:2|max:100',
			'description'                       => 'sometimes|nullable|text|max:300',
			'whatsapp'                          => 'sometimes|nullable|phone',
			'email'                             => 'sometimes|nullable|email|max:100',
			'address'                           => 'sometimes|nullable|text|max:300',
			'cep'                               => 'sometimes|nullable|string|max:10',
			'city'                              => 'sometimes|nullable|string|max:100',
			'state'                             => 'sometimes|nullable|string|max:2',

			'primary_color'                     => array( 'sometimes', 'required', $hex ),
			'secondary_color'                   => array( 'sometimes', 'required', $hex ),
			'product_columns'                   => 'sometimes|required|integer|in:1,2,3,4',
			'menu_display_mode'                 => 'sometimes|required|in:grid,cards',
			'show_powered_by'                   => 'sometimes|boolean',
			'profile_cover'                     => 'sometimes|nullable|array',
			'profile_cover.type'                => 'sometimes|required|in:none,template,photo',
			'profile_cover.template'            => 'sometimes|nullable|string|max:40',
			'profile_cover.position'            => 'sometimes|nullable|integer|between:0,100',

			'operation_modes'                   => 'sometimes|nullable|array',
			'operation_modes.*'                 => 'string|in:' . implode( ',', self::OPERATION_MODES ),
			'minimum_order_value'               => 'sometimes|nullable|integer|min:0|max:100000000',
			'disposable_items_prompt'           => 'sometimes|boolean',
			'uses_tables'                       => 'sometimes|boolean',

			'delivery_pricing_mode'             => 'sometimes|required|string|max:30',
			'delivery_fee_fixed'                => 'sometimes|nullable|integer|min:0|max:1000000',
			'free_delivery_above'               => 'sometimes|nullable|integer|min:0|max:100000000',
			'estimated_delivery_minutes'        => 'sometimes|required|integer|between:1,300',
			'estimated_pickup_minutes'          => 'sometimes|required|integer|between:1,300',

			'payment_methods'                   => 'sometimes|nullable|array',
			'payment_methods.*'                 => 'string|in:' . implode( ',', self::paymentMethodKeys() ),
			'card_brands'                       => 'sometimes|nullable|array',
			'card_brands.*'                     => 'string|in:' . implode( ',', self::CARD_BRANDS ),
			'pix_key_type'                      => 'sometimes|required|in:' . implode( ',', PixKey::TYPES ),
			'pix_key'                           => 'sometimes|nullable|string|max:100',
			'remove_pix_key'                    => 'sometimes|boolean',
			'pix_beneficiary'                   => 'sometimes|nullable|string|max:120',
			'pix_city'                          => 'sometimes|nullable|string|max:60',
			'card_surcharge_type'               => 'sometimes|required|in:none,fixed,percent',
			'card_surcharge_value'              => 'sometimes|nullable|integer|min:0|max:100000',

			'printer_settings'                  => 'sometimes|nullable|array',
			'printer_settings.paper_width'      => 'sometimes|required|integer|in:56,76,80',
			'printer_settings.font_size'        => 'sometimes|required|integer|between:8,48',
			'printer_settings.show_service_fee' => 'sometimes|boolean',

			'social_links'                      => 'sometimes|nullable|array',
			'seo_title'                         => 'sometimes|nullable|string|max:120',
			'seo_description'                   => 'sometimes|nullable|text|max:300',
			'seo_keywords'                      => 'sometimes|nullable|string|max:255',

			'pwa_enabled'                       => 'sometimes|boolean',
			'pwa_name'                          => 'sometimes|nullable|string|max:100',
			'pwa_short_name'                    => 'sometimes|nullable|string|max:30',
			'pwa_description'                   => 'sometimes|nullable|text|max:300',
			'pwa_theme_color'                   => array( 'sometimes', 'required', $hex ),
			'pwa_background_color'              => array( 'sometimes', 'required', $hex ),
			'pwa_display'                       => 'sometimes|required|in:standalone,fullscreen,minimal-ui,browser',
			'pwa_orientation'                   => 'sometimes|required|in:any,portrait,landscape',
			'pwa_categories'                    => 'sometimes|nullable|string|max:255',
		);

		foreach ( self::IMAGES as $image ) {
			$rules[ $image[4] ] = 'sometimes|boolean';
		}

		return $rules;
	}

	/** Nomes dos campos obrigatórios nas mensagens ("Preencha o nome da loja."). */
	private static function labels(): array {
		return array(
			'name'                         => 'o nome da loja',
			'primary_color'                => 'a cor principal',
			'secondary_color'              => 'a cor secundária',
			'pwa_theme_color'              => 'a cor do tema',
			'pwa_background_color'         => 'a cor de fundo',
			'estimated_delivery_minutes'   => 'o tempo de entrega',
			'estimated_pickup_minutes'     => 'o tempo de retirada',
			'delivery_pricing_mode'        => 'como a taxa é calculada',
			'printer_settings.paper_width' => 'a largura do papel',
			'printer_settings.font_size'   => 'o tamanho da letra',
		);
	}

	/**
	 * Endereço da imagem salva: o anexo (tamanho pedido) ou, para ícones que o
	 * WordPress não trata como imagem (ICO), o arquivo. Sem anexo, o endereço
	 * gravado (lojas migradas da versão 2).
	 *
	 * @param mixed $id
	 */
	private static function imageUrl( $id, string $size, string $fallback = '' ): ?string {
		$id = is_numeric( $id ) ? (int) $id : 0;
		if ( $id > 0 ) {
			$image = Media::image( $id, $size );
			if ( null !== $image ) {
				return $image['url'];
			}
			$url = 'attachment' === get_post_type( $id ) ? wp_get_attachment_url( $id ) : false;
			return $url ? (string) $url : null;
		}
		return '' !== $fallback ? esc_url_raw( $fallback ) : null;
	}

	/**
	 * Favicon .ico: o WordPress lê o arquivo como image/vnd.microsoft.icon e,
	 * sem este mapa, recusa a extensão. Só vale durante o envio do favicon.
	 *
	 * @param mixed $map tipo real → extensão
	 * @return array
	 */
	public static function icoMimes( $map ): array {
		$map                             = is_array( $map ) ? $map : array();
		$map['image/vnd.microsoft.icon'] = 'ico';
		$map['image/x-icon']             = 'ico';
		return $map;
	}

	/** "#ABC" → "#aabbcc". */
	private static function hex6( string $value ): string {
		$value = strtolower( trim( $value ) );
		if ( preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m ) ) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		return $value;
	}
}
