/**
 * DeletePlanModal - the plan delete confirmation, opened by the table's
 * `delete` row action.
 *
 * Reads the products the delete takes off sale when it opens and names the first
 * of them, each linked to its edit page. Existing subscriptions keep their terms,
 * so the confirmation always says so. A failed read still lets the merchant
 * delete. The table owns the modal so it cannot be closed while the delete runs.
 */

import {
	Button,
	Flex,
	FlexItem,
	Modal,
	Notice,
	Spinner,
	VisuallyHidden,
} from '@wordpress/components';
import {
	createInterpolateElement,
	useEffect,
	useState,
} from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { fetchOffSaleProducts } from '../api';

/**
 * The off-sale sentence: the listed products, linked to their edit pages, then
 * "and N more" when the total is larger than the list. The separator and the
 * "more" pattern are translatable, and the whole sentence is one string.
 *
 * @param {Object} props          Component props.
 * @param {Array}  props.products Listed products: id, name, edit_link.
 * @param {number} props.total    Count of every off-sale product.
 * @return {Object} The sentence.
 */
function OffSaleWarning( { products, total } ) {
	const more = total - products.length;
	const elements = {};
	const tags = products.map( ( product, index ) => {
		const tag = `product${ index }`;
		const name = decodeEntities( product.name );
		elements[ tag ] = product.edit_link ? (
			<a href={ product.edit_link }>{ name }</a>
		) : (
			<span>{ name }</span>
		);
		return `<${ tag } />`;
	} );

	let list = tags.reduce( ( joined, tag ) =>
		sprintf(
			/* translators: 1: the list so far; 2: the next product name. */
			_x(
				'%1$s, %2$s',
				'list of product names',
				'woocommerce-subscriptions-lite'
			),
			joined,
			tag
		)
	);
	if ( more > 0 ) {
		list = sprintf(
			/* translators: 1: list of product names; 2: number of products not named. */
			_n(
				'%1$s and %2$d more',
				'%1$s and %2$d more',
				more,
				'woocommerce-subscriptions-lite'
			),
			list,
			more
		);
	}

	return (
		<p>
			{ createInterpolateElement(
				sprintf(
					/* translators: %s: the product names. */
					_n(
						'This product is sold only on subscription and will no longer be for sale: %s.',
						'These products are sold only on subscription and will no longer be for sale: %s.',
						total,
						'woocommerce-subscriptions-lite'
					),
					list
				),
				elements
			) }
		</p>
	);
}

/**
 * @param {Object}   props          Component props.
 * @param {Object}   props.plan     The plan to delete.
 * @param {Function} props.onClose  Closes the modal.
 * @param {Function} props.onDelete Deletes the plan; resolves on success, rejects with an Error whose message says why not.
 * @return {Object} DeletePlanModal component.
 */
export function DeletePlanModal( { plan, onClose, onDelete } ) {
	const [ offSale, setOffSale ] = useState( { status: 'loading' } );
	const [ isDeleting, setIsDeleting ] = useState( false );
	const [ deleteError, setDeleteError ] = useState( '' );

	useEffect( () => {
		let isCurrent = true;
		fetchOffSaleProducts( plan.id ).then(
			( response ) => {
				if ( isCurrent ) {
					setOffSale( {
						status: 'loaded',
						products: response?.products ?? [],
						total: response?.total ?? 0,
					} );
				}
			},
			() => {
				if ( isCurrent ) {
					setOffSale( { status: 'failed' } );
				}
			}
		);

		return () => {
			isCurrent = false;
		};
	}, [ plan.id ] );

	const confirm = async () => {
		setIsDeleting( true );
		setDeleteError( '' );
		try {
			await onDelete( plan );
			onClose();
		} catch ( error ) {
			setDeleteError(
				error?.message ||
					__(
						'The plan could not be deleted.',
						'woocommerce-subscriptions-lite'
					)
			);
			setIsDeleting( false );
		}
	};

	return (
		<Modal
			title={ __( 'Delete plan?', 'woocommerce-subscriptions-lite' ) }
			onRequestClose={ onClose }
			size="medium"
			isDismissible={ ! isDeleting }
			shouldCloseOnClickOutside={ ! isDeleting }
			shouldCloseOnEsc={ ! isDeleting }
		>
			{ deleteError && (
				<Notice status="error" isDismissible={ false }>
					{ deleteError }
				</Notice>
			) }
			<p>
				{ __(
					'Existing subscriptions keep their terms.',
					'woocommerce-subscriptions-lite'
				) }
			</p>
			<div aria-live="polite">
				{ offSale.status === 'loading' && (
					<>
						<Spinner />
						<VisuallyHidden>
							{ __(
								'Checking the products this delete would take off sale.',
								'woocommerce-subscriptions-lite'
							) }
						</VisuallyHidden>
					</>
				) }
				{ offSale.status === 'loaded' &&
					offSale.products.length > 0 && (
						<OffSaleWarning
							products={ offSale.products }
							total={ offSale.total }
						/>
					) }
				{ offSale.status === 'failed' && (
					<p>
						{ __(
							'The products this delete would take off sale could not be checked.',
							'woocommerce-subscriptions-lite'
						) }
					</p>
				) }
			</div>
			<Flex justify="flex-end">
				<FlexItem>
					<Button
						variant="tertiary"
						onClick={ onClose }
						disabled={ isDeleting }
						accessibleWhenDisabled
					>
						{ __( 'Cancel', 'woocommerce-subscriptions-lite' ) }
					</Button>
				</FlexItem>
				<FlexItem>
					<Button
						variant="primary"
						isDestructive
						isBusy={ isDeleting }
						disabled={ offSale.status === 'loading' || isDeleting }
						accessibleWhenDisabled
						onClick={ confirm }
					>
						{ __( 'Delete', 'woocommerce-subscriptions-lite' ) }
					</Button>
				</FlexItem>
			</Flex>
		</Modal>
	);
}
