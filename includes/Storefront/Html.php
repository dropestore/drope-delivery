<?php
/**
 * Ajudantes de HTML dos modelos da loja (sempre com saída escapada).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

defined( 'ABSPATH' ) || exit;

final class Html {

	/** Centavos → "R$ 25,90". */
	public static function money( int $cents ): string {
		return 'R$ ' . number_format( $cents / 100, 2, ',', '.' );
	}

	/**
	 * Preço do card conforme o modo do produto.
	 *
	 * @return string "" quando o preço fica escondido
	 */
	public static function priceLabel( array $product ): string {
		$price = (int) ( $product['price'] ?? 0 );
		switch ( (string) ( $product['pricing_display_mode'] ?? 'show' ) ) {
			case 'from':
				return 'A partir de ' . self::money( $price );
			case 'hide':
			case 'hidden':
				return '';
			case 'consultation':
			case 'on_request':
				return 'Sob consulta';
			default:
				return self::money( $price );
		}
	}

	/** O produto pode ser pedido agora (não esgotado e no horário)? */
	public static function available( array $product ): bool {
		return empty( $product['sold_out'] ) && empty( $product['off_hours'] );
	}

	/**
	 * <img> de anexo com srcset (ou de URL, sem srcset).
	 *
	 * @param array{0:int,1:int} $box   largura × altura reservadas (evita a página pular)
	 * @param array<string,string> $attrs atributos extras (class, sizes, loading, fetchpriority...)
	 */
	public static function image( ?int $id, ?string $url, string $alt, array $box, array $attrs = array(), string $size = 'medium_large' ): string {
		$src    = '';
		$srcset = '';
		if ( $id && $id > 0 ) {
			$img = wp_get_attachment_image_src( $id, $size );
			if ( $img ) {
				$src    = (string) $img[0];
				$srcset = (string) wp_get_attachment_image_srcset( $id, $size );
			}
		}
		if ( '' === $src && $url ) {
			$src = $url;
		}
		if ( '' === $src ) {
			return '';
		}

		$attrs = array_merge(
			array(
				'loading'  => 'lazy',
				'decoding' => 'async',
			),
			$attrs
		);
		if ( isset( $attrs['loading'] ) && 'eager' === $attrs['loading'] ) {
			unset( $attrs['loading'] );
		}

		$html = '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( $alt ) . '" width="' . (int) $box[0] . '" height="' . (int) $box[1] . '"';
		if ( '' !== $srcset ) {
			$html .= ' srcset="' . esc_attr( $srcset ) . '"';
		} else {
			unset( $attrs['sizes'] );
		}
		foreach ( $attrs as $name => $value ) {
			$html .= ' ' . esc_attr( (string) $name ) . '="' . esc_attr( (string) $value ) . '"';
		}
		return $html . '>';
	}

	/** Atributos HTML a partir de um array (valores escapados). */
	public static function attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			if ( null === $value || false === $value ) {
				continue;
			}
			$out .= ' ' . esc_attr( (string) $name );
			if ( true !== $value ) {
				$out .= '="' . esc_attr( (string) $value ) . '"';
			}
		}
		return $out;
	}

	/** JSON seguro para <script type="application/json"> e atributos. */
	public static function json( $data ): string {
		return (string) wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/** "1 item" / "3 itens". */
	public static function items( int $count ): string {
		return $count . ' ' . ( 1 === $count ? 'item' : 'itens' );
	}
}
