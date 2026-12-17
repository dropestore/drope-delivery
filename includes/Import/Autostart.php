<?php
/**
 * Importação que começa sozinha, pedida pela ponte do 2.x.
 *
 * A ponte (DROPE Delivery 2.2.2, docs/ponte-2x.md) troca a pasta do 2.x pelo
 * 3.x e grava a opção drope_delivery_import_autostart (carregada com o site):
 *
 *   array( 'types' => array( 'settings', 'menu', ... ), 'user_id' => 1, 'at' => time(), 'source' => 'ponte-2.2.2' )
 *
 * Na primeira carga do 3.x (com o banco já preparado), a importação começa uma
 * vez, como se o dono tivesse clicado em "Importar" com esses tipos marcados,
 * em nome de quem migrou. A opção sai antes de começar: duas requisições ao
 * mesmo tempo não começam duas importações, e uma falha não fica tentando de
 * novo (o dono segue pela tela Importar, que mostra o motivo).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Database\Migrator;
use DropeDelivery\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Autostart {

	public const OPTION = 'drope_delivery_import_autostart';

	/** wp_loaded: depois do banco (plugins_loaded) e com as extensões no ar. */
	public static function maybeStart(): void {
		// Opção carregada com o site: sem pedido da ponte, nenhuma consulta a mais.
		$all = wp_load_alloptions();
		if ( ! isset( $all[ self::OPTION ] ) || wp_installing() ) {
			return;
		}
		if ( Migrator::version() < Schema::VERSION ) {
			return; // Banco ainda não preparado (outra requisição está criando): fica para a próxima.
		}

		$request = get_option( self::OPTION );
		if ( ! delete_option( self::OPTION ) ) {
			return; // Outra requisição pegou o pedido primeiro.
		}

		$request = is_array( $request ) ? $request : array();
		$types   = array_values( array_intersect( Runner::TYPES, (array) ( $request['types'] ?? array() ) ) );
		$userId  = (int) ( $request['user_id'] ?? 0 );
		if ( empty( $types ) || $userId <= 0 || ! user_can( $userId, 'manage_options' ) || ! Source::found() ) {
			return;
		}

		try {
			Runner::start( $types, $userId );
		} catch ( Problem $e ) {
			// Já há uma importação, ou nada a importar: a tela Importar mostra o caminho.
			unset( $e );
		}
	}
}
