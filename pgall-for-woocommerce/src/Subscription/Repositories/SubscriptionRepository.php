<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Repositories;

use CodeMShop\PAFW\Subscription\Database\Tables;
use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;

// 구독 전용 테이블에 한해 직접 SQL 을 쓴다 (CLAUDE.md). 테이블명은 Tables 가 만든 고정 값이고 값은 모두 prepare/포맷으로 바인딩한다.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class SubscriptionRepository {
	public function find( int $id ): ?Subscription {
		global $wpdb;
		$table = Tables::subscriptions();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		return is_array( $row ) ? Subscription::from_row( $row ) : null;
	}
	public function find_by_user( int $user_id ): ?Subscription {
		global $wpdb;
		$table = Tables::subscriptions();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d", $user_id ), ARRAY_A );

		return is_array( $row ) ? Subscription::from_row( $row ) : null;
	}
	public function insert( Subscription $draft ): Subscription {
		global $wpdb;

		if ( $draft->id > 0 ) {
			throw new \InvalidArgumentException( 'Subscription is already persisted.' );
		}

		$now = Utc::format( Utc::now() );
		$row = $draft->to_row();
		unset( $row['id'] );
		$row['created_at'] = $now;
		$row['updated_at'] = $now;

		$previous = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( Tables::subscriptions(), $row );
		$wpdb->suppress_errors( $previous );

		if ( 1 !== $inserted ) {
			throw new \RuntimeException( 'Could not insert subscription.' );
		}

		$saved = $this->find( (int) $wpdb->insert_id );
		if ( null === $saved ) {
			throw new \RuntimeException( 'Inserted subscription not found.' );
		}

		return $saved;
	}
	public function update_fields( Subscription $subscription, ?array $only = null ): Subscription {
		global $wpdb;

		$row = $subscription->to_row();
		unset( $row['id'], $row['user_id'], $row['status'], $row['created_at'] );
		if ( null !== $only ) {
			$row = array_intersect_key( $row, array_flip( $only ) );
		}
		$row['updated_at'] = Utc::format( Utc::now() );

		if ( false === $wpdb->update( Tables::subscriptions(), $row, array( 'id' => $subscription->id ) ) ) {
			throw new \RuntimeException( 'Could not update subscription.' );
		}

		$saved = $this->find( $subscription->id );
		if ( null === $saved ) {
			throw new \RuntimeException( 'Updated subscription not found.' );
		}

		return $saved;
	}
	public function find_due( \DateTimeImmutable $now, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$table = Tables::subscriptions();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status IN (%s, %s) AND next_payment_at IS NOT NULL AND next_payment_at <= %s ORDER BY next_payment_at ASC, id ASC LIMIT %d OFFSET %d",
				SubscriptionStatus::active()->value,
				SubscriptionStatus::past_due()->value,
				(string) Utc::format( $now ),
				max( 1, $limit ),
				max( 0, $offset )
			),
			ARRAY_A
		);

		return array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), ( $rows ?? array() ) );
	}
	public function find_exhausted_past_due( \DateTimeImmutable $failed_before, int $limit ): array {
		global $wpdb;
		$table = Tables::subscriptions();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND next_payment_at IS NULL AND last_failed_at IS NOT NULL AND last_failed_at <= %s ORDER BY last_failed_at ASC, id ASC LIMIT %d",
				SubscriptionStatus::past_due()->value,
				(string) Utc::format( $failed_before ),
				max( 1, $limit )
			),
			ARRAY_A
		);

		return array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), ( $rows ?? array() ) );
	}
	public function find_cancel_due( \DateTimeImmutable $now, int $limit ): array {
		global $wpdb;
		$table = Tables::subscriptions();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND cancel_at IS NOT NULL AND cancel_at <= %s ORDER BY cancel_at ASC, id ASC LIMIT %d",
				SubscriptionStatus::pending_cancel()->value,
				(string) Utc::format( $now ),
				max( 1, $limit )
			),
			ARRAY_A
		);

		return array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), ( $rows ?? array() ) );
	}
	public function count_open_by_product( int $product_id ): int {
		global $wpdb;
		$table = Tables::subscriptions();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE product_id = %d AND status NOT IN (%s, %s)",
				$product_id,
				SubscriptionStatus::cancelled()->value,
				SubscriptionStatus::expired()->value
			)
		);
	}
	public function lock_status( int $id ): ?SubscriptionStatus {
		global $wpdb;
		$table = Tables::subscriptions();

		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d FOR UPDATE", $id ) );

		return is_string( $status ) ? SubscriptionStatus::tryFrom( $status ) : null;
	}
	public function transition_status( int $id, SubscriptionStatus $from, SubscriptionStatus $to ): bool {
		global $wpdb;
		$table = Tables::subscriptions();

		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status = %s",
				$to->value,
				(string) Utc::format( Utc::now() ),
				$id,
				$from->value
			)
		);

		return 1 === $affected;
	}
	public function search( array $filters, int $page = 1, int $per_page = 20, string $orderby = 'id', string $order = 'DESC' ): array {
		global $wpdb;
		$table = Tables::subscriptions();

		list( $clause, $params ) = $this->where_clause( $filters );

		$columns  = array( 'id', 'created_at', 'next_payment_at', 'amount', 'status' );
		$orderby  = in_array( $orderby, $columns, true ) ? $orderby : 'id';
		$order    = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
		$per_page = min( 100, max( 1, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$from     = "FROM {$table} s LEFT JOIN {$wpdb->users} u ON u.ID = s.user_id WHERE {$clause}";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 테이블 이름, 화이트리스트한 정렬 컬럼, 위에서 만든 고정 조건만 끼우고 값은 모두 placeholder 로 넘긴다.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from}", $params ) );
		$sql   = "SELECT s.* {$from} ORDER BY s.{$orderby} {$order}, s.id DESC LIMIT %d OFFSET %d";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		return array(
			'items' => array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), ( $rows ?? array() ) ),
			'total' => $total,
		);
	}
	public function product_ids(): array {
		global $wpdb;
		$table = Tables::subscriptions();

		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT product_id FROM %i ORDER BY product_id ASC', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 구독 전용 테이블.

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}
	public function search_customers( string $query, int $limit = 20 ): array {
		global $wpdb;
		$table = Tables::subscriptions();
		$query = trim( $query );
		$limit = min( 50, max( 1, $limit ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $sql 는 아래에서 prepare 한 쿼리이고, 구독 전용 테이블과 users 만 읽는다.
		if ( '' === $query ) {
			$sql = $wpdb->prepare( 'SELECT u.ID, u.display_name, u.user_email FROM %i s INNER JOIN %i u ON u.ID = s.user_id ORDER BY s.id DESC LIMIT %d', $table, $wpdb->users, $limit );
		} else {
			$like = '%' . $wpdb->esc_like( $query ) . '%';
			$sql  = $wpdb->prepare( 'SELECT u.ID, u.display_name, u.user_email FROM %i s INNER JOIN %i u ON u.ID = s.user_id WHERE u.ID = %d OR u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s ORDER BY s.id DESC LIMIT %d', $table, $wpdb->users, (int) $query, $like, $like, $like, $limit );
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return array_map(
			static fn( array $row ): array => array(
				'id'    => (int) $row['ID'],
				'name'  => (string) $row['display_name'],
				'email' => (string) $row['user_email'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}
	private function where_clause( array $filters ): array {
		global $wpdb;

		$where  = array( '%d = %d' );
		$params = array( 1, 1 );

		$status = $filters['status'] ?? '';
		if ( '' !== $status && null !== SubscriptionStatus::tryFrom( $status ) ) {
			$where[]  = 's.status = %s';
			$params[] = $status;
		}

		$product_id = (int) ( $filters['product_id'] ?? 0 );
		if ( $product_id > 0 ) {
			$where[]  = 's.product_id = %d';
			$params[] = $product_id;
		}

		$user_id = (int) ( $filters['user_id'] ?? 0 );
		if ( $user_id > 0 ) {
			$where[]  = 's.user_id = %d';
			$params[] = $user_id;
		}

		$due_before = $filters['due_before'] ?? '';
		if ( '' !== $due_before ) {
			$where[]  = 's.next_payment_at IS NOT NULL AND s.next_payment_at <= %s';
			$params[] = $due_before;
		}

		$search = trim( $filters['search'] ?? '' );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(s.id = %d OR s.user_id = %d OR u.user_email LIKE %s OR u.display_name LIKE %s OR u.user_login LIKE %s)';
			$params[] = (int) $search;
			$params[] = (int) $search;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		return array( implode( ' AND ', $where ), $params );
	}
	public function find_matching( array $filters, int $limit ): array {
		global $wpdb;
		$table = Tables::subscriptions();

		list( $clause, $params ) = $this->where_clause( $filters );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 테이블 이름과 위에서 만든 고정 조건만 끼우고 값은 모두 placeholder 로 넘긴다.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT s.* FROM {$table} s LEFT JOIN {$wpdb->users} u ON u.ID = s.user_id WHERE {$clause} ORDER BY s.id ASC LIMIT %d", array_merge( $params, array( max( 1, $limit ) ) ) ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		return array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), ( $rows ?? array() ) );
	}
	public function find_many( array $ids ): array {
		global $wpdb;
		$table = Tables::subscriptions();

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$out = array();

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 테이블 이름과 placeholder 개수만 끼운다.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id IN ({$placeholders}) ORDER BY id ASC", $chunk ), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			foreach ( (array) $rows as $row ) {
				$out[] = Subscription::from_row( $row );
			}
		}

		usort( $out, static fn( Subscription $a, Subscription $b ): int => $a->id <=> $b->id );

		return $out;
	}
	public function active_ids_after( int $after_id, int $limit ): array {
		global $wpdb;
		$table = Tables::subscriptions();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 테이블 이름만 끼운다.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE status = %s AND id > %d ORDER BY id ASC LIMIT %d",
				SubscriptionStatus::active()->value,
				max( 0, $after_id ),
				max( 1, $limit )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', (array) $ids );
	}
	public function active_ids_page( int $page, int $size ): array {
		global $wpdb;
		$table = Tables::subscriptions();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 테이블 이름만 끼운다.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE status = %s ORDER BY id ASC LIMIT %d OFFSET %d",
				SubscriptionStatus::active()->value,
				max( 1, $size ),
				max( 0, ( $page - 1 ) * $size )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', (array) $ids );
	}
}
