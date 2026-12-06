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
use CodeMShop\PAFW\Subscription\Support\InputLimits;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 응답에는 사유 코드로 고른 안내 문구만 담는다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class AmountChanger {
	public static function allowed(): array {
		return array(
			SubscriptionStatus::active(),
			SubscriptionStatus::past_due(),
			SubscriptionStatus::paused(),
			SubscriptionStatus::pending_cancel(),
		);
	}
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
	public function change( int $id, Actor $admin, string $amount, string $reason, ?string $batch_id = null, ?string $expected_old = null ): Subscription {
		$reason = trim( $reason );
		$new    = AmountCalculator::parse_amount( $amount, wc_get_price_decimals() );
		if ( ! $admin->is_admin() || ! InputLimits::valid_reason( $reason ) || null === $new ) {
			throw new Ex( Ex::INVALID, 'Admin, reason and a valid amount are required.' );
		}

		$lock = 'renew_' . $id;
		if ( ! NamedLock::acquire( $lock ) ) {
			throw new Ex( Ex::BUSY, 'A renewal is in progress.' );
		}

		try {
			$subscription = $this->subscriptions->find( $id );
			if ( null === $subscription ) {
				throw new Ex( Ex::NOT_FOUND, 'Subscription not found.' );
			}
			if ( ! in_array( $subscription->status, self::allowed(), true ) ) {
				throw new Ex( Ex::NOT_ALLOWED, 'This subscription status cannot change its amount.' );
			}

			$old = number_format( (float) $subscription->amount, 2, '.', '' );
			if ( null !== $expected_old && number_format( (float) $expected_old, 2, '.', '' ) !== $old ) {
				throw new Ex( Ex::STALE, 'The amount was changed after it was previewed.' );
			}
			if ( $old === $new ) {
				throw new Ex( Ex::INVALID, 'The amount is the same as the current amount.' );
			}

			$context = array( 'reason' => $reason );
			if ( null !== $batch_id ) {
				$context['batch_id'] = $batch_id;
			}

			$fresh = $this->machine->record_change(
				$subscription,
				$admin,
				array( 'amount' => $new ),
				'admin_amount_changed',
				array_merge(
					$context,
					array(
						'old' => $old,
						'new' => $new,
					)
				)
			);
		} catch ( ConcurrentModification $e ) {
			throw new Ex( Ex::BUSY, $e->getMessage() );
		} finally {
			NamedLock::release( $lock );
		}
		do_action( 'pafw_subscription_amount_changed', $fresh, $old, $new, $admin, $context );

		return $fresh;
	}
}
