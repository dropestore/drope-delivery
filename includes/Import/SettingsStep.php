<?php
/**
 * Importador do 2.x › configurações da loja.
 *
 * O que tem equivalente vai para Settings pelas ações do painel
 * (StoreController::update, BusinessHoursController::update e ::forceStatus,
 * DeliveryZoneController::store), com as mesmas validações da tela. Só
 * entra o que ainda não foi configurado no 3.0 (chave nunca salva ou igual
 * ao padrão): o que o lojista já mexeu no 3.0 fica como está.
 *
 * A loja aberta ou fechada à mão no 2.x continua assim (force_status), com
 * aviso no resultado: quem fechou a loja para migrar não a vê abrir sozinha.
 *
 * Um campo recusado pela validação sai do envio com o motivo e o resto vai.
 * Para o "Desfazer", o mapa guarda o valor de antes e o gravado (a chave
 * Pix só como hash: segredo nunca vai para o mapa).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Delivery\Controllers\DeliveryZoneController;
use DropeDelivery\Delivery\Zones;
use DropeDelivery\Store\Controllers\BusinessHoursController;
use DropeDelivery\Store\Controllers\StoreController;
use DropeDelivery\Store\Hours;
use DropeDelivery\Store\PixKey;
use DropeDelivery\Support\Crypto;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class SettingsStep {

	/** Nome de cada configuração para o lojista. */
	public const LABELS = array(
		'name'                       => 'Nome da loja',
		'whatsapp'                   => 'WhatsApp da loja',
		'email'                      => 'E-mail',
		'address'                    => 'Endereço',
		'city'                       => 'Cidade',
		'primary_color'              => 'Cor principal',
		'product_columns'            => 'Colunas de produtos',
		'minimum_order_value'        => 'Pedido mínimo',
		'estimated_delivery_minutes' => 'Tempo de entrega',
		'operation_modes'            => 'Como o cliente recebe',
		'payment_methods'            => 'Formas de pagamento',
		'pix_key'                    => 'Chave Pix',
		'pix_beneficiary'            => 'Nome no Pix',
		'pix_city'                   => 'Cidade do Pix',
		'business_hours'             => 'Horários de funcionamento',
		'force_status'               => 'Loja aberta ou fechada à mão',
		'zones'                      => 'Taxa de entrega por bairro ou CEP',
	);

	private const DAYS = array(
		'monday'    => 'seg',
		'tuesday'   => 'ter',
		'wednesday' => 'qua',
		'thursday'  => 'qui',
		'friday'    => 'sex',
		'saturday'  => 'sáb',
		'sunday'    => 'dom',
	);

	/** Cor padrão do 2.x: quem nunca mudou fica com a cor do 3.0. */
	private const OLD_DEFAULT_COLOR = '#ea1d2b';

	/**
	 * "Forçar abrir/fechar loja" do 2.x → force_status do 3.0. "Seguir os
	 * horários" (ignore), vazio ou outro valor: nada a trazer (o 3.0 segue os
	 * horários sem mexer).
	 */
	private const FORCE_STATUS = array(
		'open'  => 'open',
		'close' => 'closed',
	);

	// ── Leitura ─────────────────────────────────────────────────────────────

	/**
	 * Valores do 2.x convertidos para o 3.0 (só os que existem).
	 *
	 * @return array<string, array{value: mixed, display: string, error: ?string}>
	 */
	public static function values(): array {
		$out = array();
		$add = static function ( string $key, $value, string $display, ?string $error = null ) use ( &$out ): void {
			$out[ $key ] = array(
				'value'   => $value,
				'display' => $display,
				'error'   => $error,
			);
		};

		$name = Parse::line( get_option( 'fdm-business-name', '' ), 100 );
		if ( '' !== $name ) {
			$add( 'name', $name, $name, mb_strlen( $name ) < 2 ? 'Nome curto demais.' : null );
		}

		$whatsapp = get_option( 'myd-business-whatsapp', '' );
		if ( Source::filled( $whatsapp ) ) {
			$number = Phone::normalize( (string) $whatsapp );
			$add( 'whatsapp', $number, Phone::format( $number ), Phone::isValid( $number ) ? null : 'Número inválido.' );
		}

		$email = Parse::line( get_option( 'myd-business-mail', '' ), 100 );
		if ( '' !== $email ) {
			$add( 'email', $email, $email, is_email( $email ) ? null : 'E-mail inválido.' );
		}

		$address = Parse::line( get_option( 'myd-business-address', '' ), 300 );
		if ( '' !== $address ) {
			$add( 'address', $address, $address );
		}

		$city = Parse::line( get_option( 'myd-business-city', '' ), 60 );
		if ( '' !== $city ) {
			$add( 'city', $city, $city );
			$add( 'pix_city', $city, $city );
		}

		$color = strtolower( trim( (string) get_option( 'fdm-principal-color', '' ) ) );
		if ( '' !== $color && self::OLD_DEFAULT_COLOR !== $color ) {
			$add( 'primary_color', $color, $color, preg_match( '/^#[0-9a-f]{6}$/', $color ) ? null : 'Cor inválida.' );
		}

		$columns = (string) get_option( 'myd-products-list-columns', '' );
		if ( preg_match( '/(\d)\s*columns?/', $columns, $m ) && (int) $m[1] >= 1 && (int) $m[1] <= 4 ) {
			$add( 'product_columns', (int) $m[1], $m[1] );
		}

		$minimum = get_option( 'myd-option-minimum-price', '' );
		if ( Source::filled( $minimum ) && Parse::typedMoney( $minimum ) > 0 ) {
			$cents = Parse::typedMoney( $minimum );
			$add( 'minimum_order_value', $cents, Money::format( $cents ) );
		}

		$minutes = self::minutes( get_option( 'fdm-estimate-time-delivery', '' ) );
		if ( null !== $minutes ) {
			$add( 'estimated_delivery_minutes', $minutes, $minutes . ' min' );
		}

		$modes = self::operationModes();
		if ( null !== $modes ) {
			$labels = array(
				'delivery' => 'entrega',
				'pickup'   => 'retirada',
				'dine_in'  => 'no local',
			);
			$add( 'operation_modes', $modes, implode( ', ', array_map( static fn ( $m ) => $labels[ $m ], $modes ) ), empty( $modes ) ? 'Nenhuma forma ligada no 2.x.' : null );
		}

		$pix = self::pix();
		if ( null !== $pix ) {
			$add( 'pix_key', $pix['value'], $pix['display'], $pix['error'] );
			if ( null === $pix['error'] && '' !== $name ) {
				$add( 'pix_beneficiary', mb_substr( $name, 0, 25 ), mb_substr( $name, 0, 25 ) );
			}
		}

		$methods = self::paymentMethods( null !== $pix && null === $pix['error'] );
		if ( null !== $methods ) {
			$labels = array(
				'cash'             => 'dinheiro',
				'card_on_delivery' => 'cartão na entrega',
				'pix_on_delivery'  => 'Pix na entrega',
			);
			$add( 'payment_methods', $methods, implode( ', ', array_map( static fn ( $m ) => $labels[ $m ], $methods ) ), empty( $methods ) ? 'Nenhuma forma de pagamento no 2.x.' : null );
		}

		$hours = self::hours();
		if ( null !== $hours ) {
			$add( 'business_hours', $hours['value'], $hours['display'], $hours['error'] );
		}

		$force = get_option( 'drope-delivery-force-open-close-store', '' );
		$force = is_string( $force ) ? ( self::FORCE_STATUS[ trim( $force ) ] ?? null ) : null;
		if ( null !== $force ) {
			$add( 'force_status', $force, 'open' === $force ? 'Aberta à mão (fora dos horários também)' : 'Fechada à mão (ninguém consegue pedir)' );
		}

		$zones = self::zones();
		if ( null !== $zones ) {
			$add( 'zones', $zones['value'], $zones['display'], $zones['error'] );
		}

		return $out;
	}

	/** "40 a 50 min" → 50; "1 hora" → 60. */
	private static function minutes( $value ): ?int {
		if ( ! is_scalar( $value ) || ! preg_match_all( '/\d+/', (string) $value, $m ) ) {
			return null;
		}
		$max = max( array_map( 'intval', $m[0] ) );
		if ( preg_match( '/hora/i', (string) $value ) && $max <= 5 ) {
			$max *= 60;
		}
		return $max >= 1 && $max <= 300 ? $max : null;
	}

	/** Entrega, retirada e consumo no local ligados no 2.x (null = nunca salvo). */
	private static function operationModes(): ?array {
		$names = array(
			'myd-operation-mode-delivery' => array( 'delivery', 'delivery' ),
			'myd-operation-mode-take-away' => array( 'take-away', 'pickup' ),
			'myd-operation-mode-in-store'  => array( 'order-in-store', 'dine_in' ),
		);
		$saved = false;
		$modes = array();
		foreach ( $names as $option => [ $on, $mode ] ) {
			$value = get_option( $option, null );
			if ( null === $value ) {
				continue;
			}
			$saved = true;
			if ( $on === $value || Parse::flag( $value ) ) {
				$modes[] = $mode;
			}
		}
		return $saved ? $modes : null;
	}

	/**
	 * Chave Pix do 2.x conferida pelas regras do 3.0. O valor completo só
	 * vai para o Settings::setSecret(); a tela vê só o fim.
	 *
	 * @return array{value: array{type:string, key:string}|null, display:string, error:?string}|null
	 */
	private static function pix(): ?array {
		$raw = trim( (string) get_option( 'myd-business-pix', '' ) );
		if ( '' === $raw ) {
			return null;
		}
		$type = (string) get_option( 'drope-delivery-pix-type', 'phone' );
		$type = in_array( $type, PixKey::TYPES, true ) ? $type : 'random';
		try {
			$key = PixKey::normalize( $type, $raw );
			return array(
				'value'   => array(
					'type' => $type,
					'key'  => $key,
				),
				'display' => PixKey::LABELS[ $type ] . ' ' . Crypto::mask( $key ),
				'error'   => null,
			);
		} catch ( \InvalidArgumentException $e ) {
			return array(
				'value'   => null,
				'display' => PixKey::LABELS[ $type ] . ' ' . Crypto::mask( $raw ),
				'error'   => $e->getMessage(),
			);
		}
	}

	/**
	 * Formas de pagamento na entrega do 2.x (dinheiro + a lista de nomes).
	 * Pix na entrega só com uma chave Pix válida.
	 */
	private static function paymentMethods( bool $hasPix ): ?array {
		$cash  = get_option( 'fdm-payment-in-cash', null );
		$names = get_option( 'fdm-payment-type', null );
		if ( null === $cash && null === $names ) {
			return null;
		}

		$methods = array();
		if ( 'yes' === $cash ) {
			$methods[] = 'cash';
		}
		foreach ( explode( ',', is_scalar( $names ) ? (string) $names : '' ) as $name ) {
			$n = remove_accents( mb_strtolower( trim( $name ) ) );
			if ( '' === $n ) {
				continue;
			}
			if ( str_contains( $n, 'pix' ) ) {
				if ( $hasPix || Settings::hasSecret( 'pix_key' ) ) {
					$methods[] = 'pix_on_delivery';
				}
			} elseif ( preg_match( '/dinheiro|especie/', $n ) ) {
				$methods[] = 'cash';
			} else {
				$methods[] = 'card_on_delivery'; // cartões, vales e maquininha
			}
		}
		return array_values( array_unique( $methods ) );
	}

	/**
	 * Horários do 2.x ({monday: [{start, end}]}) no formato do 3.0.
	 *
	 * @return array{value: ?array, display: string, error: ?string}|null
	 */
	private static function hours(): ?array {
		$saved = get_option( 'drope-delivery-time', null );
		if ( ! is_array( $saved ) || ! Source::filled( $saved ) ) {
			return null;
		}

		$input = array();
		$shown = array();
		$notes = array();
		foreach ( self::DAYS as $day => $short ) {
			$input[ $day ] = array();
			foreach ( (array) ( $saved[ $day ] ?? array() ) as $slot ) {
				if ( ! is_array( $slot ) ) {
					continue;
				}
				$open  = trim( (string) ( $slot['start'] ?? '' ) );
				$close = trim( (string) ( $slot['end'] ?? '' ) );
				if ( '' === $open && '' === $close ) {
					continue;
				}
				if ( $open === $close ) {
					$notes[] = sprintf( '%s: abertura e fechamento iguais no 2.x (%s), horário deixado de fora.', $short, $open );
					continue;
				}
				$input[ $day ][] = array(
					'open'  => $open,
					'close' => $close,
				);
			}
			if ( ! empty( $input[ $day ] ) ) {
				$shown[] = $short . ' ' . implode( ', ', array_map( static fn ( $s ) => $s['open'] . '–' . $s['close'], $input[ $day ] ) );
			}
		}

		if ( empty( $shown ) ) {
			return null;
		}

		try {
			$value = Hours::validate( $input );
		} catch ( ValidationException $e ) {
			return array(
				'value'   => null,
				'display' => implode( ' · ', $shown ),
				'error'   => Panel::message( $e->errors(), $e->getMessage() ),
			);
		}

		return array(
			'value'   => $value,
			'display' => implode( ' · ', $shown ) . ( empty( $notes ) ? '' : ' (' . implode( ' ', $notes ) . ')' ),
			'error'   => null,
		);
	}

	/**
	 * Bairros e faixas de CEP do modo de entrega escolhido no 2.x.
	 *
	 * @return array{value: ?array{mode:string, zones:list<array>}, display: string, error: ?string}|null
	 */
	private static function zones(): ?array {
		$mode    = (string) get_option( 'drope-delivery-mode', '' );
		$options = get_option( 'drope-delivery-mode-options', array() );
		if ( '' === $mode || 'initial' === $mode || ! is_array( $options ) ) {
			return null;
		}

		if ( 'per-distance' === $mode ) {
			return array(
				'value'   => null,
				'display' => 'Por distância',
				'error'   => 'Taxa por distância é do DROPE Delivery PRO: configure por lá.',
			);
		}

		$config = is_array( $options[ $mode ] ?? null ) ? $options[ $mode ] : array();
		$fixed  = Parse::typedMoney( $config['price'] ?? '' );
		$rows   = is_array( $config['options'] ?? null ) ? array_values( $config['options'] ) : array();
		$zones  = array();
		$bad    = 0;

		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$fee = in_array( $mode, array( 'fixed-per-cep', 'fixed-per-neighborhood' ), true ) ? $fixed : Parse::typedMoney( $row['price'] ?? '' );
			$fee = max( 0, $fee );

			if ( in_array( $mode, array( 'per-neighborhood', 'fixed-per-neighborhood' ), true ) ) {
				$bairro = Parse::line( $row['from'] ?? '', 100 );
				if ( '' === $bairro ) {
					continue;
				}
				$zones[] = array(
					'key'    => 'bairro:' . $i,
					'mode'   => 'bairro',
					'bairro' => $bairro,
					'name'   => $bairro,
					'fee'    => $fee,
				);
			} elseif ( in_array( $mode, array( 'per-cep-range', 'fixed-per-cep' ), true ) ) {
				$min = Parse::cep( $row['from'] ?? '' );
				$max = Parse::cep( $row['to'] ?? '', true );
				if ( null === $min || null === $max ) {
					++$bad;
					continue;
				}
				$zones[] = array(
					'key'     => 'cep:' . $i,
					'mode'    => 'cep',
					'cep_min' => $min,
					'cep_max' => $max,
					'fee'     => $fee,
				);
			}
		}

		if ( empty( $zones ) ) {
			return null;
		}

		$target = 'bairro' === $zones[0]['mode'] ? 'bairro' : 'cep';
		$label  = 'bairro' === $target ? 'bairros' : 'faixas de CEP';
		$first  = array_slice( $zones, 0, 3 );
		$sample = implode(
			', ',
			array_map(
				static fn ( $z ) => ( 'bairro' === $z['mode'] ? $z['bairro'] : Zones::formatCep( $z['cep_min'] ) . '–' . Zones::formatCep( $z['cep_max'] ) ) . ' ' . Money::format( $z['fee'] ),
				$first
			)
		);

		return array(
			'value'   => array(
				'mode'  => $target,
				'zones' => $zones,
			),
			'display' => sprintf( '%d %s: %s%s', count( $zones ), $label, $sample, count( $zones ) > 3 ? '…' : '' ) . ( $bad > 0 ? sprintf( ' (%d faixa(s) com CEP inválido ficaram de fora)', $bad ) : '' ),
			'error'   => null,
		);
	}

	/**
	 * Configurações do 2.x sem equivalente no 3.0 (só as que têm valor).
	 * Nunca mostra o valor de chaves e senhas.
	 *
	 * @return list<array{label:string, reason:string}>
	 */
	public static function unmapped(): array {
		$list = array(
			array( array( 'myd-currency', 'fdm-currency' ), 'Moeda', 'O 3.0 usa sempre o real (R$).' ),
			array( array( 'fdm-number-decimal', 'fdm-decimal-separator' ), 'Formato dos preços', 'O 3.0 usa sempre o formato brasileiro (R$ 1.234,56).' ),
			array( array( 'fdm-business-country', 'fdm-mask-phone' ), 'País e máscara do telefone', 'O 3.0 é feito para lojas do Brasil.' ),
			array( array( 'myd-price-color' ), 'Cor dos preços', 'No 3.0 os preços usam a cor principal.' ),
			array( array( 'myd-products-list-boxshadow' ), 'Sombra nos produtos', 'O visual da loja do 3.0 é outro.' ),
			array( array( 'fdm-print-size', 'fdm-print-font-size' ), 'Tamanho da impressão', 'Ajuste em Configurações › Impressão.' ),
			array( array( 'myd-form-hide-zipcode', 'myd-form-hide-address-number' ), 'Campos escondidos no checkout', 'O checkout do 3.0 é outro: ele pede só o necessário.' ),
			array( array( 'myd-option-redirect-whatsapp' ), 'Mandar o pedido para o WhatsApp', 'No 3.0 o cliente acompanha o pedido pela página do pedido.' ),
			array( array( 'myd-template-order-custom-message-list-products', 'myd-template-order-custom-message-delivery', 'myd-template-order-custom-message-take-away', 'myd-template-order-custom-message-digital-menu' ), 'Modelos de mensagem do pedido', 'O 3.0 monta a mensagem do pedido sozinho.' ),
			array( array( 'fdm-whatsapp-enable', 'fdm-whatsapp-token', 'fdm-whatsapp-number', 'fdm-whatsapp-new', 'fdm-whatsapp-confirmed', 'fdm-whatsapp-done', 'fdm-whatsapp-waiting', 'fdm-whatsapp-in-delivery', 'fdm-whatsapp-finished', 'fdm-whatsapp-canceled', 'fdm-whatsapp-order-reminder', 'fdm-whatsapp-page-tracker' ), 'WhatsApp automático (DW-API)', 'As mensagens automáticas de WhatsApp são do DROPE Delivery PRO. O token não é copiado.' ),
			array( array( 'myd-shipping-distance-google-api-key', 'myd-shipping-distance-address-latitude', 'myd-shipping-distance-address-longitude', 'myd-shipping-distance-formated-address' ), 'Taxa por distância (Google)', 'É do DROPE Delivery PRO. A chave do Google não é copiada.' ),
			array( array( 'mercadopago-access-token' ), 'Mercado Pago', 'Pagamento online é do DROPE Delivery PRO: conecte a conta por lá. A chave não é copiada.' ),
			array( array( 'myd-api-token' ), 'Token da API', 'A API agora é a extensão DROPE Delivery API, com chaves novas.' ),
		);

		$out = array();
		foreach ( $list as [ $options, $label, $reason ] ) {
			foreach ( $options as $option ) {
				$value = get_option( $option, null );
				if ( in_array( $option, array( 'myd-currency', 'fdm-currency' ), true ) && in_array( $value, array( 'BRL', 'R$', '' ), true ) ) {
					continue;
				}
				if ( Source::filled( $value ) ) {
					$out[] = array(
						'label'  => $label,
						'reason' => $reason,
					);
					break;
				}
			}
		}

		// Extensões externas do 2.x: cada uma grava várias opções com o próprio prefixo.
		$extensions = array(
			'sumupmyd-' => array( 'Extensão SumUp do 2.x', 'O 3.0 não tem a SumUp. Pagamento online é do DROPE Delivery PRO. As chaves não são copiadas.' ),
			'mpmyd-'    => array( 'Extensão Mercado Pago do 2.x', 'Pagamento online é do DROPE Delivery PRO: conecte a conta por lá. As chaves não são copiadas.' ),
		);
		foreach ( $extensions as $prefix => [ $label, $reason ] ) {
			if ( self::hasFilledOptions( $prefix ) ) {
				$out[] = array(
					'label'  => $label,
					'reason' => $reason,
				);
			}
		}
		return $out;
	}

	/** Alguma opção com este prefixo tem valor? (sem ler nem mostrar o valor) */
	private static function hasFilledOptions( string $prefix ): bool {
		$wpdb = DB::wpdb();
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value NOT IN ('', '0', 'no', 'off', 'a:0:{}') LIMIT 1",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
	}

	/** A configuração já foi mexida no 3.0 (salva e diferente do padrão)? */
	public static function configured( string $key ): bool {
		if ( 'pix_key' === $key ) {
			return Settings::hasSecret( 'pix_key' );
		}
		if ( 'zones' === $key ) {
			return DB::query( 'delivery_zones' )->whereNull( 'deleted_at' )->exists();
		}
		$stored = get_option( Settings::OPTION, array() );
		if ( ! is_array( $stored ) || ! array_key_exists( $key, $stored ) ) {
			return false;
		}
		$defaults = Settings::defaults();
		return ! array_key_exists( $key, $defaults ) || $stored[ $key ] != $defaults[ $key ]; // phpcs:ignore Universal.Operators.StrictComparisons -- arrays com a mesma forma.
	}

	/**
	 * Prévia para a tela: o que entra, o que fica como está e o que não dá.
	 *
	 * @return list<array{key:string, label:string, value:string, status:string, reason:?string}>
	 */
	public static function preview(): array {
		$out = array();
		foreach ( self::values() as $key => $item ) {
			$row    = Map::get( 'setting', $key );
			$status = 'import';
			$reason = null;
			if ( null !== $row && Map::DONE === $row['status'] ) {
				$status = (int) $row['created'] ? 'imported' : 'kept';
				$reason = (int) $row['created'] ? null : 'Já configurado no 3.0.';
			} elseif ( null !== $item['error'] ) {
				$status = 'invalid';
				$reason = $item['error'];
			} elseif ( self::configured( $key ) ) {
				$status = 'kept';
				$reason = 'zones' === $key ? 'Já há zonas de entrega no 3.0.' : 'Já configurado no 3.0.';
			}
			$out[] = array(
				'key'    => $key,
				'label'  => self::LABELS[ $key ] ?? $key,
				'value'  => $item['display'],
				'status' => $status,
				'reason' => $reason,
			);
		}
		return $out;
	}

	// ── Gravação ────────────────────────────────────────────────────────────

	public static function run( array &$run, float $deadline ): bool {
		$runId  = (string) $run['id'];
		$store  = array();
		$hours  = null;
		$zones  = null;
		$pix    = null;
		$force  = null;
		$stored = get_option( Settings::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		foreach ( self::values() as $key => $item ) {
			Runner::tick( $run );
			if ( null !== Map::get( 'setting', $key ) ) {
				continue;
			}
			$label = self::LABELS[ $key ] ?? $key;
			if ( null !== $item['error'] ) {
				Map::skip( 'setting', $key, $label . ': ' . $item['error'], $runId );
				continue;
			}
			if ( self::configured( $key ) ) {
				Map::put( 'setting', $key, null, false, $label . ': já configurado no 3.0 (mantido).', null, $runId );
				continue;
			}
			if ( 'business_hours' === $key ) {
				$hours = $item['value'];
			} elseif ( 'zones' === $key ) {
				$zones = $item['value'];
			} elseif ( 'pix_key' === $key ) {
				$pix = $item['value'];
			} elseif ( 'force_status' === $key ) {
				$force = $item['value'];
			} else {
				$store[ $key ] = $item['value'];
			}
		}

		self::saveStore( $store, $pix, $stored, $runId );

		if ( null !== $hours ) {
			try {
				Panel::run( static fn () => ( new BusinessHoursController() )->update( Panel::request( 'PATCH', '/dashboard/store/hours', array( 'business_hours' => $hours ) ) ) );
				Map::put( 'setting', 'business_hours', null, true, null, self::undoData( 'business_hours', $stored ), $runId );
			} catch ( Problem $e ) {
				Map::skip( 'setting', 'business_hours', self::LABELS['business_hours'] . ': ' . $e->getMessage(), $runId );
			}
		}

		// Depois dos horários, pelo botão do painel (avisa as abas abertas e dispara drope_delivery_store_force_status).
		if ( null !== $force ) {
			try {
				self::forceStatus( $force );
				$note = 'open' === $force
					? 'aberta, como no 2.x: recebe pedidos mesmo fora dos horários até você escolher “Seguir meus horários” no botão da loja, no topo do painel.'
					: 'fechada, como no 2.x: ninguém consegue pedir até você escolher “Abrir agora” ou “Seguir meus horários” no botão da loja, no topo do painel.';
				Map::put( 'setting', 'force_status', null, true, self::LABELS['force_status'] . ': ' . $note, self::undoData( 'force_status', $stored ), $runId );
			} catch ( Problem $e ) {
				Map::skip( 'setting', 'force_status', self::LABELS['force_status'] . ': ' . $e->getMessage(), $runId );
			}
		}

		if ( null !== $zones ) {
			$created = self::saveZones( $zones['zones'], $runId );
			Map::put( 'setting', 'zones', null, true, null, null, $runId );

			// O modo da taxa só muda com pelo menos uma zona criada (sem zona, ninguém conseguiria pedir entrega).
			if ( $created > 0 && ! self::configured( 'delivery_pricing_mode' ) && null === Map::get( 'setting', 'delivery_pricing_mode' ) ) {
				try {
					Panel::run( static fn () => ( new StoreController() )->update( Panel::request( 'PATCH', '/dashboard/store', array( 'delivery_pricing_mode' => $zones['mode'] ) ) ) );
					Map::put( 'setting', 'delivery_pricing_mode', null, true, null, self::undoData( 'delivery_pricing_mode', $stored ), $runId );
				} catch ( Problem $e ) {
					Map::skip( 'setting', 'delivery_pricing_mode', 'Modo da taxa de entrega: ' . $e->getMessage(), $runId );
				}
			}
		}

		return true;
	}

	/**
	 * Campos da tela Configurações da loja. Campo recusado sai do envio
	 * (com o motivo) e o resto vai de novo.
	 */
	private static function saveStore( array $store, ?array $pix, array $stored, string $runId ): void {
		$data = $store;
		if ( null !== $pix ) {
			$data['pix_key_type'] = $pix['type'];
			$data['pix_key']      = $pix['key'];
		}

		for ( $attempt = 0; $attempt < 6 && ! empty( $data ); $attempt++ ) {
			try {
				( new StoreController() )->update( Panel::request( 'PATCH', '/dashboard/store', $data ) );
				break;
			} catch ( ValidationException $e ) {
				$dropped = false;
				foreach ( $e->errors() as $field => $message ) {
					$base = strtok( (string) $field, '.' );
					$base = in_array( $base, array( 'pix_key', 'pix_key_type' ), true ) ? 'pix_key' : $base;
					if ( 'pix_key' === $base ) {
						unset( $data['pix_key'], $data['pix_key_type'] );
					} elseif ( ! array_key_exists( $base, $data ) ) {
						continue;
					}
					unset( $data[ $base ] );
					Map::skip( 'setting', $base, ( self::LABELS[ $base ] ?? $base ) . ': ' . ( is_array( $message ) ? implode( ' ', $message ) : (string) $message ), $runId );
					$dropped = true;
				}
				if ( ! $dropped ) {
					foreach ( array_keys( $data ) as $key ) {
						Map::skip( 'setting', $key, ( self::LABELS[ $key ] ?? $key ) . ': ' . $e->getMessage(), $runId );
					}
					return;
				}
			}
		}

		foreach ( array_keys( $data ) as $key ) {
			if ( 'pix_key' === $key ) {
				Map::put( 'setting', 'pix_key', null, true, null, array( 'hash' => hash( 'sha256', Settings::secret( 'pix_key' ) ) ) + self::undoData( 'pix_key_type', $stored ), $runId );
			} elseif ( 'pix_key_type' !== $key ) {
				Map::put( 'setting', $key, null, true, null, self::undoData( $key, $stored ), $runId );
			}
		}
	}

	/**
	 * Bairros ou faixas de CEP, um por um (cada um vira uma zona do painel).
	 *
	 * @return int zonas criadas agora
	 */
	private static function saveZones( array $zones, string $runId ): int {
		$created = 0;
		foreach ( $zones as $zone ) {
			$key = (string) $zone['key'];
			if ( null !== Map::get( 'zone', $key ) ) {
				continue;
			}
			$input = $zone;
			unset( $input['key'] );
			$label = 'bairro' === $zone['mode'] ? sprintf( 'Bairro “%s”', $zone['bairro'] ) : sprintf( 'CEP %s a %s', Zones::formatCep( $zone['cep_min'] ), Zones::formatCep( $zone['cep_max'] ) );
			try {
				$id = DB::transaction(
					static function () use ( $input, $key, $runId ): int {
						$id = Panel::create(
							static fn () => ( new DeliveryZoneController() )->store( Panel::request( 'POST', '/dashboard/delivery-zones', $input ) ),
							'drope_delivery_delivery_zone_saved'
						);
						Map::put( 'zone', $key, $id, true, null, null, $runId );
						return $id;
					}
				);
				if ( $id > 0 ) {
					++$created;
				}
			} catch ( Problem $e ) {
				Map::skip( 'zone', $key, $label . ': ' . $e->getMessage(), $runId );
			}
		}
		return $created;
	}

	/**
	 * Abre, fecha ou devolve a loja aos horários pelo botão do painel
	 * (PATCH /dashboard/store/force-status): avisa as abas abertas (Pulse) e
	 * dispara drope_delivery_store_force_status, como quando o lojista clica.
	 *
	 * @param string|null $force 'open', 'closed' ou null (seguir os horários)
	 * @throws Problem
	 */
	private static function forceStatus( ?string $force ): void {
		Panel::run( static fn () => ( new BusinessHoursController() )->forceStatus( Panel::request( 'PATCH', '/dashboard/store/force-status', array( 'force_status' => $force ?? 'auto' ) ) ) );
	}

	/** O que havia antes e o que ficou (para o "Desfazer"). */
	private static function undoData( string $key, array $stored ): array {
		return array(
			'key'            => $key,
			'before_present' => array_key_exists( $key, $stored ),
			'before'         => $stored[ $key ] ?? null,
			'after'          => Settings::get( $key ),
		);
	}

	// ── Desfazer ────────────────────────────────────────────────────────────

	public static function undoZones( array &$run, float $deadline ): bool {
		return Runner::undoKind(
			$run,
			$deadline,
			'zone',
			static function ( int $id ): void {
				if ( null !== DB::query( 'delivery_zones' )->where( 'id', $id )->whereNull( 'deleted_at' )->value( 'id' ) ) {
					Panel::run( static fn () => ( new DeliveryZoneController() )->destroy( Panel::request( 'DELETE', '/dashboard/delivery-zones/' . $id ), (string) $id ) );
				}
			},
			'Zona de entrega'
		);
	}

	/** Volta cada configuração ao valor de antes, se ninguém mexeu depois. */
	public static function undo( array &$run, float $deadline ): bool {
		$restore  = array();
		$defaults = Settings::defaults();

		foreach ( Map::forUndo( 'setting', 500 ) as $row ) {
			$data = is_string( $row['data'] ) ? json_decode( $row['data'], true ) : null;
			if ( Map::DONE === $row['status'] && (int) $row['created'] && is_array( $data ) ) {
				$key = (string) $row['legacy_id'];
				if ( 'pix_key' === $key ) {
					if ( hash( 'sha256', Settings::secret( 'pix_key' ) ) === ( $data['hash'] ?? '' ) ) {
						Settings::setSecret( 'pix_key', null );
						if ( Settings::get( 'pix_key_type' ) == ( $data['after'] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons
							$restore['pix_key_type'] = ! empty( $data['before_present'] ) ? $data['before'] : ( $defaults['pix_key_type'] ?? 'random' );
						}
					} else {
						Runner::kept( $run, 'Chave Pix: mudou depois da importação, mantida.' );
					}
				} elseif ( Settings::get( $key ) == ( $data['after'] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons
					$restore[ $key ] = ! empty( $data['before_present'] ) ? $data['before'] : ( $defaults[ $key ] ?? null );
				} else {
					Runner::kept( $run, ( self::LABELS[ $key ] ?? $key ) . ': mudou depois da importação, mantida.' );
				}
			}
			Map::delete( (int) $row['id'] );
			Runner::tick( $run );
		}

		// A loja aberta ou fechada à mão volta pelo botão do painel, como entrou (false = não mexe).
		$force = false;
		if ( array_key_exists( 'force_status', $restore ) ) {
			$force = in_array( $restore['force_status'], array( 'open', 'closed' ), true ) ? $restore['force_status'] : null;
			unset( $restore['force_status'] );
		}

		if ( ! empty( $restore ) ) {
			Settings::update( $restore );
		}

		if ( false !== $force ) {
			try {
				self::forceStatus( $force );
			} catch ( Problem $e ) {
				Settings::update( array( 'force_status' => $force ) );
			}
		}
		return true;
	}
}
