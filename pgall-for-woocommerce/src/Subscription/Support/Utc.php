<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Support;

defined( 'ABSPATH' ) || exit;
final class Utc {

	public const FORMAT = 'Y-m-d H:i:s';
	private static ?\DateTimeImmutable $fixed_now = null;
	public static function now(): \DateTimeImmutable {
		return self::$fixed_now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}
	public static function set_now( ?\DateTimeImmutable $now ): void {
		self::$fixed_now = $now;
	}
	public static function parse( ?string $value ): ?\DateTimeImmutable {
		if ( null === $value || '' === $value || '0000-00-00 00:00:00' === $value ) {
			return null;
		}

		$dt = \DateTimeImmutable::createFromFormat( self::FORMAT, $value, new \DateTimeZone( 'UTC' ) );
		if ( false === $dt || $dt->format( self::FORMAT ) !== $value ) {
			throw new \InvalidArgumentException( 'Invalid UTC datetime: ' . $value ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $dt;
	}
	public static function format( ?\DateTimeImmutable $value ): ?string {
		return null === $value ? null : $value->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FORMAT );
	}
	public static function to_site( \DateTimeImmutable $value, string $format = 'Y-m-d H:i' ): string {
		return wp_date( $format, $value->getTimestamp() );
	}
}
