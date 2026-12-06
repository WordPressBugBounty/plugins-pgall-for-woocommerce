<?php

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<?php foreach ( $lines as $line ) : ?>
	<p><?php echo esc_html( $line ); ?></p>
<?php endforeach; ?>
<p><a href="<?php echo esc_url( $link_url ); ?>"><?php echo esc_html( $link_label ); ?></a></p>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
