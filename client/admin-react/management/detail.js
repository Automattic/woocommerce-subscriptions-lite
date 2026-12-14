import apiFetch from '@wordpress/api-fetch';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { decodeEntities } from '@wordpress/html-entities';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TabPanel,
	TextareaControl,
} from '@wordpress/components';
import { arrowLeft, moreVertical } from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';
import {
	ActionModal,
	ACTION_LABELS,
	API,
	DESTRUCTIVE_ACTIONS,
	money,
} from './action-modal';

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

function Fact( { label, children } ) {
	return (
		<div className="wcsl-detail__fact">
			<dt>{ label }</dt>
			<dd>{ children }</dd>
		</div>
	);
}

function Address( { address, countries, states } ) {
	if ( ! address || ! Object.values( address ).some( Boolean ) ) {
		return (
			<p>
				{ __( 'No address saved.', 'woocommerce-subscriptions-lite' ) }
			</p>
		);
	}
	const country =
		countries?.find( ( row ) => row.value === address.country )?.label ||
		address.country;
	const state =
		states?.[ address.country ]?.find(
			( row ) => row.value === address.state
		)?.label || address.state;
	return (
		<address className="wcsl-detail__address">
			{ [
				[ address.first_name, address.last_name ]
					.filter( Boolean )
					.join( ' ' ),
				address.company,
				address.address_1,
				address.address_2,
				[ address.city, state, address.postcode ]
					.filter( Boolean )
					.join( ', ' ),
				country,
			]
				.filter( Boolean )
				.map( ( line, index ) => (
					<span key={ index }>{ line }</span>
				) ) }
			{ address.email && (
				<a href={ `mailto:${ address.email }` }>{ address.email }</a>
			) }
			{ address.phone && <span>{ address.phone }</span> }
		</address>
	);
}

function Agreement( { record, currency, timezone } ) {
	if ( ! record || typeof record !== 'object' ) {
		return null;
	}
	return (
		<details className="wcsl-detail__agreement">
			<summary>
				{ __(
					'View recorded agreement',
					'woocommerce-subscriptions-lite'
				) }
			</summary>
			{ record.disclosure && (
				<p>
					{ decodeEntities(
						record.disclosure.replace( /<[^>]*>/g, '' )
					) }
				</p>
			) }
			{ record.agreement && (
				<p>
					{ decodeEntities(
						record.agreement.replace( /<[^>]*>/g, '' )
					) }
				</p>
			) }
			<dl className="wcsl-detail__facts">
				{ record.agreed_at_gmt && (
					<Fact
						label={ __(
							'Agreed on',
							'woocommerce-subscriptions-lite'
						) }
					>
						{ displayDate( record.agreed_at_gmt, timezone ) }
					</Fact>
				) }
				{ record.before !== undefined && (
					<Fact
						label={ __(
							'Previous recurring total',
							'woocommerce-subscriptions-lite'
						) }
					>
						{ money( record.before, currency ) }
					</Fact>
				) }
				{ record.after !== undefined && (
					<Fact
						label={ __(
							'New recurring total',
							'woocommerce-subscriptions-lite'
						) }
					>
						{ money( record.after, currency ) }
					</Fact>
				) }
				{ record.button && (
					<Fact
						label={ __(
							'Confirmation button',
							'woocommerce-subscriptions-lite'
						) }
					>
						{ record.button }
					</Fact>
				) }
				{ record.checkbox_shown && (
					<Fact
						label={ __(
							'Agreement checkbox',
							'woocommerce-subscriptions-lite'
						) }
					>
						{ record.checked
							? __( 'Accepted', 'woocommerce-subscriptions-lite' )
							: __(
									'Unchecked',
									'woocommerce-subscriptions-lite'
							  ) }
					</Fact>
				) }
			</dl>
		</details>
	);
}

