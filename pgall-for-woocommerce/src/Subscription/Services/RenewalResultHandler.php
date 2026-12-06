<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\Settings;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class RenewalResultHandler {

	public const META_MANUAL_ADMIN = '_pafw_manual_admin';

	public const META_SETTLED = '_pafw_renewal_settled';
	private SubscriptionRepository $subscriptions;
	private StateMachine $machine;
	public function __construct( SubscriptionRepository $subscriptions, StateMachine $machine ) {
		$this->subscriptions = $subscriptions;
		$this->machine       = $machine;
	}
	public static function default(): self {
		$subscriptions = new SubscriptionRepository();

		return new self( $subscriptions, new StateMachine( $subscriptions, new LogRepository() ) );
	}
	public function settle( \WC_Order $order ): bool {
		if ( 'renewal' !== $order->get_meta( SubscriptionCreator::META_ORDER_TYPE ) || 'yes' === $order->get_meta( self::META_SETTLED ) ) {
			return false;
		}

		$status = $order->get_status();
		$paid   = in_array( $status, array( 'processing', 'completed' ), true );
		if ( ! $paid && 'failed' !== $status ) {
			return false;
		}

		$subscription = $this->subscriptions->find( (int) $order->get_meta( SubscriptionCreator::META_SUBSCRIPTION_ID ) );
		if ( null === $subscription ) {
			return false;
		}

		if ( ! $subscription->status->is_renewable() ) {
			// 일시정지/해지 뒤에 도착한 결과: 구독은 건드리지 않고 운영자가 볼 수 있게 남긴다.
			$order->add_order_note(
				sprintf(
					// translators: 1: subscription id, 2: status.
					__( '구독 #%1$d이 %2$s 상태라 이 갱신 결과를 구독에 반영하지 않았습니다. 확인이 필요합니다.', 'pgall-for-woocommerce' ),
					$subscription->id,
					$subscription->status->label()
				)
			);
			$this->mark_settled( $order );

			return false;
		}

		if ( $paid ) {
			$this->succeed( $subscription, $order );
		} else {
			$this->fail( $subscription, $order );
		}

		$this->mark_settled( $order );

		return true;
	}
	private function succeed( Subscription $subscription, \WC_Order $order ): void {
		$now     = Utc::now();
		$cycle   = CycleCalculator::after_success( $subscription, $now, Settings::renewal_anchor() );
		$skipped = $cycle['skipped_cycles'];
		unset( $cycle['skipped_cycles'] );

		$changes = array_merge(
			$cycle,
			array(
				'retry_count'    => 0,
				'last_failed_at' => null,
				'last_order_id'  => $order->get_id(),
			)
		);
		$context = array(
			'order_id'       => $order->get_id(),
			'skipped_cycles' => $skipped,
		);

		// 관리자가 수동으로 처리한 갱신(갱신완료처리)은 처리한 관리자를 주체로 남긴다.
		$admin_id = (int) $order->get_meta( self::META_MANUAL_ADMIN );
		$actor    = $admin_id > 0 ? Actor::admin( $admin_id ) : Actor::system();
		if ( $admin_id > 0 ) {
			$context['manual'] = true;
		}

		if ( SubscriptionStatus::past_due() === $subscription->status ) {
			$fresh = $this->machine->transition( $subscription, SubscriptionStatus::active(), $actor, $changes, 'renewed', $context );
		} else {
			$fresh = $this->machine->record_change( $subscription, $actor, $changes, 'renewed', $context );
		}

		$order->add_order_note(
			sprintf(
				// translators: %d: subscription id.
				__( '구독 #%d 갱신 결제가 완료되었습니다.', 'pgall-for-woocommerce' ),
				$subscription->id
			)
		);
		do_action( 'pafw_subscription_renewal_completed', $fresh, $order );
	}
	private function fail( Subscription $subscription, \WC_Order $order ): void {
		$now     = Utc::now();
		$attempt = $subscription->retry_count + 1;
		$policy  = Settings::retry_policy();
		$retry   = $policy->next_retry_at( $now, $attempt );

		$changes = array(
			'retry_count'     => $attempt,
			'last_failed_at'  => $now,
			'last_order_id'   => $order->get_id(),
			'next_payment_at' => $retry,
		);
		$context = array(
			'order_id'      => $order->get_id(),
			'attempt'       => $attempt,
			'next_retry_at' => Utc::format( $retry ),
			'exhausted'     => null === $retry,
		);

		if ( SubscriptionStatus::active() === $subscription->status ) {
			$fresh = $this->machine->transition( $subscription, SubscriptionStatus::past_due(), Actor::system(), $changes, 'renewal_failed', $context );
		} else {
			$fresh = $this->machine->record_change( $subscription, Actor::system(), $changes, 'renewal_failed', $context );
		}

		$order->add_order_note(
			sprintf(
				// translators: 1: subscription id, 2: attempt number.
				__( '구독 #%1$d 갱신 결제가 실패했습니다 (%2$d번째 실패).', 'pgall-for-woocommerce' ),
				$subscription->id,
				$attempt
			)
		);
		do_action( 'pafw_subscription_renewal_failed', $fresh, $order, $attempt );
	}
	private function mark_settled( \WC_Order $order ): void {
		$order->update_meta_data( self::META_SETTLED, 'yes' );
		$order->save_meta_data();
	}
}
