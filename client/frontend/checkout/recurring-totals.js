/**
 * The recurring totals below the order total of the Cart and Checkout blocks: the total with its
 * dates, and a collapsed breakdown. The cart holds one subscription and nothing else, so the
 * breakdown is the cart's own totals.
 */

import {
	ExperimentalOrderMeta,
	Panel,
	Subtotal,
	TotalsItem,
	TotalsTaxes,
	TotalsWrapper,
} from '@woocommerce/blocks-checkout';
import { getCurrencyFromPriceResponse } from '@woocommerce/price-format';
import { getSetting } from '@woocommerce/settings';
import { __, sprintf } from '@wordpress/i18n';

const NAMESPACE = 'woocommerce-subscriptions-lite';

/**
 * An amount of the cart totals as the cart shows prices, with or without tax.
 *
 * @param {string} amount Amount without tax, in the smallest currency unit.
 * @param {string} tax    Tax on the amount.
 * @return {number} The amount to show.
 */
const toDisplayAmount = ( amount, tax ) =>
	parseInt( amount, 10 ) +
	( getSetting( 'displayCartPricesIncludingTax', false )
		? parseInt( tax, 10 )
		: 0 );

const Discount = ( { cartTotals, currency } ) => {
	const discount = toDisplayAmount(
		cartTotals.total_discount,
		cartTotals.total_discount_tax
	);

	return discount > 0 ? (
		<TotalsItem
			currency={ currency }
			label={ __( 'Discount', 'woocommerce-subscriptions-lite' ) }
			value={ -discount }
		/>
	) : null;
};

const Shipping = ( { cart, currency } ) => {
	const methods = ( cart.shippingRates ?? [] )
		.flatMap( ( shippingPackage ) => shippingPackage.shipping_rates )
		.filter( ( rate ) => rate.selected )
		.map( ( rate ) => rate.name );
	if ( ! cart.cartNeedsShipping || methods.length === 0 ) {
		return null;
	}

	const shipping = toDisplayAmount(
		cart.cartTotals.total_shipping,
		cart.cartTotals.total_shipping_tax
	);

	return (
		<TotalsWrapper>
			<TotalsItem
				currency={ currency }
				label={ __( 'Shipping', 'woocommerce-subscriptions-lite' ) }
				value={
					shipping > 0 ? (
						shipping
					) : (
						<strong>
							{ __( 'Free', 'woocommerce-subscriptions-lite' ) }
						</strong>
					)
				}
				description={ sprintf(
					/* translators: %s: shipping method (e.g. "Flat rate"). */
					__( 'via %s', 'woocommerce-subscriptions-lite' ),
					methods.join( ', ' )
				) }
			/>
		</TotalsWrapper>
	);
};

/**
 * The slot passes the props to its direct child only.
 *
 * @param {Object} props            Props from the slot.
 * @param {Object} props.extensions Extension data of the cart.
 * @param {Object} props.cart       Cart.
 * @return {?Element} The totals; null when the cart has none.
 */
export const RecurringTotals = ( { extensions, cart } ) => {
	const recurringTotals = extensions?.[ NAMESPACE ]?.recurring_totals;
	if ( ! recurringTotals ) {
		return null;
	}

	const { cartTotals } = cart;
	const currency = getCurrencyFromPriceResponse( cartTotals );
	const total = parseInt( recurringTotals.total, 10 );

	return (
		<div className="wc-subscriptions-lite-recurring-totals">
			<TotalsItem
				className="wc-subscriptions-lite-recurring-totals__title"
				currency={ currency }
				label={ recurringTotals.label }
				value={ total }
				description={
					<>
						<div>
							{ sprintf(
								/* translators: %s: date of the first renewal. */
								__(
									'Starting: %s',
									'woocommerce-subscriptions-lite'
								),
								recurringTotals.first_renewal_date
							) }
						</div>
						{ recurringTotals.length_text && (
							<div>{ recurringTotals.length_text }</div>
						) }
					</>
				}
			/>
			<Panel
				className="wc-subscriptions-lite-recurring-totals__details"
				initialOpen={ false }
				title={ __( 'Details', 'woocommerce-subscriptions-lite' ) }
			>
				<TotalsWrapper>
					<Subtotal currency={ currency } values={ cartTotals } />
					<Discount cartTotals={ cartTotals } currency={ currency } />
				</TotalsWrapper>
				<Shipping cart={ cart } currency={ currency } />
				{ getSetting( 'taxesEnabled', true ) &&
					! getSetting( 'displayCartPricesIncludingTax', false ) && (
						<TotalsWrapper>
							<TotalsTaxes
								currency={ currency }
								values={ cartTotals }
							/>
						</TotalsWrapper>
					) }
				<TotalsWrapper>
					<TotalsItem
						className="wc-subscriptions-lite-recurring-totals__total"
						currency={ currency }
						label={ __(
							'Total',
							'woocommerce-subscriptions-lite'
						) }
						value={ total }
					/>
				</TotalsWrapper>
			</Panel>
		</div>
	);
};

export const RecurringTotalsFill = () => (
	<ExperimentalOrderMeta>
		<RecurringTotals />
	</ExperimentalOrderMeta>
);
