<?php
defined( 'ABSPATH' ) || exit;
do_action( 'woocommerce_email_header', $heading, $email );
foreach ( $lines as $line ) {
	echo '<p>' . wp_kses_post( $line ) . '</p>';
}
if ( $url ) {
	echo '<p><a class="link" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
}
do_action( 'woocommerce_email_footer', $email );
