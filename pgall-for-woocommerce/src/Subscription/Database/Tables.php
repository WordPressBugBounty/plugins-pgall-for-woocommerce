<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Database;

defined( 'ABSPATH' ) || exit;
final class Tables {
	public static function subscriptions(): string {
		global $wpdb;
		return $wpdb->prefix . 'pafw_subscriptions';
	}
	public static function logs(): string {
		global $wpdb;
		return $wpdb->prefix . 'pafw_subscription_logs';
	}
	public static function stats_daily(): string {
		global $wpdb;
		return $wpdb->prefix . 'pafw_stats_daily';
	}
}
