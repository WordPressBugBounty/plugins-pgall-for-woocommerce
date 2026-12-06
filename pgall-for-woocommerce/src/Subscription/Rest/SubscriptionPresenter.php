<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Rest;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Models\SubscriptionLog;
use CodeMShop\PAFW\Subscription\Models\SubscriptionPlan;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Services\AdditionalCharger;
use CodeMShop\PAFW\Subscription\Services\AdminSettler;
use CodeMShop\PAFW\Subscription\Services\AmountChanger;
use CodeMShop\PAFW\Subscription\Services\RenewalScheduleSync;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class SubscriptionPresenter {
	public static function iso( ?\DateTimeImmutable $value ): ?string {
		return null === $value ? null : $value->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}
	public static function summary( Subscription $subscription ): array {
		$user    = get_userdata( $subscription->user_id );
		$product = wc_get_product( $subscription->product_id );
		$plan    = SubscriptionPlan::from_meta( 'yes', $subscription->period_unit, (string) $subscription->period_interval );

		return array(
			'id'              => $subscription->id,
			'status'          => $subscription->status->value,
			'status_label'    => $subscription->status->label(),
			'user'            => array(
				'id'    => $subscription->user_id,
				'name'  => $user instanceof \WP_User ? $user->display_name : '',
				'email' => $user instanceof \WP_User ? $user->user_email : '',
			),
			'product'         => array(
				'id'   => $subscription->product_id,
				'name' => $product instanceof \WC_Product ? $product->get_name() : '',
			),
			'amount'          => $subscription->amount,
			'period_label'    => $plan->label(),
			'next_payment_at' => self::iso( $subscription->next_payment_at ),
			'cancel_at'       => self::iso( $subscription->cancel_at ),
			'retry_count'     => $subscription->retry_count,
			'started_at'      => self::iso( $subscription->started_at ),
			'created_at'      => self::iso( $subscription->created_at ),
		);
	}
	public static function detail( Subscription $subscription ): array {
		$charger = AdditionalCharger::default();

		$summary            = self::summary( $subscription );
		$summary['user']    = array_merge( $summary['user'], self::contact( $subscription->user_id ) );
		$summary['product'] = array_merge( $summary['product'], array( 'edit_url' => self::edit_url( $subscription->product_id ) ) );

		return array_merge(
			$summary,
			array(
				'cancelled_at'        => self::iso( $subscription->cancelled_at ),
				'last_failed_at'      => self::iso( $subscription->last_failed_at ),
				'parent_order_id'     => $subscription->parent_order_id,
				'last_order_id'       => $subscription->last_order_id,
				'actions'             => self::actions( $subscription, null !== $charger->target_order( $subscription ) ),
				'renewal_schedule'    => self::renewal_schedule( $subscription ),
				'pre_renewal_notices' => self::pre_renewal_notices( $subscription ),
				'logs'                => self::logs( $subscription ),
				'orders'              => self::orders( $subscription ),
				'additional_charges'  => self::additional_charges( $charger->history( $subscription ) ),
			)
		);
	}
	private static function renewal_schedule( Subscription $subscription ): array {
		$info = ( new RenewalScheduleSync() )->inspect( $subscription );

		return array(
			'state'        => $info['state'],
			'scheduled_at' => self::iso( null === $info['scheduled_at'] ? null : new \DateTimeImmutable( '@' . $info['scheduled_at'] ) ),
		);
	}
	private static function pre_renewal_notices( Subscription $subscription ): array {
		$notices = apply_filters( 'pafw_subscription_pre_renewal_notices', array(), $subscription );

		$out = array();
		foreach ( $notices as $notice ) {
			if ( is_array( $notice ) && ! empty( $notice['scheduled_at'] ) ) {
				$out[] = array(
					'scheduled_at' => (string) $notice['scheduled_at'],
					'channel'      => (string) ( $notice['channel'] ?? '' ),
					'day'          => (int) ( $notice['day'] ?? 0 ),
				);
			}
		}

		return $out;
	}
	private static function contact( int $user_id ): array {
		$customer = new \WC_Customer( $user_id );

		$phone = $customer->get_billing_phone();
		if ( '' === $phone ) {
			$phone = $customer->get_shipping_phone();
		}

		$use_shipping = '' !== $customer->get_shipping_address_1();
		$postcode     = $use_shipping ? $customer->get_shipping_postcode() : $customer->get_billing_postcode();
		$line         = trim(
			( $use_shipping ? $customer->get_shipping_address_1() : $customer->get_billing_address_1() )
			. ' ' . ( $use_shipping ? $customer->get_shipping_address_2() : $customer->get_billing_address_2() )
		);
		$address      = '' === $line ? '' : ( '' === $postcode ? $line : sprintf( '(%s) %s', $postcode, $line ) );

		return array(
			'phone'    => $phone,
			'address'  => $address,
			'edit_url' => get_edit_user_link( $user_id ),
		);
	}
	private static function edit_url( int $product_id ): string {
		return (string) get_edit_post_link( $product_id, 'raw' );
	}
	public static function actions( Subscription $subscription, bool $has_charge_order ): array {
		$status  = $subscription->status;
		$actions = array();

		if ( SubscriptionStatus::past_due() === $status ) {
			$actions[] = 'charge';
		}
		if ( $status->is_renewable() ) {
			$actions[] = 'settle';
		}
		if ( $status->can_transition_to( SubscriptionStatus::active(), true ) ) {
			$actions[] = 'activate';
		}
		if ( $status->can_transition_to( SubscriptionStatus::paused(), true ) ) {
			$actions[] = 'pause';
		}
		if ( $status->can_transition_to( SubscriptionStatus::cancelled(), true ) ) {
			$actions[] = 'cancel';
		}
		if ( in_array( $status, array( SubscriptionStatus::active(), SubscriptionStatus::paused() ), true ) ) {
			$actions[] = 'change_next_payment';
		}
		if ( in_array( $status, AmountChanger::allowed(), true ) ) {
			$actions[] = 'change_amount';
		}
		if ( SubscriptionStatus::pending() !== $status && $has_charge_order ) {
			$actions[] = 'additional_charge';
		}

		return $actions;
	}
	private static function logs( Subscription $subscription ): array {
		return array_map(
			static fn( SubscriptionLog $log ): array => array(
				'id'         => $log->id,
				'event'      => $log->event,
				'from'       => $log->from_status?->value,
				'to'         => $log->to_status?->value,
				'actor'      => $log->actor->to_string(),
				'context'    => $log->context,
				'created_at' => self::iso( $log->created_at ),
			),
			( new LogRepository() )->for_subscription( $subscription->id, 100 )
		);
	}
	private static function orders( Subscription $subscription ): array {
		$orders = wc_get_orders(
			array(
				'limit'      => 20,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'status'     => 'any',
				'meta_key'   => '_pafw_subscription_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => (string) $subscription->id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);

		$rows = array();
		foreach ( $orders as $order ) {
			// 조회 조건이 무시되는 저장소를 만나도 다른 구독의 주문을 보여 주지 않는다.
			if ( (string) $subscription->id !== (string) $order->get_meta( '_pafw_subscription_id' ) ) {
				continue;
			}

			$manual = $order->get_meta( AdminSettler::META_MANUAL );
			$rows[] = array(
				'id'         => $order->get_id(),
				'number'     => (string) $order->get_order_number(),
				'type'       => (string) $order->get_meta( '_pafw_order_type' ),
				'status'     => $order->get_status(),
				'total'      => (string) $order->get_total(),
				'manual'     => is_array( $manual ),
				'created_at' => self::iso( null !== $order->get_date_created() ? \DateTimeImmutable::createFromMutable( $order->get_date_created()->setTimezone( new \DateTimeZone( 'UTC' ) ) ) : null ),
				'edit_url'   => $order->get_edit_order_url(),
			);
		}

		return $rows;
	}
	private static function additional_charges( array $history ): array {
		$rows = array();
		foreach ( $history as $transaction_id => $item ) {
			$rows[] = array(
				'transaction_id' => (string) $transaction_id,
				'status'         => (string) ( $item['status'] ?? '' ),
				'amount'         => (string) ( $item['charged_amount'] ?? '' ),
				'authorized_at'  => (string) ( $item['auth_date'] ?? '' ),
			);
		}

		return $rows;
	}
}
