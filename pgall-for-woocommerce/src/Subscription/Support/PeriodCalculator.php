<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Support;

defined( 'ABSPATH' ) || exit;
final class PeriodCalculator {
	public static function add( \DateTimeImmutable $from, string $unit, int $interval ): \DateTimeImmutable {
		return self::nth( $from, $unit, $interval, 1 );
	}
	public static function nth( \DateTimeImmutable $anchor, string $unit, int $interval, int $n ): \DateTimeImmutable {
		if ( $interval < 1 || $n < 0 ) {
			throw new \InvalidArgumentException( 'Invalid period interval or count.' );
		}

		$anchor = $anchor->setTimezone( new \DateTimeZone( 'UTC' ) );

		switch ( $unit ) {
			case 'week':
				return $anchor->add( new \DateInterval( 'P' . ( 7 * $interval * $n ) . 'D' ) );
			case 'month':
				return self::add_months( $anchor, $interval * $n );
			case 'year':
				return self::add_months( $anchor, 12 * $interval * $n );
		}

		throw new \InvalidArgumentException( 'Invalid period unit.' );
	}
	private static function add_months( \DateTimeImmutable $from, int $months ): \DateTimeImmutable {
		$index = ( (int) $from->format( 'Y' ) * 12 ) + ( (int) $from->format( 'n' ) - 1 ) + $months;
		$year  = intdiv( $index, 12 );
		$month = ( $index % 12 ) + 1;
		$first = $from->setDate( $year, $month, 1 );
		$day   = min( (int) $from->format( 'j' ), (int) $first->format( 't' ) );

		return $first->setDate( $year, $month, $day );
	}
}
