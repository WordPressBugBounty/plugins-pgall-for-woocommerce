<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Support;

use CodeMShop\PAFW\Subscription\Database\Uninstaller;

defined( 'ABSPATH' ) || exit;
final class FeatureSwitch {

	public const OPTION = 'pafw_sub_enabled';
	public static function enabled(): bool {
		return 'yes' === get_option( self::OPTION, 'no' );
	}
	public static function register(): void {
		add_action( 'update_option_' . self::OPTION, array( self::class, 'on_changed' ) );
		add_action( 'add_option_' . self::OPTION, array( self::class, 'on_changed' ) );
		add_action( 'delete_option_' . self::OPTION, array( self::class, 'on_changed' ) );
	}
	public static function on_changed(): void {
		if ( ! self::enabled() ) {
			Uninstaller::unschedule();
		}
	}
}
