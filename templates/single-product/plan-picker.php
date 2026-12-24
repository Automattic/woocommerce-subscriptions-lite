<?php
/**
 * Plan picker - the one-time vs subscription plan choice on the product page.
 *
 * This template can be overridden by copying it to
 * yourtheme/woocommerce/single-product/plan-picker.php.
 *
 * Rendered inside the add-to-cart form for simple and variable products that
 * resolve at least one selling plan. The chosen plan posts as
 * `_wcsl_selling_plan_id`; while the one-time option is selected the plan select is
 * disabled and posts nothing. Each option's text is the plan's name; the price
 * follows the selection in the product's price element (the price under a simple
 * product's name, the variation price in the form), from the price HTML the server
 * rendered for every choice. The server paints the state matching the initial
 * context, so the markup is correct before (and without) the
 * `woocommerce-subscriptions-lite/plan-picker` Interactivity API module
 * loading.
 *
 * @var WC_Product $product           Product being rendered (simple or variable).
 * @var array<int, \Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Plan> $plans Resolved plans in display order (never empty).
 * @var array<int, array{price_html: string, saves: bool}> $plan_choices Each plan's price HTML and whether it saves, keyed by plan id; empty on a variable product until a variation is shown.
 * @var array{subscribe: string, subscribe_and_save: string} $labels Translated subscription option labels.
 * @var bool       $is_variable       Whether the product is variable.
 * @var bool       $one_time_allowed  Whether one-time purchase is offered alongside the plans.
 * @var string     $plan_select_label Translated plan-select label text ("Deliver:" / "Renew:" by fulfillment type).
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 * @version 0.1.0
 */

defined( 'ABSPATH' ) || exit;

$wcsl_product_id = (int) $product->get_id();
$wcsl_select_id  = 'wc-subscriptions-lite-plan-picker-select-' . $wcsl_product_id;

// The radios need a shared name for HTML radio-group exclusivity; the product
// id suffix keeps multiple pickers on one page independent. The cart flow
// ignores this key and reads only `_wcsl_selling_plan_id`.
$wcsl_mode_name = '_wcsl_picker_mode_' . $wcsl_product_id;

$wcsl_picker_classes = 'wc-subscriptions-lite-plan-picker'
	. ( $is_variable ? ' wc-subscriptions-lite-plan-picker--variable' : '' );

$wcsl_first_plan_id = (int) reset( $plans )->get_id();

// "Subscribe & save" when the selected plan makes this product cheaper. A variable
// product starts on "Subscribe": its plans are priced once a variation is shown.
$wcsl_subscribe_label = ! empty( $plan_choices[ $wcsl_first_plan_id ]['saves'] )
	? $labels['subscribe_and_save']
	: $labels['subscribe'];

// Variable products keep the picker hidden until a variation is chosen; simple
// products seed variationChosen true and have nothing to wait for. `plans` is
// cast to an object so an empty map encodes as `{}`.
$wcsl_context = (string) wp_json_encode(
	[
		'mode'            => $one_time_allowed ? 'one-time' : 'subscribe',
		'isVariable'      => $is_variable,
		'variationChosen' => ! $is_variable,
		'plans'           => (object) $plan_choices,
		'planId'          => (string) $wcsl_first_plan_id,
		'labels'          => [
			'subscribe'        => $labels['subscribe'],
			'subscribeAndSave' => $labels['subscribe_and_save'],
		],
	]
);
?>
<fieldset
	class="<?php echo esc_attr( $wcsl_picker_classes ); ?>"
	data-wp-interactive="woocommerce-subscriptions-lite/plan-picker"
	data-wp-context="<?php echo esc_attr( $wcsl_context ); ?>"
	data-wcsl-product-id="<?php echo esc_attr( (string) $wcsl_product_id ); ?>"
	<?php if ( $is_variable ) : ?>
		data-wp-init="callbacks.initVariationBridge"
	<?php else : ?>
		data-wp-init="callbacks.initPriceBridge"
	<?php endif; ?>
