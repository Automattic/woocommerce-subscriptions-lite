<?php
defined( 'ABSPATH' ) || exit;
echo wp_strip_all_tags( $heading ) . "\n\n";
foreach ( $lines as $line ) {
	echo html_entity_decode( wp_strip_all_tags( $line ), ENT_QUOTES, 'UTF-8' ) . "\n\n";
}
echo wp_strip_all_tags( $label ) . ' ' . esc_url_raw( $url ) . "\n";
