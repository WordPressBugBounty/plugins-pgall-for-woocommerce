<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\StatsRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 응답에는 사유 코드로 고른 안내 문구만 담는다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class BulkAmountPlanner {

	public const MAX_TARGETS = 10000;
	public const SAMPLES     = 10;
	private SubscriptionRepository $subscriptions;
	private int $max_targets;
	public function __construct( SubscriptionRepository $subscriptions, int $max_targets = self::MAX_TARGETS ) {
		$this->subscriptions = $subscriptions;
		$this->max_targets   = $max_targets;
	}
	public static function default(): self {
		return new self( new SubscriptionRepository() );
	}
	public function plan( array $target, string $mode, string $value, int $rounding, int $admin_id ): array {
		$decimals = wc_get_price_decimals();

		// 방식, 값, 반올림 단위는 대상과 무관하게 먼저 검증한다.
		if ( ! $this->valid_input( $mode, $value, $rounding, $decimals ) ) {
			throw new Ex( Ex::INVALID, 'Invalid change mode, value or rounding.' );
		}

		$subscriptions = $this->targets( $target );
		if ( array() === $subscriptions ) {
			throw new Ex( Ex::INVALID, 'There are no subscriptions to change.' );
		}

		$changes = array();
		$skipped = array(
			'status'    => 0,
			'unchanged' => 0,
			'invalid'   => 0,
		);
		$before  = 0.0;
		$after   = 0.0;
		$rows    = array();

		foreach ( $subscriptions as $subscription ) {
			if ( ! in_array( $subscription->status, AmountChanger::allowed(), true ) ) {
				++$skipped['status'];
				continue;
			}

			$result = AmountCalculator::calculate( $subscription->amount, $mode, $value, $rounding, $decimals );
			if ( null === $result['amount'] ) {
				if ( AmountCalculator::UNCHANGED === $result['reason'] ) {
					++$skipped['unchanged'];
				} elseif ( AmountCalculator::INVALID_INPUT === $result['reason'] ) {
					throw new Ex( Ex::INVALID, 'Invalid change mode, value or rounding.' );
				} else {
					++$skipped['invalid'];
				}
				continue;
			}

			$old       = number_format( (float) $subscription->amount, 2, '.', '' );
			$changes[] = array(
				'id'  => $subscription->id,
				'old' => $old,
				'new' => $result['amount'],
			);
			$rows[]    = $subscription;

			// 월 환산 매출은 대시보드 MRR 과 같은 기준(유료 구독)으로만 센다.
			if ( in_array( $subscription->status, StatsRepository::paying(), true ) ) {
				$before += StatsMetrics::monthly_amount( $old, $subscription->period_unit, $subscription->period_interval );
				$after  += StatsMetrics::monthly_amount( $result['amount'], $subscription->period_unit, $subscription->period_interval );
			}
		}

		return array(
			'summary' => array(
				'target_count' => count( $subscriptions ),
				'change_count' => count( $changes ),
				'skipped'      => $skipped,
				'mrr_before'   => round( $before, 2 ),
				'mrr_after'    => round( $after, 2 ),
				'mrr_change'   => round( $after - $before, 2 ),
			),
			'samples' => $this->samples( $rows, $changes ),
			'changes' => $changes,
			'token'   => $this->token( $admin_id, $mode, $value, $rounding, $changes ),
		);
	}
	private function valid_input( string $mode, string $value, int $rounding, int $decimals ): bool {
		return AmountCalculator::INVALID_INPUT !== AmountCalculator::calculate( '1000000.00', $mode, $value, $rounding, $decimals )['reason'];
	}
	private function targets( array $target ): array {
		if ( ! empty( $target['ids'] ) ) {
			$ids = array_slice( array_map( 'intval', $target['ids'] ), 0, $this->max_targets + 1 );
			$all = $this->subscriptions->find_many( $ids );
		} else {
			$filters = (array) ( $target['filters'] ?? array() );
			$all     = $this->subscriptions->find_matching(
				array(
					'status'     => (string) ( $filters['status'] ?? '' ),
					'product_id' => (int) ( $filters['product_id'] ?? 0 ),
					'user_id'    => (int) ( $filters['user_id'] ?? 0 ),
					'search'     => (string) ( $filters['search'] ?? '' ),
				),
				$this->max_targets + 1
			);
		}

		if ( count( $all ) > $this->max_targets ) {
			throw new Ex( Ex::INVALID, 'Too many subscriptions in one batch.' );
		}

		return $all;
	}
	private function samples( array $rows, array $changes ): array {
		$out = array();

		foreach ( array_slice( $rows, 0, self::SAMPLES ) as $i => $subscription ) {
			$user    = get_userdata( $subscription->user_id );
			$product = wc_get_product( $subscription->product_id );
			$out[]   = array(
				'id'      => $subscription->id,
				'user'    => $user instanceof \WP_User ? $user->display_name : '',
				'product' => $product instanceof \WC_Product ? $product->get_name() : '',
				'old'     => $changes[ $i ]['old'],
				'new'     => $changes[ $i ]['new'],
			);
		}

		return $out;
	}
	private function token( int $admin_id, string $mode, string $value, int $rounding, array $changes ): string {
		return hash_hmac( 'sha256', (string) wp_json_encode( array( $admin_id, $mode, trim( $value ), $rounding, $changes ) ), wp_salt( 'auth' ) );
	}
}
