<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Support;

defined( 'ABSPATH' ) || exit;
final class NamedLock {
	public static function name( string $key ): string {
		global $wpdb;

		return substr( $wpdb->prefix . 'pafw_' . $key, 0, 64 );
	}
	public static function acquire( string $key ): bool {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::name( $key ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	public static function release( string $key ): void {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name( $key ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
