<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Integration;

use CodeMShop\PAFW\Subscription\Enums\SubscriptionStatus;
use CodeMShop\PAFW\Subscription\Mail\CancelScheduledEmail;
use CodeMShop\PAFW\Subscription\Mail\PaymentFailedEmail;
use CodeMShop\PAFW\Subscription\Mail\PreRenewalEmail;
use CodeMShop\PAFW\Subscription\Mail\RenewalSucceededEmail;
use CodeMShop\PAFW\Subscription\Mail\SubscriptionEmail;
use CodeMShop\PAFW\Subscription\Mail\SubscriptionEndedEmail;
use CodeMShop\PAFW\Subscription\Mail\SubscriptionStartedEmail;
use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Support\Logger;

defined( 'ABSPATH' ) || exit;
final class MailListener {
	public const META_SUPPRESS = '_pafw_suppress_mail';
	public static function register(): void {
		add_filter( 'woocommerce_email_classes', array( self::class, 'add_email_classes' ) );
		add_action( 'pafw_subscription_created', array( self::class, 'on_created' ), 20, 2 );
		add_action( 'pafw_subscription_renewal_completed', array( self::class, 'on_renewal_completed' ), 20, 2 );
		add_action( 'pafw_subscription_renewal_failed', array( self::class, 'on_renewal_failed' ), 20, 3 );
		add_action( 'pafw_subscription_status_changed', array( self::class, 'on_status_changed' ), 20, 3 );
	}
	public static function unregister(): void {
		remove_filter( 'woocommerce_email_classes', array( self::class, 'add_email_classes' ) );
		remove_action( 'pafw_subscription_created', array( self::class, 'on_created' ), 20 );
		remove_action( 'pafw_subscription_renewal_completed', array( self::class, 'on_renewal_completed' ), 20 );
		remove_action( 'pafw_subscription_renewal_failed', array( self::class, 'on_renewal_failed' ), 20 );
		remove_action( 'pafw_subscription_status_changed', array( self::class, 'on_status_changed' ), 20 );
	}
	public static function add_email_classes( $emails ): array {
		$emails = is_array( $emails ) ? $emails : array();

		$emails['PAFW_Subscription_Started']           = new SubscriptionStartedEmail();
		$emails['PAFW_Subscription_Pre_Renewal']       = new PreRenewalEmail();
		$emails['PAFW_Subscription_Renewal_Succeeded'] = new RenewalSucceededEmail();
		$emails['PAFW_Subscription_Payment_Failed']    = new PaymentFailedEmail();
		$emails['PAFW_Subscription_Cancel_Scheduled']  = new CancelScheduledEmail();
		$emails['PAFW_Subscription_Ended']             = new SubscriptionEndedEmail();

		return $emails;
	}
	public static function on_created( $subscription, $order = null ): void {
		self::send( SubscriptionStartedEmail::class, $subscription, $order );
	}
	public static function on_renewal_completed( $subscription, $order = null ): void {
		// 관리자가 "고객에게 메일 보내기"를 끄고 처리한 갱신은 보내지 않는다.
		if ( $order instanceof \WC_Order && 'yes' === $order->get_meta( self::META_SUPPRESS ) ) {
			return;
		}

		self::send( RenewalSucceededEmail::class, $subscription, $order );
	}
	public static function on_renewal_failed( $subscription, $order = null, $attempt = 0 ): void {
		unset( $attempt );
		if ( $subscription instanceof Subscription && null === $subscription->next_payment_at ) {
			self::send( PaymentFailedEmail::class, $subscription, $order );
		}
	}
	public static function on_status_changed( $subscription, $from = null, $to = null ): void {
		unset( $from );
		if ( ! $to instanceof SubscriptionStatus ) {
			return;
		}

		if ( SubscriptionStatus::pending_cancel() === $to ) {
			self::send( CancelScheduledEmail::class, $subscription, null );
		} elseif ( SubscriptionStatus::cancelled() === $to || SubscriptionStatus::expired() === $to ) {
			self::send( SubscriptionEndedEmail::class, $subscription, null );
		}
	}
	private static function send( string $email_class, $subscription, $order ): void {
		try {
			if ( ! $subscription instanceof Subscription ) {
				return;
			}

			foreach ( WC()->mailer()->get_emails() as $email ) {
				if ( $email instanceof $email_class && $email instanceof SubscriptionEmail ) {
					$email->trigger( $subscription, $order instanceof \WC_Order ? $order : null );

					return;
				}
			}
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Subscription mail %s failed: %s', $email_class, $e->getMessage() ) );
		}
	}
}
