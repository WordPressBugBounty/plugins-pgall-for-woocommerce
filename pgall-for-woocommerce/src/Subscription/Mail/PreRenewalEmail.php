<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Mail;

defined( 'ABSPATH' ) || exit;
final class PreRenewalEmail extends SubscriptionEmail {
	public function __construct() {
		$this->id           = 'pafw_subscription_pre_renewal';
		$this->title        = '구독 갱신 사전 안내 메일';
		$this->description  = '다음 갱신 결제일 전에 결제 예정 내용을 안내합니다. 기본은 7일 전에 보냅니다.';
		$this->placeholders = array();

		parent::__construct();
	}
	public function get_default_subject(): string {
		return __( '구독 갱신 결제 예정 안내', 'pgall-for-woocommerce' );
	}
	public function get_default_heading(): string {
		return __( '구독 갱신 결제 예정 안내', 'pgall-for-woocommerce' );
	}
	protected function lines(): array {
		return array(
			sprintf(
				// translators: %s: product.
				__( '구독 상품: %s', 'pgall-for-woocommerce' ),
				$this->product_name()
			),
			sprintf(
				// translators: %s: date.
				__( '결제 예정일: %s', 'pgall-for-woocommerce' ),
				$this->date_text( $this->subscription ? $this->subscription->next_payment_at : null )
			),
			sprintf(
				// translators: %s: amount and period.
				__( '결제 예정 금액: %s', 'pgall-for-woocommerce' ),
				$this->amount_text()
			),
			__( '결제일에 등록된 기본 결제수단으로 자동 결제됩니다. 결제수단 변경과 해지는 내 계정에서 결제 예정일 전까지 할 수 있습니다.', 'pgall-for-woocommerce' ),
		);
	}
}
