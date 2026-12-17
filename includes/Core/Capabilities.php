<?php
/**
 * Permissões do DROPE Delivery (capacidades do WordPress) e cargos da equipe.
 *
 *  drope_manage   dono/gerente: configurações, cardápio, cupons, clientes, relatórios
 *  drope_orders   pedidos e PDV
 *  drope_catalog  cardápio (produtos, categorias, adicionais)
 *  drope_reports  relatórios
 *  drope_kitchen  tela da cozinha (KDS)
 *  drope_driver   entregas (app do entregador)
 *
 * Administradores (manage_options) recebem todas, inclusive super admin no
 * multisite e sites onde a ativação não rodou.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Core;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	public const MANAGE  = 'drope_manage';
	public const ORDERS  = 'drope_orders';
	public const CATALOG = 'drope_catalog';
	public const REPORTS = 'drope_reports';
	public const KITCHEN = 'drope_kitchen';
	public const DRIVER  = 'drope_driver';

	public static function all(): array {
		return array( self::MANAGE, self::ORDERS, self::CATALOG, self::REPORTS, self::KITCHEN, self::DRIVER );
	}

	/** Cargos da equipe (a tela de Funcionários é do PRO; os cargos existem sempre). */
	public static function roles(): array {
		return array(
			'drope_manager'   => array(
				'label' => 'Gerente da loja',
				'caps'  => array( self::MANAGE, self::ORDERS, self::CATALOG, self::REPORTS, self::KITCHEN ),
			),
			'drope_attendant' => array(
				'label' => 'Atendente',
				'caps'  => array( self::ORDERS ),
			),
			'drope_cook'      => array(
				'label' => 'Cozinha',
				'caps'  => array( self::KITCHEN ),
			),
			'drope_courier'   => array(
				'label' => 'Entregador',
				'caps'  => array( self::DRIVER ),
			),
		);
	}

	public static function hooks(): void {
		add_filter( 'user_has_cap', array( self::class, 'grantToAdmins' ), 10, 4 );
	}

	/** Cria os cargos e dá tudo ao administrador. Roda na ativação e nas atualizações. */
	public static function install(): void {
		foreach ( self::roles() as $role => $def ) {
			$caps = array(
				'read'         => true,
				'upload_files' => 'drope_manager' === $role,
			);
			foreach ( $def['caps'] as $cap ) {
				$caps[ $cap ] = true;
			}
			remove_role( $role );
			add_role( $role, $def['label'], $caps );
		}

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::all() as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}

	public static function uninstall(): void {
		foreach ( array_keys( self::roles() ) as $role ) {
			remove_role( $role );
		}
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::all() as $cap ) {
				$admin->remove_cap( $cap );
			}
		}
	}

	/**
	 * Quem administra o site (manage_options) pode tudo no DROPE Delivery.
	 *
	 * @param array    $allcaps
	 * @param array    $caps
	 * @param array    $args
	 * @param \WP_User $user
	 */
	public static function grantToAdmins( $allcaps, $caps, $args, $user ) {
		if ( ! empty( $allcaps['manage_options'] ) || ( is_multisite() && $user instanceof \WP_User && is_super_admin( $user->ID ) ) ) {
			foreach ( self::all() as $cap ) {
				$allcaps[ $cap ] = true;
			}
		}
		return $allcaps;
	}

	/** Pode abrir o painel? (qualquer capacidade do DROPE). */
	public static function canAccessPanel( ?int $userId = null ): bool {
		$userId = $userId ?? get_current_user_id();
		if ( ! $userId ) {
			return false;
		}
		foreach ( self::all() as $cap ) {
			if ( user_can( $userId, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pode devolver um pagamento online (botão "Devolver pagamento" e cancelar
	 * com devolução)? Só o dono e o gerente (drope_manage): o dinheiro sai da
	 * conta da loja. Filtro drope_delivery_can_refund( $allowed, $userId ) para
	 * a loja que quiser liberar a outro cargo.
	 */
	public static function canRefund( ?int $userId = null ): bool {
		$userId  = $userId ?? get_current_user_id();
		$allowed = $userId > 0 && user_can( $userId, self::MANAGE );
		return (bool) apply_filters( 'drope_delivery_can_refund', $allowed, $userId );
	}

	/** Papel do usuário para o painel: owner (dono/admin), manager, attendant, kitchen, driver. */
	public static function panelRole( ?\WP_User $user = null ): string {
		$user = $user ?? wp_get_current_user();
		if ( user_can( $user, 'manage_options' ) ) {
			return 'owner';
		}
		if ( user_can( $user, self::MANAGE ) ) {
			return 'manager';
		}
		if ( user_can( $user, self::ORDERS ) ) {
			return 'attendant';
		}
		if ( user_can( $user, self::KITCHEN ) ) {
			return 'kitchen';
		}
		if ( user_can( $user, self::DRIVER ) ) {
			return 'driver';
		}
		return 'none';
	}
}
