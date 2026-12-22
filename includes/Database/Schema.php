<?php
/**
 * Tabelas do DROPE Delivery.
 *
 * Por que tabelas próprias e não posts/metas: um pedido vira uma linha (e
 * os itens, linhas numa tabela própria), com índices para as consultas do
 * painel. Em sites com milhares de pedidos por dia, isso é a diferença entre
 * milissegundos e segundos (sem varrer wp_postmeta).
 *
 * Convenções: dinheiro em centavos (inteiro), datas em UTC, JSON em longtext.
 *
 * Multisite: cada site tem as suas tabelas ({prefixo do site}drope_*).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Database;

defined( 'ABSPATH' ) || exit;

final class Schema {

	/** Suba a cada mudança nas tabelas ou nas migrações de dados abaixo. */
	public const VERSION = 7;

	/** Nomes (sem prefixo) das tabelas do núcleo. */
	public static function tableNames(): array {
		return array(
			'categories',
			'products',
			'extra_groups',
			'extra_options',
			'extra_group_category',
			'extra_group_exclusions',
			'order_statuses',
			'orders',
			'order_items',
			'order_status_history',
			'order_events',
			'customers',
			'customer_addresses',
			'coupons',
			'coupon_usages',
			'delivery_zones',
			'payment_events',
			'payments',
			'counters',
			'throttle',
			'jobs',
			'crm_messages',
			'marketing_opt_outs',
			'import_map',
			'wallet_credits',
			'wallet_entries',
		);
	}

	/** Cria ou atualiza todas as tabelas do núcleo (dbDelta: só acrescenta). */
	public static function install(): void {
		self::delta( self::statements() );
	}

	/**
	 * Roda CREATE TABLE pelo dbDelta. Aceita {charset} no SQL.
	 *
	 * @param string[] $statements
	 */
	public static function delta( array $statements ): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		foreach ( $statements as $sql ) {
			dbDelta( str_replace( '{charset}', $charset, (string) $sql ) );
		}
	}

	/** Migrações de dados por versão (rodam uma vez, em ordem). */
	public static function migrations(): array {
		return array(
			1 => array( self::class, 'seedDefaults' ),
			2 => array( self::class, 'markEnteredFlow' ),
			// Quem pediu SAIR no PRO (whatsapp_conversations.opted_out_at) vem para marketing_opt_outs.
			3 => array( \DropeDelivery\Crm\OptOut::class, 'importLegacy' ),
		);
	}

	/**
	 * Pedidos que já estavam no fluxo da loja ganham entered_flow_at (assim
	 * drope_delivery_order_created nunca sai de novo para eles). Fica de fora
	 * quem ainda espera o pagamento online ou venceu sem pagar.
	 */
	public static function markEnteredFlow(): void {
		$table = DB::table( 'orders' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		DB::wpdb()->query( "UPDATE {$table} SET entered_flow_at = IF(payment_expires_at IS NULL, created_at, COALESCE(paid_at, created_at)) WHERE entered_flow_at IS NULL AND payment_status <> 'expired' AND NOT (payment_expires_at IS NOT NULL AND payment_status IN ('pending', 'failed'))" );
	}

	/** Etapas padrão do pedido (as mesmas do SaaS). */
	public static function seedDefaults(): void {
		$table = DB::table( 'order_statuses' );
		$count = (int) DB::wpdb()->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $count > 0 ) {
			return;
		}

		$now      = DB::now();
		$statuses = array(
			array( 'Novo', 'novo', '#6B7280', 1, 0, 0, 0 ),
			array( 'Confirmado', 'confirmado', '#2563EB', 0, 0, 0, 0 ),
			array( 'Aguardando retirada', 'aguardando-retirada', '#F59E0B', 0, 0, 0, 0 ),
			array( 'Em entrega', 'em-entrega', '#8B5CF6', 0, 0, 0, 1 ),
			array( 'Finalizado', 'finalizado', '#10B981', 0, 1, 0, 0 ),
			array( 'Cancelado', 'cancelado', '#EF4444', 0, 0, 1, 0 ),
		);
		foreach ( $statuses as $i => $s ) {
			DB::wpdb()->insert(
				$table,
				array(
					'name'            => $s[0],
					'slug'            => $s[1],
					'color'           => $s[2],
					'sort_order'      => $i + 1,
					'is_default'      => $s[3],
					'is_terminal'     => $s[4],
					'is_cancellation' => $s[5],
					'is_in_delivery'  => $s[6],
					'is_system'       => 1,
					'role'            => $s[1],
					'created_at'      => $now,
					'updated_at'      => $now,
				)
			);
		}
	}

	/** @return string[] */
	private static function statements(): array {
		$t = static fn ( string $name ): string => DB::table( $name );

		return array(
			"CREATE TABLE {$t('categories')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(120) NOT NULL,
				slug varchar(140) NOT NULL,
				description text NULL,
				image_id bigint(20) unsigned NULL,
				image_url varchar(500) NULL,
				sort_order int(11) NOT NULL DEFAULT 0,
				is_active tinyint(1) NOT NULL DEFAULT 1,
				display_mode varchar(20) NULL,
				availability_windows longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY sort (is_active, sort_order),
				KEY slug (slug)
			) {charset};",

			"CREATE TABLE {$t('products')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				category_id bigint(20) unsigned NULL,
				name varchar(160) NOT NULL,
				slug varchar(180) NOT NULL,
				description text NULL,
				price int(11) NOT NULL DEFAULT 0,
				compare_at_price int(11) NULL,
				image_id bigint(20) unsigned NULL,
				image_url varchar(500) NULL,
				sort_order int(11) NOT NULL DEFAULT 0,
				is_available tinyint(1) NOT NULL DEFAULT 1,
				is_featured tinyint(1) NOT NULL DEFAULT 0,
				show_new_badge tinyint(1) NOT NULL DEFAULT 1,
				pricing_display_mode varchar(20) NOT NULL DEFAULT 'show',
				manage_stock tinyint(1) NOT NULL DEFAULT 0,
				stock_quantity int(11) NULL,
				wholesale_enabled tinyint(1) NOT NULL DEFAULT 0,
				wholesale_min_quantity int(11) NULL,
				wholesale_price int(11) NULL,
				pack_enabled tinyint(1) NOT NULL DEFAULT 0,
				pack_units int(11) NULL,
				pack_price int(11) NULL,
				tags longtext NULL,
				dietary_tags longtext NULL,
				serves tinyint(3) unsigned NULL,
				portion_quantity decimal(10,2) NULL,
				portion_unit varchar(20) NULL,
				availability_windows longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				deleted_at datetime NULL,
				PRIMARY KEY  (id),
				KEY category_sort (category_id, sort_order),
				KEY available (deleted_at, is_available),
				KEY featured (is_featured),
				KEY slug (slug)
			) {charset};",

			"CREATE TABLE {$t('extra_groups')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				product_id bigint(20) unsigned NULL,
				title varchar(120) NOT NULL,
				description varchar(300) NULL,
				type varchar(20) NOT NULL DEFAULT 'addon',
				pricing_mode varchar(20) NOT NULL DEFAULT 'sum',
				min_selections int(11) NOT NULL DEFAULT 0,
				max_selections int(11) NOT NULL DEFAULT 1,
				is_required tinyint(1) NOT NULL DEFAULT 0,
				sort_order int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY product (product_id, sort_order)
			) {charset};",

			"CREATE TABLE {$t('extra_options')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				group_id bigint(20) unsigned NOT NULL,
				name varchar(120) NOT NULL,
				description varchar(200) NULL,
				price int(11) NOT NULL DEFAULT 0,
				image_id bigint(20) unsigned NULL,
				image_url varchar(500) NULL,
				sort_order int(11) NOT NULL DEFAULT 0,
				availability varchar(20) NOT NULL DEFAULT 'available',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY grp (group_id, sort_order)
			) {charset};",

			"CREATE TABLE {$t('extra_group_category')} (
				group_id bigint(20) unsigned NOT NULL,
				category_id bigint(20) unsigned NOT NULL,
				PRIMARY KEY  (group_id, category_id),
				KEY category (category_id)
			) {charset};",

			"CREATE TABLE {$t('extra_group_exclusions')} (
				group_id bigint(20) unsigned NOT NULL,
				product_id bigint(20) unsigned NOT NULL,
				PRIMARY KEY  (group_id, product_id),
				KEY product (product_id)
			) {charset};",

			"CREATE TABLE {$t('order_statuses')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(100) NOT NULL,
				slug varchar(120) NOT NULL,
				role varchar(40) NULL,
				color varchar(9) NOT NULL DEFAULT '#6B7280',
				sort_order int(11) NOT NULL DEFAULT 0,
				is_default tinyint(1) NOT NULL DEFAULT 0,
				is_terminal tinyint(1) NOT NULL DEFAULT 0,
				is_cancellation tinyint(1) NOT NULL DEFAULT 0,
				is_in_delivery tinyint(1) NOT NULL DEFAULT 0,
				is_system tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY sort (sort_order),
				KEY slug (slug)
			) {charset};",

			"CREATE TABLE {$t('orders')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				order_number bigint(20) unsigned NOT NULL,
				token char(36) NOT NULL,
				customer_id bigint(20) unsigned NULL,
				customer_name varchar(120) NOT NULL DEFAULT '',
				customer_phone varchar(20) NOT NULL DEFAULT '',
				customer_phone_key varchar(11) NOT NULL DEFAULT '',
				device_id varchar(64) NULL,
				status_id bigint(20) unsigned NOT NULL,
				order_type varchar(20) NOT NULL DEFAULT 'delivery',
				source varchar(20) NOT NULL DEFAULT 'online',
				subtotal int(11) NOT NULL DEFAULT 0,
				delivery_fee int(11) NOT NULL DEFAULT 0,
				discount int(11) NOT NULL DEFAULT 0,
				coupon_discount int(11) NOT NULL DEFAULT 0,
				wallet_discount int(11) NOT NULL DEFAULT 0,
				card_surcharge int(11) NOT NULL DEFAULT 0,
				total int(11) NOT NULL DEFAULT 0,
				troco_amount int(11) NULL,
				payment_method varchar(30) NOT NULL DEFAULT '',
				payment_status varchar(20) NOT NULL DEFAULT 'pending',
				payment_gateway varchar(30) NULL,
				payment_reference varchar(120) NULL,
				payment_expires_at datetime NULL,
				paid_at datetime NULL,
				entered_flow_at datetime NULL,
				idempotency_key varchar(64) NULL,
				wants_disposables tinyint(1) NOT NULL DEFAULT 0,
				observations text NULL,
				address longtext NULL,
				delivery_zone_id bigint(20) unsigned NULL,
				estimated_delivery_minutes int(11) NULL,
				kds_done tinyint(1) NOT NULL DEFAULT 0,
				driver_id bigint(20) unsigned NULL,
				coupon_id bigint(20) unsigned NULL,
				coupon_code varchar(60) NULL,
				table_id bigint(20) unsigned NULL,
				created_by bigint(20) unsigned NULL,
				cashback_credited tinyint(1) NOT NULL DEFAULT 0,
				tracking longtext NULL,
				meta longtext NULL,
				scheduled_for datetime NULL,
				released_at datetime NULL,
				merged_into_id bigint(20) unsigned NULL,
				cancelled_at datetime NULL,
				cancel_reason varchar(255) NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				deleted_at datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY order_number (order_number),
				UNIQUE KEY token (token),
				UNIQUE KEY idempotency (idempotency_key),
				KEY created (deleted_at, created_at),
				KEY visible (deleted_at, merged_into_id, status_id, created_at),
				KEY status_created (status_id, created_at),
				KEY phone_created (customer_phone_key, created_at),
				KEY customer (customer_id),
				KEY payment_pending (payment_status, payment_expires_at),
				KEY payment_ref (payment_reference),
				KEY scheduled (scheduled_for, released_at),
				KEY coupon (coupon_id),
				KEY driver (driver_id)
			) {charset};",

			"CREATE TABLE {$t('order_items')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint(20) unsigned NOT NULL,
				product_id bigint(20) unsigned NULL,
				product_name varchar(160) NOT NULL,
				price int(11) NOT NULL DEFAULT 0,
				quantity int(11) NOT NULL DEFAULT 1,
				total int(11) NOT NULL DEFAULT 0,
				pricing_kind varchar(20) NOT NULL DEFAULT 'unit',
				pack_units int(11) NULL,
				extras longtext NULL,
				observations text NULL,
				is_extra_fee tinyint(1) NOT NULL DEFAULT 0,
				is_bump tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY order_id (order_id),
				KEY product (product_id, order_id)
			) {charset};",

			"CREATE TABLE {$t('order_status_history')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint(20) unsigned NOT NULL,
				status_id bigint(20) unsigned NOT NULL,
				status_name varchar(100) NOT NULL,
				user_id bigint(20) unsigned NULL,
				notes varchar(500) NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY order_id (order_id, created_at)
			) {charset};",

			"CREATE TABLE {$t('order_events')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint(20) unsigned NOT NULL,
				action varchar(40) NOT NULL,
				description varchar(500) NOT NULL DEFAULT '',
				meta longtext NULL,
				user_id bigint(20) unsigned NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY order_id (order_id, created_at)
			) {charset};",

			"CREATE TABLE {$t('customers')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				phone varchar(20) NOT NULL,
				phone_key varchar(11) NOT NULL,
				name varchar(120) NOT NULL DEFAULT '',
				email varchar(190) NULL,
				email_confirmed tinyint(1) NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NULL,
				orders_count int(11) NOT NULL DEFAULT 0,
				total_spent bigint(20) NOT NULL DEFAULT 0,
				first_order_at datetime NULL,
				last_order_at datetime NULL,
				notes text NULL,
				name_locked tinyint(1) NOT NULL DEFAULT 0,
				crm_synced_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY phone_key (phone_key),
				KEY last_order (last_order_at),
				KEY spent (total_spent),
				KEY name (name),
				KEY orders_count (orders_count),
				KEY first_order (first_order_at)
			) {charset};",

			"CREATE TABLE {$t('customer_addresses')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				customer_id bigint(20) unsigned NOT NULL,
				label varchar(40) NOT NULL DEFAULT 'Casa',
				cep varchar(8) NULL,
				street varchar(150) NOT NULL DEFAULT '',
				number varchar(20) NOT NULL DEFAULT '',
				complement varchar(150) NULL,
				reference varchar(150) NULL,
				bairro varchar(100) NULL,
				city varchar(100) NULL,
				state char(2) NULL,
				lat decimal(10,7) NULL,
				lng decimal(10,7) NULL,
				is_default tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				deleted_at datetime NULL,
				PRIMARY KEY  (id),
				KEY customer (customer_id, deleted_at)
			) {charset};",

			"CREATE TABLE {$t('coupons')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				code varchar(60) NOT NULL,
				type varchar(20) NOT NULL DEFAULT 'order',
				format varchar(20) NOT NULL DEFAULT 'value',
				amount int(11) NOT NULL DEFAULT 0,
				description varchar(255) NULL,
				valid_from date NULL,
				valid_until date NULL,
				category_id bigint(20) unsigned NULL,
				usage_limit int(11) NULL,
				usage_count int(11) NOT NULL DEFAULT 0,
				usage_limit_per_customer int(11) NULL,
				min_order_value int(11) NULL,
				min_order_scope varchar(20) NOT NULL DEFAULT 'products',
				excluded_product_ids longtext NULL,
				is_public tinyint(1) NOT NULL DEFAULT 0,
				is_active tinyint(1) NOT NULL DEFAULT 1,
				first_order_only tinyint(1) NOT NULL DEFAULT 0,
				customer_phone varchar(20) NULL,
				source varchar(20) NULL,
				referrer_phone varchar(20) NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				deleted_at datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY code (code),
				KEY active (deleted_at, is_active),
				KEY source (source)
			) {charset};",

			"CREATE TABLE {$t('coupon_usages')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				coupon_id bigint(20) unsigned NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				customer_phone_key varchar(11) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY coupon_order (coupon_id, order_id),
				KEY coupon_phone (coupon_id, customer_phone_key),
				KEY order_id (order_id)
			) {charset};",

			"CREATE TABLE {$t('delivery_zones')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(100) NOT NULL,
				mode varchar(20) NOT NULL DEFAULT 'bairro',
				bairro varchar(100) NULL,
				cep_min varchar(8) NULL,
				cep_max varchar(8) NULL,
				min_km decimal(8,2) NULL,
				max_km decimal(8,2) NULL,
				fee int(11) NOT NULL DEFAULT 0,
				min_order_value int(11) NULL,
				estimated_minutes int(11) NULL,
				sort_order int(11) NOT NULL DEFAULT 0,
				is_active tinyint(1) NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				deleted_at datetime NULL,
				PRIMARY KEY  (id),
				KEY active (deleted_at, is_active, sort_order)
			) {charset};",

			"CREATE TABLE {$t('payment_events')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				provider varchar(30) NOT NULL,
				event_id varchar(120) NOT NULL,
				resource_id varchar(120) NULL,
				action varchar(60) NULL,
				order_id bigint(20) unsigned NULL,
				payload longtext NULL,
				processed_at datetime NULL,
				error varchar(500) NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY provider_event (provider, event_id),
				KEY resource (resource_id)
			) {charset};",

			// Pagamentos: cada cobrança gerada no gateway (Pix, tentativa de cartão).
			"CREATE TABLE {$t('payments')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint(20) unsigned NOT NULL,
				gateway varchar(30) NOT NULL,
				reference varchar(120) NOT NULL,
				method varchar(20) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'pending',
				status_detail varchar(80) NULL,
				amount int(11) NOT NULL DEFAULT 0,
				refunded_amount int(11) NOT NULL DEFAULT 0,
				installments tinyint(3) unsigned NULL,
				card_brand varchar(30) NULL,
				card_last4 varchar(4) NULL,
				qr_code text NULL,
				ticket_url varchar(500) NULL,
				live_mode tinyint(1) NOT NULL DEFAULT 1,
				expires_at datetime NULL,
				paid_at datetime NULL,
				checked_at datetime NULL,
				applied_status varchar(20) NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY gateway_reference (gateway, reference),
				KEY order_id (order_id, id),
				KEY open_charges (status, checked_at)
			) {charset};",

			"CREATE TABLE {$t('counters')} (
				name varchar(40) NOT NULL,
				value bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (name)
			) {charset};",

			"CREATE TABLE {$t('throttle')} (
				k varchar(64) NOT NULL,
				hits int(11) NOT NULL DEFAULT 0,
				reset_at int(11) NOT NULL DEFAULT 0,
				PRIMARY KEY  (k),
				KEY reset_at (reset_at)
			) {charset};",

			"CREATE TABLE {$t('jobs')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				hook varchar(120) NOT NULL,
				payload longtext NULL,
				unique_key varchar(120) NULL,
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				max_attempts tinyint(3) unsigned NOT NULL DEFAULT 3,
				run_after datetime NOT NULL,
				locked_until datetime NULL,
				locked_by varchar(40) NULL,
				last_error varchar(500) NULL,
				failed_at datetime NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY unique_key (unique_key),
				KEY ready (failed_at, run_after, locked_until),
				KEY next_job (failed_at, run_after)
			) {charset};",

			// Drope CRM: cada mensagem/contato uma vez só (dedupe_key único) e o histórico de envios do painel.
			"CREATE TABLE {$t('crm_messages')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				dedupe_key varchar(120) NOT NULL,
				kind varchar(30) NOT NULL,
				order_id bigint(20) unsigned NULL,
				recipient varchar(40) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'pending',
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				error_code varchar(60) NULL,
				error_message varchar(255) NULL,
				message_id varchar(120) NULL,
				claimed_at datetime NULL,
				sent_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY dedupe_key (dedupe_key),
				KEY order_id (order_id),
				KEY created (created_at)
			) {charset};",

			// Quem não quer receber promoções pelo WhatsApp (Crm\OptOut). O telefone (E.164, só dígitos) é a chave.
			"CREATE TABLE {$t('marketing_opt_outs')} (
				phone varchar(20) NOT NULL,
				phone_key varchar(11) NOT NULL,
				opted_out_at datetime NULL,
				opted_in_at datetime NULL,
				source varchar(20) NOT NULL DEFAULT 'whatsapp',
				user_id bigint(20) unsigned NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (phone),
				KEY phone_key (phone_key, opted_out_at)
			) {charset};",

			// Importador do 2.x (Import\Map): de onde veio cada registro (id antigo → id novo).
			// created = 1: o importador criou (o "Desfazer" apaga); 0: já existia e só foi ligado.
			"CREATE TABLE {$t('import_map')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				source varchar(20) NOT NULL DEFAULT '2x',
				kind varchar(30) NOT NULL,
				legacy_id varchar(120) NOT NULL,
				new_id bigint(20) unsigned NULL,
				created tinyint(1) NOT NULL DEFAULT 0,
				status varchar(10) NOT NULL DEFAULT 'done',
				note varchar(255) NULL,
				data longtext NULL,
				run_id varchar(40) NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY legacy (source, kind, legacy_id),
				KEY kind_new (kind, new_id),
				KEY status_kind (status, kind)
			) {charset};",

			// Carteira de saldo (Wallet\Ledger): cada crédito do cliente (cashback, prêmio, crédito da loja...)
			// com o que sobra dele. status: active (tem saldo), used, expired, revoked. origin + reference
			// únicos: o mesmo prêmio nunca vira dois créditos. Nada é apagado (fica a história).
			"CREATE TABLE {$t('wallet_credits')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				customer_phone_key varchar(11) NOT NULL,
				customer_phone varchar(20) NOT NULL DEFAULT '',
				origin varchar(20) NOT NULL,
				reference varchar(100) NULL,
				amount int(11) NOT NULL,
				balance int(11) NOT NULL,
				status varchar(10) NOT NULL DEFAULT 'active',
				reason varchar(190) NULL,
				order_id bigint(20) unsigned NULL,
				expires_at datetime NULL,
				closed_at datetime NULL,
				created_by bigint(20) unsigned NULL,
				meta longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY origin_reference (origin, reference),
				KEY phone_status (customer_phone_key, status),
				KEY status_expires (status, expires_at),
				KEY order_id (order_id)
			) {charset};",

			// Movimentos de cada crédito (valor com sinal): credit (+), debit (- uso no pedido), refund (+ devolução
			// do pedido), expire (-), revoke (-). debit e refund levam order_id: é assim que o pedido devolve
			// exatamente o que usou de cada crédito.
			"CREATE TABLE {$t('wallet_entries')} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				credit_id bigint(20) unsigned NOT NULL,
				type varchar(10) NOT NULL,
				amount int(11) NOT NULL,
				order_id bigint(20) unsigned NULL,
				user_id bigint(20) unsigned NULL,
				note varchar(190) NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY credit_id (credit_id),
				KEY order_type (order_id, type),
				KEY created (created_at)
			) {charset};",
		);
	}
}
