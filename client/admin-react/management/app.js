import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	Notice,
	Modal,
	SelectControl,
	Spinner,
	Tooltip,
} from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { download, settings, chevronDown, chevronUp } from '@wordpress/icons';
import { SubscriptionDetail, displayDate } from './detail';
import { ActionModal } from './action-modal';

const config = window.wcSubscriptionsLiteManagement || {};
const api = config.restBase || '/wc/v3/subscriptions-lite/manage';
const defaultFields = [
	'status',
	'products',
	'total',
	'next_payment',
	'payment',
];
const filterKeys = [ 'status', 'gateway', 'product', 'stock', 'missed' ];
const labels = {
	pause: __( 'Pause', 'woocommerce-subscriptions-lite' ),
	'undo-pause': __( 'Undo pause', 'woocommerce-subscriptions-lite' ),
	suspend: __( 'Suspend', 'woocommerce-subscriptions-lite' ),
	resume: __( 'Resume', 'woocommerce-subscriptions-lite' ),
	skip: __( 'Skip next renewal', 'woocommerce-subscriptions-lite' ),
	cancel: __( 'Cancel subscription', 'woocommerce-subscriptions-lite' ),
	'undo-cancel': __( 'Undo cancellation', 'woocommerce-subscriptions-lite' ),
	reactivate: __( 'Reactivate', 'woocommerce-subscriptions-lite' ),
	renew: __( 'Retry payment', 'woocommerce-subscriptions-lite' ),
	trash: __( 'Move to trash', 'woocommerce-subscriptions-lite' ),
	restore: __( 'Restore', 'woocommerce-subscriptions-lite' ),
	delete: __( 'Delete permanently', 'woocommerce-subscriptions-lite' ),
};
const bulkActions = [
	'pause',
	'suspend',
	'resume',
	'cancel',
	'reactivate',
	'trash',
	'restore',
	'delete',
];

function initialView() {
	const query = new URLSearchParams( window.location.search );
	return {
		type: 'table',
		titleField: 'id',
		fields: defaultFields,
		search: query.get( 's' ) || '',
		filters: filterKeys
			.filter( ( key ) => query.get( key ) )
			.map( ( key ) => ( {
				field: key,
				operator: 'is',
				value: query.get( key ),
			} ) ),
		sort: {
			field: query.get( 'orderby' ) || 'id',
			direction: query.get( 'order' )?.toLowerCase() || 'desc',
		},
		page: Number( query.get( 'paged' ) ) || 1,
		perPage: Number( query.get( 'per_page' ) ) || 20,
		layout: { density: 'comfortable' },
	};
}

function money( amount, currency ) {
	return new Intl.NumberFormat( config.locale || 'en-US', {
		style: 'currency',
		currency: currency || config.currency || 'USD',
	} ).format( amount || 0 );
}

function Comparison( { current, previous } ) {
	if ( previous === null || previous === undefined ) {
		return (
			<span className="wcsl-metric-comparison">
				{ __(
					'Comparison available after the first snapshot',
					'woocommerce-subscriptions-lite'
				) }
			</span>
		);
	}
	const difference = current - previous;
	return (
		<span className="wcsl-metric-comparison">
			{ difference === 0
				? __(
						'Unchanged from previous period',
						'woocommerce-subscriptions-lite'
				  )
				: sprintf(
						/* translators: %s: signed numeric difference. */
						__(
							'%s from previous period',
							'woocommerce-subscriptions-lite'
						),
						( difference > 0 ? '+' : '' ) + difference
				  ) }
		</span>
	);
}

