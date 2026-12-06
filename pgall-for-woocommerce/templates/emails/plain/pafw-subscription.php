<?php

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";
foreach ( $lines as $line ) {
	echo esc_html( $line ) . "\n";
}
echo "\n" . esc_html( $link_label ) . ': ' . esc_url_raw( $link_url ) . "\n";
if ( $additional_content ) {
	echo "\n" . esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n";
}
echo "\n" . wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
