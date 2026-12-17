<?php
/**
 * Erros de validação ({ campo: "mensagem" }). O roteador devolve 422.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

class ValidationException extends \RuntimeException {

	/** @var array<string, string> */
	private array $errors;

	public function __construct( array $errors, string $message = 'Confira os campos destacados.' ) {
		parent::__construct( $message );
		$this->errors = $errors;
	}

	/** Atalho: um erro só. */
	public static function with( string $field, string $message ): self {
		return new self( array( $field => $message ), $message );
	}

	public function errors(): array {
		return $this->errors;
	}
}
