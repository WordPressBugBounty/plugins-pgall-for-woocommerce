<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Database;

use CodeMShop\PAFW\Subscription\Support\NamedLock;

defined( 'ABSPATH' ) || exit;
final class Installer {

	public const DB_VERSION = '3';
	public const OPTION     = 'pafw_sub_db_version';
	public const LOCK       = 'install';
	public static function maybe_install(): bool {
		if ( self::DB_VERSION === get_option( self::OPTION ) ) {
			return false;
		}

		// 플러그인 업데이트 직후 여러 요청이 동시에 들어와도 한 요청만 업그레이드한다. 나머지는 건너뛰고(다음 요청에서 버전을 다시 확인) 기다리지 않는다.
		if ( ! NamedLock::acquire( self::LOCK ) ) {
			return false;
		}

		try {
			// 잠금을 기다리는 사이 다른 요청이 끝냈을 수 있다.
			if ( self::DB_VERSION === get_option( self::OPTION, null ) ) {
				return false;
			}

			self::install();
		} finally {
			NamedLock::release( self::LOCK );
		}

		return true;
	}
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$subs    = Tables::subscriptions();
		$logs    = Tables::logs();
		$stats   = Tables::stats_daily();

		dbDelta(
			"CREATE TABLE {$subs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL,
  amount decimal(12,2) NOT NULL,
  period_unit varchar(10) NOT NULL,
  period_interval int(10) unsigned NOT NULL DEFAULT 1,
  next_payment_at datetime DEFAULT NULL,
  cancel_at datetime DEFAULT NULL,
  started_at datetime DEFAULT NULL,
  cancelled_at datetime DEFAULT NULL,
  parent_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  last_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  retry_count int(10) unsigned NOT NULL DEFAULT 0,
  last_failed_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  cycle_anchor_at datetime DEFAULT NULL,
  cycle_index int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY user_id (user_id),
  KEY status_next_payment (status,next_payment_at)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$logs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subscription_id bigint(20) unsigned NOT NULL,
  event varchar(50) NOT NULL,
  from_status varchar(20) DEFAULT NULL,
  to_status varchar(20) DEFAULT NULL,
  actor varchar(32) NOT NULL,
  context longtext DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY subscription_created (subscription_id,created_at)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$stats} (
  stat_date date NOT NULL,
  active_count int(10) unsigned DEFAULT NULL,
  mrr decimal(14,2) DEFAULT NULL,
  new_count int(10) unsigned NOT NULL DEFAULT 0,
  cancelled_count int(10) unsigned NOT NULL DEFAULT 0,
  failed_count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (stat_date)
) {$charset};"
		);

		self::backfill_cycle_anchor();
		self::allow_null_stats();

		update_option( self::OPTION, self::DB_VERSION );
	}
	private static function backfill_cycle_anchor(): void {
		global $wpdb;
		$table = Tables::subscriptions();

		$wpdb->query( "UPDATE {$table} SET cycle_anchor_at = COALESCE( started_at, created_at ) WHERE cycle_anchor_at IS NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	private static function allow_null_stats(): void {
		global $wpdb;
		$table = Tables::stats_daily();

		$columns = array(
			'active_count' => 'int(10) unsigned DEFAULT NULL',
			'mrr'          => 'decimal(14,2) DEFAULT NULL',
		);

		foreach ( $columns as $column => $definition ) {
			$info = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( is_array( $info ) && 'NO' === $info['Null'] ) {
				$wpdb->query( "ALTER TABLE {$table} MODIFY {$column} {$definition}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 테이블과 컬럼 이름, 정의는 이 클래스의 고정값이다.
			}
		}
	}
	public static function uninstall(): void {
		global $wpdb;

		foreach ( array( Tables::subscriptions(), Tables::logs(), Tables::stats_daily() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		delete_option( self::OPTION );
	}
}
