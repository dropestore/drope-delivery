<?php
/**
 * Importador do 2.x › avisos.
 *
 *  - Painel: a faixa do topo (prop compartilhada "announcement") mostra
 *    "Encontramos os dados do DROPE Delivery 2.x. Importar agora" para quem
 *    tem manage_options, enquanto houver o que importar. Dispensável (o
 *    painel guarda a dispensa). Some quando a importação termina.
 *  - wp-admin: o mesmo aviso UMA vez por pessoa (e dispensável), fora do
 *    painel do DROPE Delivery.
 *  - Licença do 2.x sem o PRO: a faixa avisa que os recursos pagos agora
 *    ficam no DROPE Delivery PRO, que usa a mesma licença, com o link para
 *    baixar. Nunca mostra a chave nem o e-mail inteiros.
 *
 * A faixa é uma só: avisos mais urgentes de outras extensões (que entram
 * antes, com prioridade 20) ganham; este entra com prioridade 30.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Admin\AppPage;
use DropeDelivery\Admin\SharedProps;
use DropeDelivery\Core\Extensions;
use DropeDelivery\Core\Modules;
use DropeDelivery\Http\Panel\Request;

defined( 'ABSPATH' ) || exit;

final class Notices {

	public const ANNOUNCEMENT_ID = 'import-2x';

	/** Meta do usuário: já viu o aviso no wp-admin. */
	public const SEEN_META = 'drope_delivery_import_2x_notice';

	private const PRO_SLUG = 'drope-delivery-pro';
	private const PRO_FILE = 'drope-delivery-pro/drope-delivery-pro.php';

	/**
	 * @param mixed $props
	 * @param mixed $request
	 * @return mixed
	 */
	public static function sharedProps( $props, $request = null ) {
		if ( ! is_array( $props ) || ! empty( $props['announcement'] ) || ! current_user_can( 'manage_options' ) ) {
			return $props;
		}
		if ( $request instanceof Request && str_starts_with( $request->path(), '/dashboard/importar' ) ) {
			return $props; // a própria tela já mostra tudo.
		}

		$run = Runner::get();
		if ( null !== $run && 'running' === $run['status'] ) {
			$props['announcement'] = self::bar( self::ANNOUNCEMENT_ID . '-running', 'import' === $run['mode'] ? 'Importando os dados do DROPE Delivery 2.x…' : 'Desfazendo a importação do DROPE Delivery 2.x…', 'Ver andamento', '/dashboard/importar' );
			return $props;
		}
		if ( null !== $run && 'failed' === $run['status'] ) {
			// Parou na fila, sem ninguém olhando: avisa (uma faixa por tentativa).
			$props['announcement'] = self::bar(
				self::ANNOUNCEMENT_ID . '-failed-' . $run['id'],
				'import' === $run['mode'] ? 'A importação do DROPE Delivery 2.x parou no meio.' : 'O desfazer da importação do DROPE Delivery 2.x parou no meio.',
				'Ver o motivo',
				'/dashboard/importar',
				'warning'
			);
			return $props;
		}
		if ( Runner::pending() ) {
			$props['announcement'] = self::bar( self::ANNOUNCEMENT_ID, 'Encontramos os dados do DROPE Delivery 2.x.', 'Importar agora', '/dashboard/importar' );
			return $props;
		}

		$license = self::licenseInfo();
		if ( null !== $license && ! $license['pro_active'] && null !== $license['url'] ) {
			$props['announcement'] = self::bar(
				'license-2x',
				'Os recursos pagos do DROPE Delivery 2.x agora ficam no DROPE Delivery PRO, que usa a mesma licença.',
				$license['pro_installed'] ? 'Ativar o PRO' : 'Baixar o PRO',
				$license['url']
			);
		}
		return $props;
	}

	private static function bar( string $id, string $text, string $label, string $url, string $tone = 'info' ): array {
		return array(
			'id'          => $id,
			'text'        => $text,
			'tone'        => $tone,
			'link_label'  => $label,
			'link_url'    => $url,
			'dismissible' => true,
		);
	}

	/** Aviso no wp-admin: uma vez por pessoa, fora do painel do DROPE Delivery. */
	public static function adminNotice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! Runner::pending() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && str_contains( (string) $screen->id, AppPage::SLUG ) ) {
			return;
		}
		$userId = get_current_user_id();
		if ( get_user_meta( $userId, self::SEEN_META, true ) ) {
			return;
		}
		update_user_meta( $userId, self::SEEN_META, time() );

		printf(
			'<div class="notice notice-info is-dismissible"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'DROPE Delivery:', 'drope-delivery' ),
			esc_html__( 'Encontramos os dados do DROPE Delivery 2.x.', 'drope-delivery' ),
			esc_url( admin_url( 'admin.php?page=' . AppPage::SLUG . '#/dashboard/importar' ) ),
			esc_html__( 'Importar agora', 'drope-delivery' )
		);
	}

	/**
	 * Licença do 2.x e a situação do PRO (null = sem licença do 2.x).
	 *
	 * @return array{key_hint:string, email_hint:string, pro_active:bool, pro_installed:bool, url:?string}|null
	 */
	public static function licenseInfo(): ?array {
		$license = Source::license();
		if ( null === $license ) {
			return null;
		}

		$active    = Extensions::has( self::PRO_SLUG );
		$installed = $active || file_exists( trailingslashit( WP_PLUGIN_DIR ) . self::PRO_FILE );
		$url       = null;
		if ( ! $active ) {
			$url = $installed ? admin_url( 'plugins.php' ) : self::downloadUrl();
		}

		return array(
			'key_hint'      => $license['key_hint'],
			'email_hint'    => $license['email_hint'],
			'pro_active'    => $active,
			'pro_installed' => $installed,
			'url'           => $url,
		);
	}

	/** Página do PRO com UTM (docs/produtos.md). */
	private static function downloadUrl(): string {
		$products = Modules::products();
		$url      = (string) ( $products['pro']['url'] ?? Modules::STORE_URL . '#pro' );
		return add_query_arg( 'utm_content', 'licenca-2x', SharedProps::utm( $url, 'importar-2x' ) );
	}
}
