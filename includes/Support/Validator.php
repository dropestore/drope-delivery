<?php
/**
 * Validação de formulários no estilo do Laravel (o painel já espera esse
 * formato de erro: { campo: "mensagem" }).
 *
 *   $data = Validator::make($input, [
 *       'code'     => 'required|string|max:40',
 *       'value'    => 'required|money|min:1',
 *       'type'     => 'required|in:percent,fixed,free_delivery',
 *       'items'    => 'array',
 *       'items.*.id' => 'required|integer|exists:products,id',
 *   ]);
 *
 * Devolve só os campos das regras, já convertidos (integer → int, boolean →
 * bool, money → centavos, string → texto limpo de uma linha, text → várias
 * linhas, html → HTML permitido em posts). Erro → ValidationException.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

use DropeDelivery\Core\Extensions;
use DropeDelivery\Database\DB;

defined( 'ABSPATH' ) || exit;

final class Validator {

	private array $input;
	private array $rules;
	private array $labels;
	private array $errors = array();
	private array $output = array();

	public function __construct( array $input, array $rules, array $labels = array() ) {
		$this->input  = $input;
		$this->rules  = $rules;
		$this->labels = $labels;
	}

	/**
	 * @throws ValidationException
	 */
	public static function make( array $input, array $rules, array $labels = array() ): array {
		$v = new self( $input, $rules, $labels );
		return $v->validate();
	}

	/**
	 * @throws ValidationException
	 */
	public function validate(): array {
		foreach ( $this->rules as $field => $rules ) {
			$rules = is_array( $rules ) ? $rules : explode( '|', (string) $rules );

			if ( str_contains( $field, '.*' ) ) {
				$this->validateWildcard( $field, $rules );
				continue;
			}

			$this->validateField( $field, Arr::get( $this->input, $field ), $rules, $this->has( $this->input, $field ) );
		}

		if ( ! empty( $this->errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $this->errors );
		}

		return $this->output;
	}

	private function validateWildcard( string $field, array $rules ): void {
		[ $parent, $child ] = array_pad( explode( '.*', $field, 2 ), 2, '' );
		$child              = ltrim( $child, '.' );
		$items              = Arr::get( $this->input, $parent );

		if ( ! is_array( $items ) ) {
			return;
		}

		foreach ( $items as $index => $item ) {
			$path  = $parent . '.' . $index . ( '' !== $child ? '.' . $child : '' );
			$value = '' !== $child ? Arr::get( $item, $child ) : $item;
			$has   = '' !== $child ? ( is_array( $item ) && $this->has( $item, $child ) ) : true;
			$this->validateField( $path, $value, $rules, $has );
		}
	}

	private function validateField( string $field, $value, array $rules, bool $present ): void {
		$nullable  = in_array( 'nullable', $rules, true );
		$sometimes = in_array( 'sometimes', $rules, true );
		$required  = in_array( 'required', $rules, true );

		if ( $sometimes && ! $present ) {
			return;
		}

		$empty = null === $value || ( is_string( $value ) && '' === trim( $value ) ) || ( is_array( $value ) && empty( $value ) );

		if ( $empty ) {
			if ( $required ) {
				$this->fail( $field, 'required' );
				return;
			}
			// Campo vazio e opcional: guarda null (ou o vazio do tipo).
			if ( $present || $nullable ) {
				$this->set( $field, $this->emptyValue( $rules, $value ) );
			}
			return;
		}

		$type = $this->detectType( $rules );

		// Conversão de tipo primeiro (as regras de tamanho dependem dela).
		switch ( $type ) {
			case 'integer':
				$isInt = is_int( $value )
					|| ( is_string( $value ) && preg_match( '/^-?\d+$/', trim( $value ) ) )
					|| ( is_float( $value ) && floor( $value ) === $value );
				if ( ! $isInt ) {
					$this->fail( $field, 'integer' );
					return;
				}
				$value = (int) $value;
				break;
			case 'numeric':
				if ( is_string( $value ) ) {
					$value = str_replace( ',', '.', trim( $value ) );
				}
				if ( ! is_numeric( $value ) ) {
					$this->fail( $field, 'numeric' );
					return;
				}
				$value = $value + 0;
				break;
			case 'money':
				if ( ! is_int( $value ) && ! is_float( $value ) && ! preg_match( '/^-?[\d.,\sR$]+$/u', (string) $value ) ) {
					$this->fail( $field, 'money' );
					return;
				}
				$value = Money::toCents( $value );
				break;
			case 'boolean':
				$bool = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				if ( null === $bool ) {
					$this->fail( $field, 'boolean' );
					return;
				}
				$value = $bool;
				break;
			case 'array':
				if ( ! is_array( $value ) ) {
					$this->fail( $field, 'array' );
					return;
				}
				break;
			case 'text':
				if ( ! is_scalar( $value ) ) {
					$this->fail( $field, 'string' );
					return;
				}
				$value = trim( sanitize_textarea_field( (string) $value ) );
				break;
			case 'html':
				if ( ! is_scalar( $value ) ) {
					$this->fail( $field, 'string' );
					return;
				}
				$value = trim( wp_kses_post( (string) $value ) );
				break;
			case 'raw':
				break;
			default: // string
				if ( ! is_scalar( $value ) ) {
					$this->fail( $field, 'string' );
					return;
				}
				$value = trim( sanitize_text_field( (string) $value ) );
		}

		foreach ( $rules as $rule ) {
			[ $name, $param ] = array_pad( explode( ':', (string) $rule, 2 ), 2, null );

			switch ( $name ) {
				case 'email':
					if ( ! is_email( (string) $value ) ) {
						$this->fail( $field, 'email' );
						return;
					}
					$value = sanitize_email( (string) $value );
					break;
				case 'url':
					$url = esc_url_raw( (string) $value, array( 'http', 'https' ) );
					if ( '' === $url || ! wp_http_validate_url( $url ) && ! str_starts_with( $url, 'http' ) ) {
						$this->fail( $field, 'url' );
						return;
					}
					$value = $url;
					break;
				case 'phone':
					if ( ! Phone::isValid( (string) $value ) ) {
						$this->fail( $field, 'phone' );
						return;
					}
					$value = Phone::normalize( (string) $value );
					break;
				case 'date':
					$ts = strtotime( (string) $value );
					if ( false === $ts ) {
						$this->fail( $field, 'date' );
						return;
					}
					break;
				case 'date_format':
					$d = \DateTime::createFromFormat( (string) $param, (string) $value );
					if ( ! $d || $d->format( (string) $param ) !== (string) $value ) {
						$this->fail( $field, 'date' );
						return;
					}
					break;
				case 'uuid':
					if ( ! Str::isUuid( (string) $value ) ) {
						$this->fail( $field, 'uuid' );
						return;
					}
					break;
				case 'color':
					if ( ! preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i', (string) $value ) ) {
						$this->fail( $field, 'color' );
						return;
					}
					$value = strtolower( (string) $value );
					break;
				case 'regex':
					if ( ! preg_match( (string) $param, (string) $value ) ) {
						$this->fail( $field, 'regex' );
						return;
					}
					break;
				case 'in':
					$allowed = explode( ',', (string) $param );
					$check   = is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value;
					if ( is_array( $value ) ) {
						foreach ( $value as $v ) {
							if ( ! in_array( (string) $v, $allowed, true ) ) {
								$this->fail( $field, 'in' );
								return;
							}
						}
					} elseif ( ! in_array( $check, $allowed, true ) ) {
						$this->fail( $field, 'in' );
						return;
					}
					break;
				case 'not_in':
					if ( in_array( (string) $value, explode( ',', (string) $param ), true ) ) {
						$this->fail( $field, 'in' );
						return;
					}
					break;
				case 'min':
					if ( $this->size( $value, $type ) < (float) $param ) {
						$this->fail( $field, 'min.' . $this->sizeKind( $value, $type ), array( 'min' => $this->sizeLabel( $param, $type ) ) );
						return;
					}
					break;
				case 'max':
					if ( $this->size( $value, $type ) > (float) $param ) {
						$this->fail( $field, 'max.' . $this->sizeKind( $value, $type ), array( 'max' => $this->sizeLabel( $param, $type ) ) );
						return;
					}
					break;
				case 'between':
					[ $a, $b ] = array_map( 'floatval', explode( ',', (string) $param ) );
					$s         = $this->size( $value, $type );
					if ( $s < $a || $s > $b ) {
						$this->fail( $field, 'between.' . $this->sizeKind( $value, $type ), array( 'min' => $this->sizeLabel( $a, $type ), 'max' => $this->sizeLabel( $b, $type ) ) );
						return;
					}
					break;
				case 'exists':
					[ $table, $column ] = array_pad( explode( ',', (string) $param ), 2, 'id' );
					$values             = is_array( $value ) ? $value : array( $value );
					$found              = self::countIn( $table, $column, $values );
					if ( $found < count( array_unique( $values ) ) ) {
						$this->fail( $field, 'exists' );
						return;
					}
					break;
				case 'unique':
					$parts  = explode( ',', (string) $param );
					$table  = $parts[0];
					$column = $parts[1] ?? $field;
					$ignore = isset( $parts[2] ) && '' !== $parts[2] ? (int) $parts[2] : 0;
					if ( self::taken( $table, $column, $value, $ignore, isset( $parts[3] ) && 'soft' === $parts[3] ) ) {
						$this->fail( $field, 'unique' );
						return;
					}
					break;
				case 'distinct':
					if ( is_array( $value ) && count( $value ) !== count( array_unique( array_map( 'strval', $value ) ) ) ) {
						$this->fail( $field, 'distinct' );
						return;
					}
					break;
			}
		}

		$this->set( $field, $value );
	}

	private function detectType( array $rules ): string {
		foreach ( array( 'integer', 'numeric', 'money', 'boolean', 'array', 'text', 'html', 'raw' ) as $t ) {
			if ( in_array( $t, $rules, true ) ) {
				return $t;
			}
		}
		if ( in_array( 'int', $rules, true ) ) {
			return 'integer';
		}
		if ( in_array( 'bool', $rules, true ) ) {
			return 'boolean';
		}
		return 'string';
	}

	private function emptyValue( array $rules, $value ) {
		$type = $this->detectType( $rules );
		if ( 'boolean' === $type ) {
			return false;
		}
		if ( 'array' === $type ) {
			return is_array( $value ) ? array() : null;
		}
		return null;
	}

	private function size( $value, string $type ): float {
		if ( is_array( $value ) ) {
			return count( $value );
		}
		if ( in_array( $type, array( 'integer', 'numeric' ), true ) ) {
			return (float) $value;
		}
		if ( 'money' === $type ) {
			return $value / 100; // regras de dinheiro em reais: min:1 = R$ 1,00.
		}
		return mb_strlen( (string) $value );
	}

	/** Tipo de tamanho para a mensagem: texto, número ou lista. */
	private function sizeKind( $value, string $type ): string {
		if ( is_array( $value ) ) {
			return 'array';
		}
		return in_array( $type, array( 'integer', 'numeric', 'money' ), true ) ? 'numeric' : 'string';
	}

	private function sizeLabel( $param, string $type ): string {
		if ( 'money' === $type ) {
			return Money::format( (int) round( (float) $param * 100 ) );
		}
		return (string) ( 0.0 === fmod( (float) $param, 1.0 ) ? (int) $param : $param );
	}

	private function has( array $array, string $key ): bool {
		if ( array_key_exists( $key, $array ) ) {
			return true;
		}
		foreach ( explode( '.', $key ) as $segment ) {
			if ( ! is_array( $array ) || ! array_key_exists( $segment, $array ) ) {
				return false;
			}
			$array = $array[ $segment ];
		}
		return true;
	}

	private function set( string $field, $value ): void {
		$ref = &$this->output;
		foreach ( explode( '.', $field ) as $segment ) {
			if ( ! isset( $ref[ $segment ] ) || ! is_array( $ref[ $segment ] ) ) {
				$ref[ $segment ] = $ref[ $segment ] ?? array();
			}
			$ref = &$ref[ $segment ];
		}
		$ref = $value;
	}

	/**
	 * Regra exists: quantos destes valores existem. Conta valores distintos, não
	 * linhas: numa coluna que se repete (ex.: customer_id), duas linhas com o
	 * mesmo valor não podem esconder outro valor que falta. A tabela é do núcleo
	 * ("products" = {prefix}drope_products) ou de uma extensão que registrou o
	 * começo das suas ('tables' => 'minha_ext_': "minha_ext_visitas" =
	 * {prefix}minha_ext_visitas, Extensions::table). Nenhuma outra tabela.
	 */
	private static function countIn( string $table, string $column, array $values ): int {
		$full = Extensions::table( $table );
		if ( null === $full ) {
			// Com groupBy, o count() conta os grupos: um por valor encontrado.
			return DB::query( $table )->whereIn( $column, $values )->groupBy( $column )->count();
		}
		$values = array_values( array_map( static fn ( $v ): string => is_scalar( $v ) ? (string) $v : '', $values ) );
		if ( empty( $values ) ) {
			return 0;
		}
		$wpdb = DB::wpdb();
		$col  = DB::identifier( $column );
		$sql  = "SELECT COUNT(DISTINCT {$col}) FROM `{$full}` WHERE {$col} IN (" . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')';
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Regra unique: o valor já está em outra linha? (mesmas tabelas de countIn) */
	private static function taken( string $table, string $column, $value, int $ignore, bool $soft ): bool {
		$full = Extensions::table( $table );
		if ( null === $full ) {
			$q = DB::query( $table )->where( $column, $value );
			if ( $ignore > 0 ) {
				$q->where( 'id', '!=', $ignore );
			}
			if ( $soft ) {
				$q->whereNull( 'deleted_at' );
			}
			return $q->exists();
		}
		$wpdb = DB::wpdb();
		$sql  = "SELECT 1 FROM `{$full}` WHERE " . DB::identifier( $column ) . ' = %s';
		$args = array( is_scalar( $value ) ? (string) $value : '' );
		if ( $ignore > 0 ) {
			$sql   .= ' AND `id` <> %d';
			$args[] = $ignore;
		}
		if ( $soft ) {
			$sql .= ' AND `deleted_at` IS NULL';
		}
		return null !== $wpdb->get_var( $wpdb->prepare( $sql . ' LIMIT 1', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private function fail( string $field, string $rule, array $params = array() ): void {
		if ( isset( $this->errors[ $field ] ) ) {
			return;
		}
		$label = $this->labels[ $field ] ?? $this->labels[ preg_replace( '/\.\d+\./', '.*.', $field ) ] ?? null;

		$messages = array(
			'required' => 'Preencha este campo.',
			'integer'  => 'Use um número inteiro.',
			'numeric'  => 'Use um número.',
			'money'    => 'Valor inválido.',
			'boolean'  => 'Valor inválido.',
			'array'    => 'Formato inválido.',
			'string'   => 'Texto inválido.',
			'email'    => 'E-mail inválido.',
			'url'      => 'Endereço (URL) inválido.',
			'phone'    => 'Telefone inválido. Use DDD + número.',
			'date'     => 'Data inválida.',
			'uuid'     => 'Identificador inválido.',
			'color'    => 'Cor inválida.',
			'regex'    => 'Formato inválido.',
			'in'       => 'Opção inválida.',
			'min'      => 'Mínimo: :min.',
			'max'      => 'Máximo: :max.',
			'between'  => 'Use um valor entre :min e :max.',
			'min.string'      => 'Use pelo menos :min caracteres.',
			'max.string'      => 'Use no máximo :max caracteres.',
			'between.string'  => 'Use entre :min e :max caracteres.',
			'min.numeric'     => 'O mínimo é :min.',
			'max.numeric'     => 'O máximo é :max.',
			'between.numeric' => 'Use um valor entre :min e :max.',
			'min.array'       => 'Escolha pelo menos :min.',
			'max.array'       => 'Use no máximo :max itens.',
			'between.array'   => 'Escolha entre :min e :max itens.',
			'exists'   => 'Item não encontrado.',
			'unique'   => 'Já existe um cadastro com este valor.',
			'distinct' => 'Há valores repetidos.',
		);

		$message = $messages[ $rule ] ?? $messages[ strtok( $rule, '.' ) ] ?? 'Valor inválido.';
		foreach ( $params as $k => $v ) {
			$message = str_replace( ':' . $k, (string) $v, $message );
		}
		// Singular: "1 caractere", "1 item".
		$message = str_replace( array( ' 1 caracteres', ' 1 itens' ), array( ' 1 caractere', ' 1 item' ), $message );
		if ( null !== $label && 'required' === $rule ) {
			$message = sprintf( 'Preencha %s.', mb_strtolower( $label ) );
		}

		$this->errors[ $field ] = $message;
	}
}
