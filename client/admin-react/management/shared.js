import { __ } from '@wordpress/i18n';

export const API = '/wc/v3/subscriptions-lite/manage';
export const ACTION_LABELS = {
	edit: __( 'Edit subscription', 'woocommerce-subscriptions-lite' ),
	pause: __( 'Pause', 'woocommerce-subscriptions-lite' ),
	'undo-pause': __( 'Undo pause', 'woocommerce-subscriptions-lite' ),
	skip: __( 'Skip next renewal', 'woocommerce-subscriptions-lite' ),
	suspend: __( 'Suspend', 'woocommerce-subscriptions-lite' ),
	resume: __( 'Resume', 'woocommerce-subscriptions-lite' ),
	cancel: __( 'Cancel subscription', 'woocommerce-subscriptions-lite' ),
	'undo-cancel': __( 'Undo cancellation', 'woocommerce-subscriptions-lite' ),
	reactivate: __( 'Reactivate', 'woocommerce-subscriptions-lite' ),
	renew: __( 'Renew now', 'woocommerce-subscriptions-lite' ),
	reissue: __(
		'Create pending renewal order',
		'woocommerce-subscriptions-lite'
	),
	trash: __( 'Move to Trash', 'woocommerce-subscriptions-lite' ),
	restore: __( 'Restore', 'woocommerce-subscriptions-lite' ),
	delete: __( 'Delete permanently', 'woocommerce-subscriptions-lite' ),
};
export const DESTRUCTIVE_ACTIONS = [ 'cancel', 'trash', 'delete' ];

export function money( amount, currency = 'USD' ) {
	return new Intl.NumberFormat( undefined, {
		style: 'currency',
		currency,
	} ).format( Number( amount || 0 ) );
}

export function displayDate( value, timezone = 'UTC' ) {
	if ( ! value ) {
		return __( 'Not scheduled', 'woocommerce-subscriptions-lite' );
	}
	const date = new Date(
		value.includes( 'T' ) ? value : `${ value.replace( ' ', 'T' ) }Z`
	);
	return Number.isNaN( date.getTime() )
		? value
		: new Intl.DateTimeFormat( undefined, {
				dateStyle: 'medium',
				timeStyle: 'short',
				timeZone: timezone,
		  } ).format( date );
}
