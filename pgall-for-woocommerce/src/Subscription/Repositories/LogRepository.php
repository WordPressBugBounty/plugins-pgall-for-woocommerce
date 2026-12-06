<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Repositories;

use CodeMShop\PAFW\Subscription\Database\Tables;
use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\SubscriptionLog;
use CodeMShop\PAFW\Subscription\Services\StatsCache;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;

// 구독 전용 테이블에 한해 직접 SQL 을 쓴다 (CLAUDE.md).
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class LogRepository {
	public function add( int $subscription_id, string $event, ?SubscriptionStatus $from, ?SubscriptionStatus $to, Actor $actor, array $context = array() ): void {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert(
			Tables::logs(),
			array(
				'subscription_id' => $subscription_id,
				'event'           => $event,
				'from_status'     => $from?->value,
				'to_status'       => $to?->value,
				'actor'           => $actor->to_string(),
				'context'         => array() === $context ? null : wp_json_encode( $context ),
				'created_at'      => Utc::format( Utc::now() ),
			)
		);
		$wpdb->suppress_errors( $previous );

		if ( 1 !== $inserted ) {
			throw new \RuntimeException( 'Could not write subscription log.' );
		}

		// 상태가 바뀌거나 갱신 결과가 쌓이면 대시보드 통계 캐시를 비운다.
		StatsCache::flush();
	}
	public function for_subscription( int $subscription_id, int $limit = 100 ): array {
		global $wpdb;
		$table = Tables::logs();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE subscription_id = %d ORDER BY id DESC LIMIT %d",
				$subscription_id,
				max( 1, $limit )
			),
			ARRAY_A
		);

		return array_map( static fn( array $row ): SubscriptionLog => SubscriptionLog::from_row( $row ), ( $rows ?? array() ) );
	}
	public function last_event_at( int $subscription_id, array $events ): ?\DateTimeImmutable {
		global $wpdb;
		$table = Tables::logs();

		if ( array() === $events ) {
			return null;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $events ), '%s' ) );
		$value        = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(created_at) FROM {$table} WHERE subscription_id = %d AND event IN ({$placeholders})",
				array_merge( array( $subscription_id ), array_values( $events ) )
			)
		);

		return is_string( $value ) ? Utc::parse( $value ) : null;
	}
}
