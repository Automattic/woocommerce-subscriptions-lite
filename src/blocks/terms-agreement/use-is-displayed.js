import { useResizeObserver } from '@wordpress/compose';
import { useState } from '@wordpress/element';

/**
 * Tell whether an element is displayed on this screen. WordPress hides a block per screen size with
 * CSS only, so a component cannot know it from its data.
 *
 * It starts as false: the browser reports nothing for an element that is hidden from the start.
 *
 * @return {[Function, boolean]} Callback ref for the element, and whether it is displayed.
 */
export function useIsDisplayed() {
	const [ isDisplayed, setIsDisplayed ] = useState( false );
	const setElement = useResizeObserver( ( entries ) => {
		// The width only: a displayed element without content has no height.
		setIsDisplayed( entries[ entries.length - 1 ].contentRect.width > 0 );
	} );

	return [ setElement, isDisplayed ];
}
