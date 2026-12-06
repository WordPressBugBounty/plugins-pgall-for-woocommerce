<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\InputLimits;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이고 응답에는 사유 코드로 고른 안내 문구만 담는다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class BulkAmountRunner {

	public const HOOK    = 'pafw_subscription_bulk_amount';
	public const CHUNK   = 100;
	public const KEEP    = 20;
	public const INDEX   = 'pafw_bulk_amount_batches';
	private const PREFIX = 'pafw_bulk_';
	private BulkAmountPlanner $planner;
	private AmountChanger $changer;
	private int $chunk_size;
	public function __construct( BulkAmountPlanner $planner, AmountChanger $changer, int $chunk_size = self::CHUNK ) {
		$this->planner    = $planner;
		$this->changer    = $changer;
		$this->chunk_size = max( 1, $chunk_size );
	}
	public static function default(): self {
		return new self( new BulkAmountPlanner( new SubscriptionRepository() ), AmountChanger::default() );
	}
	public static function register(): void {
		add_action( self::HOOK, array( self::default(), 'run_chunk' ), 10, 5 );
	}
	public function start( array $target, string $mode, string $value, int $rounding, string $reason, string $token, int $admin_id ): array {
		$reason = trim( $reason );
		if ( ! InputLimits::valid_reason( $reason ) ) {
			throw new Ex( Ex::INVALID, 'A reason is required.' );
		}
		if ( $admin_id <= 0 || ! user_can( $admin_id, 'manage_woocommerce' ) ) {
			throw new Ex( Ex::NOT_ALLOWED, 'The administrator is not allowed to change amounts.' );
		}

		// 화면에서 본 미리보기를 서버가 다시 계산해 같은 결과일 때만 적용한다.
		$plan = $this->planner->plan( $target, $mode, $value, $rounding, $admin_id );
		if ( '' === $token || ! hash_equals( $plan['token'], $token ) ) {
			throw new Ex( Ex::STALE, 'The preview is out of date.' );
		}
		if ( 0 === $plan['summary']['change_count'] ) {
			throw new Ex( Ex::INVALID, 'There is nothing to change.' );
		}

		$batch_id = wp_generate_uuid4();
		$chunks   = array_chunk( $plan['changes'], $this->chunk_size );

		update_option(
			self::PREFIX . $batch_id,
			array(
				'admin_id'   => $admin_id,
				'reason'     => $reason,
				'mode'       => $mode,
				'value'      => trim( $value ),
				'rounding'   => $rounding,
				'total'      => count( $plan['changes'] ),
				'chunks'     => count( $chunks ),
				'summary'    => $plan['summary'],
				'cancelled'  => false,
				'created_at' => time(),
			),
			false
		);
		$this->remember( $batch_id );

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			throw new \RuntimeException( 'Action Scheduler is not available.' );
		}

		foreach ( $chunks as $index => $items ) {
			$rows = array_map( static fn( array $item ): array => array( $item['id'], $item['old'], $item['new'] ), $items );
			as_enqueue_async_action( self::HOOK, array( $batch_id, $index, $rows, $reason, $admin_id ), self::group( $batch_id ) );
		}

		return array(
			'batch_id' => $batch_id,
			'total'    => count( $plan['changes'] ),
			'chunks'   => count( $chunks ),
			'summary'  => $plan['summary'],
		);
	}
	public function run_chunk( $batch_id, $index = 0, $items = array(), $reason = '', $admin_id = 0 ): void {
		$batch_id = (string) $batch_id;
		$index    = (int) $index;
		$items    = is_array( $items ) ? $items : array();
		$admin_id = (int) $admin_id;
		$header   = get_option( self::PREFIX . $batch_id );

		// 없는 배치, 중단된 배치, 이미 처리한 조각은 아무것도 하지 않는다.
		if ( ! is_array( $header ) || ! empty( $header['cancelled'] ) || false !== get_option( self::chunk_key( $batch_id, $index ) ) ) {
			return;
		}

		$result = array(
			'changed' => 0,
			'skipped' => array(
				'changed'   => 0,
				'status'    => 0,
				'unchanged' => 0,
				'missing'   => 0,
			),
			'failed'  => 0,
		);

		// 권한 이중 확인: 예약된 뒤 관리자의 권한이 회수됐을 수 있다.
		if ( $admin_id <= 0 || ! user_can( $admin_id, 'manage_woocommerce' ) ) {
			$result['failed'] = count( $items );
			update_option( self::chunk_key( $batch_id, $index ), $result, false );

			return;
		}

		$actor = Actor::admin( $admin_id );
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || 3 !== count( $item ) ) {
				++$result['failed'];
				continue;
			}

			try {
				$this->changer->change( (int) $item[0], $actor, (string) $item[2], (string) $reason, $batch_id, (string) $item[1] );
				++$result['changed'];
			} catch ( Ex $e ) {
				$this->tally( $result, $e );
			} catch ( \Throwable $e ) {
				++$result['failed'];
				Logger::error( sprintf( 'Bulk amount change failed for subscription %d: %s', (int) $item[0], $e->getMessage() ) );
			}
		}

		update_option( self::chunk_key( $batch_id, $index ), $result, false );
	}
	private function tally( array &$result, Ex $e ): void {
		switch ( $e->reason() ) {
			case Ex::STALE:
				++$result['skipped']['changed'];
				break;
			case Ex::NOT_ALLOWED:
				++$result['skipped']['status'];
				break;
			case Ex::NOT_FOUND:
				++$result['skipped']['missing'];
				break;
			case Ex::INVALID:
				++$result['skipped']['unchanged'];
				break;
			default:
				++$result['failed']; // 갱신 진행 중(BUSY) 등.
		}
	}
	public function status( string $batch_id ): ?array {
		$header = get_option( self::PREFIX . $batch_id );
		if ( ! is_array( $header ) ) {
			return null;
		}

		$changed = 0;
		$failed  = 0;
		$skipped = array(
			'changed'   => 0,
			'status'    => 0,
			'unchanged' => 0,
			'missing'   => 0,
		);
		$done    = 0;

		for ( $i = 0; $i < (int) $header['chunks']; $i++ ) {
			$result = get_option( self::chunk_key( $batch_id, $i ) );
			if ( ! is_array( $result ) ) {
				continue;
			}
			++$done;
			$changed += (int) $result['changed'];
			$failed  += (int) $result['failed'];
			foreach ( $skipped as $key => $count ) {
				$skipped[ $key ] = $count + (int) ( $result['skipped'][ $key ] ?? 0 );
			}
		}

		$skipped_total = array_sum( $skipped );
		$state         = ! empty( $header['cancelled'] ) ? 'cancelled' : ( $done >= (int) $header['chunks'] ? 'done' : 'running' );

		return array(
			'batch_id'       => $batch_id,
			'state'          => $state,
			'total'          => (int) $header['total'],
			'processed'      => $changed + $skipped_total + $failed,
			'changed'        => $changed,
			'skipped'        => $skipped_total,
			'skipped_detail' => $skipped,
			'failed'         => $failed,
			'chunks'         => (int) $header['chunks'],
			'chunks_done'    => $done,
		);
	}
	public function cancel( string $batch_id ): bool {
		$header = get_option( self::PREFIX . $batch_id );
		if ( ! is_array( $header ) ) {
			return false;
		}

		// 플래그가 먼저다: 이미 실행을 시작한 조각도 다음 확인에서 멈춘다.
		$header['cancelled'] = true;
		update_option( self::PREFIX . $batch_id, $header, false );

		if ( function_exists( 'as_get_scheduled_actions' ) && class_exists( '\ActionScheduler' ) ) {
			$ids = as_get_scheduled_actions(
				array(
					'hook'     => self::HOOK,
					'group'    => self::group( $batch_id ),
					'status'   => 'pending',
					'per_page' => -1,
				),
				'ids'
			);
			foreach ( $ids as $id ) {
				\ActionScheduler::store()->cancel_action( (int) $id );
			}
		}

		return true;
	}
	public static function forget( string $batch_id ): void {
		$header = get_option( self::PREFIX . $batch_id );
		if ( is_array( $header ) ) {
			for ( $i = 0; $i < (int) $header['chunks']; $i++ ) {
				delete_option( self::chunk_key( $batch_id, $i ) );
			}
		}
		delete_option( self::PREFIX . $batch_id );
	}
	private function remember( string $batch_id ): void {
		$index   = array_values( array_filter( (array) get_option( self::INDEX, array() ), 'is_string' ) );
		$index[] = $batch_id;

		foreach ( array_splice( $index, 0, max( 0, count( $index ) - self::KEEP ) ) as $old ) {
			self::forget( (string) $old );
		}

		update_option( self::INDEX, $index, false );
	}
	private static function group( string $batch_id ): string {
		return self::PREFIX . $batch_id;
	}
	private static function chunk_key( string $batch_id, int $index ): string {
		return self::PREFIX . $batch_id . '_' . $index;
	}
}
