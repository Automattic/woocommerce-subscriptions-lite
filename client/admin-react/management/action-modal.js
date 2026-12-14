import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import {
	Button,
	ComboboxControl,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	Spinner,
	TabPanel,
	TextControl,
} from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { __, _n, sprintf } from '@wordpress/i18n';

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

const dateField = ( id, label ) => ( {
	id,
	label,
	type: 'text',
	Edit: ( { data, onChange } ) => (
		<TextControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			type="date"
			label={ label }
			value={ data[ id ] || '' }
			onChange={ ( value ) => onChange( { [ id ]: value } ) }
		/>
	),
} );

function Fields( { data, fields, onChange } ) {
	return (
		<DataForm
			data={ data }
			fields={ fields }
			form={ {
				layout: { type: 'regular' },
				fields: fields.map( ( field ) => field.id ),
			} }
			onChange={ onChange }
		/>
	);
}

function AddressForm( { type, address, detail, onChange } ) {
	const fields = [
		{
			id: 'first_name',
			label: __( 'First name', 'woocommerce-subscriptions-lite' ),
		},
		{
			id: 'last_name',
			label: __( 'Last name', 'woocommerce-subscriptions-lite' ),
		},
		{
			id: 'company',
			label: __( 'Company', 'woocommerce-subscriptions-lite' ),
		},
		{
			id: 'address_1',
			label: __( 'Address', 'woocommerce-subscriptions-lite' ),
		},
		{
			id: 'address_2',
			label: __(
				'Apartment, suite, etc.',
				'woocommerce-subscriptions-lite'
			),
		},
		{ id: 'city', label: __( 'City', 'woocommerce-subscriptions-lite' ) },
		{
			id: 'country',
			label: __( 'Country / Region', 'woocommerce-subscriptions-lite' ),
			elements: detail.countries,
		},
		{
			id: 'state',
			label: __( 'State / Province', 'woocommerce-subscriptions-lite' ),
			...( detail.states?.[ address.country ]?.length
				? { elements: detail.states[ address.country ] }
				: {} ),
		},
		{
			id: 'postcode',
			label: __( 'Postal code', 'woocommerce-subscriptions-lite' ),
		},
		...( type === 'billing'
			? [
					{
						id: 'email',
						label: __( 'Email', 'woocommerce-subscriptions-lite' ),
					},
					{
						id: 'phone',
						label: __( 'Phone', 'woocommerce-subscriptions-lite' ),
					},
			  ]
			: [] ),
	].map( ( field ) => ( { type: 'text', ...field } ) );
	return (
		<Fields
			data={ address }
			fields={ fields }
			onChange={ ( patch ) =>
				onChange( {
					...address,
					...patch,
					...( 'country' in patch ? { state: '' } : {} ),
				} )
			}
		/>
	);
}

function ProductPicker( { input, update } ) {
	const [ search, setSearch ] = useState( '' );
	const [ options, setOptions ] = useState( [] );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		let current = true;
		const timer = setTimeout( () => {
			apiFetch( {
				path: `${ API }/products?search=${ encodeURIComponent(
					search
				) }`,
			} )
				.then( ( data ) => {
					if ( current ) {
						setOptions(
							data.items.map( ( product ) => ( {
								value: String( product.id ),
								label: product.label,
							} ) )
						);
						setError( '' );
					}
				} )
				.catch( ( e ) => current && setError( e.message ) );
		}, 250 );
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ search ] );
	return (
		<div className="wcsl-action__section">
			<ComboboxControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __(
					'Add a product',
					'woocommerce-subscriptions-lite'
				) }
				value={ input.add_product || null }
				options={ options }
				onFilterValueChange={ setSearch }
				onChange={ ( value ) => update( { add_product: value || '' } ) }
				help={ __(
					'Search for a product or a specific variation.',
					'woocommerce-subscriptions-lite'
				) }
			/>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ input.add_product && (
				<Fields
					data={ input }
					onChange={ update }
					fields={ [
						{
							id: 'add_qty',
							type: 'integer',
							label: __(
								'Quantity to add',
								'woocommerce-subscriptions-lite'
							),
						},
						{
							id: 'add_price',
							type: 'text',
							label: __(
								'Unit price',
								'woocommerce-subscriptions-lite'
							),
							description: __(
								'Leave blank to use the current product price.',
								'woocommerce-subscriptions-lite'
							),
						},
					] }
				/>
			) }
		</div>
	);
}

