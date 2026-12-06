<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class RenewalScheduler {

	public const HOOK_PROCESS = 'pafw_subscription_process_due';
	public const HOOK_RENEW   = 'pafw_subscription_renew';
	public const GROUP        = 'pafw';
	public const INTERVAL     = 3600;
	public const BATCH        = 500;
	public const OPTION_SWEEP = 'pafw_sub_sweep_status';
	private const MAX_PAGES = 10;
	public static function register(): void {
		$scheduler = new self();

		add_action( self::HOOK_PROCESS, array( $scheduler, 'run_process' ) );
		add_action( self::HOOK_RENEW, array( $scheduler, 'run_renewal' ), 10, 1 );
		// Action Scheduler 저장소는 init 이후에 쓸 수 있다.
		add_action( 'init', array( $scheduler, 'schedule_recurring' ), 20 );
	}
	public function schedule_recurring(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		$current = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK_PROCESS,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 5,
			)
		);

		// 반복 예약이 아닌 작업(단발 등)이 같은 훅으로 남아 있어도 오류 없이 지우고 다시 만든다.
		if ( 1 === count( $current ) ) {
			$schedule = reset( $current )->get_schedule();

			if ( method_exists( $schedule, 'get_recurrence' ) && self::INTERVAL === (int) $schedule->get_recurrence() ) {
				return;
			}
		}

		if ( array() !== $current ) {
			as_unschedule_all_actions( self::HOOK_PROCESS, array(), self::GROUP );
		}

		as_schedule_recurring_action( time(), self::INTERVAL, self::HOOK_PROCESS, array(), self::GROUP );
	}
	public static function sweep_status(): array {
		$value = get_option( self::OPTION_SWEEP, array() );
		$value = is_array( $value ) ? $value : array();

		return array(
			'last_run' => isset( $value['last_run'] ) ? (string) $value['last_run'] : null,
			'repaired' => isset( $value['repaired'] ) ? (int) $value['repaired'] : 0,
		);
	}
	public function run_process(): void {
		$this->process_due();
	}
	public function process_due( int $batch = self::BATCH ): array {
		$stale  = ( new StaleRenewalCleaner() )->run();
		$expiry = ExpiryProcessor::default()->run();
		$sweep  = $this->reconcile( max( 1, $batch ) );

		update_option(
			self::OPTION_SWEEP,
			array(
				'last_run' => Utc::format( Utc::now() ),
				'repaired' => $sweep['repaired'],
			),
			false
		);

		return array(
			'enqueued'     => $sweep['enqueued'],
			'repaired'     => $sweep['repaired'],
			'expired'      => $expiry['expired'],
			'cancelled'    => $expiry['cancelled'],
			'stale_failed' => $stale,
		);
	}
	public function run_renewal( $subscription_id ): void {
		RenewalEngine::default()->renew( (int) $subscription_id );
	}
	private function reconcile( int $batch ): array {
		$result = array(
			'enqueued' => 0,
			'repaired' => 0,
		);

		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return $result;
		}

		$repo  = new SubscriptionRepository();
		$logs  = new LogRepository();
		$sync  = new RenewalScheduleSync();
		$notes = new PreRenewalNoticeScheduler();
		$now   = Utc::now();
		$until = $now->modify( '+100 years' ); // 결제일이 있는 갱신 대상 전체.

		for ( $page = 0; $page < self::MAX_PAGES && $result['repaired'] < $batch; $page++ ) {
			$rows = $repo->find_due( $until, $batch, $page * $batch );

			foreach ( $rows as $subscription ) {
				if ( $result['repaired'] >= $batch ) {
					break 2;
				}

				try {
					// 사전 안내 메일 예약도 함께 맞춘다 (기능을 다시 켰거나 일수 필터가 바뀐 경우를 복구한다).
					$notes->sync( $subscription );

					$outcome = $sync->sync( $subscription, true );

					if ( RenewalScheduleSync::SCHEDULED !== $outcome && RenewalScheduleSync::RESCHEDULED !== $outcome ) {
						continue;
					}

					++$result['repaired'];
					if ( null !== $subscription->next_payment_at && $subscription->next_payment_at <= $now ) {
						++$result['enqueued'];
					}

					$logs->add(
						$subscription->id,
						'renewal_schedule_repaired',
						$subscription->status,
						$subscription->status,
						Actor::system(),
						array(
							'result'          => $outcome,
							'next_payment_at' => Utc::format( $subscription->next_payment_at ),
						)
					);
				} catch ( \Throwable $e ) {
					// 한 건의 오류가 나머지 점검을 막지 않는다.
					Logger::error( sprintf( 'Renewal schedule check failed for subscription %d: %s', $subscription->id, $e->getMessage() ) );
				}
			}

			if ( count( $rows ) < $batch ) {
				break;
			}
		}

		return $result;
	}
}
