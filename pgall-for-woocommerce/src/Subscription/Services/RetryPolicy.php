<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

defined( 'ABSPATH' ) || exit;
final class RetryPolicy {

	public const DEFAULT_SCHEDULE   = array( 1, 3, 5 );
	public const DEFAULT_GRACE_DAYS = 3;
	private array $schedule;
	private int $grace_days;
	public function __construct( array $schedule, int $grace_days ) {
		if ( $grace_days < 0 ) {
			throw new \InvalidArgumentException( 'Grace days must not be negative.' );
		}

		$this->schedule   = self::sanitize_schedule( $schedule );
		$this->grace_days = $grace_days;
	}
	public static function defaults(): self {
		return new self( self::DEFAULT_SCHEDULE, self::DEFAULT_GRACE_DAYS );
	}
	public static function sanitize_schedule( $value ): array {
		if ( ! is_array( $value ) ) {
			return self::DEFAULT_SCHEDULE;
		}

		$days = array();
		foreach ( $value as $item ) {
			if ( ( is_int( $item ) || is_float( $item ) || ( is_string( $item ) && ctype_digit( $item ) ) ) && (int) $item >= 1 ) {
				$days[] = (int) $item;
			}
		}

		if ( array() === $days ) {
			return self::DEFAULT_SCHEDULE;
		}

		sort( $days );

		return $days;
	}
	public function schedule(): array {
		return $this->schedule;
	}
	public function grace_days(): int {
		return $this->grace_days;
	}
	public function is_exhausted( int $failed_attempts ): bool {
		$this->assert_attempt( $failed_attempts );

		return $failed_attempts > count( $this->schedule );
	}
	public function next_retry_at( \DateTimeImmutable $failed_at, int $failed_attempts ): ?\DateTimeImmutable {
		if ( $this->is_exhausted( $failed_attempts ) ) {
			return null;
		}

		return $failed_at->add( new \DateInterval( 'P' . $this->schedule[ $failed_attempts - 1 ] . 'D' ) );
	}
	public function expires_at( \DateTimeImmutable $last_failed_at ): \DateTimeImmutable {
		return $last_failed_at->add( new \DateInterval( 'P' . $this->grace_days . 'D' ) );
	}
	private function assert_attempt( int $failed_attempts ): void {
		if ( $failed_attempts < 1 ) {
			throw new \InvalidArgumentException( 'Failed attempts must be at least 1.' );
		}
	}
}
