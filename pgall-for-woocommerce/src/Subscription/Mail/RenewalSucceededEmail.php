<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription\Mail;

defined( 'ABSPATH' ) || exit;
final class RenewalSucceededEmail extends SubscriptionEmail {
	public function __construct() {
		$this->id           = 'pafw_subscription_renewal_succeeded';
		$this->title        = '구독 갱신 결제 완료 메일';
		$this->description  = '정기 결제가 성공했을 때 보냅니다.';
		$this->placeholders = array();

		parent::__construct();
	}
	public function get_default_subject(): string {
		return __( '구독 결제가 완료되었습니다', 'pgall-for-woocommerce' );
	}
	public function get_default_heading(): string {
		return __( '구독 결제가 완료되었습니다', 'pgall-for-woocommerce' );
	}
	protected function lines(): array {
		$lines = array(
			sprintf(
				// translators: %s: product.
				__( '구독 상품: %s', 'pgall-for-woocommerce' ),
				$this->product_name()
			),
		);
		if ( null !== $this->order ) {
			// translators: 1: amount, 2: order number.
			$lines[] = sprintf( __( '결제 금액: %1$s (주문 #%2$s)', 'pgall-for-woocommerce' ), wp_strip_all_tags( $this->order->get_formatted_order_total() ), $this->order->get_order_number() );
		}
		// translators: %s: date.
		$lines[] = sprintf( __( '다음 결제일: %s', 'pgall-for-woocommerce' ), $this->date_text( $this->subscription ? $this->subscription->next_payment_at : null ) );

		return $lines;
	}
}
