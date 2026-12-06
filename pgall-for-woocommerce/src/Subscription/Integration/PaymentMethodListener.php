<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Services\RetryNow;
use CodeMShop\PAFW\Subscription\Support\Logger;

defined( 'ABSPATH' ) || exit;
final class PaymentMethodListener {
	public static function register(): void {
		add_action( 'woocommerce_new_payment_token', array( self::class, 'handle' ), 20, 2 );
	}
	public static function unregister(): void {
		remove_action( 'woocommerce_new_payment_token', array( self::class, 'handle' ), 20 );
	}
	public static function handle( $token_id, $token = null ): void {
		try {
			if ( ! $token instanceof \WC_Payment_Token || $token->get_user_id() < 1 ) {
				return;
			}

			$subscription = ( new SubscriptionRepository() )->find_by_user( $token->get_user_id() );
			if ( null === $subscription || SubscriptionStatus::past_due() !== $subscription->status ) {
				return;
			}

			$default = \WC_Payment_Tokens::get_customer_default_token( $token->get_user_id() );
			if ( ! $default instanceof \WC_Payment_Token || $default->get_id() !== (int) $token_id ) {
				return;
			}

			RetryNow::default()->schedule_after_card_change( $subscription->id );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Retry after card change failed for token %d: %s', (int) $token_id, $e->getMessage() ) );
		}
	}
}
