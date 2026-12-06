<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Repositories;

use CodeMShop\PAFW\Subscription\Database\Tables;
use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Models\SubscriptionLog;
use CodeMShop\PAFW\Subscription\Services\StatsCache;
use CodeMShop\PAFW\Subscription\Services\StatsMetrics;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;

// 구독 전용 테이블에 한해 직접 SQL 을 쓴다 (CLAUDE.md).
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class StatsRepository {
	public static function paying(): array {
		return array( SubscriptionStatus::active(), SubscriptionStatus::pending_cancel() );
	}
	public function paying_totals(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT period_unit, period_interval, COUNT(*) AS cnt, SUM(amount) AS total FROM %i WHERE status IN (%s, %s) GROUP BY period_unit, period_interval',
				Tables::subscriptions(),
				self::paying()[0]->value,
				self::paying()[1]->value
			),
			ARRAY_A
		);

		$count = 0;
		$mrr   = 0.0;
		foreach ( (array) $rows as $row ) {
			$count += (int) $row['cnt'];
			$mrr   += StatsMetrics::monthly_amount( (string) $row['total'], (string) $row['period_unit'], (int) $row['period_interval'] );
		}

		return array(
			'count' => $count,
			'mrr'   => round( $mrr, 2 ),
		);
	}
	public function status_counts(): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS cnt FROM %i GROUP BY status ORDER BY status ASC', Tables::subscriptions() ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['cnt'];
		}

		return $out;
	}
	public function product_counts(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT product_id, COUNT(*) AS cnt FROM %i WHERE status IN (%s, %s) GROUP BY product_id ORDER BY cnt DESC, product_id ASC',
				Tables::subscriptions(),
				self::paying()[0]->value,
				self::paying()[1]->value
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => array(
				'product_id' => (int) $row['product_id'],
				'count'      => (int) $row['cnt'],
			),
			(array) $rows
		);
	}
	public function event_counts( \DateTimeImmutable $from, \DateTimeImmutable $to ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT event, COUNT(*) AS cnt FROM %i WHERE created_at >= %s AND created_at < %s GROUP BY event ORDER BY event ASC',
				Tables::logs(),
				(string) Utc::format( $from ),
				(string) Utc::format( $to )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['event'] ] = (int) $row['cnt'];
		}

		return $out;
	}
	public function upcoming( \DateTimeImmutable $from, \DateTimeImmutable $to ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total FROM %i WHERE status = %s AND next_payment_at >= %s AND next_payment_at < %s',
				Tables::subscriptions(),
				SubscriptionStatus::active()->value,
				(string) Utc::format( $from ),
				(string) Utc::format( $to )
			),
			ARRAY_A
		);

		return array(
			'count'  => (int) ( $row['cnt'] ?? 0 ),
			'amount' => round( (float) ( $row['total'] ?? 0 ), 2 ),
		);
	}
	public function attention( int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE status = %s ORDER BY last_failed_at DESC, id DESC LIMIT %d',
				Tables::subscriptions(),
				SubscriptionStatus::past_due()->value,
				max( 1, $limit )
			),
			ARRAY_A
		);

		return array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), (array) $rows );
	}
	public function recent_logs( int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', Tables::logs(), max( 1, $limit ) ), ARRAY_A );

		return array_map( static fn( array $row ): SubscriptionLog => SubscriptionLog::from_row( $row ), (array) $rows );
	}
	public function save_day( string $date, ?int $active, ?float $mrr, int $created, int $cancelled, int $failed ): void {
		global $wpdb;

		$sql = 'INSERT INTO %i (stat_date, active_count, mrr, new_count, cancelled_count, failed_count) VALUES (%s, '
			. ( null === $active ? 'NULL' : '%d' ) . ', '
			. ( null === $mrr ? 'NULL' : '%f' ) . ', %d, %d, %d) '
			. 'ON DUPLICATE KEY UPDATE active_count = VALUES(active_count), mrr = VALUES(mrr), new_count = VALUES(new_count), cancelled_count = VALUES(cancelled_count), failed_count = VALUES(failed_count)';

		$args = array( Tables::stats_daily(), $date );
		if ( null !== $active ) {
			$args[] = $active;
		}
		if ( null !== $mrr ) {
			$args[] = $mrr;
		}
		array_push( $args, $created, $cancelled, $failed );

		$result = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not save daily stats.' );
		}

		StatsCache::flush();
	}
	public function days( string $from_date, string $to_date ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE stat_date >= %s AND stat_date <= %s ORDER BY stat_date ASC', Tables::stats_daily(), $from_date, $to_date ),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => array(
				'date'            => (string) $row['stat_date'],
				'active_count'    => null === $row['active_count'] ? null : (int) $row['active_count'],
				'mrr'             => null === $row['mrr'] ? null : (float) $row['mrr'],
				'new_count'       => (int) $row['new_count'],
				'cancelled_count' => (int) $row['cancelled_count'],
				'failed_count'    => (int) $row['failed_count'],
			),
			(array) $rows
		);
	}
	public function has_day( string $date ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT stat_date FROM %i WHERE stat_date = %s', Tables::stats_daily(), $date ) );
	}
	public function first_log_at(): ?\DateTimeImmutable {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i', Tables::logs() ) );

		return is_string( $value ) ? Utc::parse( $value ) : null;
	}
}
