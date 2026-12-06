<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Mail;

use CodeMShop\PAFW\Subscription\Models\Subscription;
use CodeMShop\PAFW\Subscription\Integration\MyAccount;
use CodeMShop\PAFW\Subscription\Support\Logger;
use CodeMShop\PAFW\Subscription\Support\Settings;
use CodeMShop\PAFW\Subscription\Support\Utc;

defined( 'ABSPATH' ) || exit;
abstract class SubscriptionEmail extends \WC_Email {
	public $subscription = null;
	public $order = null;
	public function __construct() {
		$this->customer_email = true;
		$this->template_base  = dirname( __DIR__, 3 ) . '/templates/';
		$this->template_html  = 'emails/pafw-subscription.php';
		$this->template_plain = 'emails/plain/pafw-subscription.php';

		parent::__construct();
	}
	abstract protected function lines(): array;
	public function trigger( Subscription $subscription, ?\WC_Order $order = null ): bool {
		try {
			$this->subscription = $subscription;
			$this->order        = $order;
			$this->setup_locale();

			$user = get_userdata( $subscription->user_id );
			$to   = (string) get_user_meta( $subscription->user_id, 'billing_email', true );
			if ( '' === $to && $user instanceof \WP_User ) {
				$to = $user->user_email;
			}
			$this->recipient = $to;

			$sent = false;
			if ( $this->is_enabled() && $this->get_recipient() ) {
				$sent = $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}

			$this->restore_locale();

			return (bool) $sent;
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'Subscription email %s failed for subscription %d: %s', $this->id, $subscription->id, $e->getMessage() ) );

			return false;
		}
	}
	public function get_content_html(): string {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), 'pafw/', $this->template_base );
	}
	public function get_content_plain(): string {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), 'pafw/', $this->template_base );
	}
	private function template_args( bool $plain_text ): array {
		return array(
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'lines'              => $this->lines(),
			'link_url'           => wc_get_account_endpoint_url( MyAccount::ENDPOINT ),
			'link_label'         => __( '내 구독 보기', 'pgall-for-woocommerce' ),
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}
	public function get_default_additional_content(): string {
		return '';
	}
	protected function product_name(): string {
		$product = null !== $this->subscription ? wc_get_product( $this->subscription->product_id ) : null;

		return $product instanceof \WC_Product ? $product->get_name() : __( '구독 상품', 'pgall-for-woocommerce' );
	}
	protected function amount_text(): string {
		if ( null === $this->subscription ) {
			return '';
		}

		return sprintf(
			// translators: 1: amount, 2: period.
			__( '%1$s / %2$s', 'pgall-for-woocommerce' ),
			wp_strip_all_tags( wc_price( (float) $this->subscription->amount ) ),
			\CodeMShop\PAFW\Subscription\Models\SubscriptionPlan::from_meta( 'yes', $this->subscription->period_unit, (string) $this->subscription->period_interval )->label()
		);
	}
	protected function date_text( ?\DateTimeImmutable $date ): string {
		return null === $date ? '' : Utc::to_site( $date, 'Y-m-d' );
	}
	protected function grace_end_text(): string {
		if ( null === $this->subscription || null === $this->subscription->last_failed_at ) {
			return '';
		}

		return $this->date_text( Settings::retry_policy()->expires_at( $this->subscription->last_failed_at ) );
	}
}
