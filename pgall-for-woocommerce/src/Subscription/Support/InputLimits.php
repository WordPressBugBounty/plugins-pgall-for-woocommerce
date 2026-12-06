<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Support;

defined( 'ABSPATH' ) || exit;
final class InputLimits {

	public const REASON_MAX = 500;
	public const NOTE_MAX   = 1000;
	public static function valid_reason( string $reason ): bool {
		return '' !== $reason && mb_strlen( $reason ) <= self::REASON_MAX;
	}
	public static function valid_note( string $note ): bool {
		return '' !== $note && mb_strlen( $note ) <= self::NOTE_MAX;
	}
}