function NoteModal( { subscriptionId, entry, onClose, onSuccess } ) {
	const [ text, setText ] = useState(
		entry?.payload?.text || entry?.text || ''
	);
	const [ visibility, setVisibility ] = useState( 'private' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ deleting, setDeleting ] = useState( false );
	const save = async ( remove = false ) => {
		setBusy( true );
		setError( '' );
		try {
			await apiFetch( {
				path: `${ API }/subscriptions/${ subscriptionId }/notes${
					entry ? `/${ entry.id }` : ''
				}`,
				method: remove ? 'DELETE' : 'POST',
				data: remove
					? undefined
					: { text, visibility: entry?.visibility || visibility },
			} );
			onSuccess( remove );
		} catch ( e ) {
			setError( e.message );
		} finally {
			setBusy( false );
		}
	};
	return (
		<Modal
			title={
				entry
					? __( 'Edit note', 'woocommerce-subscriptions-lite' )
					: __( 'Add a note', 'woocommerce-subscriptions-lite' )
			}
			onRequestClose={ busy ? () => {} : onClose }
			size="medium"
			className="wcsl-action"
			shouldCloseOnClickOutside={ ! busy }
			shouldCloseOnEsc={ ! busy }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ deleting ? (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Permanently delete your note? This cannot be undone.',
						'woocommerce-subscriptions-lite'
					) }
				</Notice>
			) : (
				<>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Note', 'woocommerce-subscriptions-lite' ) }
						value={ text }
						onChange={ setText }
						rows={ 5 }
						disabled={ busy }
					/>
					{ ! entry && (
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __(
								'Visibility',
								'woocommerce-subscriptions-lite'
							) }
							value={ visibility }
							onChange={ setVisibility }
							options={ [
								{
									value: 'private',
									label: __(
										'Private - store team only',
										'woocommerce-subscriptions-lite'
									),
								},
								{
									value: 'public',
									label: __(
										'Public - visible to the subscriber',
										'woocommerce-subscriptions-lite'
									),
								},
							] }
							help={ __(
								'Public notes are emailed when the public-note email is enabled.',
								'woocommerce-subscriptions-lite'
							) }
						/>
					) }
				</>
			) }
			<div className="wcsl-action__footer">
				{ entry && ! deleting && (
					<Button
						variant="tertiary"
						isDestructive
						disabled={ busy }
						onClick={ () => setDeleting( true ) }
					>
						{ __(
							'Delete note',
							'woocommerce-subscriptions-lite'
						) }
					</Button>
				) }
				<Button
					variant="tertiary"
					disabled={ busy }
					onClick={ deleting ? () => setDeleting( false ) : onClose }
				>
					{ __( 'Cancel', 'woocommerce-subscriptions-lite' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive={ deleting }
					isBusy={ busy }
					disabled={ busy || ( ! deleting && ! text.trim() ) }
					onClick={ () => save( deleting ) }
				>
					{ deleting
						? __( 'Delete note', 'woocommerce-subscriptions-lite' )
						: __( 'Save note', 'woocommerce-subscriptions-lite' ) }
				</Button>
			</div>
		</Modal>
	);
}

