<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Models;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class Subscription {

	public const PERIOD_UNITS = array( 'week', 'month', 'year' );
	public function __construct(
		public int $id,
		public int $user_id,
		public int $product_id,
		public SubscriptionStatus $status,
		public string $amount,
		public string $period_unit,
		public int $period_interval,
		public ?\DateTimeImmutable $next_payment_at = null,
		public ?\DateTimeImmutable $cancel_at = null,
		public ?\DateTimeImmutable $started_at = null,
		public ?\DateTimeImmutable $cancelled_at = null,
		public int $parent_order_id = 0,
		public int $last_order_id = 0,
		public int $retry_count = 0,
		public ?\DateTimeImmutable $last_failed_at = null,
		public ?\DateTimeImmutable $created_at = null,
		public ?\DateTimeImmutable $updated_at = null,
		public ?\DateTimeImmutable $cycle_anchor_at = null,
		public int $cycle_index = 0
	) {
		if ( $id < 0 || $user_id < 1 || $product_id < 1 || $parent_order_id < 0 || $last_order_id < 0 || $retry_count < 0 || $cycle_index < 0 ) {
			throw new \InvalidArgumentException( 'Invalid subscription id value.' );
		}
		if ( 1 !== preg_match( '/^[0-9]{1,10}(\.[0-9]{1,2})?$/', $amount ) ) {
			throw new \InvalidArgumentException( 'Invalid subscription amount.' );
		}
		if ( ! in_array( $period_unit, self::PERIOD_UNITS, true ) ) {
			throw new \InvalidArgumentException( 'Invalid subscription period unit.' );
		}
		if ( $period_interval < 1 ) {
			throw new \InvalidArgumentException( 'Invalid subscription period interval.' );
		}
	}
	public static function from_row( array $row ): self {
		$status = SubscriptionStatus::tryFrom( (string) ( $row['status'] ?? '' ) );
		if ( null === $status ) {
			throw new \InvalidArgumentException( 'Unknown subscription status.' );
		}

		$date = static fn( string $key ): ?\DateTimeImmutable => Utc::parse( isset( $row[ $key ] ) ? (string) $row[ $key ] : null );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['user_id'] ?? 0 ),
			(int) ( $row['product_id'] ?? 0 ),
			$status,
			(string) ( $row['amount'] ?? '' ),
			(string) ( $row['period_unit'] ?? '' ),
			(int) ( $row['period_interval'] ?? 0 ),
			$date( 'next_payment_at' ),
			$date( 'cancel_at' ),
			$date( 'started_at' ),
			$date( 'cancelled_at' ),
			(int) ( $row['parent_order_id'] ?? 0 ),
			(int) ( $row['last_order_id'] ?? 0 ),
			(int) ( $row['retry_count'] ?? 0 ),
			$date( 'last_failed_at' ),
			$date( 'created_at' ),
			$date( 'updated_at' ),
			$date( 'cycle_anchor_at' ),
			(int) ( $row['cycle_index'] ?? 0 )
		);
	}
	public function to_row(): array {
		return array(
			'id'              => (string) $this->id,
			'user_id'         => (string) $this->user_id,
			'product_id'      => (string) $this->product_id,
			'status'          => $this->status->value,
			'amount'          => $this->amount,
			'period_unit'     => $this->period_unit,
			'period_interval' => (string) $this->period_interval,
			'next_payment_at' => Utc::format( $this->next_payment_at ),
			'cancel_at'       => Utc::format( $this->cancel_at ),
			'started_at'      => Utc::format( $this->started_at ),
			'cancelled_at'    => Utc::format( $this->cancelled_at ),
			'parent_order_id' => (string) $this->parent_order_id,
			'last_order_id'   => (string) $this->last_order_id,
			'retry_count'     => (string) $this->retry_count,
			'last_failed_at'  => Utc::format( $this->last_failed_at ),
			'created_at'      => Utc::format( $this->created_at ),
			'updated_at'      => Utc::format( $this->updated_at ),
			'cycle_anchor_at' => Utc::format( $this->cycle_anchor_at ),
			'cycle_index'     => (string) $this->cycle_index,
		);
	}
	public function with( array $changes ): self {
		$values = get_object_vars( $this );

		foreach ( $changes as $key => $value ) {
			if ( ! array_key_exists( $key, $values ) || 'id' === $key || 'status' === $key ) {
				throw new \InvalidArgumentException( 'Field cannot be changed: ' . $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			$values[ $key ] = $value;
		}

		return new self( ...$values );
	}
	public function with_status_unchecked( SubscriptionStatus $status ): self {
		$values           = get_object_vars( $this );
		$values['status'] = $status;

		return new self( ...$values );
	}
}
