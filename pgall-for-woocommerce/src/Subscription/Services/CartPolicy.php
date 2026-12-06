<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;

defined( 'ABSPATH' ) || exit;
final class CartPolicy {

	public const MULTIPLE = 'multiple_subscriptions';
	public const QUANTITY = 'quantity';
	public const MIXED    = 'mixed';
	public const COUPON   = 'coupon';
	public static function cart_errors( array $lines, bool $has_coupon ): array {
		$subscriptions = array_values( array_filter( $lines, static fn( array $line ): bool => $line['subscription'] ) );

		if ( array() === $subscriptions ) {
			return array();
		}

		$errors = array();

		if ( count( $subscriptions ) > 1 ) {
			$errors[] = self::MULTIPLE;
		}

		foreach ( $subscriptions as $line ) {
			if ( 1 !== $line['quantity'] ) {
				$errors[] = self::QUANTITY;
				break;
			}
		}

		if ( count( $subscriptions ) !== count( $lines ) ) {
			$errors[] = self::MIXED;
		}

		if ( $has_coupon ) {
			$errors[] = self::COUPON;
		}

		return $errors;
	}
	public static function should_redirect_guest( bool $is_checkout_page, bool $logged_in, bool $is_order_endpoint, bool $cart_has_subscription ): bool {
		return $is_checkout_page && ! $logged_in && ! $is_order_endpoint && $cart_has_subscription;
	}
	public static function can_purchase_with( ?SubscriptionStatus $existing ): bool {
		return SubscriptionStatus::paused() !== $existing && SubscriptionStatus::pending() !== $existing;
	}
}
