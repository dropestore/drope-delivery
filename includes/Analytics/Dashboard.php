<?php
/**
 * Dados da tela "Início" do painel.
 *
 * today() e live() são leves e sempre frescos; history() e insights() são
 * as análises pesadas, em cache por 10 minutos (e chegam depois da tela, como
 * props adiadas).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Analytics;

use DropeDelivery\Core\Cache;
use DropeDelivery\Core\Modules;
use DropeDelivery\Core\Settings;
use DropeDelivery\Database\DB;
use DropeDelivery\Store\Hours;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	public const WEEKDAYS = array( 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado', 'domingo' );

	private StoreAnalytics $a;

	/** @var array<string, mixed> */
	private array $memo = array();

	public function __construct( ?StoreAnalytics $analytics = null ) {
		$this->a = $analytics ?? new StoreAnalytics();
	}

	// ── Hoje ────────────────────────────────────────────────────────────────

	public function today(): array {
		if ( isset( $this->memo['today'] ) ) {
			return $this->memo['today'];
		}

		$tz    = wp_timezone();
		$now   = new \DateTimeImmutable( 'now', $tz );
		$start = $now->setTime( 0, 0 );
		$end   = $start->modify( '+1 day' );

		$today   = $this->a->totals( $start, $end );
		$compare = $this->a->totals( $start->modify( '-7 days' ), $now->modify( '-7 days' ) );

		$typical = Cache::remember( 'analytics', 'typical:' . $start->format( 'Y-m-d' ) . ':' . $now->format( 'H' ), HOUR_IN_SECONDS, fn () => $this->a->typicalDay( $now, 4 ) );

		$hourly = $this->a->hourly( $start, $end );
		$series = array();
		$acc    = 0;
		$hour   = (int) $now->format( 'G' );
		for ( $h = 0; $h < 24; $h++ ) {
			$acc     += $hourly[ $h ]['revenue'];
			$series[] = array(
				'hour'    => $h,
				'label'   => sprintf( '%02dh', $h ),
				'today'   => $h <= $hour ? $acc : null,
				'typical' => $typical['samples'] > 0 ? $typical['cumulative'][ $h ] : null,
				'orders'  => $hourly[ $h ]['orders'],
			);
		}

		$projection = null;
		$basis      = null;
		if ( $typical['samples'] >= 2 && $typical['total'] > 0 ) {
			$share = ( $typical['cumulative'][ $hour ] ?? 0 ) / $typical['total'];
			if ( $share >= 0.15 && $share < 0.98 ) {
				$projection = (int) round( $today['revenue'] / $share );
				$basis      = 'pace';
			} elseif ( $share < 0.15 ) {
				$projection = max( $today['revenue'], $typical['total'] );
				$basis      = 'typical';
			} else {
				$projection = $today['revenue'];
				$basis      = 'closed';
			}
		}

		return $this->memo['today'] = array(
			'date'             => $start->format( 'Y-m-d' ),
			'now'              => $now->format( DATE_ATOM ),
			'weekday'          => self::WEEKDAYS[ (int) $now->format( 'N' ) - 1 ],
			'totals'           => $today,
			'compare'          => $compare,
			'deltas'           => array(
				'revenue'    => StoreAnalytics::growth( $today['revenue'], $compare['revenue'] ),
				'orders'     => StoreAnalytics::growth( $today['orders'], $compare['orders'] ),
				'avg_ticket' => StoreAnalytics::growth( $today['avg_ticket'], $compare['avg_ticket'] ),
				'customers'  => StoreAnalytics::growth( $today['customers'], $compare['customers'] ),
			),
			'hourly'           => $series,
			'typical_total'    => $typical['samples'] > 0 ? $typical['total'] : null,
			'typical_samples'  => $typical['samples'],
			'projection'       => $projection,
			'projection_basis' => $basis,
		);
	}

	// ── Ao vivo ─────────────────────────────────────────────────────────────

	public function live(): array {
		return $this->memo['live'] ??= array(
			'board'  => $this->a->liveBoard(),
			'recent' => $this->a->recentOrders( 6 ),
		);
	}

	// ── Primeiros passos ────────────────────────────────────────────────────

	public function checklist(): array {
		return ( new SetupChecklist() )->build();
	}

	// ── Avisos do topo ──────────────────────────────────────────────────────

	/**
	 * Avisos do topo do Início, só para quem gerencia a loja (drope_manage):
	 * cartão online pausado por muitas recusas (Payments\CardBreaker) e
	 * tarefas em segundo plano paradas (Jobs\Health). Leves: vão a cada minuto
	 * com "hoje" e "agora na loja".
	 *
	 * @return list<array{key:string, tone:string, title:string, text:string, command:?string, note:?string, action:?array{label:string, href:string}}>
	 */
	public function alerts(): array {
		if ( ! current_user_can( \DropeDelivery\Core\Capabilities::MANAGE ) ) {
			return array();
		}
		$alerts = array();

		$card = class_exists( \DropeDelivery\Payments\CardBreaker::class ) ? \DropeDelivery\Payments\CardBreaker::notice() : null;
		if ( null !== $card ) {
			$alerts[] = array(
				'key'     => 'card_paused',
				'tone'    => 'danger',
				'title'   => 'Cartão online pausado por segurança',
				'text'    => sprintf(
					'%d cartões foram recusados em %d min na sua loja, o que costuma ser alguém testando cartões roubados. O cartão online volta sozinho às %s; Pix e as outras formas de pagamento continuam. Se foi movimento normal da loja, libere agora.',
					$card['declines'],
					$card['window_minutes'],
					wp_date( 'H:i', (int) strtotime( $card['until'] ) )
				),
				'command' => null,
				'note'    => null,
				'action'  => array(
					'label' => 'Liberar o cartão agora',
					'href'  => '/dashboard/payments/card-pause/resume',
				),
			);
		}

		$jobs = \DropeDelivery\Jobs\Health::notice();
		if ( null !== $jobs ) {
			$alerts[] = array(
				'key'     => 'jobs_late',
				'tone'    => 'warning',
				'title'   => 'Tarefas em segundo plano atrasadas',
				'text'    => sprintf(
					'Há tarefas esperando há %s: avisos aos clientes, conferência de pagamentos e mensagens podem estar parados. O WordPress só roda essas tarefas quando alguém visita o site. Peça a quem cuida da hospedagem para pôr no cron do servidor, rodando a cada minuto:',
					self::duration( $jobs['late_minutes'] )
				),
				'command' => $jobs['command'],
				'note'    => "Troque /caminho/do/wordpress pela pasta do site e ponha define( 'DISABLE_WP_CRON', true ); no wp-config.php.",
				'action'  => null,
			);
		}

		/**
		 * Avisos do topo do Início (só para quem gerencia a loja).
		 *
		 * @param list<array{key:string, tone:'danger'|'warning'|'info', title:string, text:string, command?:?string, note?:?string, action?:?array{label:string, href:string}}> $alerts
		 *        action = botão que faz POST no caminho do painel (href) e volta para o Início.
		 */
		$alerts = (array) apply_filters( 'drope_delivery_dashboard_alerts', $alerts );

		$out = array();
		foreach ( $alerts as $alert ) {
			if ( ! is_array( $alert ) || empty( $alert['key'] ) || empty( $alert['title'] ) ) {
				continue;
			}
			$action = is_array( $alert['action'] ?? null ) && ! empty( $alert['action']['href'] ) ? array(
				'label' => (string) ( $alert['action']['label'] ?? 'Resolver' ),
				'href'  => (string) $alert['action']['href'],
			) : null;
			$out[]  = array(
				'key'     => (string) $alert['key'],
				'tone'    => in_array( $alert['tone'] ?? '', array( 'danger', 'warning', 'info' ), true ) ? (string) $alert['tone'] : 'warning',
				'title'   => (string) $alert['title'],
				'text'    => (string) ( $alert['text'] ?? '' ),
				'command' => isset( $alert['command'] ) && '' !== (string) $alert['command'] ? (string) $alert['command'] : null,
				'note'    => isset( $alert['note'] ) && '' !== (string) $alert['note'] ? (string) $alert['note'] : null,
				'action'  => $action,
			);
		}
		return $out;
	}

	/** 25 min, 3 h, 2 dias. */
	private static function duration( int $minutes ): string {
		if ( $minutes < 120 ) {
			return $minutes . ' min';
		}
		if ( $minutes < 48 * 60 ) {
			return (int) floor( $minutes / 60 ) . ' h';
		}
		return (int) floor( $minutes / 1440 ) . ' dias';
	}

	// ── Histórico (cache) ───────────────────────────────────────────────────

	public function history(): array {
		$day = wp_date( 'Y-m-d' );
		return $this->memo['history'] ??= Cache::remember( 'analytics', 'history:' . $day, 10 * MINUTE_IN_SECONDS, fn () => $this->a->history() );
	}

	public function insights(): array {
		if ( isset( $this->memo['insights'] ) ) {
			return $this->memo['insights'];
		}

		$history = $this->history();
		$now     = new \DateTimeImmutable( 'now', wp_timezone() );

		$ctx = array(
			'now'               => $now,
			'features'          => self::features(),
			'today'             => $this->today()['totals'],
			'typical'           => Cache::remember( 'analytics', 'typical:' . $now->format( 'Y-m-d' ) . ':' . $now->format( 'H' ), HOUR_IN_SECONDS, fn () => $this->a->typicalDay( $now, 4 ) ),
			'live'              => $this->live()['board'],
			'store'             => Hours::status(),
			'heatmap'           => $history['heatmap'],
			'month'             => $history['month'],
			'last30'            => $history['last30'],
			'prev30'            => $history['prev30'],
			'cancel30'          => $history['cancel30'],
			'prep30'            => $history['prep30'],
			'inactive'          => $history['inactive'],
			'catalog'           => $this->a->catalogHealth(),
			'stagnant'          => $history['stagnant'],
			'top'               => $history['top'],
			'reviews'           => $history['reviews'],
			'google_review_url' => Settings::string( 'google_review_url' ) ?: null,
			'whatsapp'          => array(
				'has_device' => '' !== Settings::string( 'crm_device_id' ),
				'connected'  => (bool) apply_filters( 'drope_delivery_whatsapp_connected', true ),
			),
			'coupons_active'    => self::activeCoupons(),
			'bumps_active'      => Modules::active( 'order_bumps' ) ? (int) apply_filters( 'drope_delivery_active_bumps', 0 ) : null,
		);

		return $this->memo['insights'] = ( new Insights() )->dashboard( $ctx, 6 );
	}

	/** Recursos ligados, com os nomes que as dicas usam (vindos do SaaS). */
	public static function features(): array {
		$map = Modules::map();
		return array_merge(
			$map,
			array(
				'whatsapp'  => ! empty( $map['whatsapp'] ),
				'coupons'   => ! empty( $map['coupons'] ),
				'orderbump' => ! empty( $map['order_bumps'] ),
				'campaigns' => ! empty( $map['campaigns'] ),
				'analytics' => ! empty( $map['reports'] ),
				'cashback'  => ! empty( $map['cashback'] ),
			)
		);
	}

	private static function activeCoupons(): int {
		return DB::query( 'coupons' )
			->whereNull( 'deleted_at' )
			->where( 'is_active', 1 )
			->whereRaw( '(valid_until IS NULL OR valid_until >= ?)', array( wp_date( 'Y-m-d' ) ) )
			->count();
	}
}
