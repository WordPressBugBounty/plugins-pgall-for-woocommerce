<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\NamedLock;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class RenewalEngine {

	public const SKIPPED = 'skipped';
	public const LOCKED  = 'locked';
	public const WAITING = 'waiting';
	public const SETTLED = 'settled';
	public const CHARGED = 'charged';
	public const ERROR   = 'error';
	private SubscriptionRepository $subscriptions;
	private RenewalResultHandler $results;
	public function __construct( SubscriptionRepository $subscriptions, RenewalResultHandler $results ) {
		$this->subscriptions = $subscriptions;
		$this->results       = $results;
	}
	public static function default(): self {
		return new self( new SubscriptionRepository(), RenewalResultHandler::default() );
	}
	public static function period_key( Subscription $subscription ): string {
		return $subscription->id . ':' . Utc::format( CycleCalculator::regular_due( $subscription ) ) . ':' . $subscription->retry_count;
	}
	public function renew( int $id ): string {
		$lock = 'renew_' . $id;

		if ( ! NamedLock::acquire( $lock ) ) {
			return self::LOCKED;
		}

		try {
			return $this->renew_locked( $id );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Renewal failed for subscription %d: %s', $id, $e->getMessage() ) );

			return self::ERROR;
		} finally {
			NamedLock::release( $lock );
		}
	}
	private function renew_locked( int $id ): string {
		$subscription = $this->subscriptions->find( $id );

		if ( null === $subscription
			|| ! $subscription->status->is_renewable()
			|| null === $subscription->next_payment_at
			|| $subscription->next_payment_at > Utc::now()
		) {
			return self::SKIPPED;
		}

		$key      = self::period_key( $subscription );
		$existing = $this->find_order( $key );

		if ( null !== $existing ) {
			// 같은 청구의 주문이 이미 있으면 다시 청구하지 않는다. 결제 결과가 나와 있으면 반영만 한다.
			return $this->results->settle( $existing ) ? self::SETTLED : self::WAITING;
		}

		list( $token, $reason ) = $this->resolve_token( $subscription->user_id );

		$order = RenewalOrderFactory::create( $subscription, $key, $token );

		if ( null === $token ) {
			$this->fail_order( $order, $reason );
		} else {
			$this->charge( $order, $token );
		}

		$this->results->settle( $order );

		return self::CHARGED;
	}
	private function charge( \WC_Order $order, \WC_Payment_Token $token ): void {
		$hook = 'woocommerce_scheduled_subscription_payment_' . $token->get_gateway_id();

		if ( ! has_action( $hook ) ) {
			$this->fail_order( $order, __( '결제 게이트웨이가 갱신 결제를 지원하지 않습니다.', 'pgall-for-woocommerce' ) );

			return;
		}

		try {
			do_action( $hook, $order->get_total(), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WooCommerce Subscriptions 와 같은 외부 규약 이름.
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Gateway error for renewal order %d: %s', $order->get_id(), $e->getMessage() ) );
		}

		$fresh = wc_get_order( $order->get_id() );
		if ( $fresh instanceof \WC_Order && 'pending' === $fresh->get_status() ) {
			$this->fail_order( $fresh, __( '결제 게이트웨이가 결제 결과를 돌려주지 않았습니다.', 'pgall-for-woocommerce' ) );
		}
	}
	private function fail_order( \WC_Order $order, string $reason ): void {
		$order->update_status( 'failed', $reason );
	}
	private function resolve_token( int $user_id ): array {
		$token = \WC_Payment_Tokens::get_customer_default_token( $user_id );

		if ( ! $token instanceof \WC_Payment_Token ) {
			return array( null, __( '등록된 결제수단(기본 카드)이 없습니다.', 'pgall-for-woocommerce' ) );
		}

		if ( $this->is_expired( $token ) ) {
			return array( null, __( '등록된 카드의 유효기간이 지났습니다.', 'pgall-for-woocommerce' ) );
		}

		return array( $token, '' );
	}
	private function is_expired( \WC_Payment_Token $token ): bool {
		if ( ! method_exists( $token, 'get_expiry_year' ) || ! method_exists( $token, 'get_expiry_month' ) ) {
			return false;
		}

		$year  = (int) $token->get_expiry_year();
		$month = (int) $token->get_expiry_month();
		if ( $year < 1 || $month < 1 ) {
			return false;
		}

		return ( $year * 100 + $month ) < (int) Utc::now()->format( 'Ym' );
	}
	public function find_order( string $key ): ?\WC_Order {
		// 기존(CPT) 주문 저장소는 meta_query 를 무시하고 meta_key/meta_value 만 적용한다. HPOS 는 둘 다 적용한다.
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'status'     => 'any',
				'meta_key'   => RenewalOrderFactory::META_PERIOD_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);

		$order = is_array( $orders ) ? reset( $orders ) : false;

		// 조회 조건이 무시되는 저장소를 만나도 다른 기간의 주문을 같은 청구로 오인하지 않는다.
		return $order instanceof \WC_Order && $order->get_meta( RenewalOrderFactory::META_PERIOD_KEY ) === $key ? $order : null;
	}
}
