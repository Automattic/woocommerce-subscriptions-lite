import { useResizeObserver } from '@wordpress/compose';
import { useState } from '@wordpress/element';

/**
 * Tell whether an element is displayed on this screen. WordPress hides a block per screen size with
 * CSS only, so a component cannot know it from its data.
 *
 * It is false until the browser first reports the size. A hidden element has no width.
 *
 * @return {[Function, boolean]} Callback ref for the element, and whether it is displayed.
 */
export function useIsDisplayed() {
	const [ isDisplayed, setIsDisplayed ] = useState( false );
	const setElement = useResizeObserver( ( [ { contentRect } ] ) => {
		setIsDisplayed( contentRect.width > 0 );
	} );

	return [ setElement, isDisplayed ];
}
