<?php
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}
?>

<?php do_action( 'pafw-before-exchange-return-action' ); ?>

<div class="field pafw-ex-action">
    <input type="hidden" name="order_id" value="<?php echo esc_attr( $order_id ); ?>">
	<?php
	$pafw_ex_order = wc_get_order( $order_id );
	if ( $pafw_ex_order && 0 === (int) $pafw_ex_order->get_customer_id() ) :
		?>
        <input type="hidden" name="order_key" value="<?php echo esc_attr( $pafw_ex_order->get_order_key() ); ?>">
	<?php endif; ?>
    <input type="button" class="request-exchange-return" value="<?php esc_attr_e( '신청하기', 'pgall-for-woocommerce' ); ?>">
</div>

<?php do_action( 'pafw-after-exchange-return-action' ); ?>
