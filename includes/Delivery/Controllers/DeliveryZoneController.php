<?php
/**
 * Painel › Configurações › Entrega: bairros e faixas de CEP (porte do
 * DeliveryZoneController do SaaS). A tela chama por fetch e recebe JSON.
 *
 *   GET    /dashboard/delivery-zones                lista
 *   POST   /dashboard/delivery-zones                cria (201)
 *   PATCH  /dashboard/delivery-zones/reorder        {order: [ids]} ou {zones: [{id, sort_order}]}
 *   PATCH  /dashboard/delivery-zones/{zone}/toggle  liga/desliga
 *   PATCH  /dashboard/delivery-zones/{zone}         altera
 *   DELETE /dashboard/delivery-zones/{zone}         apaga (fica no banco com deleted_at)
 *
 * Taxa, pedido mínimo e tempo em números inteiros (taxa e mínimo em centavos).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Delivery\Controllers;

use DropeDelivery\Database\DB;
use DropeDelivery\Delivery\Zones;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class DeliveryZoneController {

	public function index( Request $request ): Response {
		return Response::json( Zones::forPanel() );
	}

	public function store( Request $request ): Response {
		$count = DB::query( 'delivery_zones' )->whereNull( 'deleted_at' )->count();
		if ( $count >= Zones::MAX_ZONES ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( 'name', sprintf( 'Você chegou ao limite de %d zonas de entrega.', Zones::MAX_ZONES ) );
		}

		$row = $this->validated( $request, null );
		$now = DB::now();

		$row['sort_order'] = (int) DB::query( 'delivery_zones' )->whereNull( 'deleted_at' )->max( 'sort_order' ) + 1;
		$row['is_active']  = isset( $row['is_active'] ) ? (int) $row['is_active'] : 1;
		$row['created_at'] = $now;
		$row['updated_at'] = $now;

		$id = DB::query( 'delivery_zones' )->insert( $row );

		Zones::changed();
		$zone = Zones::findOrFail( $id );

		/**
		 * Zona de entrega criada ou alterada no painel.
		 *
		 * @param int        $id
		 * @param array      $after  zona nova
		 * @param array|null $before zona anterior (null = criada agora)
		 */
		do_action( 'drope_delivery_delivery_zone_saved', $id, $zone, null );

		return Response::json( Zones::present( $zone ), 201 );
	}

	public function update( Request $request, string $zone ): Response {
		$before = Zones::findOrFail( (int) $zone );
		$row    = $this->validated( $request, $before );

		if ( isset( $row['is_active'] ) ) {
			$row['is_active'] = (int) $row['is_active'];
		}
		$row['updated_at'] = DB::now();

		DB::query( 'delivery_zones' )->where( 'id', $before['id'] )->update( $row );

		Zones::changed();
		$after = Zones::findOrFail( $before['id'] );
		do_action( 'drope_delivery_delivery_zone_saved', $before['id'], $after, $before );

		return Response::json( Zones::present( $after ) );
	}

	public function toggle( Request $request, string $zone ): Response {
		$before = Zones::findOrFail( (int) $zone );

		DB::query( 'delivery_zones' )->where( 'id', $before['id'] )->update(
			array(
				'is_active'  => $before['is_active'] ? 0 : 1,
				'updated_at' => DB::now(),
			)
		);

		Zones::changed();
		$after = Zones::findOrFail( $before['id'] );
		do_action( 'drope_delivery_delivery_zone_saved', $before['id'], $after, $before );

		return Response::json( Zones::present( $after ) );
	}

	public function destroy( Request $request, string $zone ): Response {
		$before = Zones::findOrFail( (int) $zone );
		$now    = DB::now();

		DB::query( 'delivery_zones' )->where( 'id', $before['id'] )->update(
			array(
				'is_active'  => 0,
				'deleted_at' => $now,
				'updated_at' => $now,
			)
		);

		Zones::changed();

		/**
		 * Zona de entrega apagada no painel.
		 *
		 * @param int   $id
		 * @param array $before
		 */
		do_action( 'drope_delivery_delivery_zone_deleted', $before['id'], $before );

		return Response::json(
			array(
				'ok'      => true,
				'message' => 'Zona excluída com sucesso.',
			)
		);
	}

	public function reorder( Request $request ): Response {
		$positions = array();

		$order = $request->input( 'order' );
		if ( is_array( $order ) ) {
			foreach ( array_values( $order ) as $index => $id ) {
				if ( is_numeric( $id ) && (int) $id > 0 ) {
					$positions[ (int) $id ] = $index + 1;
				}
			}
		} else {
			$zones = $request->input( 'zones' );
			foreach ( is_array( $zones ) ? $zones : array() as $item ) {
				if ( is_array( $item ) && is_numeric( $item['id'] ?? null ) && is_numeric( $item['sort_order'] ?? null ) ) {
					$positions[ (int) $item['id'] ] = max( 0, (int) $item['sort_order'] );
				}
			}
		}

		if ( empty( $positions ) ) {
			throw ValidationException::with( 'order', 'Formato inválido.' );
		}
		if ( count( $positions ) > Zones::MAX_ZONES ) {
			throw ValidationException::with( 'order', 'Itens demais para reordenar de uma vez.' );
		}

		// Só zonas que existem (ids de fora são ignorados).
		$existing  = array_map( 'intval', DB::query( 'delivery_zones' )->whereNull( 'deleted_at' )->whereIn( 'id', array_keys( $positions ) )->pluck( 'id' ) );
		$positions = array_intersect_key( $positions, array_flip( $existing ) );

		if ( ! empty( $positions ) ) {
			$cases = array();
			foreach ( $positions as $id => $position ) {
				$cases[] = 'WHEN ' . (int) $id . ' THEN ' . (int) $position;
			}
			DB::statement(
				sprintf(
					'UPDATE `%s` SET `sort_order` = CASE `id` %s ELSE `sort_order` END, `updated_at` = %s WHERE `id` IN (%s)',
					DB::table( 'delivery_zones' ),
					implode( ' ', $cases ),
					DB::literal( DB::now() ),
					implode( ',', array_map( 'intval', array_keys( $positions ) ) )
				)
			);
			Zones::changed();
		}

		return Response::json( array( 'ok' => true ) );
	}

	/**
	 * Campos aceitos (as regras do SaaS, por modo). Na edição, o que não veio
	 * fica como está.
	 *
	 * @throws ValidationException
	 */
	private function validated( Request $request, ?array $before ): array {
		$editing = null !== $before;
		$modes   = Zones::modes();

		$data = $request->validate(
			array(
				'name'              => 'sometimes|nullable|string|max:100',
				'mode'              => ( $editing ? 'sometimes|' : '' ) . 'required|string|in:' . implode( ',', $modes ),
				'bairro'            => 'sometimes|nullable|string|max:100',
				'cep_min'           => 'sometimes|nullable|string|max:10',
				'cep_max'           => 'sometimes|nullable|string|max:10',
				'min_km'            => 'sometimes|nullable|numeric|min:0|max:500',
				'max_km'            => 'sometimes|nullable|numeric|min:0|max:500',
				'fee'               => ( $editing ? 'sometimes|' : '' ) . 'required|integer|min:0|max:1000000',
				'min_order_value'   => 'sometimes|nullable|integer|min:0|max:100000000',
				'estimated_minutes' => 'sometimes|nullable|integer|between:1,300',
				'is_active'         => 'sometimes|boolean',
			),
			array(
				'mode' => 'O tipo da zona',
				'fee'  => 'A taxa de entrega',
			)
		);

		$merged = array_merge( $before ?? array(), $data );
		$mode   = (string) $merged['mode'];
		$name   = trim( (string) ( $merged['name'] ?? '' ) );
		$errors = array();
		$row    = array();

		foreach ( array( 'mode', 'fee', 'is_active' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$row[ $key ] = $data[ $key ];
			}
		}
		foreach ( array( 'min_order_value', 'estimated_minutes' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$row[ $key ] = null !== $data[ $key ] ? (int) $data[ $key ] : null;
			}
		}

		if ( 'bairro' === $mode ) {
			$bairro = trim( (string) ( $merged['bairro'] ?? '' ) );
			if ( '' === $bairro ) {
				$bairro = $name; // zona antiga só com nome: o nome é o bairro.
			}
			if ( '' === $bairro ) {
				$errors['bairro'] = 'Preencha o bairro.';
			} elseif ( $this->bairroTaken( $bairro, $before['id'] ?? 0 ) ) {
				$errors['bairro'] = 'Este bairro já está cadastrado.';
			}
			$row['bairro']  = $bairro;
			$row['name']    = '' !== $name ? $name : $bairro;
			$row['cep_min'] = null;
			$row['cep_max'] = null;
			$row['min_km']  = null;
			$row['max_km']  = null;
		} elseif ( 'cep' === $mode ) {
			$min = Zones::cleanCep( $merged['cep_min'] ?? '' );
			$max = Zones::cleanCep( $merged['cep_max'] ?? '' );
			if ( null === $min ) {
				$errors['cep_min'] = 'Informe um CEP válido.';
			}
			if ( null === $max ) {
				$errors['cep_max'] = 'Informe um CEP válido.';
			}
			if ( null !== $min && null !== $max && $min > $max ) {
				$errors['cep_max'] = 'O CEP final precisa ser igual ou maior que o inicial.';
			}
			$row['cep_min'] = $min;
			$row['cep_max'] = $max;
			$row['name']    = '' !== $name ? $name : ( null !== $min && null !== $max ? 'CEP ' . Zones::formatCep( $min ) . ' a ' . Zones::formatCep( $max ) : 'Faixa de CEP' );
			$row['bairro']  = null;
			$row['min_km']  = null;
			$row['max_km']  = null;
		} else {
			// Modo de extensão (ex.: distância do PRO): ela valida o resto pelo filtro.
			if ( '' === $name ) {
				$errors['name'] = 'Preencha o nome da zona.';
			}
			$row['name'] = $name;
			foreach ( array( 'min_km', 'max_km' ) as $key ) {
				if ( array_key_exists( $key, $data ) ) {
					$row[ $key ] = null !== $data[ $key ] ? round( (float) $data[ $key ], 2 ) : null;
				}
			}
		}

		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors );
		}

		/**
		 * Linha da zona antes de gravar (extensões validam e completam os
		 * modos delas; lance ValidationException para recusar).
		 *
		 * @param array      $row    colunas a gravar
		 * @param array      $data   campos validados do formulário
		 * @param string     $mode   modo da zona
		 * @param array|null $before zona atual (null = nova)
		 */
		$row = (array) apply_filters( 'drope_delivery_delivery_zone_data', $row, $data, $mode, $before );

		if ( mb_strlen( (string) ( $row['name'] ?? '' ) ) > 100 ) {
			$row['name'] = mb_substr( (string) $row['name'], 0, 100 );
		}

		return $row;
	}

	/** Outro bairro (ligado ou não) com o mesmo nome, sem contar acento e maiúscula. */
	private function bairroTaken( string $bairro, int $ignoreId ): bool {
		$rows = DB::query( 'delivery_zones' )
			->select( 'id', 'name', 'bairro' )
			->whereNull( 'deleted_at' )
			->where( 'mode', 'bairro' )
			->limit( Zones::MAX_ZONES )
			->get();

		foreach ( $rows as $row ) {
			if ( (int) $row['id'] === $ignoreId ) {
				continue;
			}
			$label = '' !== trim( (string) $row['bairro'] ) ? (string) $row['bairro'] : (string) $row['name'];
			if ( Zones::sameBairro( $label, $bairro ) ) {
				return true;
			}
		}
		return false;
	}
}
