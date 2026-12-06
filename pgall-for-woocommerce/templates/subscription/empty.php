<?php

defined( 'ABSPATH' ) || exit;
?>
<div class="woocommerce-info pafw-sub-empty">
	<?php esc_html_e( '진행 중인 구독이 없습니다.', 'pgall-for-woocommerce' ); ?>
	<a class="button" href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>"><?php esc_html_e( '상품 보러 가기', 'pgall-for-woocommerce' ); ?></a>
</div>
