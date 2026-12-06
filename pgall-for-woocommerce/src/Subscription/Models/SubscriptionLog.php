<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Models;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
final class SubscriptionLog {
	public function __construct(
		public int $id,
		public int $subscription_id,
		public string $event,
		public ?SubscriptionStatus $from_status,
		public ?SubscriptionStatus $to_status,
		public Actor $actor,
		public array $context,
		public ?\DateTimeImmutable $created_at
	) {
	}
	public static function from_row( array $row ): self {
		$context = array();
		if ( isset( $row['context'] ) && '' !== $row['context'] ) {
			$decoded = json_decode( (string) $row['context'], true );
			$context = is_array( $decoded ) ? $decoded : array();
		}

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['subscription_id'] ?? 0 ),
			(string) ( $row['event'] ?? '' ),
			isset( $row['from_status'] ) ? SubscriptionStatus::tryFrom( (string) $row['from_status'] ) : null,
			isset( $row['to_status'] ) ? SubscriptionStatus::tryFrom( (string) $row['to_status'] ) : null,
			Actor::from_string( (string) ( $row['actor'] ?? '' ) ),
			$context,
			Utc::parse( isset( $row['created_at'] ) ? (string) $row['created_at'] : null )
		);
	}
}
