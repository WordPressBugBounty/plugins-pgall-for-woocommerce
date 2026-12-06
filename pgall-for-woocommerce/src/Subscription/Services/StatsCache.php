<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

defined( 'ABSPATH' ) || exit;
final class StatsCache {

	public const OPTION = 'pafw_stats_cache_version';
	public const TTL    = 300;
	public static function remember( string $name, string $variant, callable $compute ): array {
		$key    = 'pafw_stats_' . md5( $name . '|' . $variant . '|' . self::version() );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$value = (array) $compute();
		set_transient( $key, $value, self::TTL );

		return $value;
	}
	public static function flush(): void {
		update_option( self::OPTION, (string) microtime( true ), false );
	}
	private static function version(): string {
		return (string) get_option( self::OPTION, '0' );
	}
}
