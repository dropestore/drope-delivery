<?php
/**
 * Importador do 2.x › pedidos antigos (opcional), como HISTÓRICO.
 *
 * Entram pelo OrderService::import(): fechados (Finalizado ou Cancelado),
 * com source = 'import' e sem disparar nenhum gancho — nada de "pedido
 * novo", WhatsApp, impressão ou webhook. Rascunhos do checkout ("started")
 * não são pedidos e ficam de fora. Os números novos seguem a ordem dos
 * antigos (do mais velho para o mais novo); o número do 2.x fica em
 * meta.import.legacy_number e no histórico do pedido.
 *
 * Exceção: pedido em andamento no 2.x feito nas últimas 24 h (OPEN_HOURS)
 * entra ABERTO, na etapa equivalente (openStage), para a loja terminar de
 * atender no painel. Também sem gancho na hora de gravar; o painel e a
 * página do pedido ficam sabendo pelo Pulse, sem o toque de pedido novo.
 *
 * Depois dos pedidos, Customers\Stats recalcula os números de cada cliente.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

use DropeDelivery\Customers\Stats;
use DropeDelivery\Database\DB;
use DropeDelivery\Orders\Orders;
use DropeDelivery\Orders\OrderService;
use DropeDelivery\Orders\Statuses;
use DropeDelivery\Realtime\Pulse;

defined( 'ABSPATH' ) || exit;

final class OrderStep {

	private const BATCH = 25;

	/** Status do 2.x → nome que o lojista via (pt-BR do 2.x). */
	public const STATUS_LABELS = array(
		'new'         => 'Novo',
		'confirmed'   => 'Confirmado',
		'done'        => 'Pronto',
		'waiting'     => 'Aguardando',
		'in-delivery' => 'Em entrega',
		'finished'    => 'Finalizado',
		'canceled'    => 'Cancelado',
		'refund'      => 'Reembolsado',
	);

	/** Prefixo da chave de idempotência dos pedidos importados. */
	public const KEY_PREFIX = 'import-2x-';

	/** Pedido em andamento feito há até tantas horas entra aberto (os outros, fechados). */
	public const OPEN_HOURS = 24;

	public static function run( array &$run, float $deadline ): bool {
		$done   = Statuses::completed();
		$cancel = Statuses::cancellation();
		if ( null === $done || null === $cancel ) {
			throw new Problem( 'Para importar pedidos, a loja precisa das etapas “Finalizado” e “Cancelado” (Configurações › Etapas do pedido).' );
		}

		while ( microtime( true ) < $deadline ) {
			$posts = Source::posts( Source::ORDER, (int) $run['cursor'], self::BATCH, Source::PLACED );
			if ( empty( $posts ) ) {
				return true;
			}
			Source::prime( array_column( $posts, 'ID' ) );

			foreach ( $posts as $post ) {
				self::order( $post, (string) $run['id'], $done, $cancel );
				$run['cursor'] = (int) $post['ID'];
				Runner::tick( $run );
				wp_cache_delete( (int) $post['ID'], 'post_meta' );
			}

			Runner::save( $run );
			if ( count( $posts ) < self::BATCH ) {
				return true;
			}
		}
		return false;
	}

	private static function order( array $post, string $runId, array $done, array $cancel ): void {
		$legacy = (string) $post['ID'];
		if ( null !== Map::get( 'order', $legacy ) ) {
			return;
		}

		$meta = Source::meta( (int) $post['ID'] );
		$old  = (string) ( $meta['order_status'] ?? '' );
		if ( 'started' === $old ) {
			return; // rascunho do checkout: nunca foi pedido.
		}

		$notes     = array();
		$createdAt = Parse::orderDate( $meta['order_date'] ?? '', (string) $post['post_date_gmt'], (string) $post['post_date'] );
		$cancelled = in_array( $old, array( 'canceled', 'refund' ), true );

		[ $phone, $key ] = Parse::phone( $meta['customer_phone'] ?? '' );
		if ( strlen( $key ) < 8 ) {
			$key = ''; // telefone que não é telefone ("123"): o pedido fica sem cliente, como no passo dos clientes.
		}
		$customerId = null;
		if ( '' !== $key ) {
			$customerId = Map::newId( 'customer', $key );
			if ( null === $customerId ) {
				$found      = DB::query( 'customers' )->where( 'phone_key', $key )->value( 'id' );
				$customerId = null !== $found ? (int) $found : null;
			}
		}

		$ship = (string) ( $meta['order_ship_method'] ?? '' );
		$type = array(
			'delivery'       => 'delivery',
			'take-away'      => 'pickup',
			'order-in-store' => 'dine_in',
		)[ $ship ] ?? ( null !== Parse::address( $meta ) ? 'delivery' : 'pickup' );

		// Em andamento no 2.x e feito nas últimas 24 h: entra aberto, na etapa equivalente.
		$stage  = ! $cancelled && in_array( $old, Source::OPEN_STATUSES, true ) && self::recent( $meta, $post ) ? self::openStage( $old, $type ) : null;
		$open   = null !== $stage;
		$status = $cancelled ? $cancel : ( $open ? $stage : $done );
		if ( $open ) {
			$notes[] = sprintf( 'Estava em andamento no 2.x (“%s”): entrou aberto, em “%s”, para a loja terminar de atender.', self::STATUS_LABELS[ $old ] ?? $old, $stage['name'] );
		}

		$items    = self::items( $meta );
		$itemsSum = array_sum( array_column( $items, 'total' ) );
		$fee      = 'delivery' === $type ? max( 0, Parse::storedMoney( $meta['order_delivery_price'] ?? '' ) ) : 0;
		$subtotal = $itemsSum > 0 ? $itemsSum : max( 0, Parse::storedMoney( $meta['order_subtotal'] ?? '' ) );
		$total    = max( 0, Parse::storedMoney( $meta['order_total'] ?? '' ) );
		if ( $total <= 0 ) {
			$total = $subtotal + $fee;
		}

		if ( empty( $items ) ) {
			$items[] = array(
				'product_id'   => null,
				'product_name' => 'Itens do pedido (2.x)',
				'price'        => $subtotal,
				'quantity'     => 1,
				'total'        => $subtotal,
				'extras'       => array(),
				'observations' => null,
			);
			$notes[] = 'O 2.x não guardou os itens deste pedido.';
		}

		$coupon         = mb_strtoupper( Parse::line( $meta['order_coupon'] ?? '', 60 ) );
		$discount       = 0;
		$couponDiscount = 0;
		$gap            = $subtotal + $fee - $total;
		if ( $gap > 0 ) {
			// discount é o desconto TODO do pedido (como num pedido novo): com cupom, o cupom é parte dele.
			$discount = $gap;
			if ( '' !== $coupon ) {
				$couponDiscount = $gap;
			}
		} elseif ( $gap < 0 ) {
			$subtotal = max( 0, $total - $fee );
			$notes[]  = 'Subtotal ajustado para bater com o total do 2.x.';
		}

		$payType  = (string) ( $meta['order_payment_type'] ?? '' );
		$payText  = Parse::line( $meta['order_payment_method'] ?? '', 60 );
		$change   = Parse::storedMoney( $meta['order_change'] ?? '' );
		$method   = self::paymentMethod( $payType, $payText, $change > 0 );
		$oldPay   = (string) ( $meta['order_payment_status'] ?? '' );
		$payState = OrderService::PAYMENT_PAID;
		if ( $cancelled ) {
			if ( 'refund' === $old ) {
				$payState = OrderService::PAYMENT_REFUNDED;
			} elseif ( 'paid' === $oldPay ) {
				$payState = OrderService::PAYMENT_PAID;
			} elseif ( 'failed' === $oldPay ) {
				$payState = OrderService::PAYMENT_FAILED;
			} else {
				$payState = OrderService::PAYMENT_PENDING;
			}
		} elseif ( $open && 'paid' !== $oldPay ) {
			$payState = OrderService::PAYMENT_PENDING; // em andamento: pago só se o 2.x já marcou; senão, a receber.
		}

		$table        = Parse::line( $meta['order_table'] ?? '', 40 );
		$observations = '' !== $table ? 'Mesa ' . $table : null;

		$order = array(
			'idempotency_key'    => self::KEY_PREFIX . $legacy,
			'status_id'          => (int) $status['id'],
			'customer_id'        => $customerId,
			'customer_name'      => Parse::line( $meta['order_customer_name'] ?? '', 120 ),
			'customer_phone'     => substr( $phone, 0, 20 ),
			'customer_phone_key' => $key,
			'order_type'         => $type,
			'subtotal'           => $subtotal,
			'delivery_fee'       => $fee,
			'discount'           => $discount,
			'coupon_discount'    => $couponDiscount,
			'total'              => $total,
			'troco_amount'       => 'cash' === $method && $change > 0 ? $change : null,
			'payment_method'     => mb_substr( $method, 0, 30 ),
			'payment_status'     => $payState,
			'paid_at'            => OrderService::PAYMENT_PAID === $payState ? $createdAt : null,
			'observations'       => $observations,
			'address'            => 'delivery' === $type ? Parse::address( $meta ) : null,
			'coupon_code'        => '' !== $coupon ? $coupon : null,
			'cancel_reason'      => $cancelled ? ( 'refund' === $old ? 'Reembolsado no 2.x' : 'Cancelado no 2.x' ) : null,
			'created_at'         => $createdAt,
			'meta'               => array(
				'import' => array(
					'source'                => '2.x',
					'legacy_id'             => (int) $legacy,
					'legacy_number'         => (int) $legacy,
					'legacy_status'         => $old,
					'legacy_payment_type'   => $payType,
					'legacy_payment_method' => $payText,
					'legacy_payment_status' => $oldPay,
					'table'                 => '' !== $table ? $table : null,
				),
			),
		);
		if ( '' === $order['customer_name'] ) {
			$order['customer_name'] = 'Cliente';
		}

		$history = array(
			array(
				'notes' => sprintf( 'Importado do DROPE Delivery 2.x: pedido nº %s, status “%s”.', $legacy, self::STATUS_LABELS[ $old ] ?? ( '' !== $old ? $old : 'sem status' ) )
					. ( $open ? sprintf( ' Entrou aberto, em “%s”, para terminar o atendimento.', $stage['name'] ) : '' ),
			),
		);

		try {
			$saved = DB::transaction(
				static function () use ( $order, $items, $history, $meta, $createdAt, $legacy, $runId, $notes, $open ): array {
					$result = OrderService::import( $order, $items, $history, self::events( $meta, $createdAt ), $open );
					$data   = null;
					if ( $open ) {
						// Marca para o Desfazer: o pedido aberto que a loja já mexeu no 3.0 fica (undo()).
						$data = array(
							'open'       => true,
							'updated_at' => (string) DB::query( 'orders' )->where( 'id', $result['id'] )->value( 'updated_at' ),
						);
					}
					// Já existia (a mesma chave, de uma importação desfeita que deixou o pedido): só liga.
					Map::put( 'order', $legacy, $result['id'], $result['created'], implode( ' ', $notes ), $data, $runId );
					return $result;
				}
			);
		} catch ( \InvalidArgumentException $e ) {
			Map::skip( 'order', $legacy, sprintf( 'Pedido nº %s: %s', $legacy, $e->getMessage() ), $runId );
			return;
		}

		if ( $open && ! empty( $saved['created'] ) ) {
			self::announce( (int) $saved['id'] );
		}
	}

	/**
	 * Feito nas últimas OPEN_HOURS? Pela data do pedido no 2.x (order_date) e
	 * pela data do post: as que existirem precisam concordar. Sem nenhuma
	 * data legível, não: uma data quebrada nunca reabre um pedido velho.
	 */
	private static function recent( array $meta, array $post ): bool {
		$since = time() - self::OPEN_HOURS * HOUR_IN_SECONDS;
		$dates = array();

		$local = Parse::localDate( $meta['order_date'] ?? '' );
		if ( null !== $local ) {
			$dates[] = $local->getTimestamp();
		}
		$gmt = (string) ( $post['post_date_gmt'] ?? '' );
		if ( '' !== $gmt && ! str_starts_with( $gmt, '0000' ) ) {
			$at = strtotime( $gmt . ' UTC' );
			if ( false !== $at ) {
				$dates[] = $at;
			}
		}

		return ! empty( $dates ) && min( $dates ) >= $since;
	}

	/**
	 * Etapa do 3.0 para um pedido em andamento do 2.x (docs/importar-2x.md):
	 *
	 *   new (Novo)                      → Novo (a etapa inicial)
	 *   confirmed (Confirmado)          → Confirmado
	 *   done (Pronto), waiting (pronto,
	 *   esperando o entregador)         → entrega: Confirmado (ainda na loja; o próximo passo é Em entrega)
	 *                                     retirada e no local: Aguardando retirada
	 *   in-delivery (Em entrega)        → entrega: Em entrega; retirada e no local: Aguardando retirada
	 *
	 * Pelo papel (role) das etapas do sistema. Se a loja mudou as etapas (PRO),
	 * a mais parecida: Em entrega → a etapa marcada "em entrega"; Aguardando
	 * retirada → uma etapa de retirada; Confirmado → o "Avançar" da etapa
	 * inicial. Nunca uma etapa que encerra o pedido; sem outra, a inicial.
	 * Nenhuma etapa aberta: null (o pedido entra fechado, como os antigos).
	 */
	private static function openStage( string $old, string $type ): ?array {
		$open = array_filter( Statuses::all(), static fn ( array $s ): bool => ! $s['is_terminal'] && ! $s['is_cancellation'] );
		if ( empty( $open ) ) {
			return null;
		}
		$default = Statuses::default();
		$first   = isset( $open[ $default['id'] ] ) ? $default : reset( $open );

		$role = static function ( string $role ) use ( $open ): ?array {
			foreach ( $open as $status ) {
				if ( $role === $status['role'] ) {
					return $status;
				}
			}
			return null;
		};
		$confirmed = static function () use ( $role, $open, $first, $type ): array {
			$found = $role( 'confirmado' );
			if ( null === $found ) {
				$next  = Statuses::next( (int) $first['id'], $type );
				$found = null !== $next && isset( $open[ (int) $next['id'] ] ) ? $next : $first;
			}
			return $found;
		};

		$delivery = 'delivery' === $type;
		switch ( $old ) {
			case 'new':
				return $first;
			case 'confirmed':
				return $confirmed();
			case 'in-delivery':
				if ( $delivery ) {
					$found = $role( 'em-entrega' );
					if ( null === $found ) {
						foreach ( $open as $status ) {
							if ( $status['is_in_delivery'] ) {
								$found = $status;
								break;
							}
						}
					}
					return $found ?? $confirmed();
				}
				// Retirada ou no local "em entrega" no 2.x: já saiu da cozinha.
				return self::pickupStage( $role, $open, $first ) ?? $confirmed();
			default: // done, waiting: pronto.
				return $delivery ? $confirmed() : ( self::pickupStage( $role, $open, $first ) ?? $confirmed() );
		}
	}

	/** "Aguardando retirada" (ou outra etapa aberta de retirada que não seja a inicial). */
	private static function pickupStage( callable $role, array $open, array $first ): ?array {
		$found = $role( 'aguardando-retirada' );
		if ( null !== $found ) {
			return $found;
		}
		foreach ( $open as $status ) {
			if ( $status['id'] !== $first['id'] && Statuses::SCOPE_PICKUP === $status['order_type_scope'] ) {
				return $status;
			}
		}
		return null;
	}

	/** Pedido aberto importado: o painel e a página do pedido ficam sabendo (sem o toque de pedido novo). */
	private static function announce( int $orderId ): void {
		$row = Orders::find( $orderId );
		if ( null === $row ) {
			return;
		}
		Pulse::touch( false );
		Pulse::order( (string) $row['token'], Orders::pulseData( $row ) );
	}

	/**
	 * Itens do pedido no formato do 3.0 (preço da unidade sem adicionais,
	 * total da linha com adicionais, adicionais com quantidade por unidade).
	 */
	private static function items( array $meta ): array {
		$out = array();
		foreach ( Source::orderItems( $meta ) as $item ) {
			$item  = (array) $item;
			$title = Parse::line( $item['product_name'] ?? '', 200 );
			$qty   = Parse::int( $item['quantity'] ?? 0 );
			if ( preg_match( '/^(\d+)\s*x\s+(.+)$/iu', $title, $m ) ) {
				$qty   = $qty > 0 ? $qty : (int) $m[1];
				$title = trim( $m[2] );
			}
			$qty  = max( 1, $qty );
			$name = Parse::line( $item['name'] ?? '', 160 );
			$name = '' !== $name ? $name : ( '' !== $title ? $title : 'Produto' );

			$groups = is_array( $item['extras'] ?? null ) ? ( $item['extras']['groups'] ?? null ) : null;
			$extras = is_array( $groups ) ? self::extrasFromGroups( $groups ) : self::extrasFromText( (string) ( is_scalar( $item['product_extras'] ?? '' ) ? $item['product_extras'] : '' ) );

			$perUnit = 0;
			foreach ( $extras as $extra ) {
				$perUnit += $extra['price'] * max( 1, $extra['quantity'] );
			}

			$unit = self::number( $item['price'] ?? null ) ? Parse::typedMoney( $item['price'] ) : null;
			if ( self::number( $item['total'] ?? null ) ) {
				$line = Parse::typedMoney( $item['total'] );
			} elseif ( isset( $item['product_price'] ) && '' !== trim( (string) $item['product_price'] ) ) {
				$line = Parse::storedMoney( $item['product_price'] );
			} else {
				$line = ( (int) $unit + $perUnit ) * $qty;
			}
			$line = max( 0, $line );
			if ( null === $unit ) {
				$unit = max( 0, intdiv( $line, $qty ) - $perUnit );
			}

			$productId = Parse::int( $item['id'] ?? 0 );
			$note      = Parse::text( $item['note'] ?? ( $item['product_note'] ?? '' ), 500 );

			$out[] = array(
				'product_id'   => $productId > 0 ? Map::newId( 'product', (string) $productId ) : null,
				'product_name' => mb_substr( $name, 0, 160 ),
				'price'        => max( 0, (int) $unit ),
				'quantity'     => $qty,
				'total'        => $line,
				'extras'       => $extras,
				'observations' => '' !== $note ? $note : null,
			);
		}
		return $out;
	}

	/** extras.groups do 2.x → adicionais no formato do 3.0. */
	private static function extrasFromGroups( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$title = Parse::line( $group['group'] ?? '', 120 );
			foreach ( (array) ( $group['items'] ?? array() ) as $extra ) {
				$name = is_array( $extra ) ? Parse::line( $extra['name'] ?? '', 120 ) : '';
				if ( '' === $name ) {
					continue;
				}
				$out[] = array(
					'name'        => $name,
					'price'       => max( 0, Parse::typedMoney( $extra['price'] ?? 0 ) ),
					'quantity'    => max( 1, Parse::int( $extra['quantity'] ?? 1, 1 ) ),
					'option_id'   => null,
					'group_id'    => null,
					'group_title' => $title,
				);
			}
		}
		return $out;
	}

	/** Texto do 2.x ("Borda:\n1x Catupiry\n") → adicionais (preço desconhecido = 0, já está no total da linha). */
	private static function extrasFromText( string $text ): array {
		$out   = array();
		$group = '';
		foreach ( preg_split( '/\r?\n/', wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^(\d+)\s*x\s+(.+)$/iu', $line, $m ) ) {
				$name  = trim( $m[2] );
				$price = 0;
				if ( preg_match( '/^(.*?)\s*[\(\-–]?\s*\+?\s*R\$\s*([\d.,]+)\)?$/u', $name, $p ) ) {
					$name  = trim( $p[1], " \t-–(" );
					$price = Parse::storedMoney( $p[2] );
				}
				$out[] = array(
					'name'        => mb_substr( $name, 0, 120 ),
					'price'       => $price,
					'quantity'    => max( 1, (int) $m[1] ),
					'option_id'   => null,
					'group_id'    => null,
					'group_title' => $group,
				);
			} else {
				$group = mb_substr( rtrim( $line, ':' ), 0, 120 );
			}
		}
		return $out;
	}

	/** Notas do pedido no 2.x (lista {type, note, date}) → eventos do pedido. */
	private static function events( array $meta, string $createdAt ): array {
		$notes = $meta['order_notes'] ?? null;
		if ( ! is_array( $notes ) ) {
			return array();
		}
		$format = (string) get_option( 'date_format', 'd/m/Y' ) . ' - ' . (string) get_option( 'time_format', 'H:i' );
		$events = array();
		foreach ( array_slice( $notes, 0, 50 ) as $note ) {
			if ( ! is_array( $note ) ) {
				continue;
			}
			$text = Parse::line( $note['note'] ?? '', 450 );
			if ( '' === $text ) {
				continue;
			}
			$when     = Parse::localDate( $note['date'] ?? '', array( $format, 'd/m/Y - H:i', 'd/m/Y H:i' ) );
			$events[] = array(
				'action'      => 'note',
				'description' => 'Nota do 2.x: ' . $text,
				'meta'        => array( 'type' => sanitize_key( (string) ( $note['type'] ?? '' ) ) ),
				'created_at'  => null !== $when ? $when->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : $createdAt,
			);
		}
		return $events;
	}

	/**
	 * Forma de pagamento do 2.x (texto livre) → chave do 3.0. O que não tem
	 * chave conhecida fica com o texto do 2.x (o painel mostra o texto).
	 */
	public static function paymentMethod( string $type, string $text, bool $hasChange ): string {
		$n      = remove_accents( mb_strtolower( $text ) );
		$online = 'payment-integration' === $type || (bool) preg_match( '/integracao|mercado\s*pago|online/', $n );

		if ( $online ) {
			if ( str_contains( $n, 'pix' ) ) {
				return 'pix';
			}
			if ( preg_match( '/cart|credit|credito|debito/', $n ) ) {
				return 'credit_card';
			}
			return '' !== $text ? mb_substr( $text, 0, 30 ) : 'Pagamento online';
		}
		if ( preg_match( '/dinheiro|cash|especie/', $n ) ) {
			return 'cash';
		}
		if ( str_contains( $n, 'pix' ) ) {
			return 'pix_on_delivery';
		}
		if ( preg_match( '/cart|credit|credito|debito|vale|refeic|aliment|ticket|sodexo|alelo|pluxee|maquin|\bvr\b|\bva\b/', $n ) ) {
			return 'card_on_delivery';
		}
		if ( '' === $n ) {
			return $hasChange ? 'cash' : 'Não informado';
		}
		return mb_substr( $text, 0, 30 );
	}

	private static function number( $value ): bool {
		return is_int( $value ) || is_float( $value ) || ( is_string( $value ) && '' !== trim( $value ) && is_numeric( trim( $value ) ) );
	}

	// ── Clientes depois dos pedidos ─────────────────────────────────────────

	/** Recalcula os números dos clientes dos pedidos importados. */
	public static function stats( array &$run, float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			$keys = DB::query( 'orders' )
				->select( 'customer_phone_key' )
				->where( 'source', 'import' )
				->where( 'customer_phone_key', '>', (string) $run['cursor'] )
				->groupBy( 'customer_phone_key' )
				->orderBy( 'customer_phone_key' )
				->limit( 100 )
				->pluck( 'customer_phone_key' );

			if ( empty( $keys ) ) {
				return true;
			}
			foreach ( $keys as $key ) {
				$key = (string) $key;
				// Só quem tem cadastro (o passo dos clientes criou ou ligou): sem cadastro, o
				// Stats::refresh criaria um com o gancho de cliente novo.
				if ( DB::query( 'customers' )->where( 'phone_key', $key )->exists() ) {
					Stats::refresh( $key );
				}
				$run['cursor'] = $key;
				Runner::tick( $run );
			}
			Runner::save( $run );
			if ( count( $keys ) < 100 ) {
				return true;
			}
		}
		return false;
	}

	// ── Desfazer ────────────────────────────────────────────────────────────

	/**
	 * Apaga os pedidos importados (em lotes) e recalcula os clientes deles. O
	 * pedido que entrou aberto e que a loja já mexeu no 3.0 (etapa, pagamento,
	 * edição: o updated_at mudou desde a importação) fica, com o motivo.
	 */
	public static function undo( array &$run, float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			$rows = Map::forUndo( 'order', 100 );
			if ( empty( $rows ) ) {
				return true;
			}

			$ids     = array();
			$created = array();
			$opened  = array();
			foreach ( $rows as $row ) {
				if ( Map::DONE === $row['status'] && (int) $row['created'] && null !== $row['new_id'] ) {
					$data = is_string( $row['data'] ?? null ) ? json_decode( $row['data'], true ) : null;
					if ( is_array( $data ) && ! empty( $data['open'] ) ) {
						$opened[ (int) $row['new_id'] ] = array( (string) ( $data['updated_at'] ?? '' ), (string) $row['legacy_id'] );
					} else {
						$ids[] = (int) $row['new_id'];
					}
				}
				$created[] = (int) $row['id'];
			}
			foreach ( self::attended( $opened ) as $orderId => $note ) {
				Runner::kept( $run, $note );
				unset( $opened[ $orderId ] );
			}
			$ids = array_merge( $ids, array_keys( $opened ) );

			$keys = array();
			foreach ( OrderService::purgeImported( $ids ) as $purged ) {
				if ( '' !== $purged['phone_key'] ) {
					$keys[ $purged['phone_key'] ] = true;
				}
			}
			foreach ( array_keys( $keys ) as $key ) {
				Stats::refresh( (string) $key );
			}
			foreach ( $created as $mapId ) {
				Map::delete( $mapId );
				Runner::tick( $run );
			}
			Runner::save( $run );
		}
		return false;
	}

	/**
	 * Dos pedidos que entraram abertos, os que a loja já mexeu no 3.0 (o
	 * updated_at não é mais o da importação). Excluído pela loja não conta:
	 * sai junto.
	 *
	 * @param array<int, array{0: string, 1: string}> $opened id → [updated_at da importação, nº do 2.x]
	 * @return array<int, string> id → nota para "O que ficou"
	 */
	private static function attended( array $opened ): array {
		if ( empty( $opened ) ) {
			return array();
		}
		$rows = DB::query( 'orders' )
			->select( 'id', 'order_number', 'updated_at', 'deleted_at' )
			->whereIn( 'id', array_keys( $opened ) )
			->where( 'source', 'import' )
			->get();

		$out = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( empty( $row['deleted_at'] ) && (string) $row['updated_at'] !== $opened[ $id ][0] ) {
				$out[ $id ] = sprintf( 'Pedido nº %d (nº %s no 2.x): entrou aberto e a loja já mexeu nele no 3.0, continua no painel.', (int) $row['order_number'], $opened[ $id ][1] );
			}
		}
		return $out;
	}
}
