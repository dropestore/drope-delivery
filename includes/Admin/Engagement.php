<?php
/**
 * Fidelização: a página central das mecânicas que fazem o cliente voltar.
 *
 * Boas-vindas vem no grátis. Roleta, raspadinha, cartão fidelidade, cashback,
 * indicação e níveis VIP são extensões pagas: cada uma registra a própria
 * tela em /dashboard/fidelidade/<caminho> e, enquanto não estiver liberada,
 * o núcleo mostra ali a tela "Liberar recurso".
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Admin;

defined( 'ABSPATH' ) || exit;

final class Engagement {

	/** Recurso (Core\Modules) => caminho da tela da extensão, na ordem da vitrine. */
	public const MECHANICS = array(
		'wheel'    => 'roleta',
		'scratch'  => 'raspadinha',
		'loyalty'  => 'cartao-fidelidade',
		'cashback' => 'cashback',
		'referral' => 'indicacao',
		'vip'      => 'vip',
	);

	/** Tela das boas-vindas (grátis, no núcleo). */
	public const WELCOME_HREF = '/dashboard/fidelidade/boas-vindas';

	/** A tela das boas-vindas já existe? (até lá, a vitrine mostra "Em breve"). */
	public const WELCOME_READY = true;

	public static function href( string $module ): string {
		return '/dashboard/fidelidade/' . ( self::MECHANICS[ $module ] ?? sanitize_key( $module ) );
	}
}
