<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Integration\ProductMeta;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Models\SubscriptionPlan;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\PeriodCalculator;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class SubscriptionCreator {

	public const META_SUBSCRIPTION_ID = '_pafw_subscription_id';
	public const META_ORDER_TYPE      = '_pafw_order_type';
	private SubscriptionRepository $subscriptions;
	private StateMachine $machine;
	public function __construct( SubscriptionRepository $subscriptions, StateMachine $machine ) {
		$this->subscriptions = $subscriptions;
		$this->machine       = $machine;
	}
	public static function default(): self {
		$subscriptions = new SubscriptionRepository();
		$logs          = new LogRepository();

		return new self( $subscriptions, new StateMachine( $subscriptions, $logs ) );
	}
	public function create_from_order( \WC_Order $order ): ?Subscription {
		$user_id = $order->get_customer_id();
		if ( $user_id < 1 ) {
			return null;
		}

		$found = $this->find_plan( $order );
		if ( null === $found ) {
			return null;
		}

		list( $product, $plan ) = $found;

		$amount = wc_format_decimal( $order->get_total(), 2 );
		if ( (float) $amount <= 0 ) {
			return null;
		}

		// 이미 처리한 주문.
		$linked = (int) $order->get_meta( self::META_SUBSCRIPTION_ID );
		if ( $linked > 0 ) {
			return $this->subscriptions->find( $linked );
		}

		$existing = $this->subscriptions->find_by_user( $user_id );

		$context = array( 'order_id' => $order->get_id() );
		if ( ! $this->has_payment_token( $order, $user_id ) ) {
			$context['no_payment_token'] = true;
		}

		$fields = array(
			'product_id'      => $product->get_id(),
			'amount'          => $amount,
			'period_unit'     => $plan->unit,
			'period_interval' => $plan->interval,
			'last_order_id'   => $order->get_id(),
		);

		if ( null === $existing ) {
			$subscription = $this->create_new( $order, $user_id, $fields );
			$result       = $this->activate( $subscription, $order, $plan, $context );

			return $this->finish( $order, $result, true );
		}

		return $this->handle_existing( $existing, $order, $plan, $fields, $context );
	}
	private function handle_existing( Subscription $existing, \WC_Order $order, SubscriptionPlan $plan, array $fields, array $context ): ?Subscription {
		$order_id = $order->get_id();

		// 같은 주문을 이미 처리한 경우 (주문 메타 저장이 누락된 경우 포함).
		if ( $existing->parent_order_id === $order_id || $existing->last_order_id === $order_id ) {
			if ( SubscriptionStatus::pending() === $existing->status ) {
				return $this->finish( $order, $this->activate( $existing, $order, $plan, $context ), true );
			}

			return $this->finish( $order, $existing, false );
		}

		$actor = Actor::customer();
		$start = $this->paid_at( $order );
		$next  = PeriodCalculator::add( $start, $plan->unit, $plan->interval );

		switch ( $existing->status ) {
			case SubscriptionStatus::cancelled():
			case SubscriptionStatus::expired():
				$reset   = array_merge(
					$fields,
					array(
						'parent_order_id' => $order_id,
						'cancel_at'       => null,
						'cancelled_at'    => null,
						'retry_count'     => 0,
						'last_failed_at'  => null,
						'next_payment_at' => null,
						'started_at'      => null,
						'cycle_anchor_at' => null,
						'cycle_index'     => 0,
					)
				);
				$pending = $this->machine->transition( $existing, SubscriptionStatus::pending(), $actor, $reset, 'resubscribed', $context );

				return $this->finish( $order, $this->activate( $pending, $order, $plan, $context ), true );

			case SubscriptionStatus::active():
				$changed = $this->machine->record_change(
					$existing,
					$actor,
					array_merge(
						$fields,
						array(
							'next_payment_at' => $next,
							'retry_count'     => 0,
							'last_failed_at'  => null,
							'cycle_anchor_at' => $start,
							'cycle_index'     => 0,
						)
					),
					'plan_changed',
					$context
				);

				return $this->finish( $order, $changed, false );

			case SubscriptionStatus::past_due():
			case SubscriptionStatus::pending_cancel():
				$event   = SubscriptionStatus::past_due() === $existing->status ? 'plan_changed_recovered' : 'plan_changed_resumed';
				$changed = $this->machine->transition(
					$existing,
					SubscriptionStatus::active(),
					$actor,
					array_merge(
						$fields,
						array(
							'next_payment_at' => $next,
							'retry_count'     => 0,
							'last_failed_at'  => null,
							'cancel_at'       => null,
							'cycle_anchor_at' => $start,
							'cycle_index'     => 0,
						)
					),
					$event,
					$context
				);

				return $this->finish( $order, $changed, false );
		}

		// 일시정지/대기 중인 구독: 체크아웃에서 막지만 결제가 이미 끝난 경우를 대비해 건드리지 않고 관리자에게 알린다.
		$order->add_order_note(
			sprintf(
				// translators: 1: subscription id, 2: status.
				__( '구독 #%1$d이 %2$s 상태라 구독을 변경하지 않았습니다. 확인이 필요합니다.', 'pgall-for-woocommerce' ),
				$existing->id,
				$existing->status->label()
			)
		);

		return null;
	}
	private function create_new( \WC_Order $order, int $user_id, array $fields ): Subscription {
		$draft = new Subscription(
			0,
			$user_id,
			(int) $fields['product_id'],
			SubscriptionStatus::pending(),
			(string) $fields['amount'],
			(string) $fields['period_unit'],
			(int) $fields['period_interval'],
			null,
			null,
			null,
			null,
			$order->get_id(),
			$order->get_id()
		);

		try {
			return $this->subscriptions->insert( $draft );
		} catch ( \RuntimeException $e ) {
			// 같은 고객의 구독이 동시에 만들어졌다면 그 구독이 이 주문의 것인지 확인한다.
			$other = $this->subscriptions->find_by_user( $user_id );
			if ( null !== $other && $other->parent_order_id === $order->get_id() ) {
				return $other;
			}

			throw $e;
		}
	}
	private function activate( Subscription $pending, \WC_Order $order, SubscriptionPlan $plan, array $context ): Subscription {
		if ( SubscriptionStatus::pending() !== $pending->status ) {
			return $pending;
		}

		$start = $this->paid_at( $order );

		return $this->machine->transition(
			$pending,
			SubscriptionStatus::active(),
			Actor::system(),
			array(
				'started_at'      => $start,
				'next_payment_at' => PeriodCalculator::add( $start, $plan->unit, $plan->interval ),
				'last_order_id'   => $order->get_id(),
				'cycle_anchor_at' => $start,
				'cycle_index'     => 0,
			),
			'activated',
			$context
		);
	}
	private function finish( \WC_Order $order, Subscription $subscription, bool $created ): Subscription {
		$order->update_meta_data( self::META_SUBSCRIPTION_ID, (string) $subscription->id );
		$order->update_meta_data( self::META_ORDER_TYPE, 'initial' );
		$order->save();

		if ( $created ) {
			$order->add_order_note(
				sprintf(
					// translators: %d: subscription id.
					__( '구독 #%d이 시작되었습니다.', 'pgall-for-woocommerce' ),
					$subscription->id
				)
			);
			do_action( 'pafw_subscription_created', $subscription, $order );
		} else {
			$order->add_order_note(
				sprintf(
					// translators: %d: subscription id.
					__( '구독 #%d에 이 주문이 반영되었습니다.', 'pgall-for-woocommerce' ),
					$subscription->id
				)
			);
		}

		return $subscription;
	}
	private function find_plan( \WC_Order $order ): ?array {
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$plan = ProductMeta::plan_for( $product );
			if ( $plan->enabled ) {
				return array( $product, $plan );
			}
		}

		return null;
	}
	private function paid_at( \WC_Order $order ): \DateTimeImmutable {
		$paid = $order->get_date_paid();
		if ( null === $paid ) {
			return Utc::now();
		}

		return ( new \DateTimeImmutable( '@' . $paid->getTimestamp() ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
	}
	private function has_payment_token( \WC_Order $order, int $user_id ): bool {
		if ( array() !== $order->get_payment_tokens() ) {
			return true;
		}

		return null !== \WC_Payment_Tokens::get_customer_default_token( $user_id ) || array() !== \WC_Payment_Tokens::get_customer_tokens( $user_id );
	}
}
