<?php
/**
 * Dados pessoais dos clientes (LGPD): o texto sugerido para a política de
 * privacidade (Configurações → Privacidade) e as ferramentas do WordPress
 * para exportar e apagar (Ferramentas → Exportar/Apagar dados pessoais),
 * do núcleo, do PRO e das extensões.
 *
 * O WordPress procura a pessoa pelo e-mail; o painel parte da ficha. O e-mail
 * da ficha pode ter sido digitado por qualquer um num pedido com o telefone de
 * outra pessoa, e responder a ele entregaria (ou apagaria) os dados do dono do
 * telefone. Por isso, pelo e-mail só vale a ficha com o e-mail confirmado pela
 * equipe (Clientes → a ficha → Editar); as outras viram um aviso. Nos dois
 * casos sai daqui o mesmo cliente (subject*()): fichas, telefones, e-mails,
 * nomes e aparelhos. Quem guarda dado de cliente recebe esse array e cuida só
 * das próprias tabelas, por um registro único (handlers()):
 *
 *  - privacy.php na pasta do plugin, ao lado do uninstall.php: o núcleo o
 *    carrega enquanto as tabelas dele existirem neste site, mesmo com a
 *    extensão sem licença ou desativada (apagar dados é obrigação da loja);
 *  - ou o filtro drope_delivery_privacy_handlers.
 *
 * O que o núcleo apaga e o que fica: Erasure. Guia: docs/extensoes.md §5.5.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers;

use DropeDelivery\Core\Modules;
use DropeDelivery\Database\DB;
use DropeDelivery\Database\Migrator;
use DropeDelivery\Database\Query;
use DropeDelivery\Database\Schema;
use DropeDelivery\Import\LegacyPrivacy;
use DropeDelivery\Orders\PaymentMethods;
use DropeDelivery\Orders\Statuses;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Money;
use DropeDelivery\Support\Phone;
use DropeDelivery\Wallet\Origins;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	/** Chave do exportador na lista do WordPress. */
	public const EXPORTER = 'drope-delivery';

	/** Chave do apagar do núcleo: sempre o último da lista (depois dele a ficha não existe mais). */
	public const ERASER = 'drope-delivery';

	/** Filtro do registro: id do plugin => array( name, export, erase, count, policy ). */
	public const HANDLERS = 'drope_delivery_privacy_handlers';

	/** Nome que fica nos pedidos de quem pediu para apagar os dados. */
	public const REMOVED_NAME = 'Cliente removido';

	/** Pedidos por página: o WordPress chama de novo, página por página, até "done". */
	public const ORDERS_PER_PAGE = 50;

	/** Fichas por e-mail, no máximo (um e-mail costuma ser de uma ficha só). */
	private const MAX_CUSTOMERS = 20;

	/** Plugins oficiais com tabelas e nenhum dado de cliente: o privacy.php deles não faz falta. */
	private const NO_CUSTOMERS = array( 'drope-delivery-api-addon', 'drope-delivery-mesas-addon' );

	private const TYPE_LABELS = array(
		'delivery' => 'Entrega',
		'pickup'   => 'Retirada',
		'dine_in'  => 'Mesa',
	);

	/** @var array<string, array|null> privacy.php já carregados: pasta do plugin => o que ele devolveu */
	private static array $files = array();

	public static function hooks(): void {
		add_action( 'admin_init', array( self::class, 'policy' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'registerErasers' ) );
		add_action( 'drope_delivery_daily', array( Erasure::class, 'sweep' ) );
	}

	/** Texto sugerido em Configurações → Privacidade → Guia da política: o do núcleo e o de quem mais guarda dados. */
	public static function policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'DROPE Delivery', wp_kses_post( self::policyText() ) );
		foreach ( self::handlers() as $handler ) {
			if ( '' !== $handler['policy'] ) {
				wp_add_privacy_policy_content( $handler['name'], wp_kses_post( $handler['policy'] ) );
			}
		}
	}

	/**
	 * @param mixed $exporters lista do WordPress
	 */
	public static function register( $exporters ): array {
		$exporters = is_array( $exporters ) ? $exporters : array();

		$exporters[ self::EXPORTER ] = array(
			'exporter_friendly_name' => 'DROPE Delivery',
			'callback'               => array( self::class, 'export' ),
		);
		foreach ( self::handlers() as $id => $handler ) {
			if ( null !== $handler['export'] ) {
				$exporters[ $id ] = array(
					'exporter_friendly_name' => $handler['name'],
					'callback'               => static fn ( $email, $page = 1 ): array => self::exportFrom( $id, $email, $page ),
				);
			}
		}
		return $exporters;
	}

	/**
	 * As extensões antes e o núcleo por último: ele tira o telefone dos pedidos
	 * e apaga a ficha, e sem isso ninguém mais acha o cliente.
	 *
	 * @param mixed $erasers lista do WordPress
	 */
	public static function registerErasers( $erasers ): array {
		$erasers = is_array( $erasers ) ? $erasers : array();

		foreach ( self::handlers() as $id => $handler ) {
			if ( null !== $handler['erase'] ) {
				$erasers[ $id ] = array(
					'eraser_friendly_name' => $handler['name'],
					'callback'             => static fn ( $email, $page = 1 ): array => self::eraseFrom( $id, $email, $page ),
				);
			}
		}
		$erasers[ self::ERASER ] = array(
			'eraser_friendly_name' => 'DROPE Delivery',
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	// ── Quem mais guarda dados de clientes ──────────────────────────────────

	/**
	 * PRO, extensões e dados do 2.x: quem exporta e apaga o que guarda.
	 *
	 *   name    nome do plugin na lista do WordPress e no painel
	 *   export  fn( array $subject, int $page ): array   use exported()
	 *   erase   fn( array $subject, int $page ): array   use erased()
	 *   count   fn( array $subject ): int   registros deste cliente (a confirmação do painel)
	 *   policy  texto (HTML) para a política de privacidade
	 *   tables  false = não cria tabelas neste site (privacy.php carregado sempre que o plugin está instalado)
	 *
	 * @return array<string, array{name: string, export: ?callable, erase: ?callable, count: ?callable, policy: string}>
	 */
	public static function handlers(): array {
		$found = array();
		foreach ( self::folders() as $folder ) {
			$handler = self::fromFile( $folder );
			if ( null !== $handler && ( false === ( $handler['tables'] ?? true ) || self::hasTables( $folder ) ) ) {
				$found[ $folder ] = $handler;
			}
		}
		if ( LegacyPrivacy::found() ) {
			$found[ LegacyPrivacy::ID ] = LegacyPrivacy::handler();
		}

		/**
		 * Quem guarda dados pessoais dos clientes. Um plugin com tabelas próprias
		 * (migrations) não precisa do filtro: basta o privacy.php na pasta dele.
		 *
		 * @param array<string, array> $handlers id => array( name, export, erase, count, policy )
		 */
		$found = (array) apply_filters( self::HANDLERS, $found );

		$out = array();
		foreach ( $found as $id => $handler ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || self::ERASER === $id || ! is_array( $handler ) ) {
				continue;
			}
			$call       = static fn ( string $key ): ?callable => isset( $handler[ $key ] ) && is_callable( $handler[ $key ] ) ? $handler[ $key ] : null;
			$out[ $id ] = array(
				'name'   => is_string( $handler['name'] ?? null ) && '' !== $handler['name'] ? $handler['name'] : $id,
				'export' => $call( 'export' ),
				'erase'  => $call( 'erase' ),
				'count'  => $call( 'count' ),
				'policy' => is_string( $handler['policy'] ?? null ) ? $handler['policy'] : '',
			);
		}
		return $out;
	}

	/**
	 * Plugins com tabelas neste site e sem como apagar o que guardam: excluídos
	 * (a exclusão mantém as tabelas para uma reinstalação e leva o privacy.php
	 * embora), versão antiga sem privacy.php ou arquivo com erro.
	 *
	 * @return string[] nomes
	 */
	public static function missing(): array {
		$handlers = self::handlers();
		$names    = array();
		foreach ( Modules::products() as $product ) {
			$folder = dirname( (string) ( $product['plugin'] ?? '' ) );
			if ( '.' !== $folder && '' !== $folder && ! isset( $handlers[ $folder ] ) && ! in_array( $folder, self::NO_CUSTOMERS, true ) && self::hasTables( $folder ) ) {
				$names[] = (string) $product['name'];
			}
		}
		return $names;
	}

	/**
	 * missing(), só quando ainda há dados desta pessoa fora do núcleo: procura o
	 * telefone, o e-mail e o nome completo em todas as outras tabelas. Vale
	 * depois de os outros apagarem o que guardam.
	 *
	 * @return string[] nomes (vazio: nada dela ficou para trás)
	 */
	public static function leftBehind( array $subject ): array {
		global $wpdb;
		$missing = self::missing();
		$pattern = empty( $missing ) ? '' : Scrubber::pattern( $subject, true );
		if ( '' === $pattern ) {
			return array();
		}
		$core   = array_map( array( DB::class, 'table' ), Schema::tableNames() );
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . DB::PREFIX ) . '%' ) );
		foreach ( array_diff( $tables, $core ) as $table ) {
			$where = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ) as $column ) {
				if ( preg_match( '/char|text|json/i', (string) $column['Type'] ) ) {
					$where[] = $wpdb->prepare( '%i REGEXP %s', $column['Field'], $pattern );
				}
			}
			if ( empty( $where ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL -- cada parte já passou pelo prepare().
			if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE ', $table ) . implode( ' OR ', $where ) . ' LIMIT 1' ) ) {
				return $missing;
			}
		}
		return array();
	}

	/**
	 * Pastas onde procurar o privacy.php: plugins que já criaram tabelas neste
	 * site (versões do Migrator) e os oficiais instalados. O PRO vem antes: o
	 * Histórico dele aponta para registros que as extensões apagam depois.
	 */
	private static function folders(): array {
		$out = array( 'drope-delivery-pro' => 'drope-delivery-pro' );
		foreach ( Modules::products() as $product ) {
			$folder = dirname( (string) ( $product['plugin'] ?? '' ) );
			if ( '.' !== $folder && '' !== $folder ) {
				$out[ $folder ] = $folder;
			}
		}
		foreach ( array_keys( Migrator::state() ) as $source ) {
			$folder = sanitize_key( (string) $source );
			// O PRO tem uma versão de banco por recurso: "drope-delivery-pro-audit" → "drope-delivery-pro".
			while ( '' !== $folder && ! is_dir( WP_PLUGIN_DIR . '/' . $folder ) ) {
				$cut    = strrpos( $folder, '-' );
				$folder = false === $cut ? '' : substr( $folder, 0, $cut );
			}
			if ( '' !== $folder && 'drope-delivery' !== $folder && 'core' !== $source ) {
				$out[ $folder ] = $folder;
			}
		}
		return array_values( $out );
	}

	/** As tabelas deste plugin (ou de um recurso dele) existem neste site? */
	private static function hasTables( string $folder ): bool {
		foreach ( array_keys( Migrator::state() ) as $source ) {
			if ( $source === $folder || str_starts_with( (string) $source, $folder . '-' ) ) {
				return true;
			}
		}
		return false;
	}

	/** O privacy.php da pasta (só núcleo e WordPress dentro dele: a extensão pode estar desativada). */
	private static function fromFile( string $folder ): ?array {
		if ( ! array_key_exists( $folder, self::$files ) ) {
			$handler = null;
			$file    = WP_PLUGIN_DIR . '/' . $folder . '/privacy.php';
			if ( is_readable( $file ) ) {
				try {
					$handler = ( static fn () => include $file )();
				} catch ( \Throwable $e ) {
					$handler = null; // Entra em missing(): a tela avisa.
				}
			}
			self::$files[ $folder ] = is_array( $handler ) ? $handler : null;
		}
		return self::$files[ $folder ];
	}

	/**
	 * Resposta do "export" de um registro (item() monta cada item; os vazios saem).
	 *
	 * @param array $items itens de item()
	 */
	public static function exported( array $items, bool $done = true ): array {
		return array(
			'data' => array_values( array_filter( $items ) ),
			'done' => $done,
		);
	}

	/**
	 * Resposta do "erase" de um registro.
	 *
	 * @param int      $removed  quantos registros saíram ou ficaram sem os dados da pessoa
	 * @param int      $retained quantos ficaram (sem os dados, ou por obrigação)
	 * @param string[] $messages o que ficou e por quê, para quem apagou (sem dado da pessoa)
	 */
	public static function erased( int $removed, int $retained = 0, array $messages = array(), bool $done = true ): array {
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => $done,
		);
	}

	// ── Ponte com o WordPress ───────────────────────────────────────────────

	/**
	 * @param mixed $email
	 * @param mixed $page
	 */
	private static function exportFrom( string $id, $email, $page ): array {
		$handler = self::handlers()[ $id ] ?? null;
		$subject = self::subject( is_string( $email ) ? $email : '' );
		if ( null === $subject || null === ( $handler['export'] ?? null ) ) {
			return self::exported( array() );
		}
		$result = (array) call_user_func( $handler['export'], $subject, max( 1, (int) $page ) );
		return self::exported( (array) ( $result['data'] ?? array() ), ! array_key_exists( 'done', $result ) || (bool) $result['done'] );
	}

	/**
	 * @param mixed $email
	 * @param mixed $page
	 */
	private static function eraseFrom( string $id, $email, $page ): array {
		$handler = self::handlers()[ $id ] ?? null;
		$subject = self::subject( is_string( $email ) ? $email : '' );
		if ( null === $subject || null === ( $handler['erase'] ?? null ) ) {
			return self::eraseResult( array() );
		}
		if ( ! empty( self::openOrders( $subject ) ) ) {
			// Nada sai com pedido em andamento. Quem explica é o núcleo, o último da lista.
			return self::eraseResult( array( 'items_retained' => 1 ) );
		}
		return self::eraseResult( (array) call_user_func( $handler['erase'], $subject, max( 1, (int) $page ) ) );
	}

	/**
	 * Apagar do núcleo (Ferramentas → Apagar dados pessoais): 50 pedidos por
	 * página e, no fim, cupons, créditos sem saldo, endereços e ficha.
	 *
	 * @param mixed $email e-mail pedido na ferramenta
	 * @param mixed $page página (cada chamada pega os próximos pedidos que faltam)
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$subject = self::subject( is_string( $email ) ? $email : '' );
		if ( null === $subject ) {
			$waiting = self::customers( sanitize_email( is_string( $email ) ? $email : '' ), false );
			if ( empty( $waiting ) ) {
				return self::eraseResult( array() );
			}
			$who = implode( ', ', array_map( static fn ( array $c ): string => trim( $c['name'] . ' ' . Phone::format( (string) $c['phone'] ) ), $waiting ) );
			return self::eraseResult(
				array(
					'items_retained' => 1,
					'messages'       => array( sprintf( 'Nada foi apagado: o e-mail está na ficha de %s, mas foi digitado num pedido e a loja ainda não confirmou que é dessa pessoa. Fale com ela pelo telefone da ficha. Se for, abra Clientes no painel do DROPE Delivery, edite a ficha, marque o e-mail como confirmado e apague de novo.', $who ) ),
				)
			);
		}
		$left = empty( self::openOrders( $subject ) ) ? self::leftBehind( $subject ) : array();
		if ( ! empty( $left ) ) {
			// Sem a ficha ninguém mais acha o que ficou no plugin excluído: ela espera a reinstalação.
			return self::eraseResult(
				array(
					'items_retained' => 1,
					'messages'       => array( Erasure::leftMessage( $left ) . ' Instale a versão mais nova (não precisa ativar nem ter licença) e apague de novo: até lá, a ficha e os pedidos do cliente ficam como estão. Para apagar assim mesmo, abra a ficha dele em Clientes, no painel do DROPE Delivery.' ),
				)
			);
		}
		return self::eraseResult( Erasure::page( $subject, Erasure::FROM_WORDPRESS ) );
	}

	/** Resposta do apagar no formato que o WordPress confere. */
	private static function eraseResult( array $result ): array {
		return array(
			'items_removed'  => ! empty( $result['items_removed'] ),
			'items_retained' => ! empty( $result['items_retained'] ),
			'messages'       => array_values( array_filter( array_map( 'strval', (array) ( $result['messages'] ?? array() ) ) ) ),
			'done'           => ! array_key_exists( 'done', $result ) || (bool) $result['done'],
		);
	}

	/**
	 * Dados de quem tem este e-mail. Página 1: ficha, endereços, promoções,
	 * créditos, cupons e os primeiros pedidos; páginas seguintes: mais pedidos.
	 *
	 * @param mixed $email e-mail pedido na ferramenta
	 * @param mixed $page página (começa em 1)
	 * @return array{data: array, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$email = sanitize_email( is_string( $email ) ? $email : '' );
		$page  = max( 1, (int) $page );
		$done  = array(
			'data' => array(),
			'done' => true,
		);
		if ( '' === $email ) {
			return $done;
		}

		$customers = self::customers( $email );
		if ( empty( $customers ) ) {
			if ( 1 === $page && ! empty( self::customers( $email, false ) ) ) {
				$done['data'][] = self::waitingItem();
			}
			return $done;
		}
		$ids  = array_map( static fn ( array $c ): int => (int) $c['id'], $customers );
		$keys = array_values( array_filter( array_map( static fn ( array $c ): string => (string) $c['phone_key'], $customers ) ) );

		$items = array();
		if ( 1 === $page ) {
			foreach ( $customers as $customer ) {
				$items[] = self::customerItem( $customer );
			}
			$items = array_merge( $items, self::addressItems( $ids ), self::optOutItems( $keys ), self::walletItems( $keys ), self::couponItems( $customers ) );
		}

		$orders = self::orders( $ids, $keys, $page );
		foreach ( $orders as $order ) {
			$items[] = $order;
		}

		return array(
			'data' => $items,
			'done' => count( $orders ) < self::ORDERS_PER_PAGE,
		);
	}

	// ── Busca ───────────────────────────────────────────────────────────────

	/**
	 * O cliente pelo e-mail confirmado da ficha.
	 * É o que o PRO e as extensões recebem para exportar e apagar.
	 *
	 * @return array{email: string, customer_ids: int[], phone_keys: string[], phones: string[], emails: string[], user_ids: int[], names: string[], device_ids: string[]}|null
	 */
	public static function subject( string $email ): ?array {
		$email = sanitize_email( $email );
		$rows  = '' !== $email ? self::customers( $email ) : array();
		return empty( $rows ) ? null : self::describe( $rows, array(), $email );
	}

	/** O mesmo, pela ficha (Clientes no painel). */
	public static function subjectForCustomer( int $customerId ): ?array {
		$row = Customers::row( $customerId );
		return null === $row ? null : self::describe( array( $row ) );
	}

	/** O mesmo, pelo telefone, também de quem só tem pedidos (sem ficha). */
	public static function subjectForPhone( string $phone ): ?array {
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return null;
		}
		$row = DB::query( 'customers' )->where( 'phone_key', $key )->first();
		if ( null !== $row ) {
			return self::describe( array( $row ) );
		}
		return DB::query( 'orders' )->where( 'customer_phone_key', $key )->exists() ? self::describe( array(), array( $key ) ) : null;
	}

	/** Pedidos do cliente (do telefone ou ligados à ficha): base de consulta. */
	public static function ordersQuery( array $subject ): Query {
		return DB::query( 'orders' )->where(
			static function ( Query $q ) use ( $subject ): void {
				$q->whereIn( 'customer_phone_key', array_filter( (array) ( $subject['phone_keys'] ?? array() ) ) );
				$ids = array_filter( array_map( 'intval', (array) ( $subject['customer_ids'] ?? array() ) ) );
				if ( ! empty( $ids ) ) {
					$q->whereRaw( 'customer_id IN (' . implode( ',', $ids ) . ')', array(), true );
				}
			}
		);
	}

	/**
	 * Ids dos pedidos do cliente, para quem guarda dado por pedido. Vale antes
	 * de o núcleo anonimizar os pedidos (por isso ele é o último).
	 *
	 * @return int[]
	 */
	public static function orderIds( array $subject ): array {
		return array_map( 'intval', self::ordersQuery( $subject )->orderBy( 'id' )->pluck( 'id' ) );
	}

	/**
	 * Pedidos em andamento ("#123"): a loja ainda precisa do telefone e do
	 * endereço para entregar, então nada é apagado até eles terminarem.
	 *
	 * @return string[]
	 */
	public static function openOrders( array $subject ): array {
		$numbers = self::ordersQuery( $subject )
			->whereNull( 'deleted_at' )
			->whereNull( 'merged_into_id' )
			->whereNull( 'cancelled_at' )
			->whereNotIn( 'status_id', Statuses::closedIds() )
			->orderBy( 'id' )
			->limit( 20 )
			->pluck( 'order_number' );
		return array_map( static fn ( $n ): string => '#' . $n, $numbers );
	}

	/** Junta o que identifica o cliente: as fichas e o que os pedidos trazem a mais. */
	private static function describe( array $rows, array $keys = array(), string $email = '' ): array {
		$subject = array(
			'email'        => $email,
			'customer_ids' => array(),
			'phone_keys'   => $keys,
			'phones'       => array(),
			'emails'       => '' !== $email ? array( $email ) : array(),
			'user_ids'     => array(),
			'names'        => array(),
			'device_ids'   => array(),
		);
		foreach ( $rows as $row ) {
			$subject['customer_ids'][] = (int) $row['id'];
			$subject['phone_keys'][]   = (string) $row['phone_key'];
			$subject['phones'][]       = (string) $row['phone'];
			$subject['emails'][]       = (string) $row['email'];
			$subject['user_ids'][]     = (int) $row['user_id'];
			$subject['names'][]        = (string) $row['name'];
		}

		// Outros nomes, jeitos de escrever o telefone e aparelhos, dos pedidos.
		foreach ( array( 'customer_phone' => 'phones', 'customer_name' => 'names', 'device_id' => 'device_ids' ) as $column => $field ) {
			$subject[ $field ] = array_merge( $subject[ $field ], self::ordersQuery( $subject )->whereNotNull( $column )->groupBy( $column )->limit( 100 )->pluck( $column ) );
		}
		foreach ( $subject['phones'] as $phone ) {
			$subject['phones'][] = Phone::normalize( (string) $phone );
		}
		if ( empty( array_filter( $subject['phones'] ) ) ) {
			$subject['phones'] = array_map( array( Phone::class, 'normalize' ), $subject['phone_keys'] );
		}

		foreach ( $subject as $field => $values ) {
			if ( is_array( $values ) ) {
				$subject[ $field ] = array_values( array_unique( array_filter( $values ) ) );
			}
		}
		return $subject;
	}

	/**
	 * Fichas com este e-mail confirmado pela equipe. Com $confirmed false: as que
	 * têm o e-mail (ou a conta do WordPress dele) só porque um pedido trouxe.
	 */
	private static function customers( string $email, bool $confirmed = true ): array {
		if ( '' === $email ) {
			return array();
		}
		$q = DB::query( 'customers' )->where( 'email', $email );
		if ( $confirmed ) {
			$q->where( 'email_confirmed', 1 );
		} else {
			$user = get_user_by( 'email', $email );
			if ( $user instanceof \WP_User ) {
				$q->orWhere( 'user_id', (int) $user->ID );
			}
		}
		return $q->orderBy( 'id' )->limit( self::MAX_CUSTOMERS )->get();
	}

	/** No arquivo de quem pediu, sem nenhum dado da ficha: quem pediu ainda não provou ser o cliente. */
	private static function waitingItem(): array {
		return array(
			'group_id'          => 'drope-delivery-customer',
			'group_label'       => 'Cliente da loja',
			'group_description' => 'Ficha do cliente na loja (DROPE Delivery).',
			'item_id'           => 'drope-delivery-customer-waiting',
			'data'              => self::pairs(
				array(
					'Falta confirmar' => 'Este e-mail foi informado num pedido da loja, mas ainda não foi confirmado como sendo do cliente. Fale com a loja pelo telefone usado nos pedidos. Depois que ela confirmar o e-mail na ficha (Clientes, no painel do DROPE Delivery), a exportação traz os dados.',
				)
			),
		);
	}

	/** Uma página de pedidos (do telefone da ficha ou ligados a ela), já no formato do WordPress. */
	private static function orders( array $ids, array $keys, int $page ): array {
		$rows = DB::query( 'orders' )
			->where(
				static function ( Query $q ) use ( $ids, $keys ): void {
					$q->whereIn( 'customer_phone_key', $keys );
					$q->whereRaw( 'customer_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')', array(), true );
				}
			)
			->orderBy( 'id' )
			->forPage( $page, self::ORDERS_PER_PAGE )
			->get();
		if ( empty( $rows ) ) {
			return array();
		}

		$orderIds = array_map( static fn ( array $o ): int => (int) $o['id'], $rows );
		$lines    = array();
		foreach ( DB::query( 'order_items' )->whereIn( 'order_id', $orderIds )->orderBy( 'id' )->get() as $item ) {
			$text = (int) $item['quantity'] . '× ' . $item['product_name'];
			if ( '' !== trim( (string) $item['observations'] ) ) {
				$text .= ' (' . trim( (string) $item['observations'] ) . ')';
			}
			$lines[ (int) $item['order_id'] ][] = $text;
		}
		$statuses = DB::query( 'order_statuses' )->pluck( 'name', 'id' );

		$items = array();
		foreach ( $rows as $o ) {
			$id      = (int) $o['id'];
			$items[] = array(
				'group_id'          => 'drope-delivery-orders',
				'group_label'       => 'Pedidos',
				'group_description' => 'Pedidos feitos na loja (DROPE Delivery).',
				'item_id'           => 'drope-delivery-order-' . $id,
				'data'              => self::pairs(
					array(
						'Pedido'                 => '#' . $o['order_number'],
						'Data'                   => self::date( $o['created_at'] ),
						'Tipo'                   => self::TYPE_LABELS[ (string) $o['order_type'] ] ?? (string) $o['order_type'],
						'Situação'               => (string) ( $statuses[ $o['status_id'] ] ?? '' ),
						'Nome'                   => (string) $o['customer_name'],
						'Telefone'               => Phone::format( (string) $o['customer_phone'] ),
						'Endereço de entrega'    => self::addressText( DB::json( $o['address'] ?? null, array() ) ),
						'Itens'                  => implode( '; ', $lines[ $id ] ?? array() ),
						'Observações'            => (string) $o['observations'],
						'Forma de pagamento'     => PaymentMethods::label( (string) $o['payment_method'] ),
						'Total'                  => Money::format( (int) $o['total'] ),
						'Cupom'                  => (string) $o['coupon_code'],
						'Origem da visita'       => self::mapText( DB::json( $o['tracking'] ?? null, array() ) ),
						'Motivo do cancelamento' => (string) $o['cancel_reason'],
					)
				),
			);
		}
		return $items;
	}

	// ── Itens do WordPress ──────────────────────────────────────────────────

	private static function customerItem( array $c ): array {
		return array(
			'group_id'          => 'drope-delivery-customer',
			'group_label'       => 'Cliente da loja',
			'group_description' => 'Ficha do cliente na loja (DROPE Delivery).',
			'item_id'           => 'drope-delivery-customer-' . (int) $c['id'],
			'data'              => self::pairs(
				array(
					'Nome'                 => (string) $c['name'],
					'Telefone'             => Phone::format( (string) $c['phone'] ),
					'E-mail'               => (string) $c['email'],
					'Pedidos'              => (string) (int) $c['orders_count'],
					'Total gasto'          => Money::format( (int) $c['total_spent'] ),
					'Primeiro pedido'      => self::date( $c['first_order_at'] ),
					'Último pedido'        => self::date( $c['last_order_at'] ),
					'Anotações da loja'    => (string) $c['notes'],
					'Cliente desde'        => self::date( $c['created_at'] ),
					'Enviado ao Drope CRM' => self::date( $c['crm_synced_at'] ),
				)
			),
		);
	}

	/** Endereços da ficha, também os que o cliente ou a loja tiraram da lista (ainda guardados). */
	private static function addressItems( array $customerIds ): array {
		$items = array();
		foreach ( DB::query( 'customer_addresses' )->whereIn( 'customer_id', $customerIds )->orderBy( 'id' )->get() as $row ) {
			$a       = Customers::formatAddress( $row );
			$items[] = array(
				'group_id'          => 'drope-delivery-addresses',
				'group_label'       => 'Endereços de entrega',
				'group_description' => 'Endereços guardados na ficha do cliente (DROPE Delivery).',
				'item_id'           => 'drope-delivery-address-' . $a['id'],
				'data'              => self::pairs(
					array(
						'Nome'        => $a['label'],
						'Endereço'    => self::addressText( $a ),
						'Referência'  => (string) $a['reference'],
						'Localização' => null !== $a['lat'] && null !== $a['lng'] ? $a['lat'] . ', ' . $a['lng'] : '',
						'Principal'   => $a['is_default'] ? 'Sim' : 'Não',
						'Removido em' => self::date( $row['deleted_at'] ?? null ),
					)
				),
			);
		}
		return $items;
	}

	/** Quem saiu (ou voltou) das mensagens de promoção. */
	private static function optOutItems( array $keys ): array {
		$items = array();
		foreach ( DB::query( 'marketing_opt_outs' )->whereIn( 'phone_key', $keys )->get() as $row ) {
			$items[] = array(
				'group_id'          => 'drope-delivery-marketing',
				'group_label'       => 'Mensagens de promoção',
				'group_description' => 'Pedido para não receber promoções pelo WhatsApp (DROPE Delivery).',
				'item_id'           => 'drope-delivery-marketing-' . $row['phone_key'],
				'data'              => self::pairs(
					array(
						'Telefone'              => Phone::format( (string) $row['phone'] ),
						'Saiu das promoções em' => self::date( $row['opted_out_at'] ),
						'Voltou em'             => self::date( $row['opted_in_at'] ),
						'Como'                  => (string) $row['source'],
					)
				),
			);
		}
		return $items;
	}

	/** Créditos na loja (cashback, devoluções, créditos dados pela loja) e os movimentos de cada um. */
	private static function walletItems( array $keys ): array {
		$credits = DB::query( 'wallet_credits' )->whereIn( 'customer_phone_key', $keys )->orderBy( 'id' )->get();
		if ( empty( $credits ) ) {
			return array();
		}
		$moves = array();
		$ids   = array_map( static fn ( array $c ): int => (int) $c['id'], $credits );
		foreach ( DB::query( 'wallet_entries' )->whereIn( 'credit_id', $ids )->orderBy( 'id' )->get() as $e ) {
			$moves[ (int) $e['credit_id'] ][] = trim( self::date( $e['created_at'] ) . ' ' . $e['type'] . ' ' . Money::format( (int) $e['amount'] ) . ( '' !== (string) $e['note'] ? ' (' . $e['note'] . ')' : '' ) );
		}

		$items = array();
		foreach ( $credits as $c ) {
			$id      = (int) $c['id'];
			$items[] = array(
				'group_id'          => 'drope-delivery-wallet',
				'group_label'       => 'Créditos na loja',
				'group_description' => 'Créditos do cliente para usar nos pedidos (DROPE Delivery).',
				'item_id'           => 'drope-delivery-wallet-' . $id,
				'data'              => self::pairs(
					array(
						'Origem'     => Origins::label( (string) $c['origin'] ),
						'Valor'      => Money::format( (int) $c['amount'] ),
						'Saldo'      => Money::format( (int) $c['balance'] ),
						'Situação'   => (string) $c['status'],
						'Motivo'     => (string) $c['reason'],
						'Validade'   => self::date( $c['expires_at'] ),
						'Criado em'  => self::date( $c['created_at'] ),
						'Movimentos' => implode( '; ', $moves[ $id ] ?? array() ),
					)
				),
			);
		}
		return $items;
	}

	/** Cupons só deste cliente (prêmios, indicação) e os que ele indicou. */
	private static function couponItems( array $customers ): array {
		$phones = array();
		foreach ( $customers as $c ) {
			$phones[] = (string) $c['phone'];
			$phones[] = Phone::normalize( (string) $c['phone'] );
		}
		$phones = array_values( array_unique( array_filter( $phones ) ) );
		if ( empty( $phones ) ) {
			return array();
		}

		$rows = DB::query( 'coupons' )
			->where(
				static function ( Query $q ) use ( $phones ): void {
					$q->whereIn( 'customer_phone', $phones );
					$q->whereRaw( 'referrer_phone IN (' . implode( ', ', array_map( array( DB::class, 'literal' ), $phones ) ) . ')', array(), true );
				}
			)
			->orderBy( 'id' )
			->get();

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'          => 'drope-delivery-coupons',
				'group_label'       => 'Cupons pessoais',
				'group_description' => 'Cupons feitos para o cliente ou ligados a uma indicação dele (DROPE Delivery).',
				'item_id'           => 'drope-delivery-coupon-' . (int) $row['id'],
				'data'              => self::pairs(
					array(
						'Código'       => (string) $row['code'],
						'Descrição'    => (string) $row['description'],
						'Para'         => Phone::format( (string) $row['customer_phone'] ),
						'Indicado por' => Phone::format( (string) $row['referrer_phone'] ),
						'Válido até'   => (string) $row['valid_until'],
						'Usos'         => (string) (int) $row['usage_count'],
					)
				),
			);
		}
		return $items;
	}

	// ── Texto ───────────────────────────────────────────────────────────────

	/**
	 * Um item do exportador no formato do WordPress. null = sem nenhum dado.
	 *
	 * @param array<string, mixed> $map nome => valor (os vazios ficam de fora)
	 */
	public static function item( string $group, string $label, string $id, array $map, string $description = '' ): ?array {
		$data = self::pairs( $map );
		return empty( $data ) ? null : array(
			'group_id'          => $group,
			'group_label'       => $label,
			'group_description' => $description,
			'item_id'           => $id,
			'data'              => $data,
		);
	}

	/** Pares nome/valor do WordPress, sem os vazios. */
	public static function pairs( array $map ): array {
		$out = array();
		foreach ( $map as $name => $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value ) {
				$out[] = array(
					'name'  => (string) $name,
					'value' => $value,
				);
			}
		}
		return $out;
	}

	/** Data do banco (UTC) no fuso da loja: "17/12/2026 21:30" ('' se vazia). */
	public static function date( $value ): string {
		$date = Date::fromDb( is_string( $value ) ? $value : null );
		return null !== $date ? $date->format( 'd/m/Y H:i' ) : '';
	}

	/** Endereço numa linha (pedido ou ficha: mesmas chaves). */
	private static function addressText( array $a ): string {
		$street = trim( (string) ( $a['street'] ?? '' ) . ', ' . (string) ( $a['number'] ?? '' ), ', ' );
		$city   = trim( (string) ( $a['city'] ?? '' ) . '/' . (string) ( $a['state'] ?? '' ), '/' );
		$cep    = preg_replace( '/\D/', '', (string) ( $a['cep'] ?? '' ) );
		$parts  = array(
			$street,
			(string) ( $a['complement'] ?? '' ),
			(string) ( $a['bairro'] ?? '' ),
			$city,
			8 === strlen( (string) $cep ) ? 'CEP ' . substr( $cep, 0, 5 ) . '-' . substr( $cep, 5 ) : '',
		);
		return implode( ' - ', array_filter( array_map( 'trim', $parts ), static fn ( string $p ): bool => '' !== $p ) );
	}

	/** {"utm_source": "instagram"} → "utm_source: instagram". */
	private static function mapText( $map ): string {
		if ( ! is_array( $map ) ) {
			return '';
		}
		$out = array();
		foreach ( $map as $key => $value ) {
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$out[] = $key . ': ' . $value;
			}
		}
		return implode( '; ', $out );
	}

	/** HTML do texto sugerido (o WordPress mostra o que tem a classe privacy-policy-tutorial só como orientação). */
	private static function policyText(): string {
		return '<p class="privacy-policy-tutorial">O DROPE Delivery guarda no banco de dados deste site o que o cliente informa ao fazer um pedido. Revise o texto abaixo e ajuste ao que a sua loja usa: o DROPE Delivery PRO e as extensões podem guardar outros dados.</p>'
			. '<p><strong class="privacy-policy-tutorial">Texto sugerido: </strong>Quando você faz um pedido no nosso cardápio digital, guardamos o seu nome, o seu telefone (WhatsApp), o endereço de entrega (nos pedidos para entregar), o seu e-mail (quando você informa), as observações, os itens, os valores e a forma de pagamento. Usamos esses dados para preparar, entregar e cobrar o pedido, falar com você sobre ele e mostrar o andamento do pedido.</p>'
			. '<p>Guardamos também uma ficha de cliente com os seus endereços, o número de pedidos e o valor gasto, para preencher os próximos pedidos e para o atendimento. Se você chegou por um link de campanha, guardamos com o pedido de onde veio a visita (por exemplo, utm_source e utm_campaign).</p>'
			. '<p>No seu aparelho, o navegador guarda a sacola, os seus últimos pedidos, o seu nome, telefone, e-mail e endereços (para você não digitar de novo), um código do aparelho e as suas preferências na loja. Isso fica no armazenamento local do navegador (não são cookies) e sai quando você apaga os dados do site no navegador.</p>'
			. '<p><strong>Serviços de terceiros</strong></p>'
			. '<p>Quando você digita o CEP, o nosso servidor consulta o ViaCEP (viacep.com.br) para preencher o endereço: só o CEP é enviado. Se você tocar em "Ver no mapa" no perfil da loja, o mapa é carregado do Google Maps, que recebe o endereço da loja e os dados de qualquer visita ao Google, como o seu IP (<a href="https://policies.google.com/privacy">política de privacidade do Google</a>). Se a loja usa o Drope CRM para mandar as mensagens do pedido pelo WhatsApp, o seu nome, o seu telefone e os dados do pedido (sem o endereço) são enviados a ele (<a href="https://dropecrm.com/politica">política de privacidade do Drope CRM</a>).</p>'
			. '<p><strong>Por quanto tempo guardamos</strong></p>'
			. '<p>Os pedidos ficam guardados enquanto forem necessários para o atendimento, a contabilidade e as obrigações legais da loja. Se você pediu para não receber promoções, guardamos esse pedido para respeitá-lo.</p>'
			. '<p><strong>Seus direitos</strong></p>'
			. '<p>Você pode pedir uma cópia dos seus dados ou que eles sejam corrigidos ou apagados: fale com a loja pelo WhatsApp ou pelo e-mail de contato e diga o telefone que você usa nos pedidos. Quando você pede para apagar, saem a sua ficha de cliente, os seus endereços e, dos pedidos, o seu nome, telefone, endereço e observações. Pedido em andamento é terminado antes.</p>'
			. '<p>O que fica guardado depois disso:</p>'
			. '<ul><li>os pedidos sem os seus dados (itens, valores, datas e forma de pagamento), para a contabilidade e as obrigações legais da loja;</li>'
			. '<li>o saldo que você ainda tiver na loja, porque o dinheiro é seu: ele continua ligado ao seu telefone até ser usado ou vencer;</li>'
			. '<li>o seu pedido para não receber promoções, se você fez um, para continuarmos respeitando.</li></ul>';
	}
}
