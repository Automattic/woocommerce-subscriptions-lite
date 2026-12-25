import { store as blockEditorStore } from '@wordpress/block-editor';
import { createBlock } from '@wordpress/blocks';
import { dispatch, select, subscribe } from '@wordpress/data';
import metadata from './block.json';

/**
 * Add the block before "Actions" in a Checkout block added in the editor. WordPress adds it only to
 * saved content, and records there when the merchant deleted it.
 */
export function addToNewCheckouts() {
	const checkedClientIds = new Set();

	subscribe( () => {
		const {
			canInsertBlockType,
			getBlockAttributes,
			getBlockIndex,
			getBlockRootClientId,
			getBlocks,
			getBlocksByName,
		} = select( blockEditorStore );

		getBlocksByName( 'woocommerce/checkout-actions-block' )
			.filter( ( clientId ) => ! checkedClientIds.has( clientId ) )
			.forEach( ( clientId ) => {
				const parentClientId = getBlockRootClientId( clientId );
				const hasBlock = getBlocks( parentClientId ).some(
					( { name } ) => name === metadata.name
				);
				const isRecorded = getBlockAttributes(
					clientId
				).metadata?.ignoredHookedBlocks?.includes( metadata.name );
				const isNeeded = ! hasBlock && ! isRecorded;
				if (
					isNeeded &&
					! canInsertBlockType( metadata.name, parentClientId )
				) {
					// A pasted checkout takes new blocks only after it is on the screen: check it again then.
					return;
				}

				// Each one is checked once. Set before the insertion, which runs this again.
				checkedClientIds.add( clientId );
				if ( isNeeded ) {
					const {
						__unstableMarkNextChangeAsNotPersistent,
						insertBlock,
					} = dispatch( blockEditorStore );
					// One undo removes the checkout with the block, never the block alone.
					__unstableMarkNextChangeAsNotPersistent();
					insertBlock(
						// The lock that the server sets on the block it adds.
						createBlock( metadata.name, {
							lock: { remove: true, move: false },
						} ),
						getBlockIndex( clientId ),
						parentClientId,
						false
					);
				}
			} );
	}, blockEditorStore );
}
