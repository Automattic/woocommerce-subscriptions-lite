<?php
/**
 * Recurring totals, below the order total of the classic cart and checkout.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/checkout/subscriptions-lite-recurring-totals.php.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 * @version 0.0.1
 *
 * @var array<int, array{class: string, label: string, value: string}> $rows Rows above the total.
 * @var string $total              Recurring total with how often it bills (HTML).
 * @var string $first_renewal_date Date of the first renewal.
 * @var string $length_text        Number of payments and date of the last one; empty without an end.
 */

defined( 'ABSPATH' ) || exit;
?>
<tr class="recurring-totals">
	<th colspan="2"><?php esc_html_e( 'Recurring totals', 'woocommerce-subscriptions-lite' ); ?></th>
</tr>
<?php foreach ( $rows as $row ) : ?>
	<tr class="<?php echo esc_attr( $row['class'] ); ?> recurring-total">
		<th><?php echo wp_kses_post( $row['label'] ); ?></th>
		<td data-title="<?php echo esc_attr( wp_strip_all_tags( $row['label'] ) ); ?>"><?php echo wp_kses_post( $row['value'] ); ?></td>
	</tr>
<?php endforeach; ?>
<tr class="order-total recurring-total">
	<th><?php esc_html_e( 'Recurring total', 'woocommerce-subscriptions-lite' ); ?></th>
	<td data-title="<?php esc_attr_e( 'Recurring total', 'woocommerce-subscriptions-lite' ); ?>">
		<?php echo wp_kses_post( $total ); ?>
		<div class="first-payment-date">
			<small>
				<?php
				/* translators: %s: date of the first renewal. */
				echo esc_html( sprintf( __( 'First renewal: %s', 'woocommerce-subscriptions-lite' ), $first_renewal_date ) );
				?>
			</small>
		</div>
		<?php if ( '' !== $length_text ) : ?>
			<div class="subscription-length"><small><?php echo esc_html( $length_text ); ?></small></div>
		<?php endif; ?>
	</td>
</tr>
