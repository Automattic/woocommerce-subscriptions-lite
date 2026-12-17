/**
 * DeletePlanModal - the plan delete confirmation, rendered by the DataViews
 * `delete` row action.
 *
 * Reads the products the delete takes off sale when it opens and names the first
 * of them, each linked to its edit page. Existing subscriptions keep their terms,
 * so the confirmation always says so. A failed read still lets the merchant
 * delete.
 */

import { Button, Flex, FlexItem, Spinner } from '@wordpress/components';
import {
	createInterpolateElement,
	Fragment,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { fetchOffSaleProducts } from '../api';

/**
 * The off-sale sentence: the listed product links, then "and N more" when the
 * total is larger than the list.
 *
 * @param {Object} props          Component props.
 * @param {Array}  props.products Listed products: id, name, edit_link.
 * @param {number} props.total    Count of every off-sale product.
 * @return {Object} The sentence.
 */
function OffSaleWarning( { products, total } ) {
	const more = total - products.length;
	const list = (
		<>
			{ products.map( ( product, index ) => (
				<Fragment key={ product.id }>
					{ index > 0 && ', ' }
					<a href={ product.edit_link }>{ product.name }</a>
				</Fragment>
			) ) }
			{ more > 0 &&
				' ' +
					sprintf(
						/* translators: %d: number of products not named. */
						_n(
							'and %d more',
							'and %d more',
							more,
							'woocommerce-subscriptions-lite'
						),
						more
					) }
		</>
	);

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
					'<products />'
				),
				{ products: list }
			) }
		</p>
	);
}

/**
 * @param {Object}   props            Component props.
 * @param {Array}    props.items      The plan to delete, as the only item.
 * @param {Function} props.closeModal Closes the modal.
 * @param {Function} props.onDelete   Deletes the plan; resolves on success.
 * @return {Object} DeletePlanModal component.
 */
export function DeletePlanModal( { items, closeModal, onDelete } ) {
	const plan = items[ 0 ];
	const [ offSale, setOffSale ] = useState( { status: 'loading' } );
	const [ isDeleting, setIsDeleting ] = useState( false );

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
		try {
			await onDelete( plan );
			closeModal();
		} catch {
			// The manager has shown the error; the merchant may try again.
			setIsDeleting( false );
		}
	};

	return (
		<>
			<p>
				{ __(
					'Existing subscriptions keep their terms.',
					'woocommerce-subscriptions-lite'
				) }
			</p>
			{ offSale.status === 'loading' && <Spinner /> }
			{ offSale.status === 'loaded' && offSale.total > 0 && (
				<OffSaleWarning
					products={ offSale.products }
					total={ offSale.total }
				/>
			) }
			{ offSale.status === 'failed' && (
				<p>
					{ __(
						'The products this plan is sold on could not be checked.',
						'woocommerce-subscriptions-lite'
					) }
				</p>
			) }
			<Flex justify="flex-end">
				<FlexItem>
					<Button
						variant="tertiary"
						onClick={ closeModal }
						disabled={ isDeleting }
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
						onClick={ confirm }
					>
						{ __( 'Delete', 'woocommerce-subscriptions-lite' ) }
					</Button>
				</FlexItem>
			</Flex>
		</>
	);
}