function EditForm( { detail, input, update, initialSection } ) {
	return (
		<TabPanel
			initialTabName={ initialSection || 'items' }
			tabs={ [
				{
					name: 'items',
					title: __( 'Items', 'woocommerce-subscriptions-lite' ),
				},
				{
					name: 'schedule',
					title: __(
						'Billing schedule',
						'woocommerce-subscriptions-lite'
					),
				},
				{
					name: 'addresses',
					title: __( 'Addresses', 'woocommerce-subscriptions-lite' ),
				},
			] }
		>
			{ ( tab ) => (
				<div className="wcsl-action__section">
					{ tab.name === 'items' && (
						<>
							{ detail.items.map( ( item, index ) => (
								<section
									key={ index }
									className="wcsl-action__item"
								>
									<h3>{ item.item_name }</h3>
									<Fields
										data={ {
											quantity: input.qty[ index ],
											price: input.price[ index ],
										} }
										onChange={ ( patch ) =>
											update( {
												qty: {
													...input.qty,
													...( 'quantity' in patch
														? {
																[ index ]:
																	patch.quantity,
														  }
														: {} ),
												},
												price: {
													...input.price,
													...( 'price' in patch
														? {
																[ index ]:
																	patch.price,
														  }
														: {} ),
												},
											} )
										}
										fields={ [
											{
												id: 'quantity',
												type: 'integer',
												label: __(
													'Quantity',
													'woocommerce-subscriptions-lite'
												),
											},
											{
												id: 'price',
												type: 'text',
												label: sprintf(
													/* translators: %s: Store currency code. */
													__(
														'Unit price (%s)',
														'woocommerce-subscriptions-lite'
													),
													detail.currency
												),
											},
										] }
									/>
									<Button
										variant="tertiary"
										isDestructive={
											Number( input.qty[ index ] ) > 0
										}
										onClick={ () =>
											update( {
												qty: {
													...input.qty,
													[ index ]:
														Number(
															input.qty[ index ]
														) > 0
															? 0
															: Number(
																	item.quantity
															  ),
												},
											} )
										}
									>
										{ Number( input.qty[ index ] ) > 0
											? __(
													'Remove item',
													'woocommerce-subscriptions-lite'
											  )
											: __(
													'Restore item',
													'woocommerce-subscriptions-lite'
											  ) }
									</Button>
								</section>
							) ) }
							<ProductPicker input={ input } update={ update } />
							{ detail.coupon_codes?.length > 0 && (
								<SelectControl
									__next40pxDefaultSize
									__nextHasNoMarginBottom
									label={ __(
										'Coupons',
										'woocommerce-subscriptions-lite'
									) }
									value={ input.remove_coupon || '' }
									onChange={ ( value ) =>
										update( { remove_coupon: value } )
									}
									options={ [
										{
											value: '',
											label: __(
												'Keep current coupons',
												'woocommerce-subscriptions-lite'
											),
										},
										...detail.coupon_codes.map(
											( code ) => ( {
												value: code,
												label: sprintf(
													/* translators: %s: Coupon code. */
													__(
														'Remove %s',
														'woocommerce-subscriptions-lite'
													),
													code
												),
											} )
										),
									] }
								/>
							) }
						</>
					) }
					{ tab.name === 'schedule' && (
						<>
							<Fields
								data={ input }
								onChange={ update }
								fields={ [
									{
										id: 'interval',
										type: 'integer',
										label: __(
											'Bill every',
											'woocommerce-subscriptions-lite'
										),
									},
									{
										id: 'period',
										type: 'text',
										label: __(
											'Billing period',
											'woocommerce-subscriptions-lite'
										),
										elements: [
											{
												value: 'day',
												label: __(
													'Day',
													'woocommerce-subscriptions-lite'
												),
											},
											{
												value: 'week',
												label: __(
													'Week',
													'woocommerce-subscriptions-lite'
												),
											},
											{
												value: 'month',
												label: __(
													'Month',
													'woocommerce-subscriptions-lite'
												),
											},
											{
												value: 'year',
												label: __(
													'Year',
													'woocommerce-subscriptions-lite'
												),
											},
										],
									},
								] }
							/>
							{ detail.raw_status === 'active' && (
								<Fields
									data={ input }
									onChange={ update }
									fields={ [
										{
											...dateField(
												'next_date',
												__(
													'First renewal using these terms',
													'woocommerce-subscriptions-lite'
												)
											),
											description: __(
												'Leave blank to keep the next renewal date. Dates use the store time zone.',
												'woocommerce-subscriptions-lite'
											),
										},
									] }
								/>
							) }
							<p>
								{ __(
									'The new billing frequency applies from the next renewal, or from the future date you select.',
									'woocommerce-subscriptions-lite'
								) }
							</p>
						</>
					) }
					{ tab.name === 'addresses' && (
						<>
							<h3>
								{ __(
									'Billing address',
									'woocommerce-subscriptions-lite'
								) }
							</h3>
							<AddressForm
								type="billing"
								address={ input.addresses.billing || {} }
								detail={ detail }
								onChange={ ( address ) =>
									update( {
										addresses: {
											...input.addresses,
											billing: address,
										},
									} )
								}
							/>
							{ detail.needs_shipping && (
								<>
									<h3>
										{ __(
											'Shipping address',
											'woocommerce-subscriptions-lite'
										) }
									</h3>
									<AddressForm
										type="shipping"
										address={
											input.addresses.shipping || {}
										}
										detail={ detail }
										onChange={ ( address ) =>
											update( {
												addresses: {
													...input.addresses,
													shipping: address,
												},
											} )
										}
									/>
								</>
							) }
						</>
					) }
				</div>
			) }
		</TabPanel>
	);
}

