<?php
/**
 * Subscription terms - the disclosure, with the agreement checkbox or the agreement sentence, above
 * the order button of the classic checkout.
 *
 * This template can be overridden by copying it to
 * yourtheme/woocommerce/checkout/terms-agreement.php.
 *
 * Shown when the cart contains a subscription. The button's label is in an element with the class
 * `wc-subscriptions-lite-order-button-label`: a script updates it when a payment method changes
 * the button.
 *
 * @var string $disclosure               Disclosure, as safe HTML.
 * @var string $agreement_sentence       Agreement sentence, as safe HTML.
 * @var string $agreement_checkbox_label Checkbox label, as safe HTML. Empty when shoppers agree by
 *                                       placing the order.
 * @var string $agreement_checkbox_field Name of the checkbox field. The server reads it.
 * @var string $agreement_checkbox_id    DOM id of the checkbox. Error messages link to it.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 * @version 0.1.0
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="wc-subscriptions-lite-terms-agreement">
	<p><?php echo wp_kses_post( $disclosure ); ?></p>
	<?php
	if ( '' !== $agreement_checkbox_label ) {
		// Not ticked for the shopper. An order with the box shown and not ticked is refused.
		woocommerce_form_field(
			$agreement_checkbox_field,
			[
				'type'            => 'checkbox',
				'id'              => $agreement_checkbox_id,
				'label'           => $agreement_checkbox_label,
				'required'        => true,
				'unchecked_value' => '0',
			]
		);
	} else {
		?>
		<p><?php echo wp_kses_post( $agreement_sentence ); ?></p>
	<?php } ?>
</div>
