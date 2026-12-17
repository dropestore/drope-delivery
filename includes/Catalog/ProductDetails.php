<?php
/**
 * Detalhes do produto no cardápio: "Serve N pessoas", porção, selos
 * alimentares e preço original riscado (promoção). Porte do
 * App\Services\Catalog\ProductDetails do SaaS, com as mesmas regras e mensagens.
 *
 * Campos (tabela products):
 *  - serves: 1 a 20 ("Serve 2 pessoas");
 *  - portion_quantity + portion_unit: "500 g", "1,5 kg", "8 fatias";
 *  - dietary_tags: chaves compatíveis com o iFood (vegano, vegetariano,
 *    sem_lactose, zero_acucar, organico); também aceita os nomes do iFood
 *    (VEGAN, VEGETARIAN, LAC_FREE, SUGAR_FREE, ORGANIC) na entrada;
 *  - compare_at_price: preço original em centavos, MAIOR que price.
 *    A vitrine mostra "De R$ 52,90 por R$ 45,90" e "-13%"; o carrinho e o
 *    pedido usam só price. Só aparece com o preço mostrado normalmente
 *    (pricing_display_mode "show"), nunca em "a partir de", "sob consulta"
 *    ou escondido;
 *  - availability_windows: dias e horários de venda (ver Availability);
 *  - show_new_badge: selo "Novo" nos primeiros 14 dias (ver Badges).
 *
 * Produtos aqui são as linhas do banco (arrays).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Catalog;

defined( 'ABSPATH' ) || exit;

final class ProductDetails {

	public const MAX_SERVES = 20;

	/** Maior preço original aceito (R$ 1.000.000,00). */
	public const MAX_COMPARE_AT = 100000000;

	/** Maior quantidade de porção aceita. */
	public const MAX_PORTION = 100000;

	/** Selos alimentares (chave => rótulo), na ordem em que aparecem. */
	public const DIETARY = array(
		'vegano'      => 'Vegano',
		'vegetariano' => 'Vegetariano',
		'sem_lactose' => 'Sem lactose',
		'zero_acucar' => 'Zero açúcar',
		'organico'    => 'Orgânico',
	);

	/** schema.org/suitableForDiet (só os que têm equivalente). */
	public const SCHEMA_DIETS = array(
		'vegano'      => 'https://schema.org/VeganDiet',
		'vegetariano' => 'https://schema.org/VegetarianDiet',
		'sem_lactose' => 'https://schema.org/LowLactoseDiet',
	);

	/** Unidades da porção: chave => [singular, plural]. */
	public const UNITS = array(
		'g'        => array( 'g', 'g' ),
		'kg'       => array( 'kg', 'kg' ),
		'ml'       => array( 'ml', 'ml' ),
		'l'        => array( 'L', 'L' ),
		'unidades' => array( 'unidade', 'unidades' ),
		'fatias'   => array( 'fatia', 'fatias' ),
		'pedacos'  => array( 'pedaço', 'pedaços' ),
	);

	/** Campos de detalhes (entrada do painel e de integrações). */
	public const FIELDS = array(
		'compare_at_price',
		'serves',
		'portion_quantity',
		'portion_unit',
		'dietary_tags',
		'availability_windows',
		'show_new_badge',
	);

	private const DIETARY_ALIASES = array(
		'vegan'        => 'vegano',
		'vegetarian'   => 'vegetariano',
		'lac_free'     => 'sem_lactose',
		'lactose_free' => 'sem_lactose',
		'sem lactose'  => 'sem_lactose',
		'sugar_free'   => 'zero_acucar',
		'zero açúcar'  => 'zero_acucar',
		'zero acucar'  => 'zero_acucar',
		'zero_açúcar'  => 'zero_acucar',
		'organic'      => 'organico',
		'orgânico'     => 'organico',
	);

	private const UNIT_ALIASES = array(
		'gramas'  => 'g',
		'grama'   => 'g',
		'quilo'   => 'kg',
		'kilo'    => 'kg',
		'litro'   => 'l',
		'litros'  => 'l',
		'unidade' => 'unidades',
		'un'      => 'unidades',
		'und'     => 'unidades',
		'fatia'   => 'fatias',
		'pedaço'  => 'pedacos',
		'pedaços' => 'pedacos',
		'pedaco'  => 'pedacos',
	);

	// ── Entrada (painel e integrações) ──────────────────────────────────────

	/**
	 * Detalhes vindos do formulário do painel (FormData): selos e horários
	 * chegam como dietary_tags_json / availability_windows_json, porque o
	 * FormData não envia lista vazia (e aí não daria para limpar).
	 *
	 * @return array<string, mixed> só as chaves de detalhes presentes
	 */
	public static function fromForm( array $input ): array {
		$out = array_intersect_key( $input, array_flip( self::FIELDS ) );
		foreach ( array( 'dietary_tags', 'availability_windows' ) as $key ) {
			if ( ! array_key_exists( $key . '_json', $input ) ) {
				continue;
			}
			$raw     = $input[ $key . '_json' ];
			$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
			// JSON quebrado segue como texto e a validação recusa (não vira "sempre" calado).
			$out[ $key ] = is_array( $decoded ) ? $decoded : ( null === $raw || '' === $raw ? null : $raw );
		}
		return $out;
	}

	/**
	 * Arruma a entrada antes de validar: apelidos de selo/unidade, JSON em
	 * texto, vazio vira null. Só mexe nas chaves presentes.
	 */
	public static function prepare( array $input ): array {
		foreach ( array( 'compare_at_price', 'serves', 'portion_quantity', 'portion_unit' ) as $key ) {
			if ( array_key_exists( $key, $input ) && '' === $input[ $key ] ) {
				$input[ $key ] = null;
			}
		}
		// Preço original 0 = sem promoção.
		if ( array_key_exists( 'compare_at_price', $input ) && ( 0 === $input['compare_at_price'] || '0' === $input['compare_at_price'] ) ) {
			$input['compare_at_price'] = null;
		}
		if ( array_key_exists( 'portion_quantity', $input ) && is_string( $input['portion_quantity'] ) ) {
			$input['portion_quantity'] = str_replace( ',', '.', trim( $input['portion_quantity'] ) );
			if ( '' === $input['portion_quantity'] ) {
				$input['portion_quantity'] = null;
			}
		}
		if ( isset( $input['portion_unit'] ) && is_string( $input['portion_unit'] ) ) {
			$unit                  = mb_strtolower( trim( $input['portion_unit'] ) );
			$input['portion_unit'] = self::UNIT_ALIASES[ $unit ] ?? $unit;
		}
		if ( array_key_exists( 'dietary_tags', $input ) ) {
			$tags = $input['dietary_tags'];
			if ( is_string( $tags ) ) {
				$decoded = json_decode( $tags, true );
				$tags    = is_array( $decoded ) ? $decoded : ( '' === $tags ? array() : explode( ',', $tags ) );
			}
			if ( is_array( $tags ) ) {
				$tags = array_values(
					array_map(
						static function ( $t ) {
							$t = is_string( $t ) ? mb_strtolower( trim( $t ) ) : $t;
							return is_string( $t ) ? ( self::DIETARY_ALIASES[ $t ] ?? $t ) : $t;
						},
						$tags
					)
				);
			}
			$input['dietary_tags'] = array() === $tags ? null : $tags;
		}
		if ( array_key_exists( 'availability_windows', $input ) ) {
			$w = $input['availability_windows'];
			if ( is_string( $w ) ) {
				$decoded = json_decode( $w, true );
				// JSON quebrado segue como texto e a validação recusa.
				$w = '' === $w ? null : ( is_array( $decoded ) ? $decoded : $w );
			}
			$input['availability_windows'] = array() === $w ? null : $w;
		}
		if ( array_key_exists( 'show_new_badge', $input ) && '' === $input['show_new_badge'] ) {
			$input['show_new_badge'] = null;
		}

		return $input;
	}

	/**
	 * Confere os detalhes presentes em $input (já passados por prepare()) com
	 * as regras e mensagens do SaaS. Campo ausente não é tocado.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, string>} [dados limpos, erros]
	 */
	public static function check( array $input ): array {
		$clean  = array();
		$errors = array();

		if ( array_key_exists( 'compare_at_price', $input ) ) {
			$v = $input['compare_at_price'];
			if ( null === $v ) {
				$clean['compare_at_price'] = null;
			} elseif ( ! self::isInt( $v ) ) {
				$errors['compare_at_price'] = 'Informe o preço original em centavos.';
			} elseif ( (int) $v < 1 ) {
				$errors['compare_at_price'] = 'O preço original precisa ser maior que zero.';
			} elseif ( (int) $v > self::MAX_COMPARE_AT ) {
				$errors['compare_at_price'] = 'O preço original pode ser no máximo R$ 1.000.000,00.';
			} else {
				$clean['compare_at_price'] = (int) $v;
			}
		}

		if ( array_key_exists( 'serves', $input ) ) {
			$v = $input['serves'];
			if ( null === $v ) {
				$clean['serves'] = null;
			} elseif ( ! self::isInt( $v ) || (int) $v < 1 || (int) $v > self::MAX_SERVES ) {
				$errors['serves'] = 'Informe para quantas pessoas serve: de 1 a ' . self::MAX_SERVES . '.';
			} else {
				$clean['serves'] = (int) $v;
			}
		}

		$hasQuantity = false;
		if ( array_key_exists( 'portion_quantity', $input ) ) {
			$v = $input['portion_quantity'];
			if ( null === $v ) {
				$clean['portion_quantity'] = null;
			} elseif ( ! is_numeric( $v ) || is_bool( $v ) ) {
				$errors['portion_quantity'] = 'A quantidade da porção precisa ser um número.';
			} elseif ( (float) $v <= 0 ) {
				$errors['portion_quantity'] = 'A quantidade da porção precisa ser maior que zero.';
			} elseif ( (float) $v > self::MAX_PORTION ) {
				$errors['portion_quantity'] = 'A quantidade da porção pode ser no máximo 100.000.';
			} else {
				$clean['portion_quantity'] = (float) $v;
				$hasQuantity               = true;
			}
		}

		if ( array_key_exists( 'portion_unit', $input ) || $hasQuantity ) {
			$v = $input['portion_unit'] ?? null;
			if ( null === $v ) {
				if ( $hasQuantity ) {
					$errors['portion_unit'] = 'Escolha a unidade da porção (g, kg, ml, L, unidades, fatias ou pedaços).';
				} else {
					$clean['portion_unit'] = null;
				}
			} elseif ( ! is_string( $v ) || ! isset( self::UNITS[ $v ] ) ) {
				$errors['portion_unit'] = 'Unidade da porção inválida. Use g, kg, ml, l, unidades, fatias ou pedacos.';
			} else {
				$clean['portion_unit'] = $v;
			}
		}

		if ( array_key_exists( 'dietary_tags', $input ) ) {
			$v = $input['dietary_tags'];
			if ( null === $v ) {
				$clean['dietary_tags'] = null;
			} elseif ( ! is_array( $v ) ) {
				$errors['dietary_tags'] = 'Selo inválido. Use vegano, vegetariano, sem_lactose, zero_acucar ou organico.';
			} elseif ( count( $v ) > count( self::DIETARY ) ) {
				$errors['dietary_tags'] = 'Use no máximo ' . count( self::DIETARY ) . ' selos.';
			} else {
				$seen   = array();
				$failed = false;
				foreach ( array_values( $v ) as $i => $tag ) {
					if ( ! is_string( $tag ) || ! isset( self::DIETARY[ $tag ] ) ) {
						$errors[ 'dietary_tags.' . $i ] = 'Selo inválido. Use vegano, vegetariano, sem_lactose, zero_acucar ou organico.';
						$failed                         = true;
						break;
					}
					if ( isset( $seen[ $tag ] ) ) {
						$errors[ 'dietary_tags.' . $i ] = 'Selo repetido.';
						$failed                         = true;
						break;
					}
					$seen[ $tag ] = true;
				}
				if ( ! $failed ) {
					$clean['dietary_tags'] = array_values( $v );
				}
			}
		}

		if ( array_key_exists( 'availability_windows', $input ) ) {
			$v        = $input['availability_windows'];
			$problems = Availability::validationErrors( $v );
			if ( ! empty( $problems ) ) {
				$errors['availability_windows'] = $problems[0];
			} else {
				$clean['availability_windows'] = $v;
			}
		}

		if ( array_key_exists( 'show_new_badge', $input ) ) {
			$v = $input['show_new_badge'];
			if ( null === $v ) {
				$clean['show_new_badge'] = true;
			} else {
				$bool = filter_var( $v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				if ( null === $bool ) {
					$errors['show_new_badge'] = 'Valor inválido.';
				} else {
					$clean['show_new_badge'] = $bool;
				}
			}
		}

		return array( $clean, $errors );
	}

	/** "O preço original precisa ser maior..." ou null quando está certo (ou vazio). */
	public static function compareAtError( ?int $compareAt, ?int $price ): ?string {
		if ( null === $compareAt || $compareAt <= 0 ) {
			return null;
		}
		if ( null === $price || $compareAt <= $price ) {
			return 'O preço original (riscado) precisa ser maior que o preço de venda.';
		}
		return null;
	}

	/**
	 * Depois de validar: janelas limpas, selos na ordem, porção sem metade.
	 * Devolve os valores prontos para gravar (listas em JSON).
	 */
	public static function sanitize( array $data ): array {
		if ( array_key_exists( 'availability_windows', $data ) ) {
			$data['availability_windows'] = Availability::encode( $data['availability_windows'] );
		}
		if ( array_key_exists( 'dietary_tags', $data ) ) {
			$tags                 = self::cleanDietary( $data['dietary_tags'] );
			$data['dietary_tags'] = array() === $tags ? null : wp_json_encode( $tags );
		}
		if ( array_key_exists( 'compare_at_price', $data ) && null !== $data['compare_at_price'] ) {
			$data['compare_at_price'] = (int) $data['compare_at_price'] > 0 ? (int) $data['compare_at_price'] : null;
		}
		// Porção é o par quantidade + unidade: apagar um apaga os dois.
		$hasQty  = array_key_exists( 'portion_quantity', $data );
		$hasUnit = array_key_exists( 'portion_unit', $data );
		if ( ( $hasQty && null === $data['portion_quantity'] ) || ( $hasUnit && null === $data['portion_unit'] ) ) {
			$data['portion_quantity'] = null;
			$data['portion_unit']     = null;
		} elseif ( $hasQty ) {
			$data['portion_quantity'] = round( (float) $data['portion_quantity'], 2 );
		}
		if ( array_key_exists( 'show_new_badge', $data ) ) {
			$data['show_new_badge'] = $data['show_new_badge'] ? 1 : 0;
		}

		return $data;
	}

	/** @return list<string> chaves válidas, sem repetição, na ordem de DIETARY */
	public static function cleanDietary( $tags ): array {
		if ( is_string( $tags ) ) {
			$tags = json_decode( $tags, true );
		}
		if ( ! is_array( $tags ) ) {
			return array();
		}
		$set = array_flip( array_filter( $tags, 'is_string' ) );
		return array_values( array_filter( array_keys( self::DIETARY ), static fn ( $k ) => isset( $set[ $k ] ) ) );
	}

	// ── Apresentação ────────────────────────────────────────────────────────

	/** "Serve 1 pessoa" / "Serve 4 pessoas" (null = não informado). */
	public static function servesLabel( $serves ): ?string {
		$serves = is_numeric( $serves ) ? (int) $serves : 0;
		if ( $serves < 1 ) {
			return null;
		}
		return 'Serve ' . $serves . ' ' . ( 1 === $serves ? 'pessoa' : 'pessoas' );
	}

	/** "500 g", "1,5 kg", "8 fatias", "1 fatia" (null = não informado). */
	public static function portionLabel( $quantity, $unit ): ?string {
		if ( null === $quantity || ! is_string( $unit ) || ! isset( self::UNITS[ $unit ] ) || ! is_numeric( $quantity ) || (float) $quantity <= 0 ) {
			return null;
		}
		$q      = (float) $quantity;
		$number = rtrim( rtrim( number_format( $q, 2, ',', '.' ), '0' ), ',' );
		[ $singular, $plural ] = self::UNITS[ $unit ];

		return $number . ' ' . ( abs( $q - 1.0 ) < 0.0001 ? $singular : $plural );
	}

	/** "Serve 2 pessoas · 500 g" (null = nenhum detalhe). */
	public static function detailsLine( array $product ): ?string {
		$parts = array_filter(
			array(
				self::servesLabel( $product['serves'] ?? null ),
				self::portionLabel( $product['portion_quantity'] ?? null, $product['portion_unit'] ?? null ),
			)
		);
		return array() !== $parts ? implode( ' · ', $parts ) : null;
	}

	/** @return list<string> rótulos dos selos: ["Vegano", "Sem lactose"] */
	public static function dietaryLabels( $tags ): array {
		return array_map( static fn ( $k ) => self::DIETARY[ $k ], self::cleanDietary( $tags ) );
	}

	/** 13 (%) quando o preço original é maior; null sem promoção. */
	public static function discountPercent( int $price, ?int $compareAt ): ?int {
		if ( null === $compareAt || $price <= 0 || $compareAt <= $price ) {
			return null;
		}
		$pct = (int) round( ( 1 - $price / $compareAt ) * 100 );
		return max( 1, $pct );
	}

	/**
	 * Promoção visível na vitrine: só com o preço mostrado normalmente.
	 *
	 * @return array{compare_at_price: int, percent: int}|null
	 */
	public static function promo( array $product ): ?array {
		$mode = (string) ( $product['pricing_display_mode'] ?? 'show' );
		if ( in_array( $mode, array( 'hide', 'hidden', 'from', 'consultation', 'on_request' ), true ) ) {
			return null;
		}
		$compare = isset( $product['compare_at_price'] ) && null !== $product['compare_at_price'] ? (int) $product['compare_at_price'] : null;
		$pct     = self::discountPercent( (int) ( $product['price'] ?? 0 ), $compare );

		return null !== $pct ? array(
			'compare_at_price' => (int) $compare,
			'percent'          => $pct,
		) : null;
	}

	private static function isInt( $value ): bool {
		return is_int( $value )
			|| ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', trim( $value ) ) )
			|| ( is_float( $value ) && floor( $value ) === $value );
	}
}
