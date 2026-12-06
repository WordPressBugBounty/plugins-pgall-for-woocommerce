<?php

defined( 'ABSPATH' ) || exit;

// 템플릿 파일의 변수는 함수 범위(wc_get_template)의 지역 변수다.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited

$actions = $view['actions'];
$status  = $view['status_slug'];
?>
<div class="pafw-sub">
	<table class="woocommerce-table shop_table pafw-sub__summary">
		<tbody>
			<tr>
				<th><?php esc_html_e( '구독 상품', 'pgall-for-woocommerce' ); ?></th>
				<td><?php echo esc_html( (string) $view['product_name'] ); ?></td>
			</tr>
			<tr>
				<th><?php esc_html_e( '상태', 'pgall-for-woocommerce' ); ?></th>
				<td><span class="pafw-sub__badge pafw-sub__badge--<?php echo esc_attr( (string) $status ); ?>"><?php echo esc_html( (string) $view['status_label'] ); ?></span></td>
			</tr>
			<tr>
				<th><?php esc_html_e( '결제 금액', 'pgall-for-woocommerce' ); ?></th>
				<td><?php echo wp_kses_post( (string) $view['amount_html'] ); ?> / <?php echo esc_html( (string) $view['period_label'] ); ?></td>
			</tr>
			<?php if ( 'active' === $status && '' !== $view['next_payment'] ) : ?>
				<tr>
					<th><?php esc_html_e( '다음 결제일', 'pgall-for-woocommerce' ); ?></th>
					<td><?php echo esc_html( (string) $view['next_payment'] ); ?></td>
				</tr>
			<?php endif; ?>
			<tr>
				<th><?php esc_html_e( '결제수단', 'pgall-for-woocommerce' ); ?></th>
				<td>
					<?php if ( '' !== $view['card'] ) : ?>
						<?php echo esc_html( (string) $view['card'] ); ?>
					<?php else : ?>
						<?php esc_html_e( '등록된 결제수단이 없습니다.', 'pgall-for-woocommerce' ); ?>
					<?php endif; ?>
				</td>
			</tr>
		</tbody>
	</table>

	<?php if ( 'past_due' === $status ) : ?>
		<div class="woocommerce-error pafw-sub__notice" role="alert">
			<?php esc_html_e( '결제에 실패했습니다. 결제수단을 확인해 주세요.', 'pgall-for-woocommerce' ); ?>
			<?php if ( '' !== $view['next_payment'] ) : ?>
				<?php
				printf(
					// translators: %s: date.
					esc_html__( '다음 자동 재시도: %s', 'pgall-for-woocommerce' ),
					esc_html( (string) $view['next_payment'] )
				);
				?>
			<?php elseif ( '' !== $view['grace_end'] ) : ?>
				<?php
				printf(
					// translators: %s: date.
					esc_html__( '자동 재시도가 모두 끝났습니다. %s까지 결제하지 않으면 구독이 만료됩니다.', 'pgall-for-woocommerce' ),
					esc_html( (string) $view['grace_end'] )
				);
				?>
			<?php endif; ?>
			<?php if ( in_array( 'change_payment', $actions, true ) ) : ?>
				<?php esc_html_e( '카드를 바꾸는 경우 새 카드를 기본 결제수단으로 지정해 주세요.', 'pgall-for-woocommerce' ); ?>
			<?php endif; ?>
		</div>
	<?php elseif ( 'pending_cancel' === $status ) : ?>
		<div class="woocommerce-info pafw-sub__notice">
			<?php
			printf(
				// translators: %s: date.
				esc_html__( '%s에 구독이 해지됩니다. 그 전에는 해지를 철회할 수 있습니다.', 'pgall-for-woocommerce' ),
				esc_html( (string) $view['cancel_at'] )
			);
			?>
		</div>
	<?php elseif ( 'paused' === $status ) : ?>
		<div class="woocommerce-info pafw-sub__notice"><?php esc_html_e( '구독이 일시정지되었습니다. 정지 중에는 결제되지 않습니다.', 'pgall-for-woocommerce' ); ?></div>
	<?php elseif ( 'pending' === $status ) : ?>
		<div class="woocommerce-info pafw-sub__notice"><?php esc_html_e( '결제를 확인하고 있습니다.', 'pgall-for-woocommerce' ); ?></div>
	<?php elseif ( 'cancelled' === $status || 'expired' === $status ) : ?>
		<div class="woocommerce-info pafw-sub__notice"><?php esc_html_e( '구독이 종료되었습니다.', 'pgall-for-woocommerce' ); ?></div>
	<?php endif; ?>

	<p class="pafw-sub__actions">
		<?php if ( in_array( 'retry', $actions, true ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pafw-sub__form" data-pafw-once>
				<input type="hidden" name="action" value="pafw_subscription_retry" />
				<?php wp_nonce_field( 'pafw_subscription_retry' ); ?>
				<button type="submit" class="button alt"><?php esc_html_e( '지금 결제하기', 'pgall-for-woocommerce' ); ?></button>
			</form>
		<?php endif; ?>
		<?php if ( in_array( 'resume', $actions, true ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pafw-sub__form" data-pafw-once>
				<input type="hidden" name="action" value="pafw_subscription_resume" />
				<?php wp_nonce_field( 'pafw_subscription_resume' ); ?>
				<button type="submit" class="button alt"><?php esc_html_e( '해지 철회', 'pgall-for-woocommerce' ); ?></button>
			</form>
		<?php endif; ?>
		<?php if ( in_array( 'change_payment', $actions, true ) ) : ?>
			<a class="button" href="<?php echo esc_url( (string) $view['payment_url'] ); ?>"><?php esc_html_e( '결제수단 변경', 'pgall-for-woocommerce' ); ?></a>
		<?php endif; ?>
		<?php if ( in_array( 'cancel', $actions, true ) ) : ?>
			<a class="button" href="<?php echo esc_url( (string) $view['confirm_url'] ); ?>"><?php esc_html_e( '구독 해지', 'pgall-for-woocommerce' ); ?></a>
		<?php endif; ?>
		<?php if ( in_array( 'resubscribe', $actions, true ) ) : ?>
			<a class="button alt" href="<?php echo esc_url( (string) $view['resubscribe_url'] ); ?>"><?php esc_html_e( '다시 구독하기', 'pgall-for-woocommerce' ); ?></a>
		<?php endif; ?>
	</p>

	<?php if ( array() !== $view['orders'] ) : ?>
		<h3><?php esc_html_e( '최근 주문', 'pgall-for-woocommerce' ); ?></h3>
		<table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders">
			<thead>
				<tr>
					<th><?php esc_html_e( '주문', 'pgall-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( '날짜', 'pgall-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( '상태', 'pgall-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( '합계', 'pgall-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $view['orders'] as $row ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( $row['url'] ); ?>">#<?php echo esc_html( $row['number'] ); ?></a></td>
						<td><?php echo esc_html( $row['date'] ); ?></td>
						<td><?php echo esc_html( $row['status'] ); ?></td>
						<td><?php echo wp_kses_post( $row['total'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
