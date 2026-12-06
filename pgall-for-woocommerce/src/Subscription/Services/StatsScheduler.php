<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class StatsScheduler {

	public const HOOK  = 'pafw_subscription_stats_snapshot';
	public const GROUP = 'pafw';
	public static function register(): void {
		$scheduler = new self();

		add_action( self::HOOK, array( $scheduler, 'run' ) );
		// Action Scheduler 저장소는 init 이후에 쓸 수 있다.
		add_action( 'init', array( $scheduler, 'schedule_recurring' ), 20 );
	}
	public static function next_run_at( \DateTimeImmutable $now, \DateTimeZone $tz ): \DateTimeImmutable {
		$local = $now->setTimezone( $tz );
		$run   = $local->setTime( 0, 10 );
		if ( $run <= $local ) {
			$run = $run->modify( '+1 day' );
		}

		return $run->setTimezone( new \DateTimeZone( 'UTC' ) );
	}
	public function schedule_recurring(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		if ( ! as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( self::next_run_at( Utc::now(), wp_timezone() )->getTimestamp(), DAY_IN_SECONDS, self::HOOK, array(), self::GROUP );
		}
	}
	public function run(): void {
		StatsSnapshotter::default()->run_daily();
	}
}
