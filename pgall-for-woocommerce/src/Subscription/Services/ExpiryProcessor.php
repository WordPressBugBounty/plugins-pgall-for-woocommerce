<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\Settings;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class ExpiryProcessor {

	private const BATCH = 100;
	private SubscriptionRepository $subscriptions;
	private StateMachine $machine;
	public function __construct( SubscriptionRepository $subscriptions, LogRepository $logs ) {
		$this->subscriptions = $subscriptions;
		$this->machine       = new StateMachine( $subscriptions, $logs );
	}
	public static function default(): self {
		return new self( new SubscriptionRepository(), new LogRepository() );
	}
	public function run(): array {
		$now = Utc::now();

		$expired   = 0;
		$cancelled = 0;

		$failed_before = $now->sub( new \DateInterval( 'P' . Settings::retry_policy()->grace_days() . 'D' ) );
		foreach ( $this->subscriptions->find_exhausted_past_due( $failed_before, self::BATCH ) as $subscription ) {
			$expired += $this->apply(
				$subscription,
				SubscriptionStatus::expired(),
				array( 'next_payment_at' => null ),
				'expired',
				array( 'reason' => 'retries_exhausted' )
			);
		}

		foreach ( $this->subscriptions->find_cancel_due( $now, self::BATCH ) as $subscription ) {
			$cancelled += $this->apply(
				$subscription,
				SubscriptionStatus::cancelled(),
				array(
					'cancelled_at'    => $now,
					'next_payment_at' => null,
				),
				'cancelled',
				array( 'reason' => 'cancel_at_reached' )
			);
		}

		return array(
			'expired'   => $expired,
			'cancelled' => $cancelled,
		);
	}
	private function apply( Subscription $subscription, SubscriptionStatus $to, array $changes, string $event, array $context ): int {
		try {
			$this->machine->transition( $subscription, $to, Actor::system(), $changes, $event, $context );

			return 1;
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Could not move subscription %d to %s: %s', $subscription->id, $to->value, $e->getMessage() ) );

			return 0;
		}
	}
}
