<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Models\Subscription;

defined( 'ABSPATH' ) || exit;
final class RenewalOrderFactory {

	public const META_PERIOD_KEY = '_pafw_period_key';
	public static function create( Subscription $subscription, string $period_key, ?\WC_Payment_Token $token, ?string $amount = null ): \WC_Order {
		$product = wc_get_product( $subscription->product_id );
		if ( ! $product instanceof \WC_Product ) {
			throw new \RuntimeException( 'Subscription product no longer exists.' );
		}
		$args = apply_filters(
			'pafw_subscription_renewal_order_args',
			array(
				'customer_id' => $subscription->user_id,
				'status'      => 'pending',
				'created_via' => 'pafw_subscription',
			),
			$subscription
		);
		// 필터 결과는 믿지 않는다.
		$args = is_array( $args ) ? $args : array(); // @phpstan-ignore function.alreadyNarrowedType

		$args['customer_id'] = $subscription->user_id;
		$args['status']      = 'pending';

		$order = wc_create_order( $args );
		if ( ! $order instanceof \WC_Order ) {
			throw new \RuntimeException( 'Could not create renewal order.' );
		}

		// 구독 금액이 곧 총액이므로 라인 금액을 그대로 쓰고 세금은 다시 계산하지 않는다.
		$order->add_product(
			$product,
			1,
			array(
				'subtotal' => $amount ?? $subscription->amount,
				'total'    => $amount ?? $subscription->amount,
			)
		);

		AddressCopier::copy_to_order( $subscription->user_id, $order );

		if ( null !== $token ) {
			$order->set_payment_method( $token->get_gateway_id() );
			$order->add_payment_token( $token );
		}

		$order->update_meta_data( SubscriptionCreator::META_SUBSCRIPTION_ID, (string) $subscription->id );
		$order->update_meta_data( SubscriptionCreator::META_ORDER_TYPE, 'renewal' );
		$order->update_meta_data( self::META_PERIOD_KEY, $period_key );
		$order->calculate_totals( false );
		$order->save();

		return $order;
	}
}
