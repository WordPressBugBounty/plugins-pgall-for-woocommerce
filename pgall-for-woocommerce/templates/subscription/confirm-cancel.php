<?php

defined( 'ABSPATH' ) || exit;

// 템플릿 파일의 변수는 함수 범위(wc_get_template)의 지역 변수다.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited

$immediate = 'active' !== $view['status_slug'];
?>
<div class="pafw-sub pafw-sub--confirm">
	<h3><?php esc_html_e( '구독을 해지하시겠습니까?', 'pgall-for-woocommerce' ); ?></h3>
	<p>
		<?php
		if ( $immediate ) {
			esc_html_e( '해지하면 구독이 바로 종료되고 더 이상 결제되지 않습니다.', 'pgall-for-woocommerce' );
		} else {
			printf(
				// translators: %s: date.
				esc_html__( '%s까지는 계속 이용할 수 있고, 이후 자동 결제되지 않습니다. 그 전에는 해지를 철회할 수 있습니다.', 'pgall-for-woocommerce' ),
				esc_html( (string) $view['next_payment'] )
			);
		}
		?>
	</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-pafw-once>
		<input type="hidden" name="action" value="pafw_subscription_cancel" />
		<?php wp_nonce_field( 'pafw_subscription_cancel' ); ?>
		<button type="submit" class="button alt"><?php esc_html_e( '해지하기', 'pgall-for-woocommerce' ); ?></button>
		<a class="button" href="<?php echo esc_url( (string) $view['account_url'] ); ?>"><?php esc_html_e( '돌아가기', 'pgall-for-woocommerce' ); ?></a>
	</form>
</div>
