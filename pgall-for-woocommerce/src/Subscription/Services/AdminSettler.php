<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Integration\MailListener;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\NamedLock;
use CodeMShop\PAFW\Subscription\Support\Utc;
use CodeMShop\PAFW\Subscription\Support\InputLimits;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 화면에는 사유 코드로 고른 안내 문구만 출력한다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class AdminSettler {

	public const META_MANUAL = '_pafw_manual_settlement';
	public const METHODS = array( 'bank_transfer', 'cash', 'other' );
	private SubscriptionRepository $subscriptions;
	private RenewalEngine $engine;
	private RenewalResultHandler $results;
	public function __construct( SubscriptionRepository $subscriptions, RenewalEngine $engine, RenewalResultHandler $results ) {
		$this->subscriptions = $subscriptions;
		$this->engine        = $engine;
		$this->results       = $results;
	}
	public static function default(): self {
		return new self( new SubscriptionRepository(), RenewalEngine::default(), RenewalResultHandler::default() );
	}
	public function settle( int $id, Actor $admin, string $method, string $memo, ?string $amount = null, bool $notify = true ): array {
		$memo = trim( $memo );
		if ( ! $admin->is_admin() || ! InputLimits::valid_reason( $memo ) || ! in_array( $method, self::METHODS, true ) ) {
			throw new Ex( Ex::INVALID, 'Admin, method and memo are required.' );
		}
		if ( null !== $amount && ( ! is_numeric( $amount ) || (float) $amount <= 0 ) ) {
			throw new Ex( Ex::INVALID, 'Amount must be a positive number.' );
		}

		$lock = 'renew_' . $id;
		if ( ! NamedLock::acquire( $lock ) ) {
			throw new Ex( Ex::BUSY, 'A renewal is in progress.' );
		}

		try {
			return $this->settle_locked( $id, $admin, $method, $memo, $amount, $notify );
		} finally {
			NamedLock::release( $lock );
		}
	}
	private function settle_locked( int $id, Actor $admin, string $method, string $memo, ?string $amount, bool $notify ): array {
		$subscription = $this->subscriptions->find( $id );
		if ( null === $subscription ) {
			throw new Ex( Ex::NOT_FOUND, 'Subscription not found.' );
		}

		if ( ! $subscription->status->is_renewable() ) {
			throw new Ex( Ex::NOT_ALLOWED, 'Only an active or past due subscription can be settled.' );
		}

		$key = RenewalEngine::period_key( $subscription );
		if ( null !== $this->engine->find_order( $key ) ) {
			throw new Ex( Ex::NOT_ALLOWED, 'An order for this period already exists.' );
		}

		$warnings = array();
		$charged  = null === $amount ? $subscription->amount : number_format( (float) $amount, 2, '.', '' );
		if ( (float) $charged !== (float) $subscription->amount ) {
			$warnings[] = __( '입력한 금액이 구독 금액과 다릅니다. 주문에는 입력한 금액이 기록됩니다.', 'pgall-for-woocommerce' );
		}

		$order = RenewalOrderFactory::create( $subscription, $key, null, $charged );

		// 정산 경로(RenewalListener 포함)가 처리한 관리자를 알 수 있도록 완료로 바꾸기 전에 표식을 남긴다.
		$order->update_meta_data( RenewalResultHandler::META_MANUAL_ADMIN, (string) $admin->admin_id() );
		$order->update_meta_data(
			self::META_MANUAL,
			array(
				'method'   => $method,
				'memo'     => $memo,
				'admin_id' => $admin->admin_id(),
				'amount'   => $charged,
			)
		);
		if ( ! $notify ) {
			$order->update_meta_data( MailListener::META_SUPPRESS, 'yes' );
		}
		$order->set_payment_method_title( $this->method_label( $method ) );
		$order->set_date_paid( time() );
		$order->save();

		$order->add_order_note(
			sprintf(
				// translators: 1: method, 2: admin id, 3: memo.
				__( '관리자 갱신완료처리 (%1$s, 관리자 #%2$d): %3$s', 'pgall-for-woocommerce' ),
				$this->method_label( $method ),
				$admin->admin_id(),
				$memo
			)
		);
		$order->update_status( 'completed' );

		// 리스너가 꺼진 환경에서도 반영되도록 직접 정산한다 (이미 반영됐으면 아무 일도 하지 않는다).
		$this->results->settle( $order );

		$fresh = $this->subscriptions->find( $id );
		if ( null === $fresh ) {
			throw new Ex( Ex::NOT_FOUND, 'Subscription not found.' );
		}

		return array(
			'subscription' => $fresh,
			'order'        => $order,
			'warnings'     => $warnings,
		);
	}
	private function method_label( string $method ): string {
		switch ( $method ) {
			case 'bank_transfer':
				return __( '수동 처리(무통장 입금)', 'pgall-for-woocommerce' );
			case 'cash':
				return __( '수동 처리(현금)', 'pgall-for-woocommerce' );
		}

		return __( '수동 처리(기타)', 'pgall-for-woocommerce' );
	}
}
