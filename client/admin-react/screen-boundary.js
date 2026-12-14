import { Component } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

// A plugin update can invalidate the chunk URL while an admin tab stays open.
export default class ScreenBoundary extends Component {
	state = { failed: false };

	static getDerivedStateFromError() {
		return { failed: true };
	}

	render() {
		if ( this.state.failed ) {
			return (
				<Notice status="error" isDismissible={ false }>
					{ __(
						'The subscription screen could not load.',
						'woocommerce-subscriptions-lite'
					) }
					<Button
						variant="link"
						onClick={ () => window.location.reload() }
					>
						{ __(
							'Reload this page',
							'woocommerce-subscriptions-lite'
						) }
					</Button>
				</Notice>
			);
		}
		return this.props.children;
	}
}