function Activity( { detail, onNote } ) {
	const [ view, setView ] = useState( {
		type: 'activity',
		titleField: 'label',
		descriptionField: 'description',
		fields: [],
		infiniteScrollEnabled: false,
		page: 1,
		perPage: 10,
		search: '',
		filters: [],
		layout: { density: 'compact' },
	} );
	const history = detail.history || [];
	const fields = [
		{
			id: 'label',
			label: __( 'Event', 'woocommerce-subscriptions-lite' ),
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<div className="wcsl-detail__activity-heading">
					<strong>{ item.label }</strong>
					<span className="wcsl-detail__subtle">
						<time>
							{ displayDate( item.date, detail.timezone ) }
						</time>
						{ ' · ' }
						{ item.actor?.name ||
							__( 'System', 'woocommerce-subscriptions-lite' ) }
					</span>
					{ item.type === 'note' && (
						<span className="wcsl-detail__subtle">
							{ item.visibility === 'public'
								? __(
										'Public note',
										'woocommerce-subscriptions-lite'
								  )
								: __(
										'Private note',
										'woocommerce-subscriptions-lite'
								  ) }
						</span>
					) }
				</div>
			),
		},
		{
			id: 'description',
			label: __( 'Details', 'woocommerce-subscriptions-lite' ),
			getValue: ( { item } ) => item.text || '',
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<>
					{ item.text && (
						<p className="wcsl-detail__activity-text">
							{ item.text }
						</p>
					) }
					{ item.payload?.bulk && (
						<span>
							{ __(
								'Part of a bulk action',
								'woocommerce-subscriptions-lite'
							) }
						</span>
					) }
					<Agreement
						record={ item.payload?.agreement }
						currency={ detail.currency }
						timezone={ detail.timezone }
					/>
				</>
			),
		},
		{
			id: 'date',
			label: __( 'Date', 'woocommerce-subscriptions-lite' ),
			render: ( { item } ) => (
				<time>{ displayDate( item.date, detail.timezone ) }</time>
			),
		},
		{
			id: 'actor',
			label: __( 'Author', 'woocommerce-subscriptions-lite' ),
			getValue: ( { item } ) =>
				item.actor?.name ||
				__( 'System', 'woocommerce-subscriptions-lite' ),
			enableGlobalSearch: true,
		},
		{
			id: 'type',
			label: __( 'Activity type', 'woocommerce-subscriptions-lite' ),
			elements: [
				...new Map(
					history.map( ( row ) => [
						row.type,
						{ value: row.type, label: row.label },
					] )
				).values(),
			],
			filterBy: { operators: [ 'is' ], isPrimary: true },
		},
	].map( ( field ) => ( {
		...field,
		enableSorting: false,
		enableHiding: false,
		filterBy: field.filterBy || false,
	} ) );
	const { data, paginationInfo } = filterSortAndPaginate(
		history,
		view,
		fields
	);
	useEffect( () => {
		const lastPage = Math.max( 1, paginationInfo.totalPages );
		if ( view.page > lastPage ) {
			setView( ( current ) => ( { ...current, page: lastPage } ) );
		}
	}, [ view.page, paginationInfo.totalPages ] );
	return (
		<div className="wcsl-detail__activity">
			<DataViews
				data={ data }
				fields={ fields }
				view={ view }
				onChangeView={ ( next ) =>
					setView( {
						...next,
						page:
							next.search !== view.search ||
							next.perPage !== view.perPage ||
							JSON.stringify( next.filters ) !==
								JSON.stringify( view.filters )
								? 1
								: next.page,
					} )
				}
				getItemId={ ( item ) => String( item.id ) }
				paginationInfo={ paginationInfo }
				defaultLayouts={ {
					activity: { layout: { density: 'compact' } },
				} }
				config={ { perPageSizes: [ 10, 20, 50 ] } }
				searchLabel={ __(
					'Search activity',
					'woocommerce-subscriptions-lite'
				) }
				actions={ [
					{
						id: 'edit-note',
						label: __(
							'Edit note',
							'woocommerce-subscriptions-lite'
						),
						isEligible: ( item ) => item.editable,
						callback: ( items ) => onNote( items[ 0 ] ),
					},
				] }
				header={
					<Button variant="secondary" onClick={ () => onNote( {} ) }>
						{ __( 'Add note', 'woocommerce-subscriptions-lite' ) }
					</Button>
				}
				empty={
					<p>
						{ __(
							'No activity found.',
							'woocommerce-subscriptions-lite'
						) }
					</p>
				}
			/>
		</div>
	);
}

