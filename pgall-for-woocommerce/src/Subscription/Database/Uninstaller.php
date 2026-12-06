<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Database;

use CodeMShop\PAFW\Subscription\Services\BulkAmountRunner;
use CodeMShop\PAFW\Subscription\Services\PreRenewalNoticeScheduler;
use CodeMShop\PAFW\Subscription\Services\RenewalScheduler;
use CodeMShop\PAFW\Subscription\Services\StatsScheduler;
use CodeMShop\PAFW\Subscription\Support\Settings;

defined( 'ABSPATH' ) || exit;
final class Uninstaller {
	public static function maybe_run(): bool {
		if ( ! Settings::delete_data_on_uninstall() ) {
			return false;
		}

		self::run();

		return true;
	}
	public static function run(): void {
		self::unschedule();
		self::delete_options();
		self::delete_transients();

		// 테이블과 DB 버전 옵션.
		Installer::uninstall();
	}
	public static function unschedule(): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		foreach ( array( RenewalScheduler::HOOK_PROCESS, RenewalScheduler::HOOK_RENEW, PreRenewalNoticeScheduler::HOOK, StatsScheduler::HOOK, BulkAmountRunner::HOOK ) as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}
	private static function delete_options(): void {
		global $wpdb;

		$patterns = array(
			'pafw\_sub\_%',
			'pafw\_bulk\_%',
			'pafw\_stats\_cache\_version',
			'woocommerce\_pafw\_subscription\_%\_settings',
		);

		foreach ( $patterns as $pattern ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $pattern ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 정리 작업.
		}

		wp_cache_flush();
	}
	private static function delete_transients(): void {
		global $wpdb;

		foreach ( array( 'pafw\_stats\_%', 'pafw\_sub\_blocked\_delete\_%' ) as $pattern ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 정리 작업.
				$wpdb->prepare(
					'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
					$wpdb->options,
					'\_transient\_' . $pattern,
					'\_transient\_timeout\_' . $pattern
				)
			);
		}
	}
}
