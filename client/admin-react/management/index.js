import {
	createRoot,
	lazy,
	Suspense,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ScreenBoundary from '../screen-boundary';
import './style.scss';

const SubscriptionList = lazy( () =>
	import( /* webpackChunkName: "subscription-list" */ './app' )
);
const SubscriptionDetail = lazy( () =>
	import( /* webpackChunkName: "subscription-detail" */ './detail' )
);

function currentDetail() {
	const params = new URLSearchParams( window.location.search );
	return params.get( 'action' ) === 'view'
		? Number( params.get( 'id' ) ) || 0
		: 0;
}

function ManagementApp() {
	const [ id, setId ] = useState( currentDetail );
	const [ restoreFocus, setRestoreFocus ] = useState( false );

	const restoreLocation = useCallback( () => {
		setId( currentDetail() );
		setRestoreFocus( true );
	}, [] );

	useEffect( () => {
		window.addEventListener( 'popstate', restoreLocation );
		return () => window.removeEventListener( 'popstate', restoreLocation );
	}, [ restoreLocation ] );

	const openDetail = useCallback(
		( nextId ) => {
			const url = new URL( window.location.href );
			url.searchParams.delete( 'manage' );
			if ( nextId ) {
				url.searchParams.set( 'action', 'view' );
				url.searchParams.set( 'id', String( nextId ) );
			} else {
				url.searchParams.delete( 'action' );
				url.searchParams.delete( 'id' );
			}
			window.history.pushState(
				{ wcslDisplay: window.history.state?.wcslDisplay },
				'',
				url
			);
			restoreLocation();
		},
		[ restoreLocation ]
	);

	return (
		<Suspense
			fallback={
				<div role="status">
					<Spinner />
					{ __(
						'Loading subscriptions…',
						'woocommerce-subscriptions-lite'
					) }
				</div>
			}
		>
			{ id ? (
				<SubscriptionDetail
					key={ id }
					id={ id }
					onBack={ () => openDetail( 0 ) }
				/>
			) : (
				<SubscriptionList
					openDetail={ openDetail }
					restoreFocus={ restoreFocus }
				/>
			) }
		</Suspense>
	);
}

const root = document.getElementById( 'wc-subscriptions-lite-management' );
if ( root ) {
	createRoot( root ).render(
		<ScreenBoundary>
			<ManagementApp />
		</ScreenBoundary>
	);
}
