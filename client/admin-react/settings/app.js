import {
	lazy,
	Suspense,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	SelectControl,
	Spinner,
	TabPanel,
	TextareaControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { __ } from '@wordpress/i18n';
import ScreenBoundary from '../screen-boundary';

const PlansApp = lazy( () =>
	import( /* webpackChunkName: "subscription-plans" */ '../plans/app' )
);

const config = window.wcSubscriptionsLitePlans?.preferences || {
	fields: [],
	values: {},
};
const tabs = [
	{ name: 'plans', title: __( 'Plans', 'woocommerce-subscriptions-lite' ) },
	{
		name: 'subscribers',
		title: __( 'Subscriber controls', 'woocommerce-subscriptions-lite' ),
	},
	{
		name: 'payments',
		title: __( 'Payments', 'woocommerce-subscriptions-lite' ),
	},
	{
		name: 'reminders',
		title: __( 'Reminders', 'woocommerce-subscriptions-lite' ),
	},
	{
		name: 'checkout',
		title: __( 'Checkout', 'woocommerce-subscriptions-lite' ),
	},
	{
		name: 'wording',
		title: __( 'Customer wording', 'woocommerce-subscriptions-lite' ),
	},
];
const groups = {
	subscribers: 'Subscriber controls',
	payments: 'Renewal payments',
	reminders: 'Renewal reminders',
	checkout: 'Checkout',
	wording: 'Checkout wording',
};
const descriptions = {
	plans: __(
		'Set the payment schedule and price offered on your products.',
		'woocommerce-subscriptions-lite'
	),
	subscribers: __(
		'Choose how subscribers can manage deliveries from their account.',
		'woocommerce-subscriptions-lite'
	),
	payments: __(
		'Manage failed renewals and payment disputes.',
		'woocommerce-subscriptions-lite'
	),
	reminders: __(
		'Choose when subscribers hear about upcoming payments and price changes.',
		'woocommerce-subscriptions-lite'
	),
	checkout: __(
		'Set the purchase options and agreement shown before payment.',
		'woocommerce-subscriptions-lite'
	),
	wording: __(
		'Personalize the subscription information your customers see.',
		'woocommerce-subscriptions-lite'
	),
};
const help = {
	pause_enabled: __(
		'Pausing postpones payments and access until the scheduled resume.',
		'woocommerce-subscriptions-lite'
	),
	pause_max_cycles: __(
		'Counted in the subscription’s billing periods.',
		'woocommerce-subscriptions-lite'
	),
	pause_interval: __(
		'Only pauses within this rolling period count toward the limit.',
		'woocommerce-subscriptions-lite'
	),
	skip_enabled: __(
		'The next delivery and payment are skipped. The following renewal keeps its scheduled date.',
		'woocommerce-subscriptions-lite'
	),
	retries_enabled: __(
		'The subscriber and store receive the first and final failure notices. Turning this off stops queued attempts.',
		'woocommerce-subscriptions-lite'
	),
	retry_days: __(
		'New retry settings apply to future payment failures.',
		'woocommerce-subscriptions-lite'
	),
	dispute_action: __(
		'Applies when the provider reports a dispute on the subscription’s most recent order.',
		'woocommerce-subscriptions-lite'
	),
	order_button: __(
		'Leave empty to use the checkout’s default button label.',
		'woocommerce-subscriptions-lite'
	),
	mixed_cart: __(
		'When disabled, checkout allows one subscription product in any quantity. Customers choose which other items to remove.',
		'woocommerce-subscriptions-lite'
	),
	agreement_checkbox: __(
		'Subscription terms appear beside the payment button in both cases. Check the consent requirements that apply to your store.',
		'woocommerce-subscriptions-lite'
	),
	bank_notice: __(
		'Check the required notice period with your payment provider.',
		'woocommerce-subscriptions-lite'
	),
};
const wordingLabels = {
	text_cancellation_instructions: __(
		'How to cancel',
		'woocommerce-subscriptions-lite'
	),
	text_disclosure: __(
		'Checkout disclosure',
		'woocommerce-subscriptions-lite'
	),
	text_agreement: __(
		'Agreement beside the order button',
		'woocommerce-subscriptions-lite'
	),
	text_checkbox: __(
		'Required checkbox label',
		'woocommerce-subscriptions-lite'
	),
	text_express: __(
		'Cart and checkout wallet agreement',
		'woocommerce-subscriptions-lite'
	),
	text_product_express: __(
		'Product wallet agreement',
		'woocommerce-subscriptions-lite'
	),
	text_renewal: __(
		'Product renewal information',
		'woocommerce-subscriptions-lite'
	),
};
function visible( field, values ) {
	if ( ! field.parent ) {
		return true;
	}
	const parent = config.fields.find( ( entry ) => entry.id === field.parent );
	return (
		Boolean( values[ field.parent ] ) &&
		( ! parent || visible( parent, values ) )
	);
}
function PreferenceControl( { data, field, onChange } ) {
	const definition = config.fields.find( ( entry ) => entry.id === field.id );
	const { control, id } = definition;
	const props = {
		label: wordingLabels[ id ] || field.label,
		help: help[ id ],
		onChange: ( value ) => onChange( { [ id ]: value } ),
		__nextHasNoMarginBottom: true,
	};
	if ( control === 'checkbox' ) {
		return <ToggleControl { ...props } checked={ Boolean( data[ id ] ) } />;
	}
	if ( typeof control === 'object' ) {
		return (
			<SelectControl
				{ ...props }
				__next40pxDefaultSize
				value={ data[ id ] }
				options={ Object.entries( control ).map(
					( [ value, label ] ) => ( { value, label } )
				) }
			/>
		);
	}
	if ( control === 'textarea' ) {
		return (
			<div className="wcsl-settings__wording">
				<TextareaControl { ...props } rows={ 3 } value={ data[ id ] } />
				<Button
					variant="tertiary"
					size="small"
					disabled={ data[ id ] === definition.default }
					onClick={ () => onChange( { [ id ]: definition.default } ) }
				>
					{ __(
						'Reset to default',
						'woocommerce-subscriptions-lite'
					) }
				</Button>
			</div>
		);
	}
	return (
		<TextControl
			{ ...props }
			__next40pxDefaultSize
			value={ data[ id ] }
			type={ control }
			min={ control === 'number' ? 1 : undefined }
			max={ id === 'retry_attempts' ? 5 : undefined }
			step={ control === 'number' ? 1 : undefined }
			placeholder={
				id === 'order_button'
					? __( 'Place order', 'woocommerce-subscriptions-lite' )
					: undefined
			}
		/>
	);
}
const sections = {
	subscribers: [
		{
			title: __( 'Pausing', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'pause_' ],
		},
		{
			title: __(
				'Skipping a delivery',
				'woocommerce-subscriptions-lite'
			),
			prefixes: [ 'skip_' ],
		},
	],
	payments: [
		{
			title: __( 'Payment retries', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'retry', 'retries_' ],
		},
		{
			title: __( 'Disputes', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'dispute_' ],
		},
	],
	reminders: [
		{
			title: __( 'Annual or longer', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'reminder_annual' ],
		},
		{
			title: __(
				'Between monthly and annual',
				'woocommerce-subscriptions-lite'
			),
			prefixes: [ 'reminder_intermediate' ],
		},
		{
			title: __(
				'Monthly or more often',
				'woocommerce-subscriptions-lite'
			),
			prefixes: [ 'reminder_short' ],
		},
		{
			title: __( 'Bank debit', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'bank_' ],
		},
		{
			title: __( 'Promotional prices', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'promo_' ],
		},
	],
	checkout: [
		{
			title: __(
				'Purchase and consent',
				'woocommerce-subscriptions-lite'
			),
			prefixes: [ '' ],
		},
	],
	wording: [
		{
			title: __( 'Cancellation', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'text_cancellation' ],
		},
		{
			title: __( 'Checkout', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'text_disclosure', 'text_agreement', 'text_checkbox' ],
		},
		{
			title: __( 'Express wallets', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'text_express', 'text_product_express' ],
		},
		{
			title: __( 'Product page', 'woocommerce-subscriptions-lite' ),
			prefixes: [ 'text_renewal' ],
		},
	],
};
function SectionForms( { tab, values, fields, onChange } ) {
	return sections[ tab ].map( ( section ) => {
		const selected = config.fields.filter(
			( field ) =>
				field.group === groups[ tab ] &&
				section.prefixes.some( ( prefix ) =>
					field.id.startsWith( prefix )
				) &&
				visible( field, values )
		);
		if ( ! selected.length ) {
			return null;
		}
		return (
			<Card key={ section.title }>
				<CardHeader>
					<h3>{ section.title }</h3>
				</CardHeader>
				<CardBody>
					<DataForm
						data={ values }
						fields={ fields }
						form={ {
							layout: { type: 'regular', labelPosition: 'none' },
							fields: selected.map( ( field ) => field.id ),
						} }
						onChange={ onChange }
					/>
				</CardBody>
			</Card>
		);
	} );
}
function validate( values ) {
	const invalid = config.fields.find(
		( field ) =>
			field.control === 'number' &&
			( ! /^\d+$/.test( String( values[ field.id ] ) ) ||
				Number( values[ field.id ] ) < 1 ||
				( field.id === 'retry_attempts' &&
					Number( values[ field.id ] ) > 5 ) )
	);
	if ( invalid ) {
		return {
			tab: Object.keys( groups ).find(
				( key ) => groups[ key ] === invalid.group
			),
			message: __(
				'Enter a positive whole number in each numeric field. Retry attempts must be between 1 and 5.',
				'woocommerce-subscriptions-lite'
			),
		};
	}
	for ( const prefix of [
		'reminder_annual',
		'reminder_intermediate',
		'promo',
	] ) {
		const first =
			prefix === 'promo' ? 'promo_first_days' : prefix + '_days';
		if (
			values[ prefix + '_second' ] &&
			( prefix !== 'promo' || values.promo_first ) &&
			Number( values[ prefix + '_second_days' ] ) >=
				Number( values[ first ] )
		) {
			return {
				tab: 'reminders',
				message: __(
					'The second reminder must be closer to the payment date than the first.',
					'woocommerce-subscriptions-lite'
				),
			};
		}
	}
	return null;
}
export function SettingsApp() {
	const [ values, setValues ] = useState( config.values );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const wrapper = useRef();
	const tracked = useRef( false );
	const dirty = JSON.stringify( values ) !== JSON.stringify( config.values );
	const fields = config.fields.map( ( field ) => ( {
		id: field.id,
		label: field.label,
		type: field.control === 'number' ? 'integer' : 'text',
		Edit: PreferenceControl,
	} ) );
	const initialTab = tabs.some(
		( tab ) => '#' + tab.name === window.location.hash
	)
		? window.location.hash.slice( 1 )
		: 'plans';
	useEffect( () => {
		const form = wrapper.current?.closest( 'form' );
		const submit = ( event ) => {
			const problem = validate( values );
			if ( problem ) {
				event.preventDefault();
				setError( problem );
			} else {
				setSaving( true );
			}
		};
		form?.addEventListener( 'submit', submit );
		return () => form?.removeEventListener( 'submit', submit );
	}, [ values ] );
	const change = ( patch ) => {
		setValues( ( current ) => ( { ...current, ...patch } ) );
		setError( null );
	};
	const saveStatus = saving
		? __( 'Saving…', 'woocommerce-subscriptions-lite' )
		: __( 'All changes saved', 'woocommerce-subscriptions-lite' );
	const status =
		dirty && ! saving
			? __( 'Unsaved changes', 'woocommerce-subscriptions-lite' )
			: saveStatus;
	function persistedValue( field ) {
		if ( field.control === 'checkbox' ) {
			return values[ field.id ] ? 'yes' : 'no';
		}
		return values[ field.id ] ?? '';
	}

	return (
		<div ref={ wrapper } className="wcsl-settings">
			<input type="hidden" name="save" value="Save changes" />
			{ config.fields.map( ( field ) => (
				<input
					key={ field.id }
					type="hidden"
					name={ 'wcsl_' + field.id }
					value={ persistedValue( field ) }
				/>
			) ) }
			<TabPanel
				className="wcsl-settings__tabs"
				tabs={ tabs }
				initialTabName={ initialTab }
				onSelect={ ( name ) =>
					window.history.replaceState( null, '', '#' + name )
				}
			>
				{ ( tab ) => (
					<section
						aria-label={ tab.title }
						className="wcsl-settings__section"
					>
						<div className="wcsl-settings__heading">
							<div>
								<h2>{ tab.title }</h2>
								<p>{ descriptions[ tab.name ] }</p>
							</div>
							{ ( tab.name !== 'plans' || dirty ) && (
								<div className="wcsl-settings__save">
									<span role="status">{ status }</span>
									<Button
										variant="primary"
										type="submit"
										isBusy={ saving }
										disabled={ saving || ! dirty }
									>
										{ __(
											'Save changes',
											'woocommerce-subscriptions-lite'
										) }
									</Button>
								</div>
							) }
						</div>
						{ error && (
							<Notice status="error" isDismissible={ false }>
								<p>{ error.message }</p>
								{ error.tab !== tab.name && (
									<p>
										{ __(
											'Review the settings in',
											'woocommerce-subscriptions-lite'
										) }{ ' ' }
										{
											tabs.find(
												( entry ) =>
													entry.name === error.tab
											)?.title
										}
										.
									</p>
								) }
							</Notice>
						) }
						{ tab.name === 'plans' ? (
							<>
								<p>
									{ __(
										'Apply these plans in a product’s Subscription options. Existing subscriptions keep their agreed terms when a plan changes.',
										'woocommerce-subscriptions-lite'
									) }
								</p>
								<ScreenBoundary>
									<Suspense fallback={ <Spinner /> }>
										<PlansApp />
									</Suspense>
								</ScreenBoundary>
							</>
						) : (
							<div className="wcsl-settings__form">
								{ tab.name === 'reminders' && (
									<div className="wcsl-settings__guidance">
										<p>
											{ __(
												'Lead times also apply before a scheduled resume. A reminder is sent after the previous payment when the lead time exceeds the billing period. Plans billing every one or two days receive no reminder.',
												'woocommerce-subscriptions-lite'
											) }
										</p>
										<Button
											variant="link"
											href={ config.emailUrl }
										>
											{ __(
												'Configure reminder email',
												'woocommerce-subscriptions-lite'
											) }
										</Button>
										{ ! config.remindersEnabled && (
											<Notice
												status="warning"
												isDismissible={ false }
											>
												{ __(
													'Reminders are turned off in WooCommerce email settings.',
													'woocommerce-subscriptions-lite'
												) }
											</Notice>
										) }
									</div>
								) }
								{ tab.name === 'wording' && (
									<details className="wcsl-settings__guidance">
										<summary>
											{ __(
												'Available placeholders',
												'woocommerce-subscriptions-lite'
											) }
										</summary>
										<p>
											{ __(
												'Use these in the wording below. Links can use simple HTML anchor tags.',
												'woocommerce-subscriptions-lite'
											) }
										</p>
										<code>
											[order_button],
											[cancellation_instructions],
											[my_account], [store_email],
											[reminder_lead_time], [terms],
											[privacy_policy]
										</code>
										<p>
											{ __(
												'Cancellation instructions also appear in subscription emails.',
												'woocommerce-subscriptions-lite'
											) }
										</p>
									</details>
								) }
								<SectionForms
									tab={ tab.name }
									values={ values }
									fields={ fields }
									onChange={ change }
								/>
							</div>
						) }
					</section>
				) }
			</TabPanel>
			<details
				className="wcsl-settings__comparison"
				onToggle={ ( event ) => {
					if (
						event.currentTarget.open &&
						config.trackingNonce &&
						! tracked.current
					) {
						tracked.current = true;
						fetch( window.ajaxurl, {
							method: 'POST',
							body: new URLSearchParams( {
								action: 'wcsl_view_pro_options',
								nonce: config.trackingNonce,
							} ),
						} );
					}
				} }
			>
				<summary>
					{ __(
						'Compare subscription options',
						'woocommerce-subscriptions-lite'
					) }
				</summary>
				<p>
					{ __(
						'Subscriptions Pro adds features such as switching products. Existing Lite subscriptions stay with Lite when Pro is installed. There is currently no migration between them.',
						'woocommerce-subscriptions-lite'
					) }
				</p>
			</details>
		</div>
	);
}
