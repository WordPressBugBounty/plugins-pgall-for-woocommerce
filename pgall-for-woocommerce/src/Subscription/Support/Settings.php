<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Support;

use CodeMShop\PAFW\Subscription\Services\RetryPolicy;

defined( 'ABSPATH' ) || exit;
final class Settings {

	public const OPTION_RETRY_SCHEDULE = 'pafw_sub_retry_schedule';
	public const OPTION_GRACE_DAYS     = 'pafw_sub_grace_days';
	public const OPTION_RENEWAL_ANCHOR = 'pafw_sub_renewal_anchor';
	public const OPTION_DELETE_DATA    = 'pafw_sub_delete_data';
	public const ANCHOR_KEEP           = 'keep';
	public const ANCHOR_SHIFT          = 'shift';
	public static function retry_policy(): RetryPolicy {
		$schedule = get_option( self::OPTION_RETRY_SCHEDULE, RetryPolicy::DEFAULT_SCHEDULE );
		$schedule = apply_filters( 'pafw_subscription_retry_schedule', $schedule );

		$grace = get_option( self::OPTION_GRACE_DAYS, RetryPolicy::DEFAULT_GRACE_DAYS );
		$grace = is_numeric( $grace ) && (int) $grace >= 0 ? (int) $grace : RetryPolicy::DEFAULT_GRACE_DAYS;

		return new RetryPolicy( RetryPolicy::sanitize_schedule( $schedule ), $grace );
	}
	public static function renewal_anchor(): string {
		$value = get_option( self::OPTION_RENEWAL_ANCHOR, self::ANCHOR_KEEP );

		return self::ANCHOR_SHIFT === $value ? self::ANCHOR_SHIFT : self::ANCHOR_KEEP;
	}
	public static function delete_data_on_uninstall(): bool {
		return 'yes' === get_option( self::OPTION_DELETE_DATA, 'no' );
	}
}