function TimingForm( { action, input, update } ) {
	return (
		<div className="wcsl-action__section">
			{ [ 'pause', 'cancel' ].includes( action ) && (
				<RadioControl
					label={ __(
						'When should this take effect?',
						'woocommerce-subscriptions-lite'
					) }
					selected={ input.timing }
					options={ [
						{
							value: 'end',
							label: __(
								'At the end of the paid period',
								'woocommerce-subscriptions-lite'
							),
						},
						{
							value: 'now',
							label: __(
								'Immediately',
								'woocommerce-subscriptions-lite'
							),
						},
					] }
					onChange={ ( value ) => update( { timing: value } ) }
				/>
			) }
			{ action === 'pause' && (
				<Fields
					data={ input }
					onChange={ update }
					fields={ [
						{
							id: 'cycles',
							type: 'integer',
							label: __(
								'Billing periods to pause',
								'woocommerce-subscriptions-lite'
							),
						},
						dateField(
							'resume_date',
							__(
								'Or choose a resume date (store time)',
								'woocommerce-subscriptions-lite'
							)
						),
					] }
				/>
			) }
			{ action === 'resume' && (
				<>
					<RadioControl
						label={ __(
							'When should billing and access resume?',
							'woocommerce-subscriptions-lite'
						) }
						selected={ input.resume_timing }
						options={ [
							{
								value: 'now',
								label: __(
									'Today, with a payment now',
									'woocommerce-subscriptions-lite'
								),
							},
							{
								value: 'date',
								label: __(
									'On a specific date, with a payment then',
									'woocommerce-subscriptions-lite'
								),
							},
						] }
						onChange={ ( value ) =>
							update( { resume_timing: value } )
						}
					/>
					{ input.resume_timing === 'date' && (
						<Fields
							data={ input }
							onChange={ update }
							fields={ [
								dateField(
									'resume_date',
									__(
										'Resume date (store time)',
										'woocommerce-subscriptions-lite'
									)
								),
							] }
						/>
					) }
				</>
			) }
		</div>
	);
}

