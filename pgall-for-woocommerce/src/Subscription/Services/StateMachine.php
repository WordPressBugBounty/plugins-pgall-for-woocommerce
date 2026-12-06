<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Exceptions\ConcurrentModification;
use CodeMShop\PAFW\Subscription\Exceptions\InvalidTransition;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;

defined( 'ABSPATH' ) || exit;
final class StateMachine {
	private SubscriptionRepository $subscriptions;
	private LogRepository $logs;
	public function __construct( SubscriptionRepository $subscriptions, LogRepository $logs ) {
		$this->subscriptions = $subscriptions;
		$this->logs          = $logs;
	}
	public function transition(
		Subscription $subscription,
		SubscriptionStatus $to,
		Actor $actor,
		array $changes = array(),
		string $event = 'status_changed',
		array $context = array()
	): Subscription {
		$from = $subscription->status;

		if ( ! $from->can_transition_to( $to, $actor->is_admin() ) ) {
			throw new InvalidTransition( sprintf( 'Transition %s -> %s is not allowed.', $from->value, $to->value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// 값 검증을 트랜잭션 전에 끝낸다 (status/id 변경 시도는 여기서 예외).
		$updated = $subscription->with( $changes );

		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			if ( ! $this->subscriptions->transition_status( $subscription->id, $from, $to ) ) {
				throw new ConcurrentModification( 'Subscription status was changed by another process.' );
			}

			if ( array() !== $changes ) {
				$this->subscriptions->update_fields( $updated, array_keys( $changes ) );
			}

			$this->logs->add( $subscription->id, $event, $from, $to, $actor, $context );

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		}

		$fresh = $this->subscriptions->find( $subscription->id );
		if ( null === $fresh ) {
			throw new \RuntimeException( 'Subscription disappeared after transition.' );
		}
		do_action( 'pafw_subscription_status_changed', $fresh, $from, $to );

		$this->maybe_announce_next_payment( $subscription, $fresh, $changes );

		return $fresh;
	}
	public function record_change( Subscription $subscription, Actor $actor, array $changes, string $event, array $context = array() ): Subscription {
		$updated = $subscription->with( $changes );
		$status  = $subscription->status;

		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			if ( $this->subscriptions->lock_status( $subscription->id ) !== $status ) {
				throw new ConcurrentModification( 'Subscription status was changed by another process.' );
			}

			$this->subscriptions->update_fields( $updated, array_keys( $changes ) );
			$this->logs->add( $subscription->id, $event, $status, $status, $actor, $context );

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		}

		$fresh = $this->subscriptions->find( $subscription->id );
		if ( null === $fresh ) {
			throw new \RuntimeException( 'Subscription disappeared after change.' );
		}

		$this->maybe_announce_next_payment( $subscription, $fresh, $changes );

		return $fresh;
	}
	private function maybe_announce_next_payment( Subscription $before, Subscription $fresh, array $changes ): void {
		if ( ! array_key_exists( 'next_payment_at', $changes ) ) {
			return;
		}

		$old = $before->next_payment_at;
		$new = $fresh->next_payment_at;

		if ( ( null === $old && null === $new ) || ( null !== $old && null !== $new && $old->getTimestamp() === $new->getTimestamp() ) ) {
			return;
		}
		do_action( 'pafw_subscription_next_payment_changed', $fresh, $old );
	}
}
