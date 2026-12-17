<?php
/**
 * Pedido recusado por regra de negócio (mensagens seguras para o cliente).
 *
 * Cada erro: {code, message, field, item}. Códigos em Placement::ERROR_CODES.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Orders;

defined( 'ABSPATH' ) || exit;

class PlacementException extends \RuntimeException {

	/** @var list<array{code:string, message:string, field:?string, item:?int}> */
	private array $errors;

	private int $status;

	public function __construct( array $errors, int $status = 422 ) {
		$this->errors = array_values( $errors );
		$this->status = $status;
		parent::__construct( (string) ( $this->errors[0]['message'] ?? 'Não foi possível fazer o pedido.' ) );
	}

	public static function single( string $code, string $message, ?string $field = null, ?int $item = null, int $status = 422 ): self {
		return new self(
			array(
				array(
					'code'    => $code,
					'message' => $message,
					'field'   => $field,
					'item'    => $item,
				),
			),
			$status
		);
	}

	public function errors(): array {
		return $this->errors;
	}

	public function status(): int {
		return $this->status;
	}

	public function code(): string {
		return (string) ( $this->errors[0]['code'] ?? 'invalid' );
	}

	/** Corpo da resposta REST: {code, message, errors}. */
	public function toArray(): array {
		return array(
			'code'    => $this->code(),
			'message' => $this->getMessage(),
			'errors'  => $this->errors,
		);
	}
}