function EditPreview( { quote, detail } ) {
	if ( ! quote || ! detail ) {
		return null;
	}
	const policy = quote.plan_payload?.billing_policy;
	const interval = Number( policy?.interval || 1 );
	const frequency = {
		day: sprintf(
			/* translators: %d: Billing interval in days. */
			_n(
				'Every %d day',
				'Every %d days',
				interval,
				'woocommerce-subscriptions-lite'
			),
			interval
		),
		week: sprintf(
			/* translators: %d: Billing interval in weeks. */
			_n(
				'Every %d week',
				'Every %d weeks',
				interval,
				'woocommerce-subscriptions-lite'
			),
			interval
		),
		month: sprintf(
			/* translators: %d: Billing interval in months. */
			_n(
				'Every %d month',
				'Every %d months',
				interval,
				'woocommerce-subscriptions-lite'
			),
			interval
		),
		year: sprintf(
			/* translators: %d: Billing interval in years. */
			_n(
				'Every %d year',
				'Every %d years',
				interval,
				'woocommerce-subscriptions-lite'
			),
			interval
		),
	};
	return (
		<div className="wcsl-action__quote">
			<h4>
				{ __(
					'Recurring items after this change',
					'woocommerce-subscriptions-lite'
				) }
			</h4>
			<ul>
				{ quote.items?.map( ( item, index ) => (
					<li key={ index }>
						{ sprintf(
							/* translators: %1$s: Product name. %2$d: Quantity. %3$s: Line total. */
							__(
								'%1$s · Quantity %2$d · %3$s',
								'woocommerce-subscriptions-lite'
							),
							item.item_name,
							item.quantity,
							money( item.total, detail.currency )
						) }
					</li>
				) ) }
			</ul>
			<p>
				{ sprintf(
					/* translators: %1$s: Shipping charge. %2$s: Tax amount. */
					__(
						'Shipping %1$s · Tax %2$s',
						'woocommerce-subscriptions-lite'
					),
					money( quote.shipping_total, detail.currency ),
					money( quote.tax_total, detail.currency )
				) }
			</p>
			{ policy && frequency[ policy.period ] && (
				<p>{ frequency[ policy.period ] }</p>
			) }
			{ [ 'billing', 'shipping' ]
				.filter( ( type ) =>
					Object.entries( quote.addresses?.[ type ] || {} ).some(
						( [ key, value ] ) =>
							String( value || '' ) !==
							String( detail.addresses?.[ type ]?.[ key ] || '' )
					)
				)
				.map( ( type ) => {
					const address = quote.addresses[ type ];
					return (
						<div key={ type }>
							<h4>
								{ type === 'billing'
									? __(
											'Updated billing address',
											'woocommerce-subscriptions-lite'
									  )
									: __(
											'Updated shipping address',
											'woocommerce-subscriptions-lite'
									  ) }
							</h4>
							<p>
								{ [
									[ address.first_name, address.last_name ]
										.filter( Boolean )
										.join( ' ' ),
									address.company,
									address.address_1,
									address.address_2,
									address.city,
									address.state,
									address.postcode,
									detail.countries.find(
										( country ) =>
											country.value === address.country
									)?.label || address.country,
								]
									.filter( Boolean )
									.join( ', ' ) }
							</p>
						</div>
					);
				} ) }
		</div>
	);
}

/**
 * Server-issued review tokens bind confirmation to the exact displayed changes.
 * @param {Object}   props                Component properties.
 * @param {Array}    props.items          Selected subscriptions.
 * @param {string}   props.action         Action slug.
 * @param {Function} props.onClose        Close the modal.
 * @param {Function} props.onSuccess      Refresh after a completed change.
 * @param {string}   props.initialSection Initial editor section.
 */
