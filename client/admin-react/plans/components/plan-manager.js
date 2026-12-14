/**
 * PlanManager - orchestrates the plan list, editor modal, and CRUD.
 */

import { useCallback, useMemo, useState } from '@wordpress/element';
import { Button, Flex, FlexItem, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';
import { config } from '../config';
import apiFetch from '@wordpress/api-fetch';
import { normalizeDefinitions } from '../definitions';
import { buildFieldRegistry } from '../fields';
import { usePlans } from '../hooks/use-plans';
import { useNotifications } from '../hooks/use-notifications';
import { useValidation } from '../hooks/use-validation';
import { getSaveErrorMessages } from '../utils/save-error';
import { PlansTable } from './plans-table';
import { PlanModal } from './plan-modal';

const DEFAULT_VIEW = {
	type: 'table',
	perPage: 100,
	page: 1,
	sort: { field: 'id', direction: 'asc' },
	layout: {},
};

const CLOSED_EDITOR = {
	isOpen: false,
	plan: null,
	isSaving: false,
	apiErrors: [],
	duplicateWarning: false,
};

/**
 * @return {Object} PlanManager component.
 */
export function PlanManager() {
	const [ view, setView ] = useState( DEFAULT_VIEW );
	const [ editor, setEditor ] = useState( CLOSED_EDITOR );

	const definitions = useMemo(
		() => normalizeDefinitions( config.definitions ),
		[]
	);
	const registry = useMemo(
		() => buildFieldRegistry( { definitions, config } ),
		[ definitions ]
	);

	const {
		plans,
		paginationInfo,
		isLoading,
		error: loadError,
		setError: setLoadError,
		reload,
		savePlan,
		reorder,
	} = usePlans( view );
	const { showSuccess, showError } = useNotifications();
	const { findDuplicate } = useValidation( registry );

	const openCreate = useCallback( () => {
		setEditor( { ...CLOSED_EDITOR, isOpen: true } );
	}, [] );

	const openEdit = useCallback( ( plan ) => {
		setEditor( { ...CLOSED_EDITOR, isOpen: true, plan } );
	}, [] );

	const closeEditor = useCallback( () => setEditor( CLOSED_EDITOR ), [] );

	const handleFieldChange = useCallback( () => {
		setEditor( ( current ) =>
			current.apiErrors.length > 0 || current.duplicateWarning
				? { ...current, apiErrors: [], duplicateWarning: false }
				: current
		);
	}, [] );

	const handleSave = useCallback(
		async ( payload ) => {
			const isDuplicate =
				findDuplicate( payload, plans, editor.plan?.id ).isDuplicate;
			if ( isDuplicate ) {
				setEditor( ( current ) => ( {
					...current,
					duplicateWarning: true,
				} ) );
				return;
			}

			setEditor( ( current ) => ( {
				...current,
				isSaving: true,
				apiErrors: [],
			} ) );

			try {
				await savePlan( payload, editor.plan );
				showSuccess(
					editor.plan
						? __(
								'Plan updated.',
								'woocommerce-subscriptions-lite'
						  )
						: __(
								'Plan created.',
								'woocommerce-subscriptions-lite'
						  )
				);
				setEditor( CLOSED_EDITOR );
				await reload();
			} catch ( saveError ) {
				setEditor( ( current ) => ( {
					...current,
					isSaving: false,
					apiErrors: getSaveErrorMessages(
						saveError,
						__(
							'Subscription plan could not be saved.',
							'woocommerce-subscriptions-lite'
						)
					),
				} ) );
			}
		},
		[ editor.plan, findDuplicate, plans, reload, savePlan, showSuccess ]
	);

	const deletePlan = useCallback( async ( plan ) => {
		try {
			const path = config.restBase + '/' + plan.id;
			const impact = await apiFetch( { path: '/wc/v3/subscriptions-lite/plans/' + plan.id + '/impact' } );
			const warning = impact.products.length ? ' These subscription-only products will no longer be for sale: ' + impact.products.join( ', ' ) + '.' : '';
			if ( !window.confirm( 'Permanently delete ' + plan.name + '? Existing subscriptions keep their terms and will continue renewing.' + warning ) ) { return; }
			await apiFetch( { path, method: 'DELETE', data: { extension_slug: config.extensionSlug } } );
			await reload();
			showSuccess( 'Plan deleted.' );
		} catch ( error ) { showError( error.message ); }
	}, [ reload, showSuccess, showError ] );

	const handleReorder = useCallback(
		async ( ids ) => {
			try {
				await reorder( ids );
				showSuccess(
					__(
						'Plans reordered successfully.',
						'woocommerce-subscriptions-lite'
					)
				);
			} catch ( reorderError ) {
				showError(
					reorderError?.message ||
						__(
							'Plan order could not be saved.',
							'woocommerce-subscriptions-lite'
						)
				);
			}
		},
		[ reorder, showError, showSuccess ]
	);

	return (
		<div className="wc-subscriptions-lite-plans">
			{ loadError && (
				<Notice
					status="error"
					onRemove={ () => setLoadError( '' ) }
					className="wc-subscriptions-lite-plans__notice"
				>
					{ loadError }
				</Notice>
			) }

			<div className="wc-subscriptions-lite-plans__panel">
				<PlansTable
					plans={ plans }
					registry={ registry }
					definitions={ definitions }
					view={ view }
					onChangeView={ setView }
					paginationInfo={ paginationInfo }
					isLoading={ isLoading }
					onEdit={ openEdit }
					onDelete={ deletePlan }
					onReorder={ handleReorder }
				/>

				<Flex className="wc-subscriptions-lite-plans__add-plan-button">
					<FlexItem>
						<Button
							variant="secondary"
							icon={ plus }
							onClick={ openCreate }
						>
							{ __(
								'Add subscription plan',
								'woocommerce-subscriptions-lite'
							) }
						</Button>
					</FlexItem>
				</Flex>
			</div>

			{ editor.isOpen && (
				<PlanModal
					registry={ registry }
					definitions={ definitions }
					plan={ editor.plan }
					isSaving={ editor.isSaving }
					apiErrors={ editor.apiErrors }
					duplicateWarning={ editor.duplicateWarning }
					onClose={ closeEditor }
					onSave={ handleSave }
					onFieldChange={ handleFieldChange }
				/>
			) }
		</div>
	);
}
