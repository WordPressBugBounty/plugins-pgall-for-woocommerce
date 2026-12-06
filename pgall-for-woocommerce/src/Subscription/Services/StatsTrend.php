<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

defined( 'ABSPATH' ) || exit;
final class StatsTrend {

	public const UNITS = array( 'day', 'week', 'month' );
	public static function bucket( array $rows, string $unit ): array {
		usort( $rows, static fn( array $a, array $b ): int => strcmp( $a['date'], $b['date'] ) );

		$out = array();
		foreach ( $rows as $row ) {
			$key = self::key( $row['date'], $unit );

			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'date'      => $key,
					'active'    => null,
					'mrr'       => null,
					'new'       => 0,
					'cancelled' => 0,
					'failed'    => 0,
				);
			}

			$out[ $key ]['new']       += $row['new_count'];
			$out[ $key ]['cancelled'] += $row['cancelled_count'];
			$out[ $key ]['failed']    += $row['failed_count'];
			if ( null !== $row['active_count'] ) {
				$out[ $key ]['active'] = $row['active_count'];
			}
			if ( null !== $row['mrr'] ) {
				$out[ $key ]['mrr'] = $row['mrr'];
			}
		}

		return array_values( $out );
	}
	private static function key( string $date, string $unit ): string {
		$day = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );

		return match ( $unit ) {
			'week'  => $day->modify( '-' . ( (int) $day->format( 'N' ) - 1 ) . ' days' )->format( 'Y-m-d' ),
			'month' => $day->format( 'Y-m-01' ),
			default => $day->format( 'Y-m-d' ),
		};
	}
}
