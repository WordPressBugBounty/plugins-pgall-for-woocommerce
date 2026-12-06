<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class RenewalScheduleSync {

	public const UNCHANGED   = 'unchanged';
	public const SCHEDULED   = 'scheduled';
	public const RESCHEDULED = 'rescheduled';
	public const CANCELLED   = 'cancelled';
	public const NONE        = 'none';
	public const RUNNING     = 'running';

	// inspect() 가 돌려주는 상태.
	public const STATE_OK         = 'ok';
	public const STATE_MISSING    = 'missing';
	public const STATE_MISMATCH   = 'mismatch';
	public const STATE_RUNNING    = 'running';
	public const STATE_NONE       = 'none';
	public const STATE_UNEXPECTED = 'unexpected';
	private static bool $registered = false;
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		$sync = new self();

		add_action( 'pafw_subscription_created', array( $sync, 'on_event' ), 10, 1 );
		add_action( 'pafw_subscription_status_changed', array( $sync, 'on_event' ), 10, 1 );
		add_action( 'pafw_subscription_next_payment_changed', array( $sync, 'on_event' ), 10, 1 );
	}
	public function on_event( $subscription ): void {
		if ( ! $subscription instanceof Subscription ) {
			return;
		}

		try {
			$this->sync( $subscription );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Renewal schedule sync failed for subscription %d: %s', $subscription->id, $e->getMessage() ) );
		}
	}
	public function sync( Subscription $subscription, bool $skip_if_running = false ): string {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return self::NONE;
		}

		$id      = $subscription->id;
		$desired = $this->desired_timestamp( $subscription );
		$pending = $this->pending_times( $id );

		if ( null === $desired ) {
			if ( array() === $pending ) {
				return self::NONE;
			}

			as_unschedule_all_actions( RenewalScheduler::HOOK_RENEW, array( $id ), RenewalScheduler::GROUP );

			return self::CANCELLED;
		}

		if ( 1 === count( $pending ) && $this->matches( $pending[0], $desired ) ) {
			return self::UNCHANGED;
		}

		if ( array() === $pending && $skip_if_running && $this->has_running( $id ) ) {
			return self::RUNNING;
		}

		if ( array() !== $pending ) {
			as_unschedule_all_actions( RenewalScheduler::HOOK_RENEW, array( $id ), RenewalScheduler::GROUP );
		}

		// 이미 지난 시각이면 다음 큐 실행 때 바로 처리된다.
		as_schedule_single_action( $desired, RenewalScheduler::HOOK_RENEW, array( $id ), RenewalScheduler::GROUP );

		return array() === $pending ? self::SCHEDULED : self::RESCHEDULED;
	}
	public function has_running( int $id ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		return array() !== as_get_scheduled_actions(
			array(
				'hook'     => RenewalScheduler::HOOK_RENEW,
				'args'     => array( $id ),
				'group'    => RenewalScheduler::GROUP,
				'status'   => 'in-progress',
				'per_page' => 1,
			),
			'ids'
		);
	}
	public function inspect( Subscription $subscription ): array {
		$desired = $this->desired_timestamp( $subscription );
		$pending = $this->pending_times( $subscription->id );
		$times   = array_filter( $pending, static fn( $time ): bool => null !== $time );
		$first   = array() === $times ? null : min( $times );

		if ( null === $desired ) {
			$state = array() === $pending ? self::STATE_NONE : self::STATE_UNEXPECTED;
		} elseif ( array() === $pending ) {
			$state = $this->has_running( $subscription->id ) ? self::STATE_RUNNING : self::STATE_MISSING;
		} elseif ( 1 === count( $pending ) && $this->matches( $pending[0], $desired ) ) {
			$state = self::STATE_OK;
		} else {
			$state = self::STATE_MISMATCH;
		}

		return array(
			'state'        => $state,
			'scheduled_at' => $first,
		);
	}
	public function desired_timestamp( Subscription $subscription ): ?int {
		if ( ! $subscription->status->is_renewable() || null === $subscription->next_payment_at ) {
			return null;
		}

		return $subscription->next_payment_at->getTimestamp();
	}
	public function pending_times( int $id ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}

		$times = array();

		foreach ( as_get_scheduled_actions(
			array(
				'hook'     => RenewalScheduler::HOOK_RENEW,
				'args'     => array( $id ),
				'group'    => RenewalScheduler::GROUP,
				'status'   => 'pending', // 실행 중(in-progress) 작업은 제외한다.
				'per_page' => 20,
			)
		) as $action ) {
			$date    = $action->get_schedule()->get_date();
			$times[] = null === $date ? null : $date->getTimestamp();
		}

		return $times;
	}
	private function matches( ?int $pending, int $desired ): bool {
		$now = Utc::now()->getTimestamp();

		if ( null === $pending ) {
			return $desired <= $now;
		}

		return $pending === $desired || ( $pending <= $now && $desired <= $now );
	}
}
