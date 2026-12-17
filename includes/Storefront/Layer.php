<?php
/**
 * Camada global da loja, impressa uma vez no rodapé de toda página que usa
 * alguma tela da loja: folha do produto, busca, sacola, checkout, pedido,
 * acompanhamento, meus pedidos, promoções, perfil e avisos. Fica fora do
 * conteúdo do tema (um "transform" de tema não quebra o position:fixed).
 *
 * Também imprime o "boot" (JSON) que o JavaScript lê ao iniciar.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Hook;

defined( 'ABSPATH' ) || exit;

final class Layer {

	private static bool $needed  = false;
	private static bool $app     = false;
	private static bool $printed = false;

	public static function need(): void {
		self::$needed = true;
	}

	/** A página tem a loja completa (registra o PWA, rotas da loja). */
	public static function hasApp(): void {
		self::$app = true;
	}

	public static function needed(): bool {
		return self::$needed;
	}

	/** wp_footer (prioridade 5, antes dos scripts). */
	public static function print(): void {
		if ( ! self::$needed || self::$printed ) {
			return;
		}
		self::$printed = true;

		// JS/CSS de loja do PRO e das extensões (blocos e widgets enfileiram só o da loja).
		Assets::enqueueExtensions();

		$config = StoreConfig::get();
		Templates::part(
			'layer/layer.php',
			array(
				'config' => $config,
				'cover'  => StoreConfig::cover(),
			)
		);

		// Dados (não código), pela função do WordPress: o filtro wp_inline_script_attributes vale (ex.: nonce de CSP).
		wp_print_inline_script_tag(
			Html::json( self::boot( $config ) ),
			array(
				'type' => 'application/json',
				'id'   => 'dd-boot',
			)
		);
	}

	/** Dados de partida do JavaScript. */
	public static function boot( array $config ): array {
		$client     = MenuData::client();
		$extensions = Assets::extensionBoot();

		$boot = array(
			'v'           => defined( 'DROPE_DELIVERY_VERSION' ) ? DROPE_DELIVERY_VERSION : '3',
			'api'         => esc_url_raw( rest_url( 'drope-delivery/v1/' ) ),
			'site'        => substr( md5( home_url( '/' ) ), 0, 8 ),
			'storeUrl'    => Urls::store(),
			'trackingUrl' => Urls::tracking( '00000000-0000-4000-8000-000000000000' ),
			'app'         => self::$app,
			'config'      => $config,
			'configHash'  => substr( md5( (string) wp_json_encode( $config ) ), 0, 16 ),
			'menu'        => $client['menu'],
			'menuHash'    => $client['hash'],
			'pwa'         => self::$app ? Pwa::client() : null,
			// Extensões com JS nesta página (a loja espera por elas) e os dados delas.
			'extensions'  => $extensions['ids'],
			'ext'         => $extensions['data'],
		);

		/**
		 * Dados de partida do JavaScript da loja. Extensões acrescentam os seus
		 * em $boot['ext']['<id>'] (nada pessoal: a página fica em cache).
		 *
		 * @param array $boot
		 */
		$boot = (array) Hook::filter( 'drope_delivery_storefront_boot', $boot );
		if ( is_array( $boot['ext'] ?? null ) ) {
			$boot['ext'] = (object) $boot['ext']; // {} no JSON mesmo vazio
		}
		return $boot;
	}
}
