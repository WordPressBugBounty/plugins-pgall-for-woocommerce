<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Exceptions\ConcurrentModification;
use CodeMShop\PAFW\Subscription\Exceptions\InvalidTransition;
use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\NamedLock;
use CodeMShop\PAFW\Subscription\Support\Utc;
use CodeMShop\PAFW\Subscription\Support\InputLimits;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 화면에는 사유 코드로 고른 안내 문구만 출력한다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class AdminStatusChanger {

	public const TARGETS = array( 'active', 'paused', 'cancelled' );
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
	public function change( int $id, Actor $admin, string $target, string $reason, ?\DateTimeImmutable $next_payment_at = null ): Subscription {
		$reason = trim( $reason );
		if ( ! $admin->is_admin() || ! InputLimits::valid_reason( $reason ) || ! in_array( $target, self::TARGETS, true ) ) {
			throw new Ex( Ex::INVALID, 'Admin, target and reason are required.' );
		}

		return $this->locked(
			$id,
			function ( Subscription $subscription ) use ( $admin, $target, $reason, $next_payment_at ): Subscription {
				$context = array( 'reason' => $reason );

				try {
					switch ( $target ) {
						case 'cancelled':
							return $this->machine->transition(
								$subscription,
								SubscriptionStatus::cancelled(),
								$admin,
								array(
									'cancelled_at'    => Utc::now(),
									'next_payment_at' => null,
								),
								'admin_cancelled',
								$context
							);

						case 'paused':
							return $this->machine->transition( $subscription, SubscriptionStatus::paused(), $admin, array(), 'admin_paused', $context );

						default:
							$date = $this->require_future( $next_payment_at );

							return $this->machine->transition(
								$subscription,
								SubscriptionStatus::active(),
								$admin,
								array_merge(
									$this->date_fields( $date ),
									array(
										'retry_count'    => 0,
										'last_failed_at' => null,
										'cancel_at'      => null,
										'cancelled_at'   => null,
									)
								),
								'admin_activated',
								array_merge( $context, array( 'next_payment_at' => Utc::format( $date ) ) )
							);
					}
				} catch ( InvalidTransition $e ) {
					throw new Ex( Ex::NOT_ALLOWED, $e->getMessage() );
				}
			}
		);
	}
	public function change_next_payment( int $id, Actor $admin, \DateTimeImmutable $next_payment_at, string $reason ): Subscription {
		$reason = trim( $reason );
		if ( ! $admin->is_admin() || ! InputLimits::valid_reason( $reason ) ) {
			throw new Ex( Ex::INVALID, 'Admin and reason are required.' );
		}

		return $this->locked(
			$id,
			function ( Subscription $subscription ) use ( $admin, $next_payment_at, $reason ): Subscription {
				if ( ! in_array( $subscription->status, array( SubscriptionStatus::active(), SubscriptionStatus::paused() ), true ) ) {
					throw new Ex( Ex::NOT_ALLOWED, 'Only an active or paused subscription can change its payment date.' );
				}

				$date = $this->require_future( $next_payment_at );

				return $this->machine->record_change(
					$subscription,
					$admin,
					$this->date_fields( $date ),
					'admin_date_changed',
					array(
						'reason'          => $reason,
						'next_payment_at' => Utc::format( $date ),
						'previous'        => null !== $subscription->next_payment_at ? Utc::format( $subscription->next_payment_at ) : null,
					)
				);
			}
		);
	}
	private function date_fields( \DateTimeImmutable $date ): array {
		return array(
			'next_payment_at' => $date,
			'cycle_anchor_at' => null,
			'cycle_index'     => 0,
		);
	}
	private function require_future( ?\DateTimeImmutable $date ): \DateTimeImmutable {
		if ( null === $date || $date <= Utc::now() ) {
			throw new Ex( Ex::INVALID, 'A future payment date is required.' );
		}

		return $date;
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
