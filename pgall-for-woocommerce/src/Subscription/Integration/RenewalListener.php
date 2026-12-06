<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use CodeMShop\PAFW\Subscription\Services\RenewalResultHandler;
use CodeMShop\PAFW\Subscription\Support\Logger;

defined( 'ABSPATH' ) || exit;
final class RenewalListener {
	public static function register(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'handle' ), 20, 4 );
	}
	public static function unregister(): void {
		remove_action( 'woocommerce_order_status_changed', array( self::class, 'handle' ), 20 );
	}
	public static function handle( $order_id, $from = '', $to = '', $order = null ): void {
		unset( $from, $to );

		try {
			$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
			if ( $order instanceof \WC_Order ) {
				RenewalResultHandler::default()->settle( $order );
			}
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Renewal result handling failed for order %d: %s', (int) $order_id, $e->getMessage() ) );
		}
	}
}
