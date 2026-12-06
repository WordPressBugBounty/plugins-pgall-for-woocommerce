<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class StaleRenewalCleaner {

	public const DEFAULT_MINUTES = 30;

	private const BATCH = 50;
	public function run(): int {
		$minutes = (int) apply_filters( 'pafw_subscription_stale_pending_minutes', self::DEFAULT_MINUTES );
		$minutes = max( 1, $minutes );
		$limit   = Utc::now()->getTimestamp() - ( $minutes * MINUTE_IN_SECONDS );

		$orders = wc_get_orders(
			array(
				'limit'        => self::BATCH,
				'status'       => 'pending',
				'date_created' => '<' . $limit,
				'meta_key'     => SubscriptionCreator::META_ORDER_TYPE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => 'renewal', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);

		$count = 0;
		foreach ( $orders as $order ) {
			// 조회 조건이 무시되는 저장소를 만나도 갱신 주문이 아닌 주문은 건드리지 않는다.
			if ( 'renewal' !== $order->get_meta( SubscriptionCreator::META_ORDER_TYPE ) ) {
				continue;
			}

			try {
				$order->update_status( 'failed', __( '결제 결과를 받지 못한 채 시간이 지나 실패로 처리했습니다.', 'pgall-for-woocommerce' ) );
				++$count;
			} catch ( \Throwable $e ) {
				Logger::error( sprintf( 'Could not fail stale renewal order %d: %s', $order->get_id(), $e->getMessage() ) );
			}
		}

		return $count;
	}
}
