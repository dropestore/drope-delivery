<?php
/**
 * O cliente não tem o saldo pedido (débito "tudo ou nada" recusado; nada foi gravado).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Wallet;

defined( 'ABSPATH' ) || exit;

final class InsufficientBalance extends \RuntimeException {

	public int $available;

	public int $requested;

	public function __construct( int $available, int $requested ) {
		$this->available = $available;
		$this->requested = $requested;
		parent::__construct( 'Saldo insuficiente.' );
	}
}
