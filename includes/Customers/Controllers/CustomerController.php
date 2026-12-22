<?php
/**
 * Clientes no painel (porte do Owner\CustomerController do SaaS): lista com
 * busca, filtros e ordenação; ficha com histórico de pedidos e endereços;
 * edição de nome, telefone e observações; ficha rápida do gestor de pedidos.
 *
 * Saldo e cashback vêm das extensões de fidelização (Cashback, Roleta,
 * Raspadinha, Indicação, VIP), pelos filtros abaixo.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Customers\Controllers;

use DropeDelivery\Analytics\StoreAnalytics;
use DropeDelivery\Core\Capabilities;
use DropeDelivery\Customers\CustomerExport;
use DropeDelivery\Customers\Customers;
use DropeDelivery\Customers\Listing;
use DropeDelivery\Customers\Stats;
use DropeDelivery\Database\DB;
use DropeDelivery\Orders\PaymentMethods;
use DropeDelivery\Http\Panel\HttpException;
use DropeDelivery\Http\Panel\Request;
use DropeDelivery\Http\Panel\Response;
use DropeDelivery\Support\Date;
use DropeDelivery\Support\Phone;
use DropeDelivery\Support\Str;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class CustomerController {

	/** Nomes curtos das formas do núcleo na ficha (os mesmos do SaaS); as de extensões vêm de PaymentMethods::label(). */
	private const PAYMENT_LABELS = array(
		'pix'              => 'PIX',
		'credit_card'      => 'Crédito',
		'debit_card'       => 'Débito',
		'cash'             => 'Dinheiro',
		'card_on_delivery' => 'Cartão (entrega)',
		'pix_on_delivery'  => 'Pix (entrega)',
		'store_credit'     => 'Crédito da loja',
	);

	private const ORDERS_PER_PAGE = 15;

	// ── Lista ───────────────────────────────────────────────────────────────

	public function index( Request $request ): Response {
		$filters = Listing::filters( $request->all() );

		$customers = Listing::sorted( Listing::query( $filters ), $filters )
			->select( 'c.*' )
			->paginate( Listing::PER_PAGE, $request->page(), array( Listing::class, 'row' ) );

		/**
		 * Linhas da lista de clientes (a extensão Cashback preenche cashback_balance aqui, numa consulta só).
		 *
		 * @param array $rows
		 */
		$customers['data'] = array_values( (array) apply_filters( 'drope_delivery_customers_rows', $customers['data'] ) );

		$global = DB::query( 'customers' )
			->where( 'orders_count', '>', 0 )
			->selectRaw( 'COUNT(*) AS customers' )
			->selectRaw( 'COALESCE(SUM(orders_count), 0) AS orders' )
			->selectRaw( 'COALESCE(SUM(total_spent), 0) AS revenue' )
			->first();

		return Response::page(
			'Owner/Customers/Index',
			array(
				'customers'   => $customers,
				'globalStats' => array(
					'total_customers' => (int) ( $global['customers'] ?? 0 ),
					'total_orders'    => (int) ( $global['orders'] ?? 0 ),
					'total_revenue'   => (int) ( $global['revenue'] ?? 0 ),
					// Pedidos válidos (sem cancelados): a base do ticket médio.
					'paid_orders'     => (int) ( $global['orders'] ?? 0 ),
				),
				'segments'    => Listing::segmentCounts( $filters ),
				'filters'     => $filters,
				'export_url'  => CustomerExport::url(),
			)
		);
	}

	/** Endereço antigo do SaaS (/customers/detail?phone=...): leva à ficha. */
	public function detail( Request $request ): Response {
		$id = self::idByPhone( (string) $request->query( 'phone', '' ) );
		if ( $id <= 0 ) {
			throw HttpException::notFound( 'Cliente não encontrado.' );
		}
		return Response::redirect( '/dashboard/customers/' . $id );
	}

	// ── Ficha ───────────────────────────────────────────────────────────────

	public function show( Request $request, string $customer ): Response {
		$row = Customers::findOrFail( (int) $customer );
		$key = (string) $row['phone_key'];

		// Números conferidos na hora (e corrigidos, se algum aviso de pedido se perdeu).
		$stats = Stats::compute( $key );
		if ( $stats['orders_count'] !== (int) $row['orders_count'] || $stats['total_spent'] !== (int) $row['total_spent'] || $stats['last_order_at'] !== ( $row['last_order_at'] ?: null ) ) {
			$fresh = Stats::refresh( $key );
			if ( null !== $fresh ) {
				$stats = array_intersect_key( $fresh, $stats );
			}
		}

		$orders    = $stats['orders_count'];
		$spent     = $stats['total_spent'];
		$monthFrom = Date::now()->modify( 'first day of this month' )->setTime( 0, 0, 0 );
		$month     = ( new StoreAnalytics() )->sales( $monthFrom )
			->where( 'o.customer_phone_key', $key )
			->selectRaw( 'COUNT(*) AS n' )
			->selectRaw( 'COALESCE(SUM(o.total), 0) AS revenue' )
			->first();

		$favourite = self::favourites( $key, 1 );
		$payment   = self::favouritePayment( $key );

		$customerData = array(
			'id'                   => (int) $row['id'],
			'phone'                => (string) $row['phone'],
			'name'                 => '' !== (string) $row['name'] ? (string) $row['name'] : 'Cliente',
			'email'                => ! empty( $row['email'] ) ? (string) $row['email'] : null,
			'email_confirmed'      => ! empty( $row['email'] ) && ! empty( $row['email_confirmed'] ),
			'notes'                => ! empty( $row['notes'] ) ? (string) $row['notes'] : null,
			'total_orders'         => $orders,
			'paid_orders'          => self::paidCount( $key ),
			'cancelled_orders'     => self::cancelledCount( $key ),
			'total_spent'          => $spent,
			'avg_ticket'           => $orders > 0 ? (int) round( $spent / $orders ) : 0,
			'first_order_at'       => Date::iso( $stats['first_order_at'] ),
			'last_order_at'        => Date::iso( $stats['last_order_at'] ),
			'month_orders'         => (int) ( $month['n'] ?? 0 ),
			'month_revenue'        => (int) ( $month['revenue'] ?? 0 ),
			'favourite_product'    => $favourite[0]['name'] ?? null,
			'favourite_payment'    => null !== $payment ? ( self::PAYMENT_LABELS[ $payment ] ?? PaymentMethods::label( $payment ) ) : null,
			'avg_frequency_days'   => self::frequency( $orders, $stats['first_order_at'], $stats['last_order_at'] ),
			// Saldo e cashback: extensões de fidelização (filtro abaixo).
			'cashback_balance'     => 0,
			'cashback_percentage'  => 0,
			'cashback_expiry_days' => 0,
			'credit_balance'       => 0,
			'created_at'           => Date::iso( $row['created_at'] ),
		);

		/**
		 * Ficha do cliente no painel (as extensões completam saldo e cashback).
		 *
		 * @param array $customer
		 * @param array $row      linha do banco
		 */
		$customerData = (array) apply_filters( 'drope_delivery_customer_profile', $customerData, $row );

		/**
		 * Movimentos de saldo do cliente para o slot customer.wallet (extensões de fidelização).
		 *
		 * @param array $credits
		 * @param array $row     linha do banco
		 */
		$credits = array_values( (array) apply_filters( 'drope_delivery_customer_credits', array(), $row ) );

		return Response::page(
			'Owner/Customers/Show',
			array(
				'customer'  => $customerData,
				'addresses' => Customers::addresses( (int) $row['id'] ),
				'orders'    => self::orders( $key, $request->page() ),
				'credits'   => $credits,
			)
		);
	}

	/**
	 * Ficha rápida (gaveta do gestor de pedidos): JSON enxuto, como no SaaS.
	 * Atendentes (drope_orders) também abrem.
	 */
	public function summary( Request $request ): Response {
		$phone = trim( (string) $request->query( 'phone', '' ) );
		$key   = mb_strlen( $phone ) <= 32 ? Phone::key( $phone ) : '';
		if ( '' === $key ) {
			throw HttpException::notFound( 'Cliente não encontrado.' );
		}

		$all = DB::query( 'orders', 'o' )
			->leftJoin( 'order_statuses', 'st', 'st.id', '=', 'o.status_id' )
			->where( 'o.customer_phone_key', $key )
			->whereNull( 'o.deleted_at' )
			->whereNull( 'o.merged_into_id' )
			->selectRaw( 'COUNT(*) AS total' )
			->selectRaw( 'COALESCE(SUM(o.cancelled_at IS NOT NULL OR st.is_cancellation = 1), 0) AS cancelled' )
			->first();
		if ( (int) ( $all['total'] ?? 0 ) === 0 ) {
			throw HttpException::notFound( 'Cliente não encontrado.' );
		}

		$stats    = Stats::compute( $key );
		$customer = DB::query( 'customers' )->where( 'phone_key', $key )->first();
		$recent   = DB::query( 'orders', 'o' )
			->leftJoin( 'order_statuses', 'st', 'st.id', '=', 'o.status_id' )
			->select( 'o.id', 'o.order_number', 'o.order_type', 'o.total', 'o.payment_status', 'o.customer_name', 'o.created_at' )
			->selectRaw( 'st.name AS status_name, st.color AS status_color' )
			->where( 'o.customer_phone_key', $key )
			->whereNull( 'o.deleted_at' )
			->whereNull( 'o.merged_into_id' )
			->orderBy( 'o.created_at', 'desc' )
			->orderBy( 'o.id', 'desc' )
			->limit( 6 )
			->get();

		$name = null !== $customer && '' !== (string) $customer['name'] ? (string) $customer['name'] : (string) ( $recent[0]['customer_name'] ?? '' );
		$n    = $stats['orders_count'];
		$id   = null !== $customer ? (int) $customer['id'] : 0;
		$pay  = self::favouritePayment( $key );

		return Response::json(
			array(
				'id'                      => $id ?: null,
				'detail_url'              => $id > 0 && current_user_can( Capabilities::MANAGE ) ? '/dashboard/customers/' . $id : null,
				'phone'                   => null !== $customer ? (string) $customer['phone'] : $phone,
				'name'                    => '' !== $name ? $name : 'Cliente',
				'total_orders'            => (int) $all['total'],
				'cancelled_orders'        => (int) $all['cancelled'],
				'paid_orders'             => self::paidCount( $key ),
				'total_spent'             => $stats['total_spent'],
				'avg_ticket'              => $n > 0 ? (int) round( $stats['total_spent'] / $n ) : 0,
				'first_order_at'          => Date::iso( $stats['first_order_at'] ),
				'last_order_at'           => Date::iso( $stats['last_order_at'] ),
				'avg_frequency_days'      => self::frequency( $n, $stats['first_order_at'], $stats['last_order_at'] ),
				'favourite_payment'       => $pay,
				// Nome da forma para a tela (com o das formas de extensões).
				'favourite_payment_label' => null !== $pay ? PaymentMethods::label( $pay ) : null,
				/** Saldo do cliente, em centavos (extensões de fidelização; filtro: saldo, phone_key). */
				'credit_balance'          => (int) apply_filters( 'drope_delivery_customer_credit_balance', 0, $key ),
				'favourites'              => self::favourites( $key, 3 ),
				'addresses'               => $id > 0 ? array_map(
					static fn ( array $a ): array => array_intersect_key( $a, array_flip( array( 'id', 'label', 'street', 'number', 'complement', 'bairro', 'city', 'is_default' ) ) ),
					Customers::addresses( $id, 3 )
				) : array(),
				'recent_orders'           => array_map(
					static fn ( array $o ): array => array(
						'id'             => (int) $o['id'],
						'order_number'   => (string) $o['order_number'],
						'order_type'     => (string) $o['order_type'],
						'total'          => (int) $o['total'],
						'payment_status' => (string) $o['payment_status'],
						'status'         => null !== $o['status_name'] ? array(
							'name'  => (string) $o['status_name'],
							'color' => (string) $o['status_color'],
						) : null,
						'created_at'     => Date::iso( $o['created_at'] ),
					),
					$recent
				),
			)
		);
	}

	// ── Edição ──────────────────────────────────────────────────────────────

	/** Nome, e-mail, observações e telefone (cada um opcional). */
	public function update( Request $request, string $customer ): Response {
		$row  = Customers::findOrFail( (int) $customer );
		$id   = (int) $row['id'];
		$data = $request->validate(
			array(
				'name'  => 'sometimes|string|min:2|max:120',
				'email' => 'sometimes|nullable|email|max:190',
				'email_confirmed' => 'sometimes|boolean',
				'notes' => 'sometimes|nullable|text|max:' . Customers::NOTES_MAX,
				'phone' => 'sometimes|string|max:30',
			),
			array(
				'name'  => 'O nome',
				'phone' => 'O telefone',
			)
		);

		$update = array();
		if ( array_key_exists( 'name', $data ) ) {
			$update['name']        = Str::clean( $data['name'], 120 );
			$update['name_locked'] = 1; // pedidos novos não trocam mais o nome que o lojista escolheu.
		}
		if ( array_key_exists( 'email', $data ) ) {
			$update['email']           = $data['email'] ?: null;
			$update['email_confirmed'] = $data['email'] ? 1 : 0; // a equipe digitou: é o e-mail do cliente.
		} elseif ( ! empty( $data['email_confirmed'] ) && ! empty( $row['email'] ) ) {
			$update['email_confirmed'] = 1;
		}
		if ( array_key_exists( 'notes', $data ) ) {
			$update['notes'] = null !== $data['notes'] && '' !== $data['notes'] ? $data['notes'] : null;
		}
		if ( ! empty( $update ) ) {
			$update['updated_at'] = DB::now();
			DB::query( 'customers' )->where( 'id', $id )->update( $update );
		}

		$message = 'Cliente atualizado.';
		if ( array_key_exists( 'phone', $data ) && '' !== trim( (string) $data['phone'] ) && Phone::key( $data['phone'] ) !== (string) $row['phone_key'] ) {
			$result  = Customers::changePhone( $id, (string) $data['phone'] );
			$message = sprintf( 'Telefone atualizado em %d pedido(s).', $result['orders'] );
			if ( null !== $result['merged'] ) {
				$message .= ' O cadastro que já existia com este número foi juntado a este.';
			}
		} elseif ( array_key_exists( 'phone', $data ) && '' === trim( (string) $data['phone'] ) ) {
			throw new ValidationException( array( 'phone' => 'Informe um telefone válido com DDD.' ) );
		}

		/**
		 * Cliente editado no painel.
		 *
		 * @param int $customerId
		 */
		do_action( 'drope_delivery_customer_saved', $id );

		return Response::back()->with( 'success', $message );
	}

	public function destroyAddress( Request $request, string $address ): Response {
		$row = DB::query( 'customer_addresses' )->where( 'id', (int) $address )->whereNull( 'deleted_at' )->first();
		if ( null === $row ) {
			throw HttpException::notFound( 'Endereço não encontrado. Ele pode já ter sido removido.' );
		}

		Customers::removeAddress( $row );

		return Response::back()->with( 'success', 'Endereço removido.' );
	}

	// ── Internos ────────────────────────────────────────────────────────────

	private static function idByPhone( string $phone ): int {
		$phone = trim( $phone );
		if ( '' === $phone || mb_strlen( $phone ) > 32 ) {
			return 0;
		}
		$key = Phone::key( $phone );
		if ( '' === $key ) {
			return 0;
		}
		$id = (int) DB::query( 'customers' )->where( 'phone_key', $key )->value( 'id' );
		if ( $id <= 0 ) {
			// Só existe nos pedidos (pedido antigo): cria o cadastro agora.
			$fresh = Stats::refresh( $key );
			$id    = (int) ( $fresh['id'] ?? 0 );
		}
		return $id;
	}

	/** Pedidos do cliente (todos, inclusive cancelados), do mais novo ao mais antigo. */
	private static function orders( string $key, int $page ): array {
		$orders = DB::query( 'orders', 'o' )
			->leftJoin( 'order_statuses', 'st', 'st.id', '=', 'o.status_id' )
			->select( 'o.id', 'o.order_number', 'o.order_type', 'o.subtotal', 'o.delivery_fee', 'o.discount', 'o.total', 'o.payment_method', 'o.payment_status', 'o.cashback_credited', 'o.cancelled_at', 'o.created_at' )
			->selectRaw( 'st.name AS status_name, st.color AS status_color, st.is_cancellation AS status_cancellation' )
			->where( 'o.customer_phone_key', $key )
			->whereNull( 'o.deleted_at' )
			->whereNull( 'o.merged_into_id' )
			->orderBy( 'o.created_at', 'desc' )
			->orderBy( 'o.id', 'desc' )
			->paginate(
				self::ORDERS_PER_PAGE,
				$page,
				static fn ( array $o ): array => array(
					'id'                   => (int) $o['id'],
					'order_number'         => (string) $o['order_number'],
					'order_type'           => (string) $o['order_type'],
					'subtotal'             => (int) $o['subtotal'],
					'delivery_fee'         => (int) $o['delivery_fee'],
					'discount'             => (int) $o['discount'],
					'total'                => (int) $o['total'],
					'payment_method'       => (string) $o['payment_method'],
					'payment_method_label' => PaymentMethods::label( (string) $o['payment_method'] ),
					'payment_status'       => (string) $o['payment_status'],
					'cancelled'            => ! empty( $o['cancelled_at'] ) || ! empty( $o['status_cancellation'] ),
					'cashback_credited'    => ! empty( $o['cashback_credited'] ),
					'cashback_amount'      => 0,
					'cashback_expires'     => null,
					'status'               => null !== $o['status_name'] ? array(
						'name'  => (string) $o['status_name'],
						'color' => (string) $o['status_color'],
					) : null,
					'created_at'           => Date::iso( $o['created_at'] ),
				)
			);

		/**
		 * Pedidos da página na ficha do cliente (a extensão Cashback preenche cashback_amount e cashback_expires, numa consulta só).
		 *
		 * @param array  $rows
		 * @param string $key  phone_key do cliente
		 */
		$orders['data'] = array_values( (array) apply_filters( 'drope_delivery_customer_orders', $orders['data'], $key ) );
		return $orders;
	}

	/** Produtos que o cliente mais pede (quantidade, só pedidos válidos, sem taxas extras). */
	private static function favourites( string $key, int $limit ): array {
		$rows = ( new StoreAnalytics() )->sales()
			->join( 'order_items', 'oi', 'oi.order_id', '=', 'o.id' )
			->where( 'o.customer_phone_key', $key )
			->where( 'oi.is_extra_fee', 0 )
			->selectRaw( 'oi.product_name AS name, SUM(oi.quantity) AS qty' )
			->groupBy( 'oi.product_name' )
			->orderByRaw( 'qty DESC, name ASC' )
			->limit( $limit )
			->get();

		return array_map(
			static fn ( array $r ): array => array(
				'name' => (string) $r['name'],
				'qty'  => (int) $r['qty'],
			),
			$rows
		);
	}

	/** Forma de pagamento mais usada (chave: pix, cash...). */
	private static function favouritePayment( string $key ): ?string {
		$row = ( new StoreAnalytics() )->sales()
			->where( 'o.customer_phone_key', $key )
			->where( 'o.payment_method', '!=', '' )
			->selectRaw( 'o.payment_method AS method, COUNT(*) AS n' )
			->groupBy( 'o.payment_method' )
			->orderByRaw( 'n DESC, method ASC' )
			->first();
		return null !== $row ? (string) $row['method'] : null;
	}

	private static function paidCount( string $key ): int {
		return ( new StoreAnalytics() )->sales()
			->where( 'o.customer_phone_key', $key )
			->where( 'o.payment_status', 'paid' )
			->count();
	}

	private static function cancelledCount( string $key ): int {
		return DB::query( 'orders', 'o' )
			->leftJoin( 'order_statuses', 'st', 'st.id', '=', 'o.status_id' )
			->where( 'o.customer_phone_key', $key )
			->whereNull( 'o.deleted_at' )
			->whereNull( 'o.merged_into_id' )
			->whereRaw( 'o.cancelled_at IS NOT NULL OR st.is_cancellation = 1' )
			->count();
	}

	/** Dias, em média, entre um pedido e outro: (último − primeiro) / (pedidos − 1). */
	private static function frequency( int $orders, ?string $first, ?string $last ): ?float {
		if ( $orders < 2 || null === $first || null === $last ) {
			return null;
		}
		$seconds = strtotime( $last . ' UTC' ) - strtotime( $first . ' UTC' );
		return round( max( 0, $seconds ) / DAY_IN_SECONDS / ( $orders - 1 ), 1 );
	}
}