function Orders( { orders, timezone } ) {
	return (
		<div className="wcsl-detail__tab-content wcsl-detail__table-scroll">
			<table className="widefat striped">
				<caption className="screen-reader-text">
					{ __(
						'Subscription orders',
						'woocommerce-subscriptions-lite'
					) }
				</caption>
				<thead>
					<tr>
						{ [
							__( 'Order', 'woocommerce-subscriptions-lite' ),
							__( 'Type', 'woocommerce-subscriptions-lite' ),
							__( 'Date', 'woocommerce-subscriptions-lite' ),
							__( 'Status', 'woocommerce-subscriptions-lite' ),
							__( 'Total', 'woocommerce-subscriptions-lite' ),
						].map( ( title ) => (
							<th key={ title } scope="col">
								{ title }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ orders.map( ( order ) => (
						<tr key={ order.id }>
							<td>
								<a href={ order.url }>
									#{ order.number || order.id }
								</a>
							</td>
							<td>{ order.type_label || order.type }</td>
							<td>{ displayDate( order.date, timezone ) }</td>
							<td>{ order.status_label || order.status }</td>
							<td>
								{ order.total_formatted ||
									money( order.total, order.currency ) }
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
			{ ! orders.length && (
				<p>
					{ __( 'No orders yet.', 'woocommerce-subscriptions-lite' ) }
				</p>
			) }
		</div>
	);
}

export function SubscriptionDetail( { id, onBack } ) {
	const headingRef = useRef( null );
	const [ detail, setDetail ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ success, setSuccess ] = useState( '' );
	const [ modal, setModal ] = useState( null );
	const [ note, setNote ] = useState( null );
	const [ deepLinkOpened, setDeepLinkOpened ] = useState( false );
	const load = useCallback( async () => {
		setLoading( true );
		setError( '' );
		try {
			setDetail(
				await apiFetch( { path: `${ API }/subscriptions/${ id }` } )
			);
		} catch ( e ) {
			setError( e.message );
		} finally {
			setLoading( false );
		}
	}, [ id ] );
	useEffect( () => {
		load();
	}, [ load ] );
	useEffect( () => {
		if ( ! loading && detail ) {
			headingRef.current?.focus();
		}
	}, [ loading, detail ] );
	useEffect( () => {
		const requested = new URLSearchParams( window.location.search ).get(
			'manage'
		);
		if (
			detail &&
			! deepLinkOpened &&
			requested &&
			detail.actions.includes( requested )
		) {
			setModal( { action: requested } );
			setDeepLinkOpened( true );
		}
	}, [ detail, deepLinkOpened ] );
	const finishAction = ( result ) => {
		setModal( null );
		if (
			result.changed?.includes( Number( id ) ) &&
			[ 'trash', 'delete' ].includes( modal.action )
		) {
			onBack();
			return;
		}
		setSuccess(
			__( 'Subscription updated.', 'woocommerce-subscriptions-lite' )
		);
		load();
	};
	return (
		<div className="wcsl-detail">
			<Button variant="tertiary" icon={ arrowLeft } onClick={ onBack }>
				{ __( 'All subscriptions', 'woocommerce-subscriptions-lite' ) }
			</Button>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }{ ' ' }
					<Button variant="link" onClick={ load }>
						{ __( 'Try again', 'woocommerce-subscriptions-lite' ) }
					</Button>
				</Notice>
			) }
			{ success && (
				<Notice status="success" onRemove={ () => setSuccess( '' ) }>
					{ success }
				</Notice>
			) }
			{ loading && (
				<div className="wcsl-detail__loading" role="status">
					<Spinner />
					{ __(
						'Loading subscription…',
						'woocommerce-subscriptions-lite'
					) }
				</div>
			) }
			{ detail && ! loading && (
				<>
					<header className="wcsl-detail__header">
						<div>
							<h1 ref={ headingRef } tabIndex={ -1 }>
								{ sprintf(
									/* translators: %d: Subscription ID. */
									__(
										'Subscription #%d',
										'woocommerce-subscriptions-lite'
									),
									detail.id
								) }
							</h1>
							<p>
								<mark
									className={ `wcsl-status wcsl-status-${ detail.status }` }
								>
									<span>{ detail.status_label }</span>
								</mark>
							</p>
						</div>
						<div className="wcsl-detail__actions">
							{ detail.actions.includes( 'edit' ) && (
								<Button
									variant="primary"
									disabled={ detail.locked }
									onClick={ () =>
										setModal( { action: 'edit' } )
									}
								>
									{ __(
										'Edit subscription',
										'woocommerce-subscriptions-lite'
									) }
								</Button>
							) }
							{ detail.actions.some(
								( action ) => action !== 'edit'
							) && (
								<DropdownMenu
									icon={ moreVertical }
									label={ __(
										'Subscription actions',
										'woocommerce-subscriptions-lite'
									) }
									disabled={ detail.locked }
								>
									{ ( { onClose } ) => (
										<>
											<MenuGroup>
												{ detail.actions
													.filter(
														( action ) =>
															action !== 'edit' &&
															! DESTRUCTIVE_ACTIONS.includes(
																action
															)
													)
													.map( ( action ) => (
														<MenuItem
															key={ action }
															onClick={ () => {
																onClose();
																setModal( {
																	action,
																} );
															} }
														>
															{ ACTION_LABELS[
																action
															] || action }
														</MenuItem>
													) ) }
											</MenuGroup>
											{ detail.actions.some( ( action ) =>
												DESTRUCTIVE_ACTIONS.includes(
													action
												)
											) && (
												<MenuGroup>
													{ detail.actions
														.filter( ( action ) =>
															DESTRUCTIVE_ACTIONS.includes(
																action
															)
														)
														.map( ( action ) => (
															<MenuItem
																key={ action }
																isDestructive
																onClick={ () => {
																	onClose();
																	setModal( {
																		action,
																	} );
																} }
															>
																{
																	ACTION_LABELS[
																		action
																	]
																}
															</MenuItem>
														) ) }
												</MenuGroup>
											) }
										</>
									) }
								</DropdownMenu>
							) }
						</div>
					</header>
					{ detail.flags.newer_terms && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'These terms were saved by a newer plugin version. Some details may be missing.',
								'woocommerce-subscriptions-lite'
							) }
						</Notice>
					) }
					{ detail.locked && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'Another change is in progress. Refresh after it finishes.',
								'woocommerce-subscriptions-lite'
							) }
						</Notice>
					) }
					{ detail.raw_status === 'payment-pending' && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'The latest payment is being processed. Subscription access continues while the bank confirms it.',
								'woocommerce-subscriptions-lite'
							) }
						</Notice>
					) }
					{ detail.raw_status === 'past-due' && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The latest renewal is unpaid. Renew now retries that payment. An address change also updates the unpaid order.',
								'woocommerce-subscriptions-lite'
							) }
							{ detail.orders.find( ( order ) =>
								[ 'pending', 'failed', 'on-hold' ].includes(
									order.status
								)
							) && (
								<p>
									<a
										href={
											detail.orders.find( ( order ) =>
												[
													'pending',
													'failed',
													'on-hold',
												].includes( order.status )
											).url
										}
									>
										{ __(
											'View unpaid renewal order',
											'woocommerce-subscriptions-lite'
										) }
									</a>
								</p>
							) }
						</Notice>
					) }
					{ detail.flags.waiting_for_stock && (
						<Notice status="warning" isDismissible={ false }>
							{ detail.stock_message ||
								__(
									'The next renewal is waiting for stock. It will be charged when the products are available.',
									'woocommerce-subscriptions-lite'
								) }
						</Notice>
					) }
					{ detail.flags.missed_renewal && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'A renewal was missed while subscriptions were inactive. Choose Resume to review a payment now or on a future date.',
								'woocommerce-subscriptions-lite'
							) }
						</Notice>
					) }
					<div className="wcsl-detail__columns">
						<div className="wcsl-detail__main">
							<Card>
								<CardHeader>
									<h2>
										{ __(
											'Subscription',
											'woocommerce-subscriptions-lite'
										) }
									</h2>
								</CardHeader>
								<CardBody>
									<dl className="wcsl-detail__facts">
										<Fact
											label={ __(
												'Recurring total',
												'woocommerce-subscriptions-lite'
											) }
										>
											<strong className="wcsl-detail__total">
												{ detail.total_formatted ||
													money(
														detail.total,
														detail.currency
													) }
											</strong>
											<span className="wcsl-detail__subtle">
												{ detail.cadence }
											</span>
										</Fact>
										<Fact
											label={
												detail.next_date_label ||
												__(
													'Next payment',
													'woocommerce-subscriptions-lite'
												)
											}
										>
											{ displayDate(
												detail.next_date,
												detail.timezone
											) }
										</Fact>
										<Fact
											label={ __(
												'Started',
												'woocommerce-subscriptions-lite'
											) }
										>
											{ displayDate(
												detail.dates.start
											) }
										</Fact>
										<Fact
											label={ __(
												'Last payment',
												'woocommerce-subscriptions-lite'
											) }
										>
											{ detail.dates.last_payment
												? displayDate(
														detail.dates
															.last_payment
												  )
												: __(
														'No payment recorded',
														'woocommerce-subscriptions-lite'
												  ) }
										</Fact>
										{ detail.dates.pause &&
											detail.dates.pause !==
												detail.next_date && (
												<Fact
													label={ __(
														'Pause starts',
														'woocommerce-subscriptions-lite'
													) }
												>
													{ displayDate(
														detail.dates.pause
													) }
												</Fact>
											) }
										{ detail.dates.resume &&
											detail.dates.resume !==
												detail.next_date && (
												<Fact
													label={ __(
														'Resumes',
														'woocommerce-subscriptions-lite'
													) }
												>
													{ displayDate(
														detail.dates.resume,
														detail.timezone
													) }
												</Fact>
											) }
										{ detail.dates.end && (
											<Fact
												label={ __(
													'Ends',
													'woocommerce-subscriptions-lite'
												) }
											>
												{ displayDate(
													detail.dates.end
												) }
											</Fact>
										) }
										{ detail.billing.max_cycles > 0 && (
											<Fact
												label={ __(
													'Payments completed',
													'woocommerce-subscriptions-lite'
												) }
											>
												{ sprintf(
													/* translators: %1$d: Completed payments. %2$d: Total payments in this subscription. */
													__(
														'%1$d of %2$d',
														'woocommerce-subscriptions-lite'
													),
													detail.billing.payments,
													detail.billing.max_cycles
												) }
											</Fact>
										) }
									</dl>
								</CardBody>
							</Card>
							<Card>
								<CardHeader>
									<h2>
										{ __(
											'Recurring items',
											'woocommerce-subscriptions-lite'
										) }
									</h2>
								</CardHeader>
								<CardBody>
									<ul className="wcsl-detail__items">
										{ detail.items.map( ( item, index ) => (
											<li key={ index }>
												<div>
													{ item.product_url ? (
														<a
															href={
																item.product_url
															}
														>
															{ item.item_name }
														</a>
													) : (
														<strong>
															{ item.item_name }
														</strong>
													) }
													<span className="wcsl-detail__subtle">
														{ sprintf(
															/* translators: %d: Quantity of this product. */
															__(
																'Quantity %d',
																'woocommerce-subscriptions-lite'
															),
															item.quantity
														) }
													</span>
												</div>
												<span>
													{ money(
														item.total,
														detail.currency
													) }
												</span>
											</li>
										) ) }
									</ul>
									{ detail.coupon_summary && (
										<p>{ detail.coupon_summary }</p>
									) }
									{ detail.shipping_lines?.map(
										( line, index ) => (
											<p key={ index }>
												{ line.method_title ||
													line.name ||
													__(
														'Shipping',
														'woocommerce-subscriptions-lite'
													) }{ ' ' }
												<strong>
													{ money(
														line.total,
														detail.currency
													) }
												</strong>
											</p>
										)
									) }
								</CardBody>
							</Card>
							<Card>
								<TabPanel
									tabs={ [
										{
											name: 'activity',
											title: __(
												'Activity',
												'woocommerce-subscriptions-lite'
											),
										},
										{
											name: 'orders',
											title: __(
												'Orders',
												'woocommerce-subscriptions-lite'
											),
										},
									] }
								>
									{ ( tab ) =>
										tab.name === 'activity' ? (
											<Activity
												detail={ detail }
												onNote={ setNote }
											/>
										) : (
											<Orders
												orders={ detail.orders }
												timezone={ detail.timezone }
											/>
										)
									}
								</TabPanel>
							</Card>
						</div>
						<aside className="wcsl-detail__aside">
							<Card>
								<CardHeader>
									<h2>
										{ __(
											'Customer',
											'woocommerce-subscriptions-lite'
										) }
									</h2>
								</CardHeader>
								<CardBody>
									<p>
										{ detail.customer.url ? (
											<a href={ detail.customer.url }>
												{ detail.customer.name }
											</a>
										) : (
											detail.customer.name
										) }
									</p>
									<a
										href={ `mailto:${ detail.customer.email }` }
									>
										{ detail.customer.email }
									</a>
								</CardBody>
							</Card>
							<Card>
								<CardHeader>
									<h2>
										{ __(
											'Payment method',
											'woocommerce-subscriptions-lite'
										) }
									</h2>
								</CardHeader>
								<CardBody>
									{ detail.payment.token_id &&
									detail.payment.method ? (
										<p>
											{ detail.payment.title ||
												detail.payment.method }
										</p>
									) : (
										<Notice
											status="warning"
											isDismissible={ false }
										>
											{ __(
												'No saved payment method. The subscriber must add one before the next renewal can be charged.',
												'woocommerce-subscriptions-lite'
											) }
										</Notice>
									) }
								</CardBody>
							</Card>
							<Card>
								<CardHeader>
									<h2>
										{ __(
											'Addresses',
											'woocommerce-subscriptions-lite'
										) }
									</h2>
									{ detail.actions.includes( 'edit' ) && (
										<Button
											variant="tertiary"
											disabled={ detail.locked }
											onClick={ () =>
												setModal( {
													action: 'edit',
													initialSection: 'addresses',
												} )
											}
										>
											{ __(
												'Edit',
												'woocommerce-subscriptions-lite'
											) }
										</Button>
									) }
								</CardHeader>
								<CardBody>
									<h3>
										{ __(
											'Billing',
											'woocommerce-subscriptions-lite'
										) }
									</h3>
									<Address
										address={ detail.addresses.billing }
										countries={ detail.countries }
										states={ detail.states }
									/>
									{ detail.needs_shipping && (
										<>
											<h3>
												{ __(
													'Shipping',
													'woocommerce-subscriptions-lite'
												) }
											</h3>
											<Address
												address={
													detail.addresses.shipping
												}
												countries={ detail.countries }
												states={ detail.states }
											/>
										</>
									) }
								</CardBody>
							</Card>
						</aside>
					</div>
				</>
			) }
			{ modal && (
				<ActionModal
					items={ [ detail ] }
					action={ modal.action }
					initialSection={ modal.initialSection }
					onClose={ () => setModal( null ) }
					onSuccess={ finishAction }
				/>
			) }
			{ note && (
				<NoteModal
					subscriptionId={ id }
					entry={ note.id ? note : null }
					onClose={ () => setNote( null ) }
					onSuccess={ ( removed ) => {
						setNote( null );
						setSuccess(
							removed
								? __(
										'Note deleted.',
										'woocommerce-subscriptions-lite'
								  )
								: __(
										'Note saved.',
										'woocommerce-subscriptions-lite'
								  )
						);
						load();
					} }
				/>
			) }
		</div>
	);
}
