<?php
/**
 * Filtro que roda em toda página da loja ou do painel: extensão com defeito não derruba a tela.
 *
 * Com apply_filters(), um erro em qualquer extensão para a página inteira. Aqui ele vai para o log
 * do PHP, e a página segue com o valor que o filtro recebeu (sem o que as extensões acrescentariam).
 *
 * NÃO use nas regras do pedido (Placement, cupons, pagamento): ali o erro precisa parar a compra.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

defined( 'ABSPATH' ) || exit;

final class Hook {

	/** @var array<string, bool> Ganchos que já foram para o log nesta página (o defeito num produto se repete em todos). */
	private static array $logged = array();

	/**
	 * apply_filters() que devolve o próprio $value quando alguém lança um erro.
	 *
	 * @param mixed $value
	 * @param mixed ...$args
	 * @return mixed
	 */
	public static function filter( string $hook, $value, ...$args ) {
		$depth = self::depth();
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- quem chama escreve o nome inteiro (drope_delivery_*).
			return apply_filters( $hook, $value, ...$args );
		} catch ( \Throwable $e ) {
			self::failed( $hook, $e, $depth );
			return $value;
		}
	}

	/** Quantos ganchos estão rodando agora (para failed()). */
	public static function depth(): int {
		return count( (array) ( $GLOBALS['wp_current_filter'] ?? array() ) );
	}

	/**
	 * Registra o erro (uma vez por gancho e por página) e desfaz a pilha de ganchos: quando alguém lança, o
	 * WordPress não desempilha, e current_filter() e doing_action() passariam a mentir no resto da página.
	 */
	public static function failed( string $hook, \Throwable $e, int $depth ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- só volta ao tamanho de antes do gancho.
		$GLOBALS['wp_current_filter'] = array_slice( (array) ( $GLOBALS['wp_current_filter'] ?? array() ), 0, $depth );
		if ( isset( self::$logged[ $hook ] ) ) {
			return;
		}
		self::$logged[ $hook ] = true;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( '[DROPE Delivery] Erro de extensão em ' . $hook . ': ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() );
	}
}
