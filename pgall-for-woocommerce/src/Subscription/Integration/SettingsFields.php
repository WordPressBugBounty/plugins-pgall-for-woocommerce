<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use CodeMShop\PAFW\Subscription\Services\RetryPolicy;
use CodeMShop\PAFW\Subscription\Support\Settings;

defined( 'ABSPATH' ) || exit;
final class SettingsFields {

	public const FIELD_RETRY_SCHEDULE = 'pafw-sub-retry-schedule';
	public const FIELD_GRACE_DAYS     = 'pafw-sub-grace-days';
	public static function register(): void {
		add_filter( 'msshelper_get_' . self::FIELD_RETRY_SCHEDULE, array( self::class, 'read_retry_schedule' ) );
		add_filter( 'msshelper_get_' . self::FIELD_GRACE_DAYS, array( self::class, 'read_grace_days' ) );
		add_action( 'update_' . self::FIELD_RETRY_SCHEDULE, array( self::class, 'save_retry_schedule' ) );
		add_action( 'update_' . self::FIELD_GRACE_DAYS, array( self::class, 'save_grace_days' ) );
	}
	public static function read_retry_schedule(): string {
		return implode( ', ', Settings::retry_policy()->schedule() );
	}
	public static function read_grace_days(): string {
		return (string) Settings::retry_policy()->grace_days();
	}
	public static function save_retry_schedule(): void {
		$raw   = isset( $_REQUEST[ self::FIELD_RETRY_SCHEDULE ] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST[ self::FIELD_RETRY_SCHEDULE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$parts = array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), static fn ( string $part ): bool => '' !== $part ) );

		if ( array() === $parts || count( $parts ) > 5 ) {
			wp_send_json_error( __( '결제 재시도 간격은 1~30일 사이의 값을 쉼표로 구분해 최대 5개까지 입력하세요.', 'pgall-for-woocommerce' ) );
		}

		foreach ( $parts as $days ) {
			if ( ! ctype_digit( $days ) || (int) $days < 1 || (int) $days > 30 ) {
				wp_send_json_error( __( '결제 재시도 간격은 1~30일 사이의 값을 쉼표로 구분해 최대 5개까지 입력하세요.', 'pgall-for-woocommerce' ) );
			}
		}

		update_option( Settings::OPTION_RETRY_SCHEDULE, RetryPolicy::sanitize_schedule( array_map( 'intval', $parts ) ) );
	}
	public static function save_grace_days(): void {
		$raw = isset( $_REQUEST[ self::FIELD_GRACE_DAYS ] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST[ self::FIELD_GRACE_DAYS ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! ctype_digit( $raw ) || (int) $raw > 30 ) {
			wp_send_json_error( __( '유예 기간은 0~30일 사이로 입력하세요.', 'pgall-for-woocommerce' ) );
		}

		update_option( Settings::OPTION_GRACE_DAYS, (int) $raw );
	}
}