>
	<legend class="screen-reader-text">
		<?php esc_html_e( 'Choose how to purchase', 'woocommerce-subscriptions-lite' ); ?>
	</legend>

	<noscript>
		<p class="wc-subscriptions-lite-plan-picker__noscript">
			<?php
			if ( $one_time_allowed ) {
				esc_html_e( 'Subscribing requires JavaScript. You can still buy this product as a one-time purchase.', 'woocommerce-subscriptions-lite' );
			} else {
				esc_html_e( 'This product is sold on a subscription plan.', 'woocommerce-subscriptions-lite' );
			}
			?>
		</p>
	</noscript>

	<?php
	// On a variable product the picker stays hidden until a variation is
	// chosen (the view module flips `variationChosen` on `show_variation`);
	// this mirrors WooCommerce hiding its own add-to-cart controls until then.
	?>
	<div
		class="wc-subscriptions-lite-plan-picker__body"
		data-wp-bind--hidden="state.isPickerHidden"
		<?php if ( $is_variable ) : ?>
			hidden
		<?php endif; ?>
	>
	<?php
	// `autocomplete="off"` on the radios and the plan select stops the browser restoring
	// them on a reload, so the controls always start in the state the context starts in.
	?>
	<?php if ( $one_time_allowed ) : ?>
		<ul class="wc-subscriptions-lite-plan-picker__modes">
			<li class="wc-subscriptions-lite-plan-picker__mode">
				<label>
					<input
						type="radio"
						name="<?php echo esc_attr( $wcsl_mode_name ); ?>"
						value="one-time"
						checked="checked"
						autocomplete="off"
						data-wp-on--change="actions.setMode"
					/>
					<?php esc_html_e( 'One-time purchase', 'woocommerce-subscriptions-lite' ); ?>
				</label>
			</li>
			<li class="wc-subscriptions-lite-plan-picker__mode">
				<label>
					<?php
					// Without JavaScript the subscribe path cannot reveal or
					// enable the plan select, so the baseline paints this radio
					// disabled (never operable-but-inert); the view module's
					// init callback enables it on hydration.
					?>
					<input
						type="radio"
						name="<?php echo esc_attr( $wcsl_mode_name ); ?>"
						value="subscribe"
						disabled="disabled"
						autocomplete="off"
						data-wp-on--change="actions.setMode"
						data-wp-init="callbacks.enableSubscribeRadio"
					/>
					<span data-wp-text="state.subscribeLabel"><?php echo esc_html( $wcsl_subscribe_label ); ?></span>
				</label>
			</li>
		</ul>
	<?php else : ?>
		<p class="wc-subscriptions-lite-plan-picker__mode-label" data-wp-text="state.subscribeLabel"><?php echo esc_html( $wcsl_subscribe_label ); ?></p>
	<?php endif; ?>

	<div
		class="wc-subscriptions-lite-plan-picker__plans"
		data-wp-bind--hidden="state.isOneTime"
		<?php if ( $one_time_allowed ) : ?>
			hidden
		<?php endif; ?>
	>
		<label class="wc-subscriptions-lite-plan-picker__plans-label" for="<?php echo esc_attr( $wcsl_select_id ); ?>">
			<?php echo esc_html( $plan_select_label ); ?>
		</label>
		<select
			id="<?php echo esc_attr( $wcsl_select_id ); ?>"
			class="wc-subscriptions-lite-plan-picker__select"
			name="_wcsl_selling_plan_id"
			autocomplete="off"
			data-wp-bind--disabled="state.isOneTime"
			data-wp-on--change="actions.setPlan"
			<?php disabled( $one_time_allowed ); ?>
		>
			<?php foreach ( $plans as $wcsl_plan ) : ?>
				<option value="<?php echo esc_attr( (string) $wcsl_plan->get_id() ); ?>">
					<?php echo esc_html( $wcsl_plan->get_name() ); ?>
				</option>
			<?php endforeach; ?>
		</select>
	</div>
	</div>
</fieldset>
