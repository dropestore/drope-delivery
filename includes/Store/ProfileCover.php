<?php
/**
 * Capa do perfil da loja na loja online: um modelo pronto ou uma foto da loja.
 * O lojista escolhe em Configurações › Aparência › Capa do perfil.
 *
 * Modelos: assets/covers/*.svg (lista em assets/covers/templates.json). Um por
 * tipo de loja (hambúrguer, pizza, japonês, açaí...): figurinhas chapadas sobre
 * a cor principal da loja. Os marcadores {{base}}, {{deep}}... viram as cores
 * de palette() e {{uid}} deixa os ids únicos. A prévia do painel
 * (src/admin/lib/profile-cover.ts) monta as mesmas cores: as duas paletas
 * andam juntas.
 *
 * Settings "profile_cover" guarda:
 *  - type: none, template ou photo;
 *  - template: a chave do modelo escolhido;
 *  - photo_id: o anexo da foto na biblioteca de mídia; photo e photo_sm: os
 *    endereços (grande e para celular) e photo_width / photo_sm_width (srcset);
 *  - position: o enquadramento vertical da foto, de 0 (topo) a 100 (base).
 * Trocar para um modelo mantém a foto guardada: voltar para ela não pede outro envio.
 *
 * Porte de App\Support\ProfileCover do SaaS.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Store;

use DropeDelivery\Core\Settings;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class ProfileCover {

	public const TYPES = array( 'none', 'template', 'photo' );

	public const DEFAULT_COLOR = '#ff7e01';

	/** Limite da foto enviada (o painel já reduz para até 1920 px antes de enviar). */
	public const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

	/** Cópia menor para o celular: um tamanho intermediário do WordPress (1024 px). */
	private const SMALL_SIZE = 'large';

	/** @var array<string, string>|null chave => nome */
	private static ?array $templates = null;

	/** @var array<string, string> */
	private static array $files = array();

	/** @return array<string, string> chave => nome, na ordem do painel */
	public static function templates(): array {
		if ( null === self::$templates ) {
			self::$templates = array();
			$file            = DROPE_DELIVERY_DIR . 'assets/covers/templates.json';
			$list            = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			foreach ( is_array( $list ) ? $list : array() as $item ) {
				if ( isset( $item['key'], $item['name'] ) && preg_match( '/^[a-z0-9-]+$/', (string) $item['key'] ) ) {
					self::$templates[ (string) $item['key'] ] = (string) $item['name'];
				}
			}
		}
		return self::$templates;
	}

	/**
	 * Como está gravado, sempre com todos os campos. Modelo que não existe mais
	 * ou foto que saiu da biblioteca viram "sem capa".
	 *
	 * @param array|null $raw valor gravado (padrão: o das configurações)
	 * @return array{type:string, template:?string, photo_id:?int, photo:?string, photo_width:?int, photo_sm:?string, photo_sm_width:?int, position:int}
	 */
	public static function settings( ?array $raw = null ): array {
		$raw      = $raw ?? (array) Settings::get( 'profile_cover', array() );
		$template = is_string( $raw['template'] ?? null ) && array_key_exists( $raw['template'], self::templates() ) ? $raw['template'] : null;
		$photo    = self::photoData( (int) ( $raw['photo_id'] ?? 0 ) );
		$type     = in_array( $raw['type'] ?? null, self::TYPES, true ) ? $raw['type'] : 'none';

		if ( ( 'template' === $type && null === $template ) || ( 'photo' === $type && null === $photo ) ) {
			$type = 'none';
		}

		return array(
			'type'           => $type,
			'template'       => $template,
			'photo_id'       => $photo['photo_id'] ?? null,
			'photo'          => $photo['photo'] ?? null,
			'photo_width'    => $photo['photo_width'] ?? null,
			'photo_sm'       => $photo['photo_sm'] ?? null,
			'photo_sm_width' => $photo['photo_sm_width'] ?? null,
			'position'       => is_numeric( $raw['position'] ?? null ) ? max( 0, min( 100, (int) $raw['position'] ) ) : 50,
		);
	}

	/**
	 * O que o perfil mostra: null (sem capa), o desenho do modelo com as cores
	 * da loja ou a foto.
	 *
	 * O SVG vem só dos arquivos do plugin, com as cores trocadas por hex
	 * validado: pode ir direto para a página.
	 *
	 * @return array{kind:string, svg:string}|array{kind:string, src:string, srcset:?string, width:?int, position:int}|null
	 */
	public static function forDisplay( string $uid = 'pc', string $attributes = 'style="position:absolute;inset:0;width:100%;height:100%;display:block"' ): ?array {
		$s = self::settings();

		if ( 'template' === $s['type'] ) {
			$svg = self::svg( $s['template'], Settings::string( 'primary_color' ), Settings::string( 'secondary_color' ), $uid, $attributes );
			return null !== $svg ? array(
				'kind' => 'template',
				'svg'  => $svg,
			) : null;
		}

		if ( 'photo' === $s['type'] ) {
			$srcset = null;
			if ( $s['photo_sm'] && $s['photo_sm_width'] && $s['photo_width'] ) {
				$srcset = $s['photo_sm'] . ' ' . $s['photo_sm_width'] . 'w, ' . $s['photo'] . ' ' . $s['photo_width'] . 'w';
			}
			return array(
				'kind'     => 'photo',
				'src'      => (string) $s['photo'],
				'srcset'   => $srcset,
				'width'    => $s['photo_width'],
				'position' => $s['position'],
			);
		}

		return null;
	}

	/**
	 * O desenho do modelo com as cores da loja. $uid deixa os ids únicos
	 * (padrões do SVG) quando há mais de uma capa na página; $attributes vai na
	 * tag <svg> (tamanho, posição).
	 */
	public static function svg( ?string $key, ?string $primary, ?string $secondary = null, string $uid = 'pc', string $attributes = '' ): ?string {
		if ( null === $key || ! array_key_exists( $key, self::templates() ) || ! preg_match( '/^[a-z0-9-]+$/', $key ) ) {
			return null;
		}
		if ( ! isset( self::$files[ $key ] ) ) {
			$file                = DROPE_DELIVERY_DIR . 'assets/covers/' . $key . '.svg';
			self::$files[ $key ] = is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$raw = self::$files[ $key ];
		if ( '' === $raw ) {
			return null;
		}

		$colors = self::palette( $primary, $secondary );
		$uid    = (string) preg_replace( '/[^a-z0-9-]/i', '', $uid );
		$uid    = '' !== $uid ? $uid : 'pc';
		$svg    = (string) preg_replace_callback(
			'/\{\{(\w+)\}\}/',
			static fn ( array $m ) => 'uid' === $m[1] ? $uid : ( $colors[ $m[1] ] ?? '#000000' ),
			$raw
		);

		return '' !== $attributes ? (string) preg_replace( '/^<svg\b/', '<svg ' . $attributes, $svg, 1 ) : $svg;
	}

	/**
	 * Cores do modelo a partir da cor principal (e da secundária, se for escura).
	 * Igual a coverPalette() de src/admin/lib/profile-cover.ts.
	 *
	 * @return array<string, string>
	 */
	public static function palette( ?string $primary, ?string $secondary = null ): array {
		$base   = self::hex( $primary ) ?? self::DEFAULT_COLOR;
		$second = self::hex( $secondary );
		// Marca muito escura (preto, azul-marinho): o tom de contraste clareia em vez de escurecer.
		$dark            = self::luminance( $base ) < 0.05;
		list( $h, $s, $l ) = self::hsl( $base );

		if ( $dark ) {
			$ink = self::mix( $base, '#ffffff', 0.52 );
		} elseif ( null !== $second && self::luminance( $second ) < 0.18 ) {
			$ink = $second;
		} else {
			$ink = self::mix( $base, '#000000', 0.46 );
		}

		return array(
			'base'   => $base,
			'deep'   => $dark ? self::mix( $base, '#ffffff', 0.2 ) : self::mix( $base, '#000000', 0.24 ),
			'deeper' => $dark ? self::mix( $base, '#ffffff', 0.36 ) : self::mix( $base, '#000000', 0.46 ),
			'mid'    => self::mix( $base, '#ffffff', 0.28 ),
			'soft'   => self::mix( $base, '#ffffff', 0.52 ),
			'light'  => self::mix( $base, '#ffffff', 0.76 ),
			'paper'  => self::mix( $base, '#ffffff', 0.91 ),
			// Amarelo de destaque; em marca amarela, branco.
			'pop'    => $h >= 38 && $h <= 80 && $s >= 0.35 && $l >= 0.35 ? '#ffffff' : '#ffc83d',
			'ink'    => $ink,
		);
	}

	/**
	 * Junta o que veio do painel ao que está gravado e devolve o valor para
	 * gravar. A foto só muda com um anexo novo ($photoId, já enviado para a
	 * biblioteca de mídia).
	 *
	 * @param array{type?:string, template?:?string, position?:int|string|null} $input
	 * @throws ValidationException
	 */
	public static function merge( array $input, ?int $photoId = null ): array {
		$next = self::settings();

		if ( null !== $photoId && $photoId > 0 ) {
			$photo = self::photoData( $photoId );
			if ( null === $photo ) {
				throw ValidationException::with( 'profile_cover_photo', 'Envie uma foto para a capa.' );
			}
			$next         = array_merge( $next, $photo );
			$next['type'] = 'photo';
		}
		if ( in_array( $input['type'] ?? null, self::TYPES, true ) ) {
			$next['type'] = $input['type'];
		}
		if ( isset( $input['template'] ) && array_key_exists( (string) $input['template'], self::templates() ) ) {
			$next['template'] = (string) $input['template'];
		}
		if ( isset( $input['position'] ) && is_numeric( $input['position'] ) ) {
			$next['position'] = max( 0, min( 100, (int) $input['position'] ) );
		}

		if ( 'template' === $next['type'] && null === $next['template'] ) {
			throw ValidationException::with( 'profile_cover.template', 'Escolha um dos modelos de capa.' );
		}
		if ( 'photo' === $next['type'] && null === $next['photo'] ) {
			throw ValidationException::with( 'profile_cover_photo', 'Envie uma foto para a capa.' );
		}

		return self::toStored( $next );
	}

	/** Valor de settings() no formato gravado (sem null). */
	public static function toStored( array $settings ): array {
		return array(
			'type'           => (string) $settings['type'],
			'template'       => (string) ( $settings['template'] ?? '' ),
			'photo_id'       => (int) ( $settings['photo_id'] ?? 0 ),
			'photo'          => (string) ( $settings['photo'] ?? '' ),
			'photo_width'    => (int) ( $settings['photo_width'] ?? 0 ),
			'photo_sm'       => (string) ( $settings['photo_sm'] ?? '' ),
			'photo_sm_width' => (int) ( $settings['photo_sm_width'] ?? 0 ),
			'position'       => (int) ( $settings['position'] ?? 50 ),
		);
	}

	/**
	 * Endereços da foto a partir do anexo: o tamanho original (o painel manda
	 * até 1920 px) e, se for bem maior, a cópia "large" para o celular.
	 *
	 * @return array{photo_id:int, photo:string, photo_width:int, photo_sm:?string, photo_sm_width:?int}|null
	 */
	public static function photoData( int $id ): ?array {
		if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
			return null;
		}
		$full = wp_get_attachment_image_src( $id, 'full' );
		if ( ! is_array( $full ) || empty( $full[0] ) ) {
			return null;
		}

		$out   = array(
			'photo_id'       => $id,
			'photo'          => (string) $full[0],
			'photo_width'    => (int) $full[1],
			'photo_sm'       => null,
			'photo_sm_width' => null,
		);
		$small = wp_get_attachment_image_src( $id, self::SMALL_SIZE );
		if ( is_array( $small ) && ! empty( $small[3] ) && (int) $small[1] > 0 && (int) $small[1] < (int) $full[1] - 200 ) {
			$out['photo_sm']       = (string) $small[0];
			$out['photo_sm_width'] = (int) $small[1];
		}
		return $out;
	}

	/** "#abc" ou "#aabbcc" vira "#aabbcc"; o resto, null. */
	private static function hex( ?string $value ): ?string {
		$value = strtolower( trim( (string) $value ) );
		if ( preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m ) ) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		return preg_match( '/^#[0-9a-f]{6}$/', $value ) ? $value : null;
	}

	/** @return array{0:int, 1:int, 2:int} */
	private static function rgb( string $hex ): array {
		return array( (int) hexdec( substr( $hex, 1, 2 ) ), (int) hexdec( substr( $hex, 3, 2 ) ), (int) hexdec( substr( $hex, 5, 2 ) ) );
	}

	private static function mix( string $a, string $b, float $t ): string {
		$ra  = self::rgb( $a );
		$rb  = self::rgb( $b );
		$out = '#';
		foreach ( array( 0, 1, 2 ) as $i ) {
			$out .= str_pad( dechex( (int) max( 0, min( 255, round( $ra[ $i ] + ( $rb[ $i ] - $ra[ $i ] ) * $t ) ) ) ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	private static function luminance( string $hex ): float {
		$c = array_map(
			static function ( int $v ): float {
				$v /= 255;
				return $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
			},
			self::rgb( $hex )
		);
		return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
	}

	/** @return array{0:float, 1:float, 2:float} matiz (0 a 360), saturação e luminosidade (0 a 1) */
	private static function hsl( string $hex ): array {
		list( $r, $g, $b ) = array_map( static fn ( int $v ) => $v / 255, self::rgb( $hex ) );
		$max             = max( $r, $g, $b );
		$min             = min( $r, $g, $b );
		$l               = ( $max + $min ) / 2;
		if ( $max === $min ) {
			return array( 0.0, 0.0, $l );
		}
		$d = $max - $min;
		$s = $l > 0.5 ? $d / ( 2 - $max - $min ) : $d / ( $max + $min );
		if ( $max === $r ) {
			$h = ( $g - $b ) / $d + ( $g < $b ? 6 : 0 );
		} elseif ( $max === $g ) {
			$h = ( $b - $r ) / $d + 2;
		} else {
			$h = ( $r - $g ) / $d + 4;
		}
		return array( $h * 60, $s, $l );
	}
}
