<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Models\SubscriptionLog;
use CodeMShop\PAFW\Subscription\Repositories\StatsRepository;
use CodeMShop\PAFW\Subscription\Rest\SubscriptionPresenter;
use CodeMShop\PAFW\Subscription\Support\StatsPeriod;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class StatsService {
	private const TOP_PRODUCTS = 6;

	public const MIN_DAYS     = 7;
	public const MAX_DAYS     = 400;
	public const DEFAULT_DAYS = 90;
	private StatsRepository $stats;
	private \DateTimeZone $tz;
	public function __construct( StatsRepository $stats, ?\DateTimeZone $tz = null ) {
		$this->stats = $stats;
		$this->tz    = $tz ?? wp_timezone();
	}
	public static function default(): self {
		return new self( new StatsRepository() );
	}
	public function summary(): array {
		return StatsCache::remember( 'summary', $this->tz->getName(), fn(): array => $this->compute_summary() );
	}
	public function trend( int $days, string $unit ): array {
		$days = max( self::MIN_DAYS, min( self::MAX_DAYS, $days ) );
		$unit = in_array( $unit, StatsTrend::UNITS, true ) ? $unit : 'day';

		return StatsCache::remember( 'trend', $this->tz->getName() . '|' . $days . '|' . $unit, fn(): array => $this->compute_trend( $days, $unit ) );
	}
	public function upcoming(): array {
		return StatsCache::remember( 'upcoming', '', fn(): array => $this->compute_upcoming() );
	}
	private function compute_summary(): array {
		$now    = Utc::now();
		$month  = StatsPeriod::month( $now, $this->tz, 0 );
		$prev   = StatsPeriod::month( $now, $this->tz, -1 );
		$totals = $this->stats->paying_totals();

		$this_events = $this->stats->event_counts( $month['from'], $month['to'] );
		$prev_events = $this->stats->event_counts( $prev['from'], $prev['to'] );

		$new       = $this_events['activated'] ?? 0;
		$cancelled = ( $this_events['cancelled'] ?? 0 ) + ( $this_events['expired'] ?? 0 );
		$prev_new  = $prev_events['activated'] ?? 0;
		$prev_cxl  = ( $prev_events['cancelled'] ?? 0 ) + ( $prev_events['expired'] ?? 0 );

		// 전월 말 값은 스냅샷에서 읽는다. 없으면 모른다(null).
		$prev_end        = $this->snapshot( $prev['end_date'] );
		$prev_active     = $prev_end['active_count'] ?? null;
		$prev_mrr        = $prev_end['mrr'] ?? null;
		$prev_start_snap = $this->snapshot( ( new \DateTimeImmutable( $prev['start_date'], $this->tz ) )->modify( '-1 day' )->format( 'Y-m-d' ) );
		$prev_start      = $prev_start_snap['active_count'] ?? null;

		// 월초 활성 수: 전월 말 스냅샷, 없으면 현재 값에서 이번 달 변동을 거꾸로 뺀다.
		$start_active = $prev_active ?? max( 0, $totals['count'] + $cancelled - $new );

		$succeeded      = $this_events['renewed'] ?? 0;
		$attempted      = $succeeded + ( $this_events['renewal_failed'] ?? 0 );
		$prev_succeeded = $prev_events['renewed'] ?? 0;
		$prev_attempted = $prev_succeeded + ( $prev_events['renewal_failed'] ?? 0 );

		return array(
			'period'   => array(
				'start_date' => $month['start_date'],
				'end_date'   => $month['end_date'],
			),
			'kpi'      => array(
				'active'       => self::kpi_count( $totals['count'], $prev_active ),
				'mrr'          => self::kpi_amount( $totals['mrr'], $prev_mrr ),
				'new'          => self::kpi_count( $new, $prev_new ),
				'cancelled'    => self::kpi_count( $cancelled, $prev_cxl ),
				'churn_rate'   => self::kpi_rate( StatsMetrics::churn_rate( $cancelled, $start_active ), null === $prev_start ? null : StatsMetrics::churn_rate( $prev_cxl, $prev_start ) ),
				'success_rate' => self::kpi_rate( StatsMetrics::payment_success_rate( $succeeded, $attempted ), StatsMetrics::payment_success_rate( $prev_succeeded, $prev_attempted ) ),
			),
			'statuses' => $this->statuses(),
			'products' => $this->products(),
		);
	}
	private function compute_trend( int $days, string $unit ): array {
		$now  = Utc::now();
		$to   = StatsPeriod::yesterday( $now, $this->tz );
		$from = ( new \DateTimeImmutable( $to, $this->tz ) )->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );

		return array(
			'days'   => $days,
			'unit'   => $unit,
			'points' => StatsTrend::bucket( $this->stats->days( $from, $to ), $unit ),
		);
	}
	private function compute_upcoming(): array {
		$now      = Utc::now();
		$upcoming = $this->stats->upcoming( $now, $now->modify( '+7 days' ) );

		return array(
			'next_7_days' => array(
				'count'  => $upcoming['count'],
				'amount' => number_format( $upcoming['amount'], 2, '.', '' ),
			),
			'attention'   => array_map(
				static fn( $subscription ): array => SubscriptionPresenter::summary( $subscription ),
				$this->stats->attention( 10 )
			),
			'recent'      => array_map(
				static fn( SubscriptionLog $log ): array => array(
					'id'              => $log->id,
					'subscription_id' => $log->subscription_id,
					'event'           => $log->event,
					'actor'           => $log->actor->to_string(),
					'created_at'      => SubscriptionPresenter::iso( $log->created_at ),
				),
				$this->stats->recent_logs( 10 )
			),
		);
	}
	private function snapshot( string $date ): ?array {
		$rows = $this->stats->days( $date, $date );

		return $rows[0] ?? null;
	}
	private function statuses(): array {
		$out = array();
		foreach ( $this->stats->status_counts() as $status => $count ) {
			$enum  = SubscriptionStatus::tryFrom( $status );
			$out[] = array(
				'status' => $status,
				'label'  => null === $enum ? $status : $enum->label(),
				'count'  => $count,
			);
		}

		return $out;
	}
	private function products(): array {
		$rows = $this->stats->product_counts();
		$top  = array_slice( $rows, 0, self::TOP_PRODUCTS );
		$out  = array();

		foreach ( $top as $row ) {
			$product = wc_get_product( $row['product_id'] );
			$out[]   = array(
				'product_id' => $row['product_id'],
				'name'       => $product instanceof \WC_Product ? $product->get_name() : '#' . $row['product_id'],
				'count'      => $row['count'],
			);
		}

		$rest = array_slice( $rows, self::TOP_PRODUCTS );
		if ( array() !== $rest ) {
			$out[] = array(
				'product_id' => 0,
				'name'       => __( '기타', 'pgall-for-woocommerce' ),
				'count'      => (int) array_sum( array_column( $rest, 'count' ) ),
			);
		}

		return $out;
	}
	private static function kpi_count( int $value, ?int $previous ): array {
		return array(
			'value'       => $value,
			'previous'    => $previous,
			'change'      => null === $previous ? null : StatsMetrics::change_percent( (float) $value, (float) $previous ),
			'change_type' => 'percent',
		);
	}
	private static function kpi_amount( float $value, ?float $previous ): array {
		return array(
			'value'       => $value,
			'previous'    => $previous,
			'change'      => null === $previous ? null : StatsMetrics::change_percent( $value, $previous ),
			'change_type' => 'percent',
		);
	}
	private static function kpi_rate( ?float $value, ?float $previous ): array {
		return array(
			'value'       => $value,
			'previous'    => $previous,
			'change'      => ( null === $value || null === $previous ) ? null : round( $value - $previous, 1 ),
			'change_type' => 'points',
		);
	}
}
