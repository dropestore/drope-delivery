<?php
/**
 * Importador do 2.x › gravação pelo mesmo caminho do painel.
 *
 * O importador não escreve SQL nas tabelas do núcleo: monta o mesmo pedido
 * que a tela mandaria e chama a ação do núcleo (CategoryController::store,
 * ProductController::store, CouponController::store...). Assim valem as
 * mesmas regras, mensagens, slugs, cache e ganchos de quando o lojista
 * cadastra à mão. O id criado vem do gancho "..._saved" que a ação dispara.
 *
 * Erro de validação vira Problem com a mensagem do painel (é o "porquê"
 * que aparece no resultado da importação).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class Panel {

	/** Pedido do painel montado aqui (sem arquivo enviado). */
	public static function request( string $method, string $path, array $data = array() ): Request {
		return new Request( $method, $path, array(), $data );
	}

	/**
	 * Roda uma ação do painel e devolve o id que o gancho $hook recebeu
	 * primeiro (o registro criado).
	 *
	 * @param callable $action fn(): Response
	 * @param string   $hook   ex.: drope_delivery_category_saved
	 * @throws Problem
	 */
	public static function create( callable $action, string $hook ): int {
		$captured = 0;
		$listener = static function ( $id ) use ( &$captured ) {
			if ( 0 === $captured ) {
				$captured = (int) $id;
			}
		};

		add_action( $hook, $listener, -1000, 1 );
		try {
			self::check( self::call( $action ) );
		} finally {
			remove_action( $hook, $listener, -1000 );
		}

		if ( $captured <= 0 ) {
			throw new Problem( 'O registro não foi criado.' );
		}
		return $captured;
	}

	/**
	 * Roda uma ação do painel e devolve a resposta (erros viram Problem).
	 *
	 * @param callable $action fn(): Response
	 * @throws Problem
	 */
	public static function run( callable $action ): Response {
		$response = self::call( $action );
		self::check( $response );
		return $response;
	}

	/** @throws Problem */
	private static function call( callable $action ): Response {
		try {
			$response = $action();
		} catch ( ValidationException $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new Problem( self::message( $e->errors(), $e->getMessage() ) );
		} catch ( HttpException $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new Problem( '' !== $e->getMessage() ? $e->getMessage() : 'Recusado pelo painel.' );
		}
		if ( ! $response instanceof Response ) {
			throw new Problem( 'Resposta inesperada do painel.' );
		}
		return $response;
	}

	/** Resposta de erro (Response::errors/error) → Problem. */
	private static function check( Response $response ): void {
		if ( 'errors' !== $response->type() && 'error' !== $response->type() ) {
			return;
		}
		$body = (array) $response->toArray();
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
		throw new Problem( self::message( (array) ( $body['errors'] ?? array() ), (string) ( $body['message'] ?? 'Recusado pelo painel.' ) ) );
	}

	/** Mensagens por campo → uma frase ("Nome: ... · Preço: ..."). */
	public static function message( array $errors, string $fallback = '' ): string {
		$parts = array();
		foreach ( $errors as $message ) {
			$message = is_array( $message ) ? implode( ' ', array_map( 'strval', $message ) ) : (string) $message;
			$message = trim( $message );
			if ( '' !== $message && ! in_array( $message, $parts, true ) ) {
				$parts[] = $message;
			}
		}
		if ( empty( $parts ) ) {
			return '' !== trim( $fallback ) ? trim( $fallback ) : 'Recusado pelo painel.';
		}
		return implode( ' ', array_slice( $parts, 0, 3 ) );
	}
}
