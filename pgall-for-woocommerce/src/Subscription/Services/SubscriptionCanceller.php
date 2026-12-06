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
use CodeMShop\PAFW\Subscription\Support\NamedLock;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 화면에는 사유 코드로 고른 안내 문구만 출력한다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class SubscriptionCanceller {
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
	public function cancel( int $id, Actor $actor ): Subscription {
		return $this->locked(
			$id,
			function ( Subscription $subscription ) use ( $actor ): Subscription {
				switch ( $subscription->status ) {
					case SubscriptionStatus::active():
						return $this->machine->transition(
							$subscription,
							SubscriptionStatus::pending_cancel(),
							$actor,
							array( 'cancel_at' => $subscription->next_payment_at ?? Utc::now() ),
							'cancel_requested'
						);

					case SubscriptionStatus::past_due():
					case SubscriptionStatus::paused():
						return $this->machine->transition(
							$subscription,
							SubscriptionStatus::cancelled(),
							$actor,
							array(
								'cancelled_at'    => Utc::now(),
								'next_payment_at' => null,
							),
							'cancelled',
							array( 'reason' => 'requested' )
						);

					case SubscriptionStatus::pending_cancel():
						return $subscription;
				}

				throw new Ex( Ex::NOT_ALLOWED, 'Subscription cannot be cancelled in this status.' );
			}
		);
	}
	public function resume( int $id, Actor $actor ): Subscription {
		return $this->locked(
			$id,
			function ( Subscription $subscription ) use ( $actor ): Subscription {
				if ( SubscriptionStatus::active() === $subscription->status ) {
					return $subscription;
				}

				if ( SubscriptionStatus::pending_cancel() !== $subscription->status ) {
					throw new Ex( Ex::NOT_ALLOWED, 'Only a pending cancellation can be withdrawn.' );
				}

				if ( null !== $subscription->cancel_at && $subscription->cancel_at <= Utc::now() ) {
					throw new Ex( Ex::TOO_LATE, 'Cancellation date has already passed.' );
				}

				return $this->machine->transition(
					$subscription,
					SubscriptionStatus::active(),
					$actor,
					array( 'cancel_at' => null ),
					'cancel_withdrawn'
				);
			}
		);
	}
	private function locked( int $id, callable $work ): Subscription {
		$lock = 'renew_' . $id;

		if ( ! NamedLock::acquire( $lock ) ) {
			throw new Ex( Ex::BUSY, 'A renewal is in progress.' );
		}

		try {
			$subscription = $this->subscriptions->find( $id );
			if ( null === $subscription ) {
				throw new Ex( Ex::NOT_FOUND, 'Subscription not found.' );
			}

			return $work( $subscription );
		} catch ( ConcurrentModification $e ) {
			throw new Ex( Ex::BUSY, $e->getMessage() );
		} finally {
			NamedLock::release( $lock );
		}
	}
}
