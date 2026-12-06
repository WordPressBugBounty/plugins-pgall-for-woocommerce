<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW;

defined( 'ABSPATH' ) || exit;
final class Autoloader {
	public static function register( string $prefix, string $base_dir, array $excluded = array() ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $prefix, $base_dir, $excluded ): void {
				if ( in_array( ltrim( $class_name, '\\' ), $excluded, true ) ) {
					return;
				}

				$path = self::resolve( $class_name, $prefix, $base_dir );

				if ( null !== $path && is_readable( $path ) ) {
					require_once $path;
				}
			}
		);
	}
	public static function resolve( string $class_name, string $prefix, string $base_dir ): ?string {
		$class_name = ltrim( $class_name, '\\' );

		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return null;
		}

		$relative = substr( $class_name, strlen( $prefix ) );

		if ( '' === $relative || 1 !== preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) ) {
			return null;
		}

		return rtrim( $base_dir, '/' ) . '/' . str_replace( '\\', '/', $relative ) . '.php';
	}
}
