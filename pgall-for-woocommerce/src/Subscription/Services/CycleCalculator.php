<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Support\PeriodCalculator;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class CycleCalculator {

	public const ANCHOR_KEEP  = 'keep';
	public const ANCHOR_SHIFT = 'shift';

	private const MAX_SKIP = 1000;
	public static function regular_due( Subscription $subscription ): \DateTimeImmutable {
		if ( null === $subscription->cycle_anchor_at ) {
			return $subscription->next_payment_at ?? Utc::now();
		}

		return PeriodCalculator::nth(
			$subscription->cycle_anchor_at,
			$subscription->period_unit,
			$subscription->period_interval,
			$subscription->cycle_index + 1
		);
	}
	public static function after_success( Subscription $subscription, \DateTimeImmutable $paid_at, string $mode ): array {
		$unit     = $subscription->period_unit;
		$interval = $subscription->period_interval;

		if ( self::ANCHOR_SHIFT === $mode || null === $subscription->cycle_anchor_at ) {
			return array(
				'cycle_anchor_at' => $paid_at,
				'cycle_index'     => 0,
				'next_payment_at' => PeriodCalculator::nth( $paid_at, $unit, $interval, 1 ),
				'skipped_cycles'  => 0,
			);
		}

		$anchor  = $subscription->cycle_anchor_at;
		$index   = $subscription->cycle_index + 1;
		$next    = PeriodCalculator::nth( $anchor, $unit, $interval, $index + 1 );
		$skipped = 0;

		while ( $next <= $paid_at && $skipped < self::MAX_SKIP ) {
			++$index;
			++$skipped;
			$next = PeriodCalculator::nth( $anchor, $unit, $interval, $index + 1 );
		}

		return array(
			'cycle_anchor_at' => $anchor,
			'cycle_index'     => $index,
			'next_payment_at' => $next,
			'skipped_cycles'  => $skipped,
		);
	}
}
