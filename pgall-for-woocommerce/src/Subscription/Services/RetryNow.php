<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Exceptions\ConcurrentModification;
use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 화면에는 사유 코드로 고른 안내 문구만 출력한다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class RetryNow {

	public const SUCCESS = 'success';
	public const FAILED  = 'failed';
	public const WAITING = 'waiting';
	public const MIN_INTERVAL = 300;

	private const EVENTS = array( 'retry_requested', 'retry_after_card_change' );
	private SubscriptionRepository $subscriptions;
	private StateMachine $machine;
	private LogRepository $logs;
	private RenewalEngine $engine;
	public function __construct( SubscriptionRepository $subscriptions, StateMachine $machine, LogRepository $logs, RenewalEngine $engine ) {
		$this->subscriptions = $subscriptions;
		$this->machine       = $machine;
		$this->logs          = $logs;
		$this->engine        = $engine;
	}
	public static function default(): self {
		$subscriptions = new SubscriptionRepository();
		$logs          = new LogRepository();

		return new self( $subscriptions, new StateMachine( $subscriptions, $logs ), $logs, RenewalEngine::default() );
	}
	public function charge_now( int $id, Actor $actor, bool $enforce_limit = true ): array {
		// 고객이 창을 닫아도 결제 기록은 끝까지 처리한다.
		ignore_user_abort( true );
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 120 );
		}

		$this->prepare( $id, $actor, $actor->is_admin() ? 'admin_charge_requested' : 'retry_requested', $enforce_limit );

		$outcome = $this->engine->renew( $id );

		if ( RenewalEngine::LOCKED === $outcome ) {
			throw new Ex( Ex::BUSY, 'A renewal is in progress.' );
		}
		if ( RenewalEngine::SKIPPED === $outcome ) {
			throw new Ex( Ex::NOT_ALLOWED, 'Subscription is not due for renewal.' );
		}

		$after = $this->subscriptions->find( $id );
		if ( null === $after ) {
			throw new Ex( Ex::NOT_FOUND, 'Subscription not found.' );
		}

		if ( RenewalEngine::WAITING === $outcome ) {
			$result = self::WAITING;
		} elseif ( SubscriptionStatus::active() === $after->status ) {
			$result = self::SUCCESS;
		} else {
			$result = self::FAILED;
		}

		return array(
			'result'       => $result,
			'subscription' => $after,
		);
	}
	public function schedule_after_card_change( int $id ): bool {
		try {
			$this->prepare( $id, Actor::system(), 'retry_after_card_change' );
		} catch ( Ex $e ) {
			return false;
		}

		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( RenewalScheduler::HOOK_RENEW, array( $id ), RenewalScheduler::GROUP ) ) {
			as_enqueue_async_action( RenewalScheduler::HOOK_RENEW, array( $id ), RenewalScheduler::GROUP );
		}

		return true;
	}
	private function prepare( int $id, Actor $actor, string $event, bool $enforce_limit = true ): Subscription {
		$subscription = $this->subscriptions->find( $id );
		if ( null === $subscription ) {
			throw new Ex( Ex::NOT_FOUND, 'Subscription not found.' );
		}

		if ( SubscriptionStatus::past_due() !== $subscription->status ) {
			throw new Ex( Ex::NOT_ALLOWED, 'Only a past due subscription can be retried.' );
		}

		$now  = Utc::now();
		$last = $enforce_limit ? $this->logs->last_event_at( $id, self::EVENTS ) : null;
		if ( null !== $last ) {
			$wait = $last->getTimestamp() + self::MIN_INTERVAL - $now->getTimestamp();
			if ( $wait > 0 ) {
				throw new Ex( Ex::TOO_SOON, 'Retried too recently.', array( 'retry_after' => $wait ) );
			}
		}

		try {
			return $this->machine->record_change( $subscription, $actor, array( 'next_payment_at' => $now ), $event );
		} catch ( ConcurrentModification $e ) {
			throw new Ex( Ex::BUSY, $e->getMessage() );
		}
	}
}
