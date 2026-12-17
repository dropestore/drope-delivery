<?php
/**
 * Importador do 2.x › leitura dos dados antigos (só leitura, nada é apagado).
 *
 * O 2.x guardava tudo em posts e metas do WordPress:
 *
 *   mydelivery-produtos   produtos (+ adicionais do produto em myd_product_extras)
 *   mydelivery-gextras    adicionais globais por categoria (myd_global_extras)
 *   mydelivery-coupons    cupons
 *   mydelivery-orders     pedidos (rascunho "started" = checkout que não terminou)
 *   {prefix}myd_customers clientes (nome + telefone)
 *   opções fdm-*, myd-*, drope-delivery-*   configurações
 *
 * Os tipos de post antigos não são registrados no 3.0, por isso a leitura é
 * direta em wp_posts (consultas preparadas, em lotes por ID) e as metas vêm
 * do cache do WordPress (update_meta_cache, um SELECT por lote).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Support\Crypto;

defined( 'ABSPATH' ) || exit;

final class Source {

	public const PRODUCT = 'mydelivery-produtos';
	public const GLOBALS = 'mydelivery-gextras';
	public const ORDER   = 'mydelivery-orders';
	public const COUPON  = 'mydelivery-coupons';

	/** Posts que contam (lixeira e rascunho automático nunca). */
	public const LIVE = array( 'publish', 'private', 'pending', 'draft', 'future' );

	/** Pedidos de verdade (rascunho = checkout que não terminou). */
	public const PLACED = array( 'publish', 'private', 'pending', 'future' );

	/** Status de pedido do 2.x que ainda estavam em andamento. */
	public const OPEN_STATUSES = array( 'new', 'confirmed', 'done', 'waiting', 'in-delivery' );

	/** Campos dos repetidores no formato antigo (achatado do ACF): nome novo → nome antigo. */
	public const EXTRA_FIELDS = array(
		'extra_title'     => 'extra_title',
		'extra_max_limit' => 'product_extra_limit_how_many',
		'extra_required'  => 'extra_required',
	);

	public const OPTION_FIELDS = array(
		'extra_option_name'        => 'extra_name',
		'extra_option_price'       => 'extra_price',
		'extra_option_description' => 'extra_description',
	);

	public const ITEM_FIELDS = array(
		'product_name'   => 'order_product',
		'product_extras' => 'order_item_extra',
		'product_price'  => 'order_item_price',
		'product_note'   => 'order_item_note',
	);

	/** Configurações que mostram que o 2.x foi usado neste site. */
	private const SETTING_MARKERS = array(
		'fdm-business-name',
		'fdm-list-menu-categories',
		'myd-business-whatsapp',
		'myd-business-mail',
		'myd-business-address',
		'drope-delivery-mode',
		'fdm-payment-type',
		'myd-business-pix',
	);

	private const SUMMARY_TRANSIENT = 'drope_delivery_import_2x_summary';
	private const FOUND_TRANSIENT   = 'drope_delivery_import_2x_found';
	private const LICENSE_TRANSIENT = 'drope_delivery_import_2x_license';

	private static ?bool $found = null;

	// ── Detecção ────────────────────────────────────────────────────────────

	/** Há dados do 2.x neste site (posts ou configurações)? */
	public static function found(): bool {
		if ( null !== self::$found ) {
			return self::$found;
		}
		$cached = get_transient( self::FOUND_TRANSIENT );
		if ( '1' === $cached || '0' === $cached ) {
			self::$found = '1' === $cached;
			return self::$found;
		}

		global $wpdb;
		$types = array( self::PRODUCT, self::GLOBALS, self::ORDER, self::COUPON );
		$found = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->posts} WHERE post_type IN (%s, %s, %s, %s) AND post_status IN ('publish', 'private', 'pending', 'draft', 'future') LIMIT 1",
				$types
			)
		);

		if ( ! $found ) {
			foreach ( self::SETTING_MARKERS as $name ) {
				if ( self::filled( get_option( $name, '' ) ) ) {
					$found = true;
					break;
				}
			}
		}

		self::$found = $found;
		set_transient( self::FOUND_TRANSIENT, $found ? '1' : '0', 12 * HOUR_IN_SECONDS );
		return $found;
	}

	/** Esquece o que foi calculado (testes e depois de importar). */
	public static function flush(): void {
		self::$found      = null;
		self::$couponUses = null;
		delete_transient( self::SUMMARY_TRANSIENT );
		delete_transient( self::FOUND_TRANSIENT );
		delete_transient( self::LICENSE_TRANSIENT );
	}

	/**
	 * O que existe no 2.x, para a tela de importação.
	 *
	 * orders_open: em andamento no 2.x; orders_open_recent: desses, os feitos nas
	 * últimas OrderStep::OPEN_HOURS (entram abertos; os outros, finalizados).
	 *
	 * @return array{categories:int, products:int, groups:int, options:int, global_groups:int, coupons:int, customers:int, orders:int, orders_open:int, orders_open_recent:int, orders_drafts:int}
	 */
	public static function summary( bool $fresh = false ): array {
		if ( ! $fresh ) {
			$cached = get_transient( self::SUMMARY_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$groups  = 0;
		$options = 0;
		$after   = 0;
		do {
			$posts = self::posts( self::PRODUCT, $after, 200 );
			self::prime( array_column( $posts, 'ID' ) );
			foreach ( $posts as $post ) {
				$after = (int) $post['ID'];
				foreach ( self::productExtras( self::meta( $after ) ) as $row ) {
					++$groups;
					$options += count( (array) ( $row['myd_extra_options'] ?? array() ) );
				}
			}
		} while ( count( $posts ) === 200 );

		$globalGroups = 0;
		$after        = 0;
		do {
			$posts = self::posts( self::GLOBALS, $after, 200 );
			self::prime( array_column( $posts, 'ID' ) );
			foreach ( $posts as $post ) {
				$after = (int) $post['ID'];
				foreach ( self::globalExtras( self::meta( $after ) ) as $row ) {
					++$globalGroups;
					$options += count( (array) ( $row['myd_extra_options'] ?? array() ) );
				}
			}
		} while ( count( $posts ) === 200 );

		$summary = array(
			'categories'    => count( self::categoryNames() ),
			'products'      => self::count( self::PRODUCT ),
			'groups'        => $groups,
			'options'       => $options,
			'global_groups' => $globalGroups,
			'coupons'       => self::count( self::COUPON ),
			'customers'     => count( self::customerKeys() ),
			'orders'        => self::orderCount(),
			'orders_open'        => self::orderCount( self::OPEN_STATUSES ),
			'orders_open_recent' => self::orderCount( self::OPEN_STATUSES, gmdate( 'Y-m-d H:i:s', time() - OrderStep::OPEN_HOURS * HOUR_IN_SECONDS ) ),
			'orders_drafts'      => self::count( self::ORDER, array( 'draft' ) ),
		);

		set_transient( self::SUMMARY_TRANSIENT, $summary, 10 * MINUTE_IN_SECONDS );
		return $summary;
	}

	// ── Posts e metas ───────────────────────────────────────────────────────

	/**
	 * Posts de um tipo antigo, em lotes por ID.
	 *
	 * @param string   $type     tipo de post do 2.x
	 * @param int      $cursor   último ID lido (0 = começo)
	 * @param int      $limit    tamanho do lote
	 * @param string[] $statuses post_status aceitos
	 * @param bool     $desc     do mais novo para o mais velho (cursor 0 = começo)
	 * @return list<array{ID:string, post_title:string, post_status:string, post_date:string, post_date_gmt:string}>
	 */
	public static function posts( string $type, int $cursor, int $limit, array $statuses = self::LIVE, bool $desc = false ): array {
		global $wpdb;

		$statuses = array_values( array_intersect( $statuses, self::LIVE ) );
		if ( empty( $statuses ) ) {
			return array();
		}
		$in     = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$cmp    = $desc ? '<' : '>';
		$order  = $desc ? 'DESC' : 'ASC';
		$cursor = $desc && $cursor <= 0 ? PHP_INT_MAX : $cursor;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- só placeholders e palavras fixas.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_status, post_date, post_date_gmt FROM {$wpdb->posts}
				WHERE post_type = %s AND post_status IN ({$in}) AND ID {$cmp} %d
				ORDER BY ID {$order} LIMIT %d",
				array_merge( array( $type ), $statuses, array( $cursor, max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/** Quantos posts de um tipo antigo. */
	public static function count( string $type, array $statuses = self::LIVE ): int {
		global $wpdb;
		$statuses = array_values( array_intersect( $statuses, self::LIVE ) );
		$in       = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ({$in})", array_merge( array( $type ), $statuses ) ) );
	}

	/**
	 * Pedidos de verdade (sem o rascunho do checkout), opcionalmente só com
	 * alguns status e só os de um momento em diante (post_date_gmt, UTC).
	 */
	public static function orderCount( ?array $statuses = null, ?string $sinceGmt = null ): int {
		global $wpdb;
		$placed = implode( ', ', array_fill( 0, count( self::PLACED ), '%s' ) );
		$args   = array_merge( array( self::ORDER ), self::PLACED );
		$where  = "(m.meta_value IS NULL OR m.meta_value <> 'started')";
		if ( null !== $statuses ) {
			$where = 'm.meta_value IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$args  = array_merge( $args, $statuses );
		}
		if ( null !== $sinceGmt ) {
			$where .= ' AND p.post_date_gmt >= %s';
			$args[] = $sinceGmt;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'order_status'
				WHERE p.post_type = %s AND p.post_status IN ({$placed}) AND {$where}",
				$args
			)
		);
		// phpcs:enable
	}

	/** Carrega as metas de vários posts de uma vez (um SELECT). */
	public static function prime( array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! empty( $ids ) ) {
			update_meta_cache( 'post', $ids );
		}
	}

	/**
	 * Todas as metas de um post (primeiro valor de cada chave). Dados
	 * serializados voltam como array, nunca como objeto.
	 */
	public static function meta( int $postId ): array {
		$all = get_post_meta( $postId );
		$out = array();
		foreach ( (array) $all as $key => $values ) {
			$value       = is_array( $values ) ? ( $values[0] ?? '' ) : $values;
			$out[ $key ] = self::unserialize( $value );
		}
		return $out;
	}

	/** Um valor do banco, desserializado sem criar objetos. */
	public static function unserialize( $value ) {
		if ( is_string( $value ) && is_serialized( $value ) ) {
			$data = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.PHP.DiscouragedPHPFunctions
			return false === $data && 'b:0;' !== trim( $value ) ? '' : $data;
		}
		return $value;
	}

	// ── Repetidores ─────────────────────────────────────────────────────────

	/** Grupos de adicionais de um produto (formato novo ou antigo). */
	public static function productExtras( array $meta ): array {
		return self::repeater( $meta, 'myd_product_extras', 'product_extras', self::EXTRA_FIELDS );
	}

	/** Grupos de um post de adicionais globais (formato novo ou antigo). */
	public static function globalExtras( array $meta ): array {
		return self::repeater( $meta, 'myd_global_extras', 'global_extras', self::EXTRA_FIELDS + array( 'extra_cat' => 'extra_cat' ) );
	}

	/** Itens de um pedido (formato novo ou antigo). */
	public static function orderItems( array $meta ): array {
		$items = $meta['myd_order_items'] ?? null;
		if ( is_array( $items ) && ! empty( $items ) ) {
			return array_values( array_filter( $items, 'is_array' ) );
		}

		$count = min( 500, Parse::int( $meta['order_items'] ?? 0 ) );
		$out   = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$row = array();
			foreach ( self::ITEM_FIELDS as $name => $legacy ) {
				$row[ $name ] = $meta[ 'order_items_' . $i . '_' . $legacy ] ?? '';
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Repetidor de grupos com as opções dentro: o array salvo em $key ou,
	 * se só houver o formato antigo, as metas achatadas ($legacy = contagem,
	 * {$legacy}_{i}_{campo}, opções em {$legacy}_{i}_extra_option_{j}_{campo}).
	 */
	private static function repeater( array $meta, string $key, string $legacy, array $fields ): array {
		$rows = $meta[ $key ] ?? null;
		if ( is_array( $rows ) && ! empty( $rows ) ) {
			return array_values( array_filter( $rows, 'is_array' ) );
		}

		$count = min( 200, Parse::int( $meta[ $legacy ] ?? 0 ) );
		$out   = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$prefix = $legacy . '_' . $i . '_';
			$row    = array();
			foreach ( $fields as $name => $old ) {
				$row[ $name ] = $meta[ $prefix . $old ] ?? '';
			}

			$options = array();
			$total   = min( 500, Parse::int( $meta[ $prefix . 'extra_option' ] ?? 0 ) );
			for ( $j = 0; $j < $total; $j++ ) {
				$option = array();
				foreach ( self::OPTION_FIELDS as $name => $old ) {
					$option[ $name ] = $meta[ $prefix . 'extra_option_' . $j . '_' . $old ] ?? '';
				}
				$options[] = $option;
			}
			$row['myd_extra_options'] = $options;
			$out[]                    = $row;
		}
		return $out;
	}

	// ── Categorias ──────────────────────────────────────────────────────────

	/**
	 * Categorias na ordem do 2.x: a lista das configurações e depois as que
	 * só aparecem nos produtos.
	 *
	 * @return list<string>
	 */
	public static function categoryNames(): array {
		global $wpdb;

		$names = array();
		$list  = get_option( 'fdm-list-menu-categories', '' );
		if ( is_string( $list ) && '' !== trim( $list ) ) {
			$names = explode( ',', $list );
		} elseif ( is_array( $list ) ) {
			$names = $list;
		}

		$used  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT m.meta_value FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE p.post_type = %s AND p.post_status IN ('publish', 'private', 'pending', 'draft', 'future') AND m.meta_key = 'product_type'
				ORDER BY m.meta_value",
				self::PRODUCT
			)
		);
		$names = array_merge( $names, (array) $used );

		$out = array();
		foreach ( $names as $name ) {
			$name = Parse::line( $name, 200 );
			$key  = self::categoryKey( $name );
			if ( '' !== $key && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $name;
			}
		}
		return array_values( $out );
	}

	/** Chave da categoria (o 2.x ligava produto e categoria pelo nome). */
	public static function categoryKey( $name ): string {
		return mb_strtolower( Parse::line( $name, 200 ) );
	}

	// ── Clientes ────────────────────────────────────────────────────────────

	/** Tabela de clientes do 2.x, se existir. */
	public static function customersTable(): ?string {
		global $wpdb;
		$table = $wpdb->prefix . 'myd_customers';
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ? $table : null;
	}

	/**
	 * Clientes da tabela antiga, em lotes por id.
	 *
	 * @return list<array{id:string, name:string, phone:string, created_at:string}>
	 */
	public static function legacyCustomers( int $afterId, int $limit ): array {
		global $wpdb;
		$table = self::customersTable();
		if ( null === $table ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, phone, created_at FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $table, $afterId, max( 1, $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Telefones distintos (chave de 11 dígitos) de pedidos e da tabela antiga.
	 *
	 * @return array<string, true>
	 */
	public static function customerKeys(): array {
		global $wpdb;

		$phones = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT m.meta_value FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE p.post_type = %s AND p.post_status IN ('publish', 'private', 'pending', 'future') AND m.meta_key = 'customer_phone'",
				self::ORDER
			)
		);

		$table = self::customersTable();
		if ( null !== $table ) {
			$phones = array_merge( (array) $phones, (array) $wpdb->get_col( $wpdb->prepare( 'SELECT phone FROM %i', $table ) ) );
		}

		$keys = array();
		foreach ( (array) $phones as $phone ) {
			[ , $key ] = Parse::phone( $phone );
			if ( strlen( $key ) >= 8 ) { // como no passo dos clientes: "123" não é telefone.
				$keys[ $key ] = true;
			}
		}
		return $keys;
	}

	// ── Cupons ──────────────────────────────────────────────────────────────

	/** @var array<string, int>|null */
	private static ?array $couponUses = null;

	/**
	 * Quantas vezes cada cupom foi usado em pedidos de verdade do 2.x
	 * (código em maiúsculas → pedidos).
	 *
	 * @return array<string, int>
	 */
	public static function couponUses(): array {
		if ( null !== self::$couponUses ) {
			return self::$couponUses;
		}

		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT UPPER(TRIM(c.meta_value)) AS code, COUNT(*) AS total FROM {$wpdb->postmeta} c
				INNER JOIN {$wpdb->posts} p ON p.ID = c.post_id
				LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = 'order_status'
				WHERE p.post_type = %s AND p.post_status IN ('publish', 'private', 'pending', 'future')
				AND c.meta_key = 'order_coupon' AND c.meta_value <> ''
				AND (s.meta_value IS NULL OR s.meta_value <> 'started')
				GROUP BY UPPER(TRIM(c.meta_value))",
				self::ORDER
			),
			ARRAY_A
		);

		self::$couponUses = array();
		foreach ( (array) $rows as $row ) {
			self::$couponUses[ (string) $row['code'] ] = (int) $row['total'];
		}
		return self::$couponUses;
	}

	// ── Licença ─────────────────────────────────────────────────────────────

	/**
	 * Licença do 2.x, só com pistas (nunca a chave nem o e-mail inteiros).
	 *
	 * @return array{key_hint:string, email_hint:string}|null
	 */
	public static function license(): ?array {
		// Só as pistas ficam no transient (nunca a chave nem o e-mail).
		$cached = get_transient( self::LICENSE_TRANSIENT );
		if ( 'none' === $cached ) {
			return null;
		}
		if ( is_array( $cached ) && isset( $cached['key_hint'], $cached['email_hint'] ) ) {
			return $cached;
		}

		$license = self::readLicense();
		set_transient( self::LICENSE_TRANSIENT, $license ?? 'none', 12 * HOUR_IN_SECONDS );
		return $license;
	}

	private static function readLicense(): ?array {
		$site = (string) preg_replace( '(^https?://)', '', site_url() );
		$key  = get_option( 'DROPEDelivery_lic_Key_s' . hash( 'crc32b', $site ), '' );

		if ( ! is_string( $key ) || '' === trim( $key ) ) {
			// O endereço do site mudou: vale a chave guardada para outro endereço.
			global $wpdb;
			$key = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 1", $wpdb->esc_like( 'DROPEDelivery_lic_Key_s' ) . '%' ) );
		}

		$key = is_string( $key ) ? trim( $key ) : '';
		if ( '' === $key ) {
			return null;
		}

		$email = get_option( 'DROPEDelivery_lic_email', '' );

		return array(
			'key_hint'   => Crypto::mask( $key ),
			'email_hint' => self::maskEmail( is_string( $email ) ? $email : '' ),
		);
	}

	/** "maria@pizzaria.com.br" → "m•••@p•••.com.br". */
	public static function maskEmail( string $email ): string {
		$email = trim( $email );
		if ( ! str_contains( $email, '@' ) ) {
			return '';
		}
		[ $local, $domain ] = explode( '@', $email, 2 );
		$parts              = explode( '.', $domain );
		$first              = (string) array_shift( $parts );
		$tail               = empty( $parts ) ? '' : '.' . implode( '.', $parts );
		return mb_substr( $local, 0, 1 ) . '•••@' . mb_substr( $first, 0, 1 ) . '•••' . $tail;
	}

	/** Opção do 2.x com valor de verdade (não vazio nem o "initial" padrão). */
	public static function filled( $value ): bool {
		if ( is_array( $value ) ) {
			$value = array_filter( $value, static fn ( $v ): bool => 'initial' !== $v && '' !== $v && null !== $v );
			return ! empty( $value );
		}
		return is_scalar( $value ) && '' !== trim( (string) $value );
	}
}
