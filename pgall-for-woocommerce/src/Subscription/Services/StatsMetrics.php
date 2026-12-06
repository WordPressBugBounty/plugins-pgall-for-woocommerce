<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

defined( 'ABSPATH' ) || exit;
final class StatsMetrics {
	private const WEEKS_PER_MONTH = 4.345;
	public static function monthly_amount( string $amount, string $unit, int $interval ): float {
		if ( $interval < 1 ) {
			return 0.0;
		}

		$value = (float) $amount;
		$month = match ( $unit ) {
			'week'  => $value * self::WEEKS_PER_MONTH,
			'month' => $value,
			'year'  => $value / 12,
			default => null,
		};

		return null === $month ? 0.0 : round( $month / $interval, 2 );
	}
	public static function rate( int $part, int $whole ): ?float {
		return $whole > 0 ? round( $part / $whole * 100, 1 ) : null;
	}
	public static function churn_rate( int $cancelled, int $start_active ): ?float {
		return self::rate( $cancelled, $start_active );
	}
	public static function payment_success_rate( int $succeeded, int $attempted ): ?float {
		return self::rate( $succeeded, $attempted );
	}
	public static function change_percent( float $current, float $previous ): ?float {
		return $previous > 0 ? round( ( $current - $previous ) / $previous * 100, 1 ) : null;
	}
}
