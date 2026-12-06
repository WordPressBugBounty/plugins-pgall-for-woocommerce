<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Mail\PreRenewalEmail;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class PreRenewalNoticeScheduler {

	public const HOOK         = 'pafw_subscription_pre_renewal_email';
	public const GROUP        = 'pafw';
	public const DEFAULT_DAYS = 7;
	public const MAX_DAYS     = 60;
	private static bool $registered = false;
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		$scheduler = new self();

		add_action( 'pafw_subscription_created', array( $scheduler, 'on_event' ), 15, 1 );
		add_action( 'pafw_subscription_status_changed', array( $scheduler, 'on_event' ), 15, 1 );
		add_action( 'pafw_subscription_next_payment_changed', array( $scheduler, 'on_event' ), 15, 1 );
		add_action( self::HOOK, array( $scheduler, 'send' ), 10, 1 );
	}
	public function on_event( $subscription ): void {
		if ( ! $subscription instanceof Subscription ) {
			return;
		}

		try {
			$this->sync( $subscription );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Pre-renewal notice sync failed for subscription %d: %s', $subscription->id, $e->getMessage() ) );
		}
	}
	public function days( Subscription $subscription ): int {
		$days = (int) apply_filters( 'pafw_subscription_pre_renewal_email_days', self::DEFAULT_DAYS, $subscription );

		return max( 0, min( self::MAX_DAYS, $days ) );
	}
	public function desired_timestamp( Subscription $subscription ): ?int {
		if ( SubscriptionStatus::active() !== $subscription->status || null === $subscription->next_payment_at ) {
			return null;
		}

		$days = $this->days( $subscription );
		if ( $days < 1 ) {
			return null;
		}

		$time = $subscription->next_payment_at->getTimestamp() - $days * DAY_IN_SECONDS;

		return $time > Utc::now()->getTimestamp() ? $time : null;
	}
	public function sync( Subscription $subscription ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		$desired = $this->desired_timestamp( $subscription );
		$pending = $this->pending_times( $subscription->id );

		if ( null !== $desired && array( $desired ) === $pending ) {
			return;
		}

		if ( array() !== $pending ) {
			as_unschedule_all_actions( self::HOOK, array( $subscription->id ), self::GROUP );
		}

		if ( null !== $desired ) {
			as_schedule_single_action( $desired, self::HOOK, array( $subscription->id ), self::GROUP );
		}
	}
	private function pending_times( int $id ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}

		$times = array();

		foreach ( as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $id ),
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 20,
			)
		) as $action ) {
			$date = $action->get_schedule()->get_date();
			if ( null !== $date ) {
				$times[] = $date->getTimestamp();
			}
		}

		return $times;
	}
	public function send( $subscription_id ): void {
		try {
			$subscription = ( new SubscriptionRepository() )->find( (int) $subscription_id );

			if ( null === $subscription || SubscriptionStatus::active() !== $subscription->status || null === $subscription->next_payment_at ) {
				return;
			}

			$days = $this->days( $subscription );
			$now  = Utc::now()->getTimestamp();
			$due  = $subscription->next_payment_at->getTimestamp();

			// 결제일이 미뤄졌거나(아직 N일보다 많이 남음) 이미 지났으면 보내지 않는다. 미뤄졌다면 새 결제일 기준으로 다시 예약돼 있다.
			if ( $days < 1 || $due <= $now || $due - $days * DAY_IN_SECONDS > $now + HOUR_IN_SECONDS ) {
				return;
			}

			$email = $this->email();
			if ( null === $email || ! $email->is_enabled() ) {
				return;
			}

			$sent = $email->trigger( $subscription, null );

			( new LogRepository() )->add(
				$subscription->id,
				$sent ? 'pre_renewal_email_sent' : 'pre_renewal_email_failed',
				$subscription->status,
				$subscription->status,
				Actor::system(),
				array( 'days' => $days )
			);
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Pre-renewal email failed for subscription %d: %s', (int) $subscription_id, $e->getMessage() ) );
		}
	}
	private function email(): ?PreRenewalEmail {
		foreach ( WC()->mailer()->get_emails() as $email ) {
			if ( $email instanceof PreRenewalEmail ) {
				return $email;
			}
		}

		return null;
	}
}
