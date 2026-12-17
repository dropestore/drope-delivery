<?php
/**
 * Exportar clientes (CSV), com os mesmos filtros da tela. Só quem administra
 * a loja (drope_manage). Abre certo no Excel (UTF-8 com BOM, separador ";").
 *
 * Proteção contra injeção de fórmula: célula que começa com = + - @ (ou
 * tabulação/quebra de linha) ganha um apóstrofo na frente, para a planilha
 * mostrar como texto em vez de executar.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers;

use DropeDelivery\Core\Capabilities;
use DropeDelivery\Core\Modules;
use DropeDelivery\Database\DB;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Phone;

defined( 'ABSPATH' ) || exit;

final class CustomerExport {

	public const ACTION = 'drope_delivery_customers_export';

	private const CHUNK = 500;

	public static function hooks(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	/** Endereço do download (com nonce). Os filtros da tela vão junto na query string. */
	public static function url(): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public static function download(): void {
		if ( ! is_user_logged_in() || ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Você não tem permissão para isso.', 'drope-delivery' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		if ( ! Modules::active( 'customers' ) ) {
			wp_die( esc_html__( 'A tela de clientes não está disponível.', 'drope-delivery' ), '', array( 'response' => 403 ) );
		}

		// Limpo aqui (texto simples) e de novo campo a campo no Listing::filters.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- conferido acima (check_admin_referer).
		$filters = Listing::filters( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- lista grande: mais tempo, sem aviso se o servidor bloquear.
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="clientes-' . Date::now()->format( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = fopen( 'php://output', 'w' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- fluxo php://output (o download), não um arquivo no disco: o WP_Filesystem não escreve em fluxo.
		fwrite( $out, "\xEF\xBB\xBF" ); // BOM: o Excel lê os acentos certos.

		$count = self::write( $out, $filters );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- fecha o php://output aberto acima.
		fclose( $out );

		/**
		 * Clientes exportados em CSV.
		 *
		 * @param int   $count   linhas
		 * @param array $filters filtros usados
		 * @param int   $userId  quem exportou
		 */
		do_action( 'drope_delivery_customers_exported', $count, $filters, get_current_user_id() );
		exit;
	}

	/**
	 * Escreve o CSV no recurso (cabeçalho + uma linha por cliente).
	 *
	 * @param resource $out
	 * @return int linhas de clientes
	 */
	public static function write( $out, array $filters ): int {
		self::put(
			$out,
			array( 'Nome', 'Telefone', 'Telefone (só números)', 'E-mail', 'Pedidos', 'Total gasto (R$)', 'Ticket médio (R$)', 'Cliente desde', 'Último pedido', 'Dias sem pedir', 'Bairro', 'Cidade', 'Observações' )
		);

		$count = 0;
		$today = Date::now()->setTime( 0, 0, 0 );

		Listing::query( $filters )
			->select( 'c.id', 'c.name', 'c.phone', 'c.email', 'c.orders_count', 'c.total_spent', 'c.first_order_at', 'c.last_order_at', 'c.notes' )
			->chunkById(
				self::CHUNK,
				static function ( array $rows ) use ( $out, $today, &$count ): void {
					$addresses = self::mainAddresses( array_map( static fn ( array $r ): int => (int) $r['id'], $rows ) );
					foreach ( $rows as $c ) {
						$orders  = (int) $c['orders_count'];
						$spent   = (int) $c['total_spent'];
						$last    = Date::fromDb( $c['last_order_at'] ?? null );
						$address = $addresses[ (int) $c['id'] ] ?? array();

						self::put(
							$out,
							array(
								(string) $c['name'],
								Phone::format( (string) $c['phone'] ),
								(string) $c['phone'],
								(string) ( $c['email'] ?? '' ),
								(string) $orders,
								self::money( $spent ),
								self::money( $orders > 0 ? (int) round( $spent / $orders ) : 0 ),
								self::date( $c['first_order_at'] ?? null ),
								self::date( $c['last_order_at'] ?? null ),
								null !== $last ? (string) max( 0, (int) $last->setTime( 0, 0, 0 )->diff( $today )->days ) : '',
								(string) ( $address['bairro'] ?? '' ),
								(string) ( $address['city'] ?? '' ),
								(string) ( $c['notes'] ?? '' ),
							)
						);
						++$count;
					}
				},
				'c.id'
			);

		return $count;
	}

	/**
	 * Texto seguro para planilha: sem fórmula no começo da célula.
	 * "=HYPERLINK(...)" → "'=HYPERLINK(...)".
	 */
	public static function cell( $value ): string {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $value );
		if ( '' === $text ) {
			return '';
		}
		$first = ltrim( $text, " \n" );
		if ( "\t" === $text[0] || preg_match( '/^[=+\-@\t]|^[\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $first ) ) {
			return "'" . $text;
		}
		return $text;
	}

	/** @param resource $out */
	private static function put( $out, array $cells ): void {
		fputcsv( $out, array_map( array( self::class, 'cell' ), $cells ), ';', '"', '' );
	}

	/** Endereço principal (ou o mais usado) de cada cliente do bloco: uma consulta. */
	private static function mainAddresses( array $customerIds ): array {
		if ( empty( $customerIds ) ) {
			return array();
		}
		$rows = DB::query( 'customer_addresses' )
			->select( 'customer_id', 'bairro', 'city' )
			->whereIn( 'customer_id', $customerIds )
			->whereNull( 'deleted_at' )
			->orderBy( 'is_default', 'desc' )
			->orderBy( 'updated_at', 'desc' )
			->get();

		$out = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['customer_id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = $row;
			}
		}
		return $out;
	}

	/** 123450 → "1234,50" (a planilha em português entende como número). */
	private static function money( int $cents ): string {
		return number_format( $cents / 100, 2, ',', '' );
	}

	private static function date( ?string $value ): string {
		$dt = Date::fromDb( $value );
		return null !== $dt ? $dt->format( 'd/m/Y H:i' ) : '';
	}
}
