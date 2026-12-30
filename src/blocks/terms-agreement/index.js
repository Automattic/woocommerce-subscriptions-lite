/**
 * The "Subscription terms" block in the editor.
 */

import {
	store as blockEditorStore,
	useBlockProps,
} from '@wordpress/block-editor';
import { registerBlockType } from '@wordpress/blocks';
import { Disabled } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { CheckboxControl } from '@woocommerce/blocks-components';
import { addToNewCheckouts } from './add-to-new-checkouts';
import metadata from './block.json';
import { TermsAgreement } from './terms-agreement';

function Edit() {
	const actionsBlockLabel = useSelect( ( select ) => {
		const { getBlockAttributes, getBlocksByName } =
			select( blockEditorStore );
		const [ clientId ] = getBlocksByName(
			'woocommerce/checkout-actions-block'
		);

		return getBlockAttributes( clientId )?.placeOrderButtonLabel;
	}, [] );

	return (
		<div { ...useBlockProps() }>
			<Disabled>
				<TermsAgreement
					orderButtonLabel={
						actionsBlockLabel || __( 'Place Order', 'woocommerce' )
					}
					Checkbox={ CheckboxControl }
				/>
			</Disabled>
		</div>
	);
}

registerBlockType( metadata.name, { edit: Edit } );
addToNewCheckouts();
