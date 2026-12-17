<?php
/**
 * Erro com código HTTP (404, 403...) e mensagem para o lojista.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Http\Panel;

defined( 'ABSPATH' ) || exit;

class HttpException extends \RuntimeException {

	private int $status;

	public function __construct( int $status, string $message = '' ) {
		parent::__construct( '' !== $message ? $message : self::defaultMessage( $status ) );
		$this->status = $status;
	}

	public function status(): int {
		return $this->status;
	}

	public static function notFound( string $message = 'Não encontrado.' ): self {
		return new self( 404, $message );
	}

	public static function forbidden( string $message = 'Você não tem permissão para isso.' ): self {
		return new self( 403, $message );
	}

	private static function defaultMessage( int $status ): string {
		switch ( $status ) {
			case 400:
				return 'Pedido inválido.';
			case 403:
				return 'Você não tem permissão para isso.';
			case 404:
				return 'Não encontrado.';
			case 409:
				return 'Isso mudou enquanto você editava. Atualize e tente de novo.';
			case 429:
				return 'Muitas tentativas seguidas. Aguarde um pouco.';
			default:
				return 'Algo deu errado. Tente de novo.';
		}
	}
}
