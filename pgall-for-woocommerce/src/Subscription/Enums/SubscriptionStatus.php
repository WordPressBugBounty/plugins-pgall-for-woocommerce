<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Enums;

defined( 'ABSPATH' ) || exit;
final class SubscriptionStatus {

	private const PENDING        = 'pending';
	private const ACTIVE         = 'active';
	private const PAST_DUE       = 'past_due';
	private const PAUSED         = 'paused';
	private const PENDING_CANCEL = 'pending_cancel';
	private const CANCELLED      = 'cancelled';
	private const EXPIRED        = 'expired';
	private const VALUES = array(
		self::PENDING,
		self::ACTIVE,
		self::PAST_DUE,
		self::PAUSED,
		self::PENDING_CANCEL,
		self::CANCELLED,
		self::EXPIRED,
	);
	private static array $instances = array();
	public string $value;
	private function __construct( string $value ) {
		$this->value = $value;
	}
	private function __clone() {}
	public static function tryFrom( string $value ): ?self {
		if ( ! in_array( $value, self::VALUES, true ) ) {
			return null;
		}

		if ( ! isset( self::$instances[ $value ] ) ) {
			self::$instances[ $value ] = new self( $value );
		}

		return self::$instances[ $value ];
	}
	public static function from( string $value ): self {
		$status = self::tryFrom( $value );

		if ( null === $status ) {
			throw new \ValueError( sprintf( '"%s" is not a valid subscription status.', $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $status;
	}
	public static function cases(): array {
		$cases = array();

		foreach ( self::VALUES as $value ) {
			$cases[] = self::from( $value );
		}

		return $cases;
	}
	public static function pending(): self {
		return self::from( self::PENDING );
	}
	public static function active(): self {
		return self::from( self::ACTIVE );
	}
	public static function past_due(): self {
		return self::from( self::PAST_DUE );
	}
	public static function paused(): self {
		return self::from( self::PAUSED );
	}
	public static function pending_cancel(): self {
		return self::from( self::PENDING_CANCEL );
	}
	public static function cancelled(): self {
		return self::from( self::CANCELLED );
	}
	public static function expired(): self {
		return self::from( self::EXPIRED );
	}
	public function allowed_transitions(): array {
		switch ( $this->value ) {
			case self::PENDING:
				return array( self::active() );
			case self::ACTIVE:
				return array( self::past_due(), self::pending_cancel(), self::paused() );
			case self::PAST_DUE:
				return array( self::active(), self::expired(), self::cancelled() );
			case self::PAUSED:
				return array( self::active(), self::cancelled() );
			case self::PENDING_CANCEL:
				return array( self::active(), self::cancelled() );
			default: // 해지, 만료.
				return array( self::pending() );
		}
	}
	public function can_transition_to( self $to, bool $as_admin = false ): bool {
		if ( $as_admin && self::cancelled() === $to && self::cancelled() !== $this ) {
			return true;
		}

		// 관리자는 해지/만료/일시정지/결제 실패/해지 예정 구독을 다시 활성으로 돌릴 수 있다 (spec 5장).
		if ( $as_admin && self::active() === $to && in_array( $this, array( self::past_due(), self::paused(), self::pending_cancel(), self::cancelled(), self::expired() ), true ) ) {
			return true;
		}

		return in_array( $to, $this->allowed_transitions(), true );
	}
	public function is_renewable(): bool {
		return self::active() === $this || self::past_due() === $this;
	}
	public function label(): string {
		switch ( $this->value ) {
			case self::PENDING:
				return __( '대기', 'pgall-for-woocommerce' );
			case self::ACTIVE:
				return __( '활성', 'pgall-for-woocommerce' );
			case self::PAST_DUE:
				return __( '결제 실패', 'pgall-for-woocommerce' );
			case self::PAUSED:
				return __( '일시정지', 'pgall-for-woocommerce' );
			case self::PENDING_CANCEL:
				return __( '해지 예정', 'pgall-for-woocommerce' );
			case self::CANCELLED:
				return __( '해지', 'pgall-for-woocommerce' );
			default:
				return __( '만료', 'pgall-for-woocommerce' );
		}
	}
}
