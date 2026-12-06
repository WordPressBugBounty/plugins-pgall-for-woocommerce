<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Support;

defined( 'ABSPATH' ) || exit;
final class Logger {

	public const SOURCE = 'pafw-subscription';
	public static function error( string $message ): void {
		wc_get_logger()->error( $message, array( 'source' => self::SOURCE ) );
	}
	public static function warning( string $message ): void {
		wc_get_logger()->warning( $message, array( 'source' => self::SOURCE ) );
	}
}
