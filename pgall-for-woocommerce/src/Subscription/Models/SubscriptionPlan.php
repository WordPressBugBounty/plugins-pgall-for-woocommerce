<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Models;

defined( 'ABSPATH' ) || exit;
final class SubscriptionPlan {

	public const UNITS = array( 'week', 'month', 'year' );
	public const MAX_INTERVAL = array(
		'week'  => 52,
		'month' => 24,
		'year'  => 5,
	);
	private function __construct(
		public bool $enabled,
		public string $unit,
		public int $interval
	) {
	}
	public static function from_meta( $enabled, $unit, $interval ): self {
		if ( 'yes' !== $enabled ) {
			return new self( false, '', 0 );
		}

		if ( ! is_string( $unit ) || ! in_array( $unit, self::UNITS, true ) ) {
			throw new \InvalidArgumentException( 'Invalid subscription period unit.' );
		}

		$interval = is_int( $interval ) ? (string) $interval : $interval;
		if ( ! is_string( $interval ) || 1 !== preg_match( '/^[1-9][0-9]{0,3}$/', $interval ) ) {
			throw new \InvalidArgumentException( 'Invalid subscription period interval.' );
		}

		if ( (int) $interval > self::MAX_INTERVAL[ $unit ] ) {
			throw new \InvalidArgumentException( 'Subscription period interval is too large.' );
		}

		return new self( true, $unit, (int) $interval );
	}
	public function label(): string {
		if ( ! $this->enabled ) {
			return '';
		}

		if ( 1 === $this->interval ) {
			$single = array(
				'week'  => __( '매주', 'pgall-for-woocommerce' ),
				'month' => __( '매월', 'pgall-for-woocommerce' ),
				'year'  => __( '매년', 'pgall-for-woocommerce' ),
			);

			return $single[ $this->unit ];
		}

		if ( 'week' === $this->unit ) {
			// translators: %d: number of weeks.
			return sprintf( __( '%d주마다', 'pgall-for-woocommerce' ), $this->interval );
		}

		if ( 'month' === $this->unit ) {
			// translators: %d: number of months.
			return sprintf( __( '%d개월마다', 'pgall-for-woocommerce' ), $this->interval );
		}

		// translators: %d: number of years.
		return sprintf( __( '%d년마다', 'pgall-for-woocommerce' ), $this->interval );
	}
}
