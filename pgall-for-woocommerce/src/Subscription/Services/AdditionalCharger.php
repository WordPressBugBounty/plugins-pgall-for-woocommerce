<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\InputLimits;
use CodeMShop\PAFW\Subscription\Support\NamedLock;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 화면에는 사유 코드로 고른 안내 문구만 출력한다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class AdditionalCharger {

	public const HISTORY_META = '_pafw_additional_charge_history';
	private SubscriptionRepository $subscriptions;
	private LogRepository $logs;
	private $executor;
	public function __construct( SubscriptionRepository $subscriptions, LogRepository $logs, ?callable $executor = null ) {
		$this->subscriptions = $subscriptions;
		$this->logs          = $logs;
		$this->executor      = $executor ?? array( self::class, 'charge_with_gateway' );
	}
	public static function default(): self {
		return new self( new SubscriptionRepository(), new LogRepository() );
	}
	public function target_order( Subscription $subscription ): ?\WC_Order {
		foreach ( array( $subscription->last_order_id, $subscription->parent_order_id ) as $order_id ) {
			$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
			if ( $order instanceof \WC_Order && (int) $order->get_customer_id() === $subscription->user_id && in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
				return $order;
			}
		}

		return null;
	}
	public function history( Subscription $subscription ): array {
		$order   = $this->target_order( $subscription );
		$history = null !== $order ? $order->get_meta( self::HISTORY_META ) : array();

		return is_array( $history ) ? $history : array();
	}
	public function charge( int $id, Actor $admin, string $amount, string $reason, string $quota = '00' ): Subscription {
		$reason = trim( $reason );
		$amount = (string) AmountCalculator::parse_amount( $amount, wc_get_price_decimals() ); // 지수 표기, 너무 큰 값, 허용 자릿수를 넘는 소수는 빈 문자열이 된다.
		if ( ! $admin->is_admin() || ! InputLimits::valid_reason( $reason ) || '' === $amount || 1 !== preg_match( '/^\d{2}$/', $quota ) ) {
			throw new Ex( Ex::INVALID, 'Admin, a valid amount and reason are required.' );
		}

		// 같은 구독의 갱신이나 다른 추가 과금과 동시에 청구되지 않도록 갱신과 같은 잠금을 쓴다.
		$lock = 'renew_' . $id;
		if ( ! NamedLock::acquire( $lock ) ) {
			throw new Ex( Ex::BUSY, 'Another operation is in progress for this subscription.' );
		}

		try {
			return $this->charge_locked( $id, $admin, $amount, $reason, $quota );
		} finally {
			NamedLock::release( $lock );
		}
	}
	private function charge_locked( int $id, Actor $admin, string $amount, string $reason, string $quota ): Subscription {
		$subscription = $this->subscriptions->find( $id );
		if ( null === $subscription ) {
			throw new Ex( Ex::NOT_FOUND, 'Subscription not found.' );
		}

		if ( SubscriptionStatus::pending() === $subscription->status ) {
			throw new Ex( Ex::NOT_ALLOWED, 'A pending subscription cannot be charged.' );
		}

		$order = $this->target_order( $subscription );
		if ( null === $order ) {
			throw new Ex( Ex::NOT_ALLOWED, 'There is no paid order to charge against.' );
		}

		$context = array(
			'order_id' => $order->get_id(),
			'amount'   => $amount,
			'reason'   => $reason,
		);

		try {
			( $this->executor )( $order, $amount, $quota );
		} catch ( Ex $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			$this->logs->add( $subscription->id, 'additional_charge_failed', $subscription->status, $subscription->status, $admin, array_merge( $context, array( 'error' => $e->getMessage() ) ) );

			throw new Ex( Ex::GATEWAY, $e->getMessage(), array( 'message' => $e->getMessage() ) );
		}

		$this->logs->add( $subscription->id, 'additional_charge', $subscription->status, $subscription->status, $admin, $context );

		return $subscription;
	}
	public static function charge_with_gateway( \WC_Order $order, string $amount, string $quota ): void {
		$gateway = function_exists( 'pafw_get_payment_gateway_from_order' ) ? pafw_get_payment_gateway_from_order( $order ) : null;

		if ( ! is_object( $gateway ) || ! method_exists( $gateway, 'process_additional_charge' ) || ! $gateway->supports( 'pafw_additional_charge' ) ) {
			throw new Ex( Ex::NOT_ALLOWED, 'The payment gateway does not support additional charges.' );
		}

		$gateway->process_additional_charge( $order->get_id(), $amount, $quota );
	}
}
