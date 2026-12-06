<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Mail;

defined( 'ABSPATH' ) || exit;
final class PaymentFailedEmail extends SubscriptionEmail {
	public function __construct() {
		$this->id           = 'pafw_subscription_payment_failed';
		$this->title        = '구독 결제 최종 실패 메일';
		$this->description  = '자동 재시도가 모두 실패했을 때 보냅니다.';
		$this->placeholders = array();

		parent::__construct();
	}
	public function get_default_subject(): string {
		return __( '구독 결제에 실패했습니다', 'pgall-for-woocommerce' );
	}
	public function get_default_heading(): string {
		return __( '구독 결제에 실패했습니다', 'pgall-for-woocommerce' );
	}
	protected function lines(): array {
		$lines = array(
			sprintf(
				// translators: %s: product.
				__( '구독 상품: %s', 'pgall-for-woocommerce' ),
				$this->product_name()
			),
			__( '여러 번 결제를 시도했지만 모두 실패했습니다. 결제수단을 확인해 주세요.', 'pgall-for-woocommerce' ),
		);
		$end   = $this->grace_end_text();
		if ( '' !== $end ) {
			// translators: %s: date.
			$lines[] = sprintf( __( '%s까지 결제수단을 바꾸거나 "지금 결제하기"로 결제하면 구독이 유지됩니다. 그 뒤에는 구독이 만료됩니다.', 'pgall-for-woocommerce' ), $end );
		}

		return $lines;
	}
}
