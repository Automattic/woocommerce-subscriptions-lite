import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { paymentStore } from '@woocommerce/block-data';
import { applyCheckoutFilter } from '@woocommerce/blocks-checkout';
import { getPaymentMethods } from '@woocommerce/blocks-registry';

// The label the merchant typed in the "Actions" block. Read now: the checkout replaces this markup when it renders.
const actionsBlockLabel = document.querySelector(
	'[data-block-name="woocommerce/checkout-actions-block"]'
)?.dataset.placeOrderButtonLabel;

/**
 * Get the label of the order button by the rule the "Actions" block uses. WooCommerce offers no
 * way to read it.
 *
 * @return {string} Plain label.
 */
export function useOrderButtonLabel() {
	const paymentMethod = useSelect(
		( select ) => select( paymentStore ).getActivePaymentMethod(),
		[]
	);

	return applyCheckoutFilter( {
		filterName: 'placeOrderButtonLabel',
		defaultValue:
			getPaymentMethods()[ paymentMethod ]?.placeOrderButtonLabel ||
			actionsBlockLabel ||
			__( 'Place Order', 'woocommerce' ),
	} );
}
