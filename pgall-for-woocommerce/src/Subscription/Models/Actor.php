<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Models;

defined( 'ABSPATH' ) || exit;
final class Actor {
	private string $kind;
	private int $admin_id;
	private function __construct( string $kind, int $admin_id = 0 ) {
		$this->kind     = $kind;
		$this->admin_id = $admin_id;
	}
	public static function system(): self {
		return new self( 'system' );
	}
	public static function customer(): self {
		return new self( 'customer' );
	}
	public static function admin( int $user_id ): self {
		if ( $user_id < 1 ) {
			throw new \InvalidArgumentException( 'Admin id must be positive.' );
		}

		return new self( 'admin', $user_id );
	}
	public static function from_string( string $value ): self {
		if ( 'system' === $value ) {
			return self::system();
		}
		if ( 'customer' === $value ) {
			return self::customer();
		}
		if ( 1 === preg_match( '/^admin:([1-9][0-9]*)$/', $value, $m ) ) {
			return self::admin( (int) $m[1] );
		}

		throw new \InvalidArgumentException( 'Invalid actor.' );
	}
	public function to_string(): string {
		return 'admin' === $this->kind ? 'admin:' . $this->admin_id : $this->kind;
	}
	public function is_admin(): bool {
		return 'admin' === $this->kind;
	}
	public function admin_id(): int {
		return $this->admin_id;
	}
}
