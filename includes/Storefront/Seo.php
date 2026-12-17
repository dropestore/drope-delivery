<?php
/**
 * SEO da página da loja: descrição, Open Graph e Twitter (só quando não há
 * plugin de SEO cuidando disso) e JSON-LD do estabelecimento com o
 * cardápio (schema.org FoodEstablishment + Menu), sempre.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Storefront;

use DropeDelivery\Core\Hook;
use DropeDelivery\Core\Settings;
use DropeDelivery\Store\Hours;

defined( 'ABSPATH' ) || exit;

final class Seo {

	/** Há um plugin de SEO ativo (ele cuida de título, descrição e OG)? */
	public static function hasSeoPlugin(): bool {
		$active = defined( 'WPSEO_VERSION' ) || class_exists( '\RankMath' ) || defined( 'AIOSEO_VERSION' )
			|| defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' ) || defined( 'SLIM_SEO_VER' )
			|| class_exists( '\Smartcrawl_Loader' );

		/**
		 * Outro plugin cuida das tags de SEO da página da loja?
		 *
		 * @param bool $active
		 */
		return (bool) apply_filters( 'drope_delivery_storefront_has_seo_plugin', $active );
	}

	/** Título da aba (document_title_parts), com o título de SEO da loja. */
	public static function title( array $parts ): array {
		if ( ! Page::isApp() || self::hasSeoPlugin() ) {
			return $parts;
		}
		$title = Settings::string( 'seo_title' );
		if ( '' !== $title ) {
			$parts['title'] = $title;
		}
		return $parts;
	}

	/** wp_head (prioridade 2). */
	public static function head(): void {
		if ( ! Page::isApp() ) {
			if ( Page::isTracking() ) {
				echo '<meta name="robots" content="noindex, nofollow">' . "\n";
			}
			return;
		}

		$name  = Settings::storeName();
		$url   = Urls::store();
		$desc  = Settings::string( 'seo_description' ) ?: ( Settings::string( 'description' ) ?: $name . ': peça delivery online' );
		$image = Settings::string( 'seo_og_image_url' ) ?: ( StoreConfig::logo() ?? '' );

		if ( ! self::hasSeoPlugin() ) {
			$title = Settings::string( 'seo_title' ) ?: $name;
			printf( '<meta name="description" content="%s">' . "\n", esc_attr( $desc ) );
			$keywords = Settings::string( 'seo_keywords' );
			if ( '' !== $keywords ) {
				printf( '<meta name="keywords" content="%s">' . "\n", esc_attr( $keywords ) );
			}
			printf( '<meta property="og:type" content="restaurant">' . "\n" );
			printf( '<meta property="og:title" content="%s">' . "\n", esc_attr( $title ) );
			printf( '<meta property="og:description" content="%s">' . "\n", esc_attr( $desc ) );
			printf( '<meta property="og:url" content="%s">' . "\n", esc_url( $url ) );
			printf( '<meta property="og:site_name" content="%s">' . "\n", esc_attr( $name ) );
			printf( '<meta property="og:locale" content="pt_BR">' . "\n" );
			if ( '' !== $image ) {
				printf( '<meta property="og:image" content="%s">' . "\n", esc_url( $image ) );
			}
			printf( '<meta name="twitter:card" content="%s">' . "\n", '' !== $image ? 'summary_large_image' : 'summary' );
			printf( '<meta name="twitter:title" content="%s">' . "\n", esc_attr( $title ) );
			printf( '<meta name="twitter:description" content="%s">' . "\n", esc_attr( $desc ) );
			if ( '' !== $image ) {
				printf( '<meta name="twitter:image" content="%s">' . "\n", esc_url( $image ) );
			}
		}

		wp_print_inline_script_tag( Html::json( self::jsonLd( $url, $desc, $image ) ), array( 'type' => 'application/ld+json' ) );
	}

	/** schema.org FoodEstablishment com o cardápio. */
	public static function jsonLd( string $url, string $desc, string $image ): array {
		$data = array(
			'@context' => 'https://schema.org',
			'@type'    => 'FoodEstablishment',
			'@id'      => trailingslashit( $url ) . '#loja',
			'name'     => Settings::storeName(),
			'url'      => $url,
		);
		if ( '' !== $desc ) {
			$data['description'] = $desc;
		}
		if ( '' !== $image ) {
			$data['image'] = $image;
		}

		$whatsapp = preg_replace( '/\D+/', '', Settings::string( 'whatsapp' ) );
		$phone    = preg_replace( '/\D+/', '', Settings::string( 'phone' ) );
		$tel      = '' !== $phone ? $phone : $whatsapp;
		if ( '' !== $tel ) {
			$data['telephone'] = '+' . ( str_starts_with( $tel, '55' ) ? $tel : '55' . $tel );
		}

		$street = Settings::string( 'address' );
		$city   = Settings::string( 'city' );
		if ( '' !== $street || '' !== $city ) {
			$data['address'] = array_filter(
				array(
					'@type'           => 'PostalAddress',
					'streetAddress'   => $street,
					'addressLocality' => $city,
					'addressRegion'   => Settings::string( 'state' ),
					'postalCode'      => Settings::string( 'cep' ),
					'addressCountry'  => 'BR',
				)
			);
		}

		$hours = self::openingHours();
		if ( array() !== $hours ) {
			$data['openingHoursSpecification'] = $hours;
		}

		$modes = (array) Settings::get( 'operation_modes', array() );
		if ( in_array( 'delivery', $modes, true ) || array() === $modes ) {
			$data['potentialAction'] = array(
				'@type'  => 'OrderAction',
				'target' => array(
					'@type'          => 'EntryPoint',
					'urlTemplate'    => $url,
					'actionPlatform' => array( 'https://schema.org/DesktopWebPlatform', 'https://schema.org/MobileWebPlatform' ),
				),
				'deliveryMethod' => array( 'http://purl.org/goodrelations/v1#DeliveryModeOwnFleet' ),
			);
		}

		$social = array_values( array_filter( array_map( static fn ( $l ) => is_array( $l ) ? (string) ( $l['url'] ?? '' ) : '', StoreConfig::social() ) ) );
		if ( array() !== $social ) {
			$data['sameAs'] = $social;
		}

		$menu = '\DropeDelivery\Catalog\Menu';
		if ( class_exists( $menu ) && method_exists( $menu, 'jsonLd' ) ) {
			try {
				$jsonLd = $menu::jsonLd( $url );
				if ( is_array( $jsonLd ) && array() !== $jsonLd ) {
					$data['hasMenu'] = $jsonLd;
				}
			} catch ( \Throwable $e ) {
				// Sem cardápio no JSON-LD.
			}
		}

		/**
		 * JSON-LD da loja (schema.org FoodEstablishment).
		 *
		 * @param array $data
		 */
		return (array) Hook::filter( 'drope_delivery_storefront_jsonld', $data );
	}

	/** Horários no formato do schema.org. */
	private static function openingHours(): array {
		$map = array(
			'monday'    => 'Monday',
			'tuesday'   => 'Tuesday',
			'wednesday' => 'Wednesday',
			'thursday'  => 'Thursday',
			'friday'    => 'Friday',
			'saturday'  => 'Saturday',
			'sunday'    => 'Sunday',
		);
		$out = array();
		foreach ( Hours::schedule() as $day => $slots ) {
			foreach ( $slots as $slot ) {
				$out[] = array(
					'@type'     => 'OpeningHoursSpecification',
					'dayOfWeek' => 'https://schema.org/' . $map[ $day ],
					'opens'     => $slot['open'],
					'closes'    => '00:00' === $slot['close'] ? '23:59' : $slot['close'],
				);
			}
		}
		return $out;
	}
}
