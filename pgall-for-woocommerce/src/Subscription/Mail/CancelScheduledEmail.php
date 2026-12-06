<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Mail;

defined( 'ABSPATH' ) || exit;
final class CancelScheduledEmail extends SubscriptionEmail {
	public function __construct() {
		$this->id           = 'pafw_subscription_cancel_scheduled';
		$this->title        = '구독 해지 예정 메일';
		$this->description  = '고객이 해지를 요청했을 때 보냅니다.';
		$this->placeholders = array();

		parent::__construct();
	}
	public function get_default_subject(): string {
		return __( '구독 해지가 예약되었습니다', 'pgall-for-woocommerce' );
	}
	public function get_default_heading(): string {
		return __( '구독 해지가 예약되었습니다', 'pgall-for-woocommerce' );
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
				__( '해지 예정일: %s (그날까지 이용할 수 있고 이후 결제되지 않습니다)', 'pgall-for-woocommerce' ),
				$this->date_text( $this->subscription ? $this->subscription->cancel_at : null )
			),
			__( '예정일 전에는 내 구독 화면에서 해지를 철회할 수 있습니다.', 'pgall-for-woocommerce' ),
		);
	}
}
