<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Repositories\StatsRepository;
use CodeMShop\PAFW\Subscription\Support\StatsPeriod;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class StatsSnapshotter {
	private const MAX_BACKFILL_DAYS = 400;
	private StatsRepository $stats;
	private \DateTimeZone $tz;
	public function __construct( StatsRepository $stats, ?\DateTimeZone $tz = null ) {
		$this->stats = $stats;
		$this->tz    = $tz ?? wp_timezone();
	}
	public static function default(): self {
		return new self( new StatsRepository() );
	}
	public function run_daily(): void {
		$now       = Utc::now();
		$yesterday = StatsPeriod::yesterday( $now, $this->tz );

		$this->backfill( $yesterday );

		$totals = $this->stats->paying_totals();
		$this->save( $yesterday, $totals['count'], $totals['mrr'] );
	}
	private function backfill( string $until ): void {
		$first = $this->stats->first_log_at();
		if ( null === $first ) {
			return;
		}

		$day   = new \DateTimeImmutable( $first->setTimezone( $this->tz )->format( 'Y-m-d' ), $this->tz );
		$limit = new \DateTimeImmutable( $until, $this->tz );
		$floor = $limit->modify( '-' . self::MAX_BACKFILL_DAYS . ' days' );
		$day   = $day < $floor ? $floor : $day;

		for ( ; $day < $limit; $day = $day->modify( '+1 day' ) ) {
			$date = $day->format( 'Y-m-d' );
			if ( ! $this->stats->has_day( $date ) ) {
				$this->save( $date, null, null );
			}
		}
	}
	private function save( string $date, ?int $active, ?float $mrr ): void {
		$range  = StatsPeriod::day( $date, $this->tz );
		$counts = $this->stats->event_counts( $range['from'], $range['to'] );

		$this->stats->save_day(
			$date,
			$active,
			$mrr,
			$counts['activated'] ?? 0,
			( $counts['cancelled'] ?? 0 ) + ( $counts['expired'] ?? 0 ),
			$counts['renewal_failed'] ?? 0
		);
	}
}
