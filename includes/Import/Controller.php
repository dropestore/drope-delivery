<?php
/**
 * Painel › Importar do 2.x (/dashboard/importar). Só para quem tem
 * manage_options (as rotas exigem; ver Provider::routes).
 *
 *   GET  /dashboard/importar                 tela (Core/Import)
 *   POST /dashboard/importar                 começa {types: [settings, menu, coupons, customers, orders]}
 *   GET  /dashboard/importar/andamento       estado (JSON)
 *   POST /dashboard/importar/continuar       trabalha ~6 s e devolve o estado (JSON)
 *   POST /dashboard/importar/tentar-de-novo  retoma depois de um erro (JSON)
 *   POST /dashboard/importar/desfazer        apaga só o que foi importado (JSON)
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class Controller {

	/** Tipos do mapa, na ordem da tela. */
	public const KIND_LABELS = array(
		'setting'      => 'Configurações',
		'zone'         => 'Zonas de entrega',
		'category'     => 'Categorias',
		'product'      => 'Produtos',
		'group'        => 'Grupos de adicionais',
		'global_group' => 'Adicionais globais',
		'coupon'       => 'Cupons',
		'customer'     => 'Clientes',
		'order'        => 'Pedidos',
	);

	/** Linhas de problema/aviso mandadas para a tela. */
	private const NOTES_LIMIT = 300;

	public function show( Request $request ): Response {
		Map::ensure();
		Source::flush(); // a tela mostra sempre o que há agora; o cache (12 h) é para o aviso.
		return Response::page( 'Core/Import', self::props() );
	}

	public function status( Request $request ): Response {
		return Response::json( self::live() );
	}

	public function start( Request $request ): Response {
		$types = $request->input( 'types' );
		$types = is_array( $types ) ? array_values( array_intersect( Runner::TYPES, array_map( 'strval', $types ) ) ) : array();
		if ( empty( $types ) ) {
			throw ValidationException::with( 'types', 'Escolha pelo menos uma coisa para importar.' );
		}
		if ( ! Source::found() ) {
			throw ValidationException::with( 'types', 'Não há dados do DROPE Delivery 2.x neste site.' );
		}

		try {
			Runner::start( $types, get_current_user_id() );
		} catch ( Problem $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( 'types', $e->getMessage() );
		}
		return Response::json( self::live() );
	}

	public function step( Request $request ): Response {
		Runner::step( 6.0 );
		return Response::json( self::live() );
	}

	public function resume( Request $request ): Response {
		try {
			Runner::resume( get_current_user_id() );
		} catch ( Problem $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( 'run', $e->getMessage() );
		}
		return Response::json( self::live() );
	}

	public function undo( Request $request ): Response {
		try {
			Runner::startUndo( get_current_user_id() );
		} catch ( Problem $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( 'run', $e->getMessage() );
		}
		return Response::json( self::live() );
	}

	// ── Dados da tela ───────────────────────────────────────────────────────

	/** Props da tela. */
	public static function props(): array {
		$found = Source::found();
		return array_merge(
			array(
				'found'    => $found,
				'summary'  => $found ? Source::summary() : null,
				'settings' => $found ? SettingsStep::preview() : array(),
				'unmapped' => $found ? SettingsStep::unmapped() : array(),
				'license'  => Notices::licenseInfo(),
				'types'    => Runner::TYPES,
			),
			self::live()
		);
	}

	/** O que muda enquanto importa (a tela pergunta de tempos em tempos). */
	public static function live(): array {
		$run = Runner::status();
		return array(
			'run'      => $run,
			'result'   => self::result(),
			'can_undo' => Map::hasImported() && ( null === $run || 'running' !== $run['status'] ),
		);
	}

	/**
	 * Números por tipo + o que ficou de fora (problems) + o que entrou com
	 * ressalva (warnings).
	 */
	private static function result(): array {
		$counts = Map::counts();
		$rows   = array();
		foreach ( self::KIND_LABELS as $kind => $label ) {
			if ( ! isset( $counts[ $kind ] ) ) {
				continue;
			}
			$rows[] = array(
				'kind'    => $kind,
				'label'   => $label,
				'created' => $counts[ $kind ]['created'],
				'linked'  => $counts[ $kind ]['linked'],
				'skipped' => $counts[ $kind ]['skipped'],
			);
		}

		$problems = Map::notes( Map::SKIPPED, self::NOTES_LIMIT );
		$warnings = Map::notes( Map::DONE, self::NOTES_LIMIT );

		return array(
			'counts'         => $rows,
			'problems'       => self::lines( $problems['rows'], false ),
			'problems_total' => $problems['total'],
			'warnings'       => self::lines( $warnings['rows'], true ),
			'warnings_total' => $warnings['total'],
		);
	}

	/**
	 * Linhas do mapa → {kind, label, text}. Avisos ganham o nome do registro.
	 *
	 * @return list<array{id:int, kind:string, label:string, text:string}>
	 */
	private static function lines( array $rows, bool $withName ): array {
		$names = array();
		if ( $withName ) {
			$byKind = array();
			foreach ( $rows as $row ) {
				if ( null !== $row['new_id'] ) {
					$byKind[ (string) $row['kind'] ][] = (int) $row['new_id'];
				}
			}
			foreach ( $byKind as $kind => $ids ) {
				$names[ $kind ] = Runner::names( $kind, $ids );
			}
		}

		$out = array();
		foreach ( $rows as $row ) {
			$kind = (string) $row['kind'];
			$text = (string) $row['note'];
			$name = $withName && null !== $row['new_id'] ? ( $names[ $kind ][ (int) $row['new_id'] ] ?? '' ) : '';
			if ( '' !== $name ) {
				$text = ( 'order' === $kind ? 'Pedido ' . $name : '“' . $name . '”' ) . ': ' . $text;
			}
			$out[] = array(
				'id'    => (int) $row['id'],
				'kind'  => $kind,
				'label' => self::KIND_LABELS[ $kind ] ?? $kind,
				'text'  => $text,
			);
		}
		return $out;
	}
}
