import { lazy, Suspense } from '@wordpress/element';
import { Spinner } from '@wordpress/components';

const Dialog = lazy( () =>
	import( /* webpackChunkName: "subscription-actions" */ './action-modal' )
);

export function ActionModal( props ) {
	return (
		<Suspense fallback={ <Spinner /> }>
			<Dialog { ...props } />
		</Suspense>
	);
}