function Metrics( { data, onFilter, days, onDays } ) {
	const [ expanded, setExpanded ] = useState( false );
	if ( ! data ) {
		return null;
	}
	const currencies = Object.entries( data.money || {} );
	const counts = data.counts || {};
	const metricLabels = {
		new: __( 'New subscriptions', 'woocommerce-subscriptions-lite' ),
		cancelled: __(
			'Cancellation requests',
			'woocommerce-subscriptions-lite'
		),
		churned: __(
			'Subscriptions ended by cancellation',
			'woocommerce-subscriptions-lite'
		),
		reactivated: __(
			'Reactivated subscriptions',
			'woocommerce-subscriptions-lite'
		),
	};
	return (
		<section
			className="wcsl-overview"
			aria-label={ __(
				'Subscription overview',
				'woocommerce-subscriptions-lite'
			) }
		>
			<div className="wcsl-overview-heading">
				<h2>{ __( 'Overview', 'woocommerce-subscriptions-lite' ) }</h2>
				<SelectControl
					label={ __(
						'Reporting period',
						'woocommerce-subscriptions-lite'
					) }
					hideLabelFromVision
					value={ String( days ) }
					options={ [ 7, 30, 90 ].map( ( value ) => ( {
						value: String( value ),
						label: sprintf(
							/* translators: %d: number of days. */
							__(
								'Last %d days',
								'woocommerce-subscriptions-lite'
							),
							value
						),
					} ) ) }
					onChange={ ( value ) => onDays( Number( value ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			<div className="wcsl-metrics">
				<Card size="small">
					<CardBody>
						<span className="wcsl-metric-label">
							{ __(
								'Active subscriptions',
								'woocommerce-subscriptions-lite'
							) }
						</span>
						<Button
							variant="link"
							className="wcsl-metric-value"
							onClick={ () => onFilter( 'status', 'active' ) }
						>
							{ data.active }
						</Button>
						<Comparison
							current={ data.active }
							previous={ data.prior?.active }
						/>
					</CardBody>
				</Card>
				<Card size="small">
					<CardBody>
						<Tooltip
							text={ __(
								'Estimated monthly revenue from active subscriptions, excluding shipping and tax. Assumes payments arrive on time.',
								'woocommerce-subscriptions-lite'
							) }
						>
							<span tabIndex="0" className="wcsl-metric-label">
								{ __(
									'Monthly recurring revenue',
									'woocommerce-subscriptions-lite'
								) }
							</span>
						</Tooltip>
						{ currencies.length ? (
							currencies.map( ( [ currency, values ] ) => (
								<div key={ currency }>
									<strong className="wcsl-metric-value">
										{ money( values[ 0 ], currency ) }
									</strong>
									<span className="wcsl-metric-comparison">
										{ data.prior
											? sprintf(
													/* translators: %s: comparison value or reporting period. */
													__(
														'Previously %s',
														'woocommerce-subscriptions-lite'
													),
													money(
														data.prior.mrr?.[
															currency
														],
														currency
													)
											  )
											: __(
													'No earlier snapshot',
													'woocommerce-subscriptions-lite'
											  ) }
									</span>
								</div>
							) )
						) : (
							<strong className="wcsl-metric-value">
								{ money( 0 ) }
							</strong>
						) }
					</CardBody>
				</Card>
				<Card size="small">
					<CardBody>
						<span className="wcsl-metric-label">
							{ __(
								'Revenue collected',
								'woocommerce-subscriptions-lite'
							) }
						</span>
						{ currencies.length ? (
							currencies.map( ( [ currency, values ] ) => (
								<div key={ currency }>
									<strong className="wcsl-metric-value">
										{ money( values[ 1 ], currency ) }
									</strong>
									<span className="wcsl-metric-comparison">
										{ sprintf(
											/* translators: %s: comparison value or reporting period. */
											__(
												'Previously %s',
												'woocommerce-subscriptions-lite'
											),
											money( values[ 2 ], currency )
										) }
									</span>
								</div>
							) )
						) : (
							<strong className="wcsl-metric-value">
								{ money( 0 ) }
							</strong>
						) }
					</CardBody>
				</Card>
				<Card size="small">
					<CardBody>
						<span className="wcsl-metric-label">
							{ metricLabels.new }
						</span>
						<Button
							variant="link"
							className="wcsl-metric-value"
							onClick={ () => onFilter( 'metric', 'new' ) }
						>
							{ counts.new?.[ 0 ] || 0 }
						</Button>
						<Comparison
							current={ counts.new?.[ 0 ] || 0 }
							previous={ counts.new?.[ 1 ] || 0 }
						/>
					</CardBody>
				</Card>
			</div>
			<Button
				variant="tertiary"
				icon={ expanded ? chevronUp : chevronDown }
				onClick={ () => setExpanded( ! expanded ) }
				aria-expanded={ expanded }
			>
				{ expanded
					? __(
							'Hide additional metrics',
							'woocommerce-subscriptions-lite'
					  )
					: __(
							'View cancellation and reactivation metrics',
							'woocommerce-subscriptions-lite'
					  ) }
			</Button>
			{ expanded && (
				<div className="wcsl-metrics wcsl-metrics-secondary">
					{ [ 'cancelled', 'churned', 'reactivated' ].map(
						( metric ) => (
							<Card key={ metric } size="small">
								<CardBody>
									<span className="wcsl-metric-label">
										{ metricLabels[ metric ] }
									</span>
									<Button
										variant="link"
										className="wcsl-metric-value"
										onClick={ () =>
											onFilter( 'metric', metric )
										}
									>
										{ counts[ metric ]?.[ 0 ] || 0 }
									</Button>
									<Comparison
										current={ counts[ metric ]?.[ 0 ] || 0 }
										previous={
											counts[ metric ]?.[ 1 ] || 0
										}
									/>
								</CardBody>
							</Card>
						)
					) }
				</div>
			) }
		</section>
	);
}

export function ManagementApp() {
	const [ view, setView ] = useState( initialView );
	const [ detailId, setDetailId ] = useState( () => {
		const params = new URLSearchParams( window.location.search );
		return params.get( 'action' ) === 'view'
			? Number( params.get( 'id' ) )
			: 0;
	} );
	const titleRef = useRef( null );
	const previousDetail = useRef( detailId );
	useEffect( () => {
		if ( previousDetail.current && ! detailId ) {
			titleRef.current?.focus();
		}
		previousDetail.current = detailId;
	}, [ detailId ] );
	const [ days, setDays ] = useState(
		() =>
			Number(
				new URLSearchParams( window.location.search ).get( 'period' )
			) || 30
	);
	const [ metric, setMetric ] = useState(
		() =>
			new URLSearchParams( window.location.search ).get( 'metric' ) || ''
	);
	const [ response, setResponse ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	const [ selection, setSelection ] = useState( [] );
	const [ dialog, setDialog ] = useState( null );
	const [ createOpen, setCreateOpen ] = useState( false );
	const [ revision, setRevision ] = useState( 0 );

	const request = useMemo( () => {
		const params = new URLSearchParams( {
			page: String( view.page ),
			per_page: String( view.perPage ),
			search: view.search || '',
			orderby: view.sort?.field || 'id',
			order: view.sort?.direction || 'desc',
			period: String( days ),
			metric,
		} );
		( view.filters || [] ).forEach( ( filter ) =>
			params.set( filter.field, filter.value )
		);
		return params.toString();
	}, [ view, days, metric ] );

	useEffect( () => {
		if ( detailId ) {
			return undefined;
		}
		let current = true;
		const timer = setTimeout( () => {
			setLoading( true );
			setError( '' );
			apiFetch( { path: api + '/subscriptions?' + request } )
				.then( ( result ) => {
					if ( current ) {
						setResponse( result );
					}
				} )
				.catch( ( failure ) => {
					if ( current ) {
						setError(
							failure.message ||
								__(
									'Subscriptions could not be loaded.',
									'woocommerce-subscriptions-lite'
								)
						);
					}
				} )
				.finally( () => {
					if ( current ) {
						setLoading( false );
					}
				} );
		}, 200 );
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ request, revision, detailId ] );

	useEffect( () => {
		const params = new URLSearchParams( request );
		params.set( 'page', 'wc-subscriptions-lite' );
		params.set( 'paged', String( view.page ) );
		params.set( 's', view.search || '' );
		params.delete( 'search' );

		if ( detailId ) {
			params.set( 'action', 'view' );
			params.set( 'id', String( detailId ) );
			const manage = new URLSearchParams( window.location.search ).get(
				'manage'
			);
			if ( manage ) {
				params.set( 'manage', manage );
			}
		}
		window.history.replaceState(
			{},
			'',
			window.location.pathname + '?' + params
		);
	}, [ request, detailId, view.page, view.search ] );

	const openDetail = useCallback( ( id ) => {
		const url = new URL( window.location.href );
		url.searchParams.delete( 'manage' );
		if ( id ) {
			url.searchParams.set( 'action', 'view' );
			url.searchParams.set( 'id', String( id ) );
		} else {
			url.searchParams.delete( 'action' );
			url.searchParams.delete( 'id' );
		}
		window.history.pushState( {}, '', url );
		setDetailId( id );
	}, [] );

	useEffect( () => {
		const restoreLocation = () => {
			const query = new URLSearchParams( window.location.search );
			setDetailId(
				query.get( 'action' ) === 'view'
					? Number( query.get( 'id' ) )
					: 0
			);
			setView( initialView() );
			setDays( Number( query.get( 'period' ) ) || 30 );
			setMetric( query.get( 'metric' ) || '' );
		};
		window.addEventListener( 'popstate', restoreLocation );
		return () => window.removeEventListener( 'popstate', restoreLocation );
	}, [] );

	const changeView = ( next ) => {
		const changed =
			next.search !== view.search ||
			JSON.stringify( next.filters ) !== JSON.stringify( view.filters ) ||
			next.perPage !== view.perPage;
		setView( { ...next, page: changed ? 1 : next.page } );
		setSelection( [] );
	};
	const filter = ( key, value ) => {
		if ( key === 'metric' ) {
			setMetric( value );
			setView( { ...view, page: 1 } );
		} else {
			setMetric( '' );
			changeView( {
				...view,
				filters: [
					...( view.filters || [] ).filter(
						( entry ) => entry.field !== key
					),
					...( value
						? [ { field: key, operator: 'is', value } ]
						: [] ),
				],
			} );
		}
	};
	const fields = useMemo(
		() =>
			[
				{
					id: 'id',
					type: 'text',
					getValue: ( { item } ) =>
						`${ item.customer.name } #${ item.id }`,
					label: __(
						'Subscription',
						'woocommerce-subscriptions-lite'
					),
					enableHiding: false,
					enableSorting: true,
					render: ( { item } ) => (
						<div className="wcsl-cell">
							<Button
								variant="link"
								onClick={ () => openDetail( item.id ) }
							>
								{ item.customer.name }{ ' ' }
								<span className="wcsl-muted">#{ item.id }</span>
							</Button>
							<span className="wcsl-muted">
								{ item.customer.email }
							</span>
						</div>
					),
				},
				{
					id: 'status',
					label: __( 'Status', 'woocommerce-subscriptions-lite' ),
					elements: response?.filters.statuses || [],
					filterBy: { operators: [ 'is' ], isPrimary: true },
					enableSorting: false,
					render: ( { item } ) => (
						<span
							className={
								'wcsl-status wcsl-status-' + item.status
							}
						>
							{ item.status_label }
						</span>
					),
				},
				{
					id: 'products',
					label: __( 'Products', 'woocommerce-subscriptions-lite' ),
					enableSorting: false,
					render: ( { item } ) => (
						<div className="wcsl-cell wcsl-products">
							{ item.products }
						</div>
					),
				},
				{
					id: 'total',
					label: __(
						'Recurring total',
						'woocommerce-subscriptions-lite'
					),
					type: 'number',
					render: ( { item } ) => (
						<div className="wcsl-cell wcsl-total">
							<strong>{ item.total_formatted }</strong>
							<span className="wcsl-muted">{ item.cadence }</span>
						</div>
					),
				},
				{
					id: 'next_payment',
					label: __( 'Next event', 'woocommerce-subscriptions-lite' ),
					getValue: ( { item } ) => item.next_date || '',
					render: ( { item } ) => (
						<div className="wcsl-cell wcsl-date">
							<span>
								{ item.next_date
									? displayDate(
											item.next_date,
											config.timezone
									  )
									: __(
											'Not scheduled',
											'woocommerce-subscriptions-lite'
									  ) }
							</span>
							<span className="wcsl-muted">
								{ item.next_date_label }
							</span>
							{ item.flags?.waiting_for_stock && (
								<span className="wcsl-attention">
									{ __(
										'Waiting for stock',
										'woocommerce-subscriptions-lite'
									) }
								</span>
							) }
						</div>
					),
				},
				{
					id: 'payment',
					label: __(
						'Payment method',
						'woocommerce-subscriptions-lite'
					),
					enableSorting: false,
					render: ( { item } ) => (
						<span
							className={
								item.payment?.token_id
									? 'wcsl-payment'
									: 'wcsl-payment wcsl-attention'
							}
						>
							{ item.payment?.title ||
								__(
									'No saved method',
									'woocommerce-subscriptions-lite'
								) }
						</span>
					),
				},
				{
					id: 'start',
					label: __( 'Started', 'woocommerce-subscriptions-lite' ),
					getValue: ( { item } ) => item.dates?.start || '',
					render: ( { item } ) =>
						displayDate( item.dates?.start, config.timezone ),
				},
				{
					id: 'last',
					label: __(
						'Last payment',
						'woocommerce-subscriptions-lite'
					),
					getValue: ( { item } ) => item.dates?.last_payment || '',
					render: ( { item } ) =>
						displayDate(
							item.dates?.last_payment,
							config.timezone
						),
				},
				{
					id: 'gateway',
					label: __(
						'Payment gateway',
						'woocommerce-subscriptions-lite'
					),
					elements: response?.filters.gateways || [],
					filterBy: { operators: [ 'is' ] },
					enableSorting: false,
					getValue: ( { item } ) =>
						item.payment?.token_id ? item.payment.method : 'none',
				},
				{
					id: 'product',
					label: __( 'Product', 'woocommerce-subscriptions-lite' ),
					elements: response?.filters.products || [],
					filterBy: { operators: [ 'is' ] },
					enableSorting: false,
					enableHiding: false,
				},
				...[
					[
						'stock',
						__(
							'Waiting for stock',
							'woocommerce-subscriptions-lite'
						),
					],
					[
						'missed',
						__(
							'Missed while inactive',
							'woocommerce-subscriptions-lite'
						),
					],
				].map( ( [ id, label ] ) => ( {
					id,
					label,
					elements: [
						{
							value: '1',
							label: __(
								'Yes',
								'woocommerce-subscriptions-lite'
							),
						},
					],
					filterBy: { operators: [ 'is' ] },
					enableSorting: false,
					enableHiding: false,
					getValue: ( { item } ) =>
						item.flags?.[
							id === 'stock'
								? 'waiting_for_stock'
								: 'missed_renewal'
						]
							? '1'
							: '',
				} ) ),
			].map( ( field ) => ( {
				...field,
				filterBy: field.filterBy || false,
			} ) ),
		[ response?.filters, openDetail ]
	);

	const actions = Object.entries( labels ).map( ( [ id, label ] ) => ( {
		id,
		label,
		isDestructive: [ 'cancel', 'delete', 'trash' ].includes( id ),
		supportsBulk: bulkActions.includes( id ),
		isEligible: ( item ) =>
			item.actions.includes( id ) &&
			! item.locked &&
			( id !== 'renew' || item.status === 'past-due' ),
		callback: ( items ) => setDialog( { items, action: id } ),
	} ) );
	const selectedStatus =
		view.filters?.find( ( entry ) => entry.field === 'status' )?.value ||
		'';
	const quickViews = [
		[ '', __( 'All subscriptions', 'woocommerce-subscriptions-lite' ) ],
		[ 'active', __( 'Active', 'woocommerce-subscriptions-lite' ) ],
		[ 'past-due', __( 'Past due', 'woocommerce-subscriptions-lite' ) ],
		[ 'paused', __( 'Paused', 'woocommerce-subscriptions-lite' ) ],
		[ 'cancelled', __( 'Cancelled', 'woocommerce-subscriptions-lite' ) ],
		[ 'trash', __( 'Trash', 'woocommerce-subscriptions-lite' ) ],
	];

	if ( detailId ) {
		return (
			<SubscriptionDetail
				id={ detailId }
				onBack={ () => {
					openDetail( 0 );
					setRevision( revision + 1 );
				} }
			/>
		);
	}

	return (
		<>
			<header className="wcsl-page-header">
				<div>
					<h1 ref={ titleRef } tabIndex={ -1 }>
						{ config.title ||
							__(
								'Subscriptions',
								'woocommerce-subscriptions-lite'
							) }
					</h1>
					<p>
						{ __(
							'Manage recurring orders and support your subscribers.',
							'woocommerce-subscriptions-lite'
						) }
					</p>
				</div>
				<div className="wcsl-page-actions">
					<Button
						variant="secondary"
						icon={ settings }
						href={ config.settingsUrl }
					>
						{ __(
							'Plans and settings',
							'woocommerce-subscriptions-lite'
						) }
					</Button>
					<Button
						variant="primary"
						onClick={ () => setCreateOpen( true ) }
					>
						{ __(
							'Create subscription',
							'woocommerce-subscriptions-lite'
						) }
					</Button>
				</div>
			</header>
			{ notice && (
				<Notice status="success" onRemove={ () => setNotice( '' ) }>
					{ notice }
				</Notice>
			) }
			<Metrics
				data={ response?.analytics }
				days={ days }
				onDays={ setDays }
				onFilter={ filter }
			/>
			<Card className="wcsl-list-card">
				<div className="wcsl-list-heading">
					<nav
						aria-label={ __(
							'Subscription status',
							'woocommerce-subscriptions-lite'
						) }
						className="wcsl-status-tabs"
					>
						{ quickViews.map( ( [ status, label ] ) => (
							<Button
								key={ status }
								variant="tertiary"
								aria-current={
									selectedStatus === status
										? 'page'
										: undefined
								}
								onClick={ () => filter( 'status', status ) }
							>
								{ label }
								{ status &&
								response?.counts?.[ status ] !== undefined ? (
									<span className="wcsl-tab-count">
										{ response.counts[ status ] }
									</span>
								) : null }
							</Button>
						) ) }
					</nav>
					<Button
						icon={ download }
						variant="tertiary"
						href={ response?.export_url }
						disabled={ ! response || loading }
					>
						{ __( 'Export', 'woocommerce-subscriptions-lite' ) }
					</Button>
				</div>
				{ metric && (
					<Notice
						status="info"
						isDismissible
						onRemove={ () => setMetric( '' ) }
					>
						{ sprintf(
							/* translators: 1: metric, 2: number of days. */
							__(
								'Showing %1$s subscriptions from the last %2$d days.',
								'woocommerce-subscriptions-lite'
							),
							metric,
							days
						) }
					</Notice>
				) }
				{ error ? (
					<Notice status="error" isDismissible={ false }>
						{ error }{ ' ' }
						<Button
							variant="link"
							onClick={ () => setRevision( revision + 1 ) }
						>
							{ __(
								'Try again',
								'woocommerce-subscriptions-lite'
							) }
						</Button>
					</Notice>
				) : null }
				{ ! response && loading ? (
					<div className="wcsl-loading" role="status">
						<Spinner />
						{ __(
							'Loading subscriptions…',
							'woocommerce-subscriptions-lite'
						) }
					</div>
				) : (
					<DataViews
						data={ response?.items || [] }
						getItemId={ ( item ) => String( item.id ) }
						fields={ fields }
						view={ view }
						onChangeView={ changeView }
						actions={ actions }
						selection={ selection }
						onChangeSelection={ setSelection }
						isLoading={ loading }
						paginationInfo={ {
							totalItems: response?.total || 0,
							totalPages: response?.total_pages || 0,
						} }
						defaultLayouts={ { table: {} } }
						config={ { perPageSizes: [ 10, 20, 50 ] } }
						searchLabel={ __(
							'Search customer, email, subscription or order',
							'woocommerce-subscriptions-lite'
						) }
						empty={
							<div className="wcsl-empty">
								<h3>
									{ __(
										'No subscriptions found',
										'woocommerce-subscriptions-lite'
									) }
								</h3>
								<p>
									{ __(
										'Try another search or clear your filters.',
										'woocommerce-subscriptions-lite'
									) }
								</p>
								<Button
									variant="secondary"
									onClick={ () => {
										changeView( {
											...view,
											search: '',
											filters: [],
										} );
										setMetric( '' );
									} }
								>
									{ __(
										'Clear filters',
										'woocommerce-subscriptions-lite'
									) }
								</Button>
							</div>
						}
					/>
				) }
			</Card>
			{ createOpen && (
				<Modal
					title={ __(
						'Create a subscription',
						'woocommerce-subscriptions-lite'
					) }
					onRequestClose={ () => setCreateOpen( false ) }
				>
					<p>
						{ __(
							'Start with a WooCommerce order. The subscription becomes active when the customer pays.',
							'woocommerce-subscriptions-lite'
						) }
					</p>
					<ol>
						<li>
							{ __(
								'Choose an existing customer, add products, and create the order.',
								'woocommerce-subscriptions-lite'
							) }
						</li>
						<li>
							{ __(
								'Choose a subscription plan for each eligible product in the order details, then update the order.',
								'woocommerce-subscriptions-lite'
							) }
						</li>
						<li>
							{ __(
								'Use Order actions to send the order details and payment link to the customer.',
								'woocommerce-subscriptions-lite'
							) }
						</li>
					</ol>
					<p>
						{ __(
							'If you mark the order paid manually, the customer must add a payment method before automatic renewals can run.',
							'woocommerce-subscriptions-lite'
						) }
					</p>
					<Button variant="primary" href={ config.ordersUrl }>
						{ __(
							'Create order',
							'woocommerce-subscriptions-lite'
						) }
					</Button>
				</Modal>
			) }
			{ dialog && (
				<ActionModal
					{ ...dialog }
					onClose={ () => setDialog( null ) }
					onSuccess={ ( result ) => {
						setDialog( null );
						setSelection( [] );
						setNotice(
							result?.message ||
								__(
									'Subscription updated.',
									'woocommerce-subscriptions-lite'
								)
						);
						setRevision( revision + 1 );
					} }
				/>
			) }
		</>
	);
}
