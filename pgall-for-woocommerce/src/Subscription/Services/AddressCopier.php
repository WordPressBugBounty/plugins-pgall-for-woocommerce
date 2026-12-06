<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

defined( 'ABSPATH' ) || exit;
final class AddressCopier {
	public static function copy_to_order( int $customer_id, \WC_Order $order ): void {
		if ( $customer_id < 1 || false === get_userdata( $customer_id ) ) {
			throw new \InvalidArgumentException( 'Unknown customer.' );
		}

		$customer = new \WC_Customer( $customer_id );

		$order->set_address( $customer->get_billing(), 'billing' );

		if ( self::has_shippable_item( $order ) ) {
			$order->set_address( $customer->get_shipping(), 'shipping' );
		}
	}
	private static function has_shippable_item( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$product = $item->get_product();

				if ( $product instanceof \WC_Product && $product->needs_shipping() ) {
					return true;
				}
			}
		}

		return false;
	}
}
