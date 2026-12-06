<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Mail;

defined( 'ABSPATH' ) || exit;
final class SubscriptionStartedEmail extends SubscriptionEmail {
	public function __construct() {
		$this->id           = 'pafw_subscription_started';
		$this->title        = '구독 시작 메일';
		$this->description  = '고객의 구독이 시작되었을 때 보냅니다.';
		$this->placeholders = array();

		parent::__construct();
	}
	public function get_default_subject(): string {
		return __( '구독이 시작되었습니다', 'pgall-for-woocommerce' );
	}
	public function get_default_heading(): string {
		return __( '구독을 시작해 주셔서 감사합니다', 'pgall-for-woocommerce' );
	}
	protected function lines(): array {
		return array(
			sprintf(
				// translators: %s: product.
				__( '구독 상품: %s', 'pgall-for-woocommerce' ),
				$this->product_name()
			),
			sprintf(
				// translators: %s: amount and period.
				__( '결제 금액: %s', 'pgall-for-woocommerce' ),
				$this->amount_text()
			),
			sprintf(
				// translators: %s: date.
				__( '다음 결제일: %s', 'pgall-for-woocommerce' ),
				$this->date_text( $this->subscription ? $this->subscription->next_payment_at : null )
			),
		);
	}
}
