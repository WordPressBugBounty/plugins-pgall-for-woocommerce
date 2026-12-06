<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Mail;

defined( 'ABSPATH' ) || exit;
final class SubscriptionEndedEmail extends SubscriptionEmail {
	public function __construct() {
		$this->id           = 'pafw_subscription_ended';
		$this->title        = '구독 종료 메일';
		$this->description  = '구독이 해지되거나 만료되었을 때 보냅니다.';
		$this->placeholders = array();

		parent::__construct();
	}
	public function get_default_subject(): string {
		return __( '구독이 종료되었습니다', 'pgall-for-woocommerce' );
	}
	public function get_default_heading(): string {
		return __( '구독이 종료되었습니다', 'pgall-for-woocommerce' );
	}
	protected function lines(): array {
		$expired = null !== $this->subscription && 'expired' === $this->subscription->status->value;

		return array(
			sprintf(
				// translators: %s: product.
				__( '구독 상품: %s', 'pgall-for-woocommerce' ),
				$this->product_name()
			),
			$expired ? __( '결제가 끝내 이루어지지 않아 구독이 만료되었습니다.', 'pgall-for-woocommerce' ) : __( '구독이 해지되어 더 이상 결제되지 않습니다.', 'pgall-for-woocommerce' ),
			__( '언제든 내 구독 화면에서 다시 구독할 수 있습니다.', 'pgall-for-woocommerce' ),
		);
	}
}
