<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Support;

defined( 'ABSPATH' ) || exit;
final class StatsPeriod {
	public static function month( \DateTimeImmutable $now, \DateTimeZone $tz, int $offset = 0 ): array {
		$first = $now->setTimezone( $tz )->modify( 'first day of this month' )->setTime( 0, 0 );
		$start = 0 === $offset ? $first : $first->modify( sprintf( '%+d month', $offset ) );
		$end   = $start->modify( '+1 month' );

		return array(
			'from'       => $start->setTimezone( new \DateTimeZone( 'UTC' ) ),
			'to'         => $end->setTimezone( new \DateTimeZone( 'UTC' ) ),
			'start_date' => $start->format( 'Y-m-d' ),
			'end_date'   => $end->modify( '-1 day' )->format( 'Y-m-d' ),
		);
	}
	public static function day( string $date, \DateTimeZone $tz ): array {
		$start = new \DateTimeImmutable( $date . ' 00:00:00', $tz );
		$utc   = new \DateTimeZone( 'UTC' );

		return array(
			'from' => $start->setTimezone( $utc ),
			'to'   => $start->modify( '+1 day' )->setTimezone( $utc ),
		);
	}
	public static function yesterday( \DateTimeImmutable $now, \DateTimeZone $tz ): string {
		return $now->setTimezone( $tz )->modify( '-1 day' )->format( 'Y-m-d' );
	}
}
