<?php
/**
 * Redes sociais da loja: gravadas em Configurações › Google e redes sociais e
 * mostradas na loja online (perfil, rodapé, JSON-LD "sameAs").
 *
 * Grava sempre o link completo do perfil. O lojista pode digitar o @, só o
 * nome ou colar o link: "@donburgao", "donburgao" e
 * "https://instagram.com/donburgao?igsh=xyz" viram
 * "https://www.instagram.com/donburgao". Link de outro site no campo de uma
 * rede é recusado.
 *
 * O painel tem uma cópia simplificada destas regras só para a prévia do link
 * (src/admin/pages/Owner/Store/settings/social.tsx). Quem decide é esta classe.
 *
 * Porte de App\Support\SocialLinks do SaaS.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Store;

use DropeDelivery\Core\Settings;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class SocialLinks {

	public const MAX_LENGTH = 255;

	/**
	 * A ordem daqui é a ordem no painel e na loja.
	 *
	 * hosts: domínios aceitos (subdomínios também). profile: link do perfil a
	 * partir do nome. handle: nome de usuário válido. at: o caminho do perfil é
	 * "/@nome". reserved: primeiro trecho do caminho que não é um perfil.
	 */
	public const NETWORKS = array(
		'instagram' => array(
			'label'    => 'Instagram',
			'color'    => '#E4405F',
			'hosts'    => array( 'instagram.com', 'instagr.am' ),
			'profile'  => 'https://www.instagram.com/%s',
			'handle'   => '[A-Za-z0-9._]{1,30}',
			'at'       => false,
			'reserved' => array( 'p', 'reel', 'reels', 'tv', 'stories', 'explore', 'accounts', 'direct', 'share' ),
		),
		'facebook'  => array(
			'label'    => 'Facebook',
			'color'    => '#1877F2',
			'hosts'    => array( 'facebook.com', 'fb.com', 'fb.me' ),
			'profile'  => 'https://www.facebook.com/%s',
			'handle'   => '[A-Za-z0-9.\-]{2,80}',
			'at'       => false,
			'reserved' => array(
				'profile.php',
				'people',
				'pages',
				'pg',
				'groups',
				'events',
				'watch',
				'reel',
				'share',
				'sharer',
				'sharer.php',
				'story.php',
				'permalink.php',
				'photo.php',
				'photo',
				'photos',
				'videos',
				'marketplace',
				'login',
				'login.php',
				'home.php',
				'hashtag',
			),
		),
		'tiktok'    => array(
			'label'    => 'TikTok',
			'color'    => '#000000',
			'hosts'    => array( 'tiktok.com' ),
			'profile'  => 'https://www.tiktok.com/@%s',
			'handle'   => '[A-Za-z0-9._]{2,24}',
			'at'       => true,
			'reserved' => array(),
		),
		'youtube'   => array(
			'label'    => 'YouTube',
			'color'    => '#FF0000',
			'hosts'    => array( 'youtube.com', 'youtu.be' ),
			'profile'  => 'https://www.youtube.com/@%s',
			'handle'   => '[A-Za-z0-9._\-]{3,30}',
			'at'       => true,
			'reserved' => array(),
		),
		'kwai'      => array(
			'label'    => 'Kwai',
			'color'    => '#FF7700',
			'hosts'    => array( 'kwai.com', 'kwai-video.com', 'kw.ai', 'kwai.net' ),
			'profile'  => 'https://www.kwai.com/@%s',
			'handle'   => '[A-Za-z0-9._\-]{2,40}',
			'at'       => true,
			'reserved' => array(),
		),
		'x'         => array(
			'label'    => 'X (Twitter)',
			'color'    => '#000000',
			'hosts'    => array( 'x.com', 'twitter.com' ),
			'profile'  => 'https://x.com/%s',
			'handle'   => '[A-Za-z0-9_]{1,15}',
			'at'       => false,
			'reserved' => array(
				'i',
				'home',
				'search',
				'explore',
				'intent',
				'share',
				'hashtag',
				'settings',
				'messages',
				'notifications',
				'login',
				'signup',
				'tos',
				'privacy',
			),
		),
		'threads'   => array(
			'label'    => 'Threads',
			'color'    => '#000000',
			'hosts'    => array( 'threads.net', 'threads.com' ),
			'profile'  => 'https://www.threads.com/@%s',
			'handle'   => '[A-Za-z0-9._]{1,30}',
			'at'       => true,
			'reserved' => array(),
		),
		'site'      => array(
			'label'    => 'Site',
			'color'    => '#374151',
			'hosts'    => array(),
			'profile'  => null,
			'handle'   => null,
			'at'       => false,
			'reserved' => array(),
		),
	);

	/**
	 * Logotipos preenchidos 24x24, desenhados em branco sobre o círculo na cor
	 * da rede. Fonte: Simple Icons (CC0); o globo do site vem do Heroicons (MIT).
	 * Os mesmos do painel (settings/social.tsx).
	 */
	public const ICONS = array(
		'instagram' => array(
			'M7.0301.084c-1.2768.0602-2.1487.264-2.911.5634-.7888.3075-1.4575.72-2.1228 1.3877-.6652.6677-1.075 1.3368-1.3802 2.127-.2954.7638-.4956 1.6365-.552 2.914-.0564 1.2775-.0689 1.6882-.0626 4.947.0062 3.2586.0206 3.6671.0825 4.9473.061 1.2765.264 2.1482.5635 2.9107.308.7889.72 1.4573 1.388 2.1228.6679.6655 1.3365 1.0743 2.1285 1.38.7632.295 1.6361.4961 2.9134.552 1.2773.056 1.6884.069 4.9462.0627 3.2578-.0062 3.668-.0207 4.9478-.0814 1.28-.0607 2.147-.2652 2.9098-.5633.7889-.3086 1.4578-.72 2.1228-1.3881.665-.6682 1.0745-1.3378 1.3795-2.1284.2957-.7632.4966-1.636.552-2.9124.056-1.2809.0692-1.6898.063-4.948-.0063-3.2583-.021-3.6668-.0817-4.9465-.0607-1.2797-.264-2.1487-.5633-2.9117-.3084-.7889-.72-1.4568-1.3876-2.1228C21.2982 1.33 20.628.9208 19.8378.6165 19.074.321 18.2017.1197 16.9244.0645 15.6471.0093 15.236-.005 11.977.0014 8.718.0076 8.31.0215 7.0301.0839m.1402 21.6932c-1.17-.0509-1.8053-.2453-2.2287-.408-.5606-.216-.96-.4771-1.3819-.895-.422-.4178-.6811-.8186-.9-1.378-.1644-.4234-.3624-1.058-.4171-2.228-.0595-1.2645-.072-1.6442-.079-4.848-.007-3.2037.0053-3.583.0607-4.848.05-1.169.2456-1.805.408-2.2282.216-.5613.4762-.96.895-1.3816.4188-.4217.8184-.6814 1.3783-.9003.423-.1651 1.0575-.3614 2.227-.4171 1.2655-.06 1.6447-.072 4.848-.079 3.2033-.007 3.5835.005 4.8495.0608 1.169.0508 1.8053.2445 2.228.408.5608.216.96.4754 1.3816.895.4217.4194.6816.8176.9005 1.3787.1653.4217.3617 1.056.4169 2.2263.0602 1.2655.0739 1.645.0796 4.848.0058 3.203-.0055 3.5834-.061 4.848-.051 1.17-.245 1.8055-.408 2.2294-.216.5604-.4763.96-.8954 1.3814-.419.4215-.8181.6811-1.3783.9-.4224.1649-1.0577.3617-2.2262.4174-1.2656.0595-1.6448.072-4.8493.079-3.2045.007-3.5825-.006-4.848-.0608M16.953 5.5864A1.44 1.44 0 1 0 18.39 4.144a1.44 1.44 0 0 0-1.437 1.4424M5.8385 12.012c.0067 3.4032 2.7706 6.1557 6.173 6.1493 3.4026-.0065 6.157-2.7701 6.1506-6.1733-.0065-3.4032-2.771-6.1565-6.174-6.1498-3.403.0067-6.156 2.771-6.1496 6.1738M8 12.0077a4 4 0 1 1 4.008 3.9921A3.9996 3.9996 0 0 1 8 12.0077',
		),
		'facebook'  => array(
			'M9.001 21.601v-7.98H6.527v-3.667h2.474v-1.58c0-4.085 1.848-5.978 5.858-5.978.401 0 .955.042 1.468.103a8.68 8.68 0 0 1 1.141.195v3.325a8.623 8.623 0 0 0-.653-.036 26.805 26.805 0 0 0-.733-.009c-.707 0-1.259.096-1.675.309a1.686 1.686 0 0 0-.679.622c-.258.42-.374.995-.374 1.752v1.297h3.919l-.386 2.103-.287 1.564h-3.246V21.601Z',
		),
		'tiktok'    => array(
			'M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.15 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z',
		),
		'youtube'   => array(
			'M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814zM9.545 15.568V8.432L15.818 12l-6.273 3.568z',
		),
		'kwai'      => array(
			'M18.315 12.264c2.33 0 4.218 1.88 4.218 4.2V19.8c0 2.32-1.888 4.2-4.218 4.2h-6.202a4.218 4.218 0 0 1-4.023-2.938l-3.676 1.833a2.04 2.04 0 0 1-2.731-.903 2.015 2.015 0 0 1-.216-.907v-5.94a2.03 2.03 0 0 1 2.035-2.024 2.044 2.044 0 0 1 .919.218l3.673 1.85a4.218 4.218 0 0 1 4.02-2.925zm-.062 2.162h-6.078c-1.153 0-2.09.921-2.108 2.065v3.247c0 1.148.925 2.081 2.073 2.1h6.113c1.153 0 2.09-.922 2.109-2.065v-3.247a2.104 2.104 0 0 0-2.074-2.1zM4.18 15.72a.554.554 0 0 0-.555.542v3.734a.556.556 0 0 0 .798.496l.01-.004 3.463-1.756V17.51l-3.467-1.73a.557.557 0 0 0-.249-.06zM9.28 0a5.667 5.667 0 0 1 4.98 2.965 4.921 4.921 0 0 1 3.36-1.317c2.714 0 4.913 2.177 4.913 4.863 0 2.686-2.2 4.863-4.912 4.863a4.921 4.921 0 0 1-3.996-2.034 5.651 5.651 0 0 1-4.345 2.034c-3.131 0-5.67-2.546-5.67-5.687C3.61 2.546 6.149 0 9.28 0Zm8.34 3.926c-1.441 0-2.61 1.157-2.61 2.585s1.169 2.585 2.61 2.585c1.443 0 2.612-1.157 2.612-2.585s-1.169-2.585-2.611-2.585zM9.28 2.287a3.395 3.395 0 0 0-3.39 3.4c0 1.877 1.518 3.4 3.39 3.4a3.395 3.395 0 0 0 3.39-3.4c0-1.878-1.518-3.4-3.39-3.4z',
		),
		'x'         => array(
			'M14.234 10.162 22.977 0h-2.072l-7.591 8.824L7.251 0H.258l9.168 13.343L.258 24H2.33l8.016-9.318L16.749 24h6.993zm-2.837 3.299-.929-1.329L3.076 1.56h3.182l5.965 8.532.929 1.329 7.754 11.09h-3.182z',
		),
		'threads'   => array(
			'M18.263 11.097c-.03-3.486-1.92-5.586-5.111-5.586-2.13 0-3.922.963-4.863 2.499l2.062 1.438c.535-.843 1.272-1.543 2.628-1.543 1.528 0 2.318.85 2.544 2.431a15 15 0 0 0-2.236-.173c-4.125 0-6.068 1.867-6.068 4.336s1.943 3.99 4.804 3.99c3.139 0 5.013-2.115 5.781-4.735.798.361 1.348 1.204 1.348 2.47 0 3.387-3.907 5.232-7.22 5.232-4.885 0-8.077-3.207-8.077-8.424 0-6.392 4.223-10.487 9.9-10.487 3.808 0 5.69 1.671 6.97 3.914l2.108-1.475C21.44 2.078 18.331 0 13.663 0 6.227 0 1.168 5.277 1.168 12.934c0 7 4.953 11.066 10.856 11.066 4.878 0 9.809-2.846 9.809-7.716 0-2.545-1.46-4.231-3.569-5.187m-6.33 4.855c-1.077 0-2.026-.512-2.026-1.453 0-1.483 1.822-1.934 3.606-1.934.678 0 1.34.045 1.927.173-.422 1.927-1.671 3.215-3.508 3.214Z',
		),
		'site'      => array(
			'M21.721 12.752a9.711 9.711 0 0 0-.945-5.003 12.754 12.754 0 0 1-4.339 2.708 18.991 18.991 0 0 1-.214 4.772 17.165 17.165 0 0 0 5.498-2.477ZM14.634 15.55a17.324 17.324 0 0 0 .332-4.647c-.952.227-1.945.347-2.966.347-1.021 0-2.014-.12-2.966-.347a17.515 17.515 0 0 0 .332 4.647 17.385 17.385 0 0 0 5.268 0ZM9.772 17.119a18.963 18.963 0 0 0 4.456 0A17.182 17.182 0 0 1 12 21.724a17.18 17.18 0 0 1-2.228-4.605ZM7.777 15.23a18.87 18.87 0 0 1-.214-4.774 12.753 12.753 0 0 1-4.34-2.708 9.711 9.711 0 0 0-.944 5.004 17.165 17.165 0 0 0 5.498 2.477ZM21.356 14.752a9.765 9.765 0 0 1-7.478 6.817 18.64 18.64 0 0 0 1.988-4.718 18.627 18.627 0 0 0 5.49-2.098ZM2.644 14.752c1.682.971 3.53 1.688 5.49 2.099a18.64 18.64 0 0 0 1.988 4.718 9.765 9.765 0 0 1-7.478-6.816ZM13.878 2.43a9.755 9.755 0 0 1 6.116 3.986 11.267 11.267 0 0 1-3.746 2.504 18.63 18.63 0 0 0-2.37-6.49ZM12 2.276a17.152 17.152 0 0 1 2.805 7.121c-.897.23-1.837.353-2.805.353-.968 0-1.908-.122-2.805-.353A17.151 17.151 0 0 1 12 2.276ZM10.122 2.43a18.629 18.629 0 0 0-2.37 6.49 11.266 11.266 0 0 1-3.746-2.504 9.754 9.754 0 0 1 6.116-3.985Z',
		),
	);

	/** Parâmetros de rastreio tirados dos links colados (além de utm_*). */
	private const TRACKING_PARAMS = array( 'igsh', 'igshid', 'mibextid', 'fbclid', 'gclid', 'si', 'is_from_webapp', 'sender_device', '_t', '_r' );

	/** @return string[] */
	public static function keys(): array {
		return array_keys( self::NETWORKS );
	}

	/**
	 * Link para gravar; null quando o campo está vazio.
	 *
	 * @param mixed $value
	 * @throws \InvalidArgumentException com a mensagem para o lojista.
	 */
	public static function normalize( string $network, $value ): ?string {
		if ( ! isset( self::NETWORKS[ $network ] ) ) {
			throw new \InvalidArgumentException( 'Rede social desconhecida.' );
		}
		$net = self::NETWORKS[ $network ];

		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) ) {
			throw new \InvalidArgumentException( 'Valor inválido.' );
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		if ( mb_strlen( $value ) > self::MAX_LENGTH ) {
			throw new \InvalidArgumentException( 'Endereço muito longo.' );
		}

		if ( 'site' === $network ) {
			return self::site( $value );
		}

		if ( ! self::looksLikeUrl( $value, $net['hosts'] ) ) {
			$handle = ltrim( $value, '@' );
			if ( ! self::validHandle( $network, $handle ) ) {
				throw new \InvalidArgumentException( 'Não reconheci esse perfil. Digite o @ (ex.: @sualoja) ou cole o link do perfil.' );
			}
			return sprintf( (string) $net['profile'], $handle );
		}

		$parts = self::parseUrl( $value );
		if ( null === $parts || ! self::hostMatches( $parts['host'], $net['hosts'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new \InvalidArgumentException( sprintf( 'Esse link não é do %s. Cole o link do perfil ou digite só o @.', $net['label'] ) );
		}
		if ( '' === trim( $parts['path'], '/' ) ) {
			throw new \InvalidArgumentException( 'Falta o perfil no link. Cole o link do perfil ou digite só o @.' );
		}

		$handle = self::handleFromPath( $network, $parts['path'] );
		if ( null !== $handle ) {
			return sprintf( (string) $net['profile'], $handle );
		}

		// Link que não é o perfil padrão (página antiga do Facebook, canal do
		// YouTube, link curto...): fica como veio, em https e sem rastreio.
		return 'https://' . $parts['host'] . $parts['path'] . self::queryWithoutTracking( $parts['query'] );
	}

	/**
	 * Aplica os valores enviados sobre os links atuais. Rede que não veio fica
	 * como está; vazia sai. Erros saem por rede (social_links.instagram...).
	 *
	 * @param array<string, mixed> $current links gravados
	 * @param array<string, mixed> $input   valores do formulário
	 * @return array<string, string>
	 * @throws ValidationException
	 */
	public static function merge( array $current, array $input ): array {
		$links  = array();
		$errors = array();
		foreach ( self::keys() as $key ) {
			try {
				$url = array_key_exists( $key, $input )
					? self::normalize( $key, $input[ $key ] )
					: ( is_string( $current[ $key ] ?? null ) ? $current[ $key ] : null );
			} catch ( \InvalidArgumentException $e ) {
				$errors[ 'social_links.' . $key ] = $e->getMessage();
				continue;
			}
			if ( null !== $url && '' !== $url ) {
				$links[ $key ] = $url;
			}
		}

		if ( ! empty( $errors ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw new ValidationException( $errors );
		}

		return $links;
	}

	/**
	 * Links gravados e válidos, na ordem de NETWORKS.
	 *
	 * @param array|null $stored links (padrão: os das configurações)
	 * @return array<string, string> rede => link
	 */
	public static function urls( ?array $stored = null ): array {
		$stored = $stored ?? Settings::get( 'social_links', array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$out = array();
		foreach ( self::keys() as $key ) {
			$url = $stored[ $key ] ?? null;
			if ( is_string( $url ) && 1 === preg_match( '~^https?://~i', $url ) ) {
				$out[ $key ] = $url;
			}
		}
		return $out;
	}

	/**
	 * Para a loja online (ícones do perfil).
	 *
	 * @return array<int, array{key:string, label:string, url:string, handle:?string, color:string, icon:string[]}>
	 */
	public static function forDisplay( ?array $stored = null ): array {
		$out = array();
		foreach ( self::urls( $stored ) as $key => $url ) {
			$out[] = array(
				'key'    => $key,
				'label'  => self::NETWORKS[ $key ]['label'],
				'url'    => $url,
				'handle' => self::handleOf( $key, $url ),
				'color'  => self::NETWORKS[ $key ]['color'],
				'icon'   => self::ICONS[ $key ],
			);
		}
		return $out;
	}

	/**
	 * Valores dos campos no painel: "@nome" quando o link é o perfil padrão da
	 * rede, o link nos outros casos e "" quando vazio. Sempre todas as redes.
	 *
	 * @return array<string, string>
	 */
	public static function inputValues( ?array $stored = null ): array {
		$urls = self::urls( $stored );
		$out  = array();
		foreach ( self::keys() as $key ) {
			$url         = $urls[ $key ] ?? '';
			$out[ $key ] = ( '' === $url || 'site' === $key ) ? $url : ( self::handleOf( $key, $url ) ?? $url );
		}
		return $out;
	}

	/** "@donburgao" quando o link é o perfil padrão da rede; o domínio no caso do site; null nos outros links. */
	public static function handleOf( string $network, string $url ): ?string {
		$net = self::NETWORKS[ $network ] ?? null;
		if ( null === $net ) {
			return null;
		}
		if ( 'site' === $network ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			return is_string( $host ) && '' !== $host ? (string) preg_replace( '/^www\./i', '', $host ) : null;
		}

		$prefix = sprintf( (string) $net['profile'], '' );
		if ( ! str_starts_with( $url, $prefix ) ) {
			return null;
		}
		$handle = substr( $url, strlen( $prefix ) );

		return self::validHandle( $network, $handle ) ? '@' . $handle : null;
	}

	private static function validHandle( string $network, string $handle ): bool {
		$pattern = self::NETWORKS[ $network ]['handle'] ?? null;
		return null !== $pattern && 1 === preg_match( '/^' . $pattern . '$/', $handle );
	}

	/** "@nome" e "nome" são perfil; "instagram.com/nome", "www..." e "minhaloja.com.br" são link. */
	private static function looksLikeUrl( string $value, array $hosts ): bool {
		if ( str_starts_with( $value, '@' ) ) {
			return false;
		}
		if ( str_contains( $value, '://' ) || str_contains( $value, '/' ) || 1 === preg_match( '/^www\./i', $value ) ) {
			return true;
		}
		$host = strtolower( (string) preg_replace( '/[?#].*$/', '', $value ) );

		return self::hostMatches( $host, $hosts ) || 1 === preg_match( '/\.(com|net|org|br)(\.[a-z]{2})?$/', $host );
	}

	private static function hostMatches( string $host, array $hosts ): bool {
		foreach ( $hosts as $allowed ) {
			if ( $host === $allowed || str_ends_with( $host, '.' . $allowed ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Partes do link (sem senha, porta e #). Sem "http(s)://" na frente, entende como https.
	 *
	 * @return array{scheme:string, host:string, path:string, query:string}|null
	 */
	private static function parseUrl( string $value ): ?array {
		$url   = 1 === preg_match( '~^[a-z][a-z0-9+.\-]*://~i', $value ) ? $value : 'https://' . ltrim( $value, '/' );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) $parts['host'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || 1 !== preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host ) ) {
			return null;
		}

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'path'   => self::encodeLoose( (string) ( $parts['path'] ?? '' ), '/' ),
			'query'  => self::encodeLoose( (string) ( $parts['query'] ?? '' ), '/?' ),
		);
	}

	/** Codifica só o que não pode ficar cru num link (espaço, acento, aspas, < >); o resto fica como veio. */
	private static function encodeLoose( string $value, string $extra ): string {
		$allowed = preg_quote( "-._~!$&'()*+,;=:@%" . $extra, '/' );

		return (string) preg_replace_callback(
			'/[^A-Za-z0-9' . $allowed . ']/',
			static fn ( array $m ) => rawurlencode( $m[0] ),
			$value
		);
	}

	/** Nome do perfil a partir do caminho do link, quando o link é o perfil (ou algo dentro dele). */
	private static function handleFromPath( string $network, string $path ): ?string {
		$net      = self::NETWORKS[ $network ];
		$segments = array_values( array_filter( explode( '/', $path ), static fn ( $s ) => '' !== $s ) );
		$first    = rawurldecode( (string) ( $segments[0] ?? '' ) );

		if ( $net['at'] ) {
			if ( ! str_starts_with( $first, '@' ) ) {
				return null;
			}
			$first = substr( $first, 1 );
		} else {
			$first = ltrim( $first, '@' );
			if ( in_array( strtolower( $first ), $net['reserved'], true ) ) {
				return null;
			}
		}

		return self::validHandle( $network, $first ) ? $first : null;
	}

	private static function queryWithoutTracking( string $query ): string {
		$pairs = array_filter(
			explode( '&', $query ),
			static function ( string $pair ): bool {
				if ( '' === $pair ) {
					return false;
				}
				$key = strtolower( rawurldecode( explode( '=', $pair, 2 )[0] ) );
				return ! in_array( $key, self::TRACKING_PARAMS, true ) && ! str_starts_with( $key, 'utm_' );
			}
		);

		return empty( $pairs ) ? '' : '?' . implode( '&', $pairs );
	}

	/** Site próprio: qualquer endereço http(s) com domínio. Sem "http(s)://" na frente, entende como https. */
	private static function site( string $value ): string {
		$parts = self::parseUrl( $value );
		if ( null === $parts ) {
			throw new \InvalidArgumentException( 'Endereço inválido. Exemplo: www.sualoja.com.br' );
		}

		return $parts['scheme'] . '://' . $parts['host'] . $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}
}
