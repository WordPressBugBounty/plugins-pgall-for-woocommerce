<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Exceptions;

defined( 'ABSPATH' ) || exit;
final class SubscriptionActionException extends \RuntimeException {

	public const NOT_FOUND   = 'not_found';
	public const NOT_ALLOWED = 'not_allowed';
	public const BUSY        = 'busy';
	public const TOO_LATE    = 'too_late';
	public const TOO_SOON    = 'too_soon';
	public const INVALID     = 'invalid';
	public const GATEWAY     = 'gateway';
	public const STALE       = 'stale';
	private string $reason;
	private array $data;
	public function __construct( string $reason, string $message = '', array $data = array() ) {
		parent::__construct( '' !== $message ? $message : $reason );
		$this->reason = $reason;
		$this->data   = $data;
	}
	public function data(): array {
		return $this->data;
	}
	public function reason(): string {
		return $this->reason;
	}
}
