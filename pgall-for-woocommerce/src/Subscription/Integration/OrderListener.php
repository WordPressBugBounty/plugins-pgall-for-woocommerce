<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use CodeMShop\PAFW\Subscription\Services\SubscriptionCreator;

defined( 'ABSPATH' ) || exit;
final class OrderListener {
	public static function register(): void {
		add_action( 'woocommerce_order_status_processing', array( self::class, 'handle' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'handle' ), 20, 1 );
	}
	public static function handle( $order_id ): void {
		try {
			$order = wc_get_order( (int) $order_id );
			if ( $order instanceof \WC_Order ) {
				SubscriptionCreator::default()->create_from_order( $order );
			}
		} catch ( \Throwable $e ) {
			wc_get_logger()->error(
				sprintf( 'Subscription creation failed for order %d: %s', (int) $order_id, $e->getMessage() ),
				array( 'source' => 'pafw-subscription' )
			);
		}
	}
}