export function ActionModal( {
	items,
	action,
	onClose,
	onSuccess,
	initialSection,
} ) {
	const [ detail, setDetail ] = useState( null );
	const [ input, setInput ] = useState( {
		cycles: 1,
		timing: 'end',
		resume_date: '',
	} );
	const [ review, setReview ] = useState( null );
	const [ busy, setBusy ] = useState( action === 'edit' );
	const [ error, setError ] = useState( '' );
	const [ result, setResult ] = useState( null );
	const ids = useMemo(
		() =>
			items.map( ( item ) =>
				typeof item === 'object' ? item.id : item
			),
		[ items ]
	);
	const firstId = ids[ 0 ];
	useEffect( () => {
		if ( action !== 'edit' ) {
			return;
		}
		let current = true;
		apiFetch( { path: `${ API }/subscriptions/${ firstId }` } )
			.then( ( data ) => {
				if ( ! current ) {
					return;
				}
				setDetail( data );
				setInput( {
					addresses: Object.fromEntries(
						Object.entries( data.addresses || {} ).map(
							( [ type, address ] ) => [ type, { ...address } ]
						)
					),
					qty: Object.fromEntries(
						data.items.map( ( row, i ) => [
							i,
							Number( row.quantity ),
						] )
					),
					price: Object.fromEntries(
						data.items.map( ( row, i ) => [
							i,
							Number( row.total ) /
								Math.max( 1, Number( row.quantity ) ),
						] )
					),
					period: data.billing.period,
					interval: data.billing.interval,
					add_product: '',
					add_qty: 1,
					add_price: '',
					next_date: '',
				} );
			} )
			.catch( ( e ) => current && setError( e.message ) )
			.finally( () => current && setBusy( false ) );
		return () => {
			current = false;
		};
	}, [ action, firstId ] );
	const update = ( patch ) => {
		setInput( ( value ) => ( { ...value, ...patch } ) );
		setError( '' );
	};
	const prepare = async () => {
		setBusy( true );
		setError( '' );
		try {
			setReview(
				await apiFetch( {
					path: `${ API }/review`,
					method: 'POST',
					data: { ids, action, input },
				} )
			);
		} catch ( e ) {
			setError(
				[ e.message, ...Object.values( e.data?.params || {} ) ].join(
					' '
				)
			);
		} finally {
			setBusy( false );
		}
	};
	const confirm = async () => {
		setBusy( true );
		setError( '' );
		try {
			const response = await apiFetch( {
				path: `${ API }/confirm`,
				method: 'POST',
				data: { token: review.token },
			} );
			setResult( response );
		} catch ( e ) {
			setError(
				[ e.message, ...Object.values( e.data?.params || {} ) ].join(
					' '
				)
			);
			setReview( null );
		} finally {
			setBusy( false );
		}
	};
	const needsRates = review?.reviews?.some( ( row ) => row.choose_rate );
	const title = ACTION_LABELS[ action ] || action;
	return (
		<Modal
			title={ title }
			onRequestClose={
				busy
					? () => {}
					: () => ( result ? onSuccess( result ) : onClose() )
			}
			size={ action === 'edit' ? 'large' : 'medium' }
			className="wcsl-action"
			shouldCloseOnClickOutside={ ! busy }
			shouldCloseOnEsc={ ! busy }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ busy && (
				<div className="wcsl-action__loading" role="status">
					<Spinner />
					<span>
						{ __( 'Working…', 'woocommerce-subscriptions-lite' ) }
					</span>
				</div>
			) }
			{ result ? (
				<>
					<Notice
						status={
							result.changed?.length ? 'success' : 'warning'
						}
						isDismissible={ false }
					>
						{ sprintf(
							/* translators: %d: Number of updated subscriptions. */
							_n(
								'%d subscription updated.',
								'%d subscriptions updated.',
								result.changed?.length || 0,
								'woocommerce-subscriptions-lite'
							),
							result.changed?.length || 0
						) }
					</Notice>
					{ [
						...( result.results || [] ),
						...( result.skipped || [] ),
					].map( ( row, index ) => (
						<p key={ `${ row.id }-${ index }` }>
							{ sprintf(
								/* translators: %1$d: Subscription ID. %2$s: Result message. */
								__(
									'Subscription #%1$d · %2$s',
									'woocommerce-subscriptions-lite'
								),
								row.id,
								row.message
							) }
						</p>
					) ) }
					<div className="wcsl-action__footer">
						<Button
							variant="primary"
							onClick={ () => onSuccess( result ) }
						>
							{ __( 'Done', 'woocommerce-subscriptions-lite' ) }
						</Button>
					</div>
				</>
			) : (
				<>
					{ ! review && ! busy && (
						<>
							{ action === 'edit' &&
								detail?.raw_status === 'payment-pending' && (
									<Notice
										status="info"
										isDismissible={ false }
									>
										{ __(
											'A payment is still being processed. Your changes apply to future renewals. The processing order keeps its existing terms.',
											'woocommerce-subscriptions-lite'
										) }
									</Notice>
								) }
							{ action === 'edit' &&
								detail?.raw_status === 'past-due' && (
									<Notice
										status="info"
										isDismissible={ false }
									>
										{ __(
											'The unpaid order keeps its products and prices. Changing the address recalculates its shipping and tax. Review both totals before saving.',
											'woocommerce-subscriptions-lite'
										) }
									</Notice>
								) }
							{ action === 'edit' && detail && (
								<EditForm
									detail={ detail }
									input={ input }
									update={ update }
									initialSection={ initialSection }
								/>
							) }
							{ [ 'pause', 'resume', 'cancel' ].includes(
								action
							) && (
								<TimingForm
									action={ action }
									input={ input }
									update={ update }
								/>
							) }
							{ action !== 'edit' && (
								<p>
									{ sprintf(
										/* translators: %d: Number of selected subscriptions. */
										_n(
											'Review this change for %d selected subscription before applying it.',
											'Review this change for %d selected subscriptions before applying it.',
											ids.length,
											'woocommerce-subscriptions-lite'
										),
										ids.length
									) }
								</p>
							) }
						</>
					) }
					{ review && (
						<div className="wcsl-action__review">
							<h3>
								{ __(
									'Review changes',
									'woocommerce-subscriptions-lite'
								) }
							</h3>
							{ review.reviews.map( ( row ) => (
								<section
									key={ row.id }
									className="wcsl-action__item"
								>
									<h4>
										{ sprintf(
											/* translators: %d: Subscription ID. */
											__(
												'Subscription #%d',
												'woocommerce-subscriptions-lite'
											),
											row.id
										) }
									</h4>
									<p className="wcsl-action__summary">
										{ row.summary }
									</p>
									{ action === 'edit' && (
										<EditPreview
											quote={ row.quote }
											detail={ detail }
										/>
									) }
									{ row.choose_rate && (
										<SelectControl
											__next40pxDefaultSize
											__nextHasNoMarginBottom
											label={ __(
												'Choose a shipping option',
												'woocommerce-subscriptions-lite'
											) }
											value={
												input.rates?.[ row.id ] || ''
											}
											options={ [
												{
													value: '',
													label: __(
														'Select a shipping option',
														'woocommerce-subscriptions-lite'
													),
												},
												...Object.entries(
													row.quote
														?.shipping_options || {}
												).map(
													( [ value, label ] ) => ( {
														value,
														label,
													} )
												),
											] }
											onChange={ ( value ) =>
												update( {
													rates: {
														...input.rates,
														[ row.id ]: value,
													},
												} )
											}
										/>
									) }
								</section>
							) ) }
							{ review.skipped?.map( ( row ) => (
								<Notice
									key={ row.id }
									status="warning"
									isDismissible={ false }
								>
									{ sprintf(
										/* translators: %1$d: Subscription ID. %2$s: Reason the action is unavailable. */
										__(
											'Subscription #%1$d will be skipped. %2$s',
											'woocommerce-subscriptions-lite'
										),
										row.id,
										row.message
									) }
								</Notice>
							) ) }
							{ review.notification_count > 0 && (
								<p>
									{ sprintf(
										/* translators: %d: Number of subscriptions. */
										_n(
											'Subscribers will be notified about %d subscription change.',
											'Subscribers will be notified about %d subscription changes.',
											review.notification_count,
											'woocommerce-subscriptions-lite'
										),
										review.notification_count
									) }
								</p>
							) }
							{ Object.entries( review.totals || {} ).map(
								( [ currency, amount ] ) => (
									<p key={ currency }>
										<strong>
											{ sprintf(
												/* translators: %s: Formatted currency amount. */
												__(
													'Total to charge now %s',
													'woocommerce-subscriptions-lite'
												),
												money( amount, currency )
											) }
										</strong>
									</p>
								)
							) }
						</div>
					) }
					<div className="wcsl-action__footer">
						<Button
							variant="tertiary"
							disabled={ busy }
							onClick={
								review ? () => setReview( null ) : onClose
							}
						>
							{ review
								? __( 'Back', 'woocommerce-subscriptions-lite' )
								: __(
										'Close',
										'woocommerce-subscriptions-lite'
								  ) }
						</Button>
						{ ! review || needsRates ? (
							<Button
								variant="primary"
								isBusy={ busy }
								disabled={
									busy || ( action === 'edit' && ! detail )
								}
								onClick={ prepare }
							>
								{ review
									? __(
											'Update review',
											'woocommerce-subscriptions-lite'
									  )
									: __(
											'Review changes',
											'woocommerce-subscriptions-lite'
									  ) }
							</Button>
						) : (
							<Button
								variant="primary"
								isDestructive={ DESTRUCTIVE_ACTIONS.includes(
									action
								) }
								isBusy={ busy }
								disabled={ busy || ! review.eligible_count }
								onClick={ confirm }
							>
								{ action === 'edit'
									? __(
											'Save changes',
											'woocommerce-subscriptions-lite'
									  )
									: title }
							</Button>
						) }
					</div>
				</>
			) }
		</Modal>
	);
}
