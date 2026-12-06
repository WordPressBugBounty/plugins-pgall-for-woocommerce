<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Services;

use CodeMShop\PAFW\Subscription\Exceptions\SubscriptionActionException as Ex;
use CodeMShop\PAFW\Subscription\Models\Actor;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Repositories\LogRepository;
use CodeMShop\PAFW\Subscription\Repositories\SubscriptionRepository;
use CodeMShop\PAFW\Subscription\Support\InputLimits;

defined( 'ABSPATH' ) || exit;

// 예외 메시지는 개발자용 고정 문자열이다.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class AdminNoter {

	public const EVENT = 'admin_note';
	private SubscriptionRepository $subscriptions;
	private LogRepository $logs;
	public function __construct( SubscriptionRepository $subscriptions, LogRepository $logs ) {
		$this->subscriptions = $subscriptions;
		$this->logs          = $logs;
	}
	public static function default(): self {
		return new self( new SubscriptionRepository(), new LogRepository() );
	}
	public function add( int $id, Actor $admin, string $note ): Subscription {
		$note = trim( $note );
		if ( ! $admin->is_admin() || ! InputLimits::valid_note( $note ) ) {
			throw new Ex( Ex::INVALID, 'Admin and a note up to the limit are required.' );
		}

		$subscription = $this->subscriptions->find( $id );
		if ( null === $subscription ) {
			throw new Ex( Ex::NOT_FOUND, 'Subscription not found.' );
		}

		$this->logs->add( $id, self::EVENT, $subscription->status, $subscription->status, $admin, array( 'note' => $note ) );

		return $subscription;
	}
}
