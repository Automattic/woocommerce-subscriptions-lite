/**
 * useIgnoreWheel - keeps the mouse wheel from changing a focused number input.
 */

import { useEffect, useRef } from '@wordpress/element';

/**
 * Ref for a number input that ignores the mouse wheel while focused.
 *
 * Browsers step a focused number input on wheel, so a merchant scrolling
 * the page would change the value. The wheel is cancelled instead, keeping
 * focus and the value. The listener is native because React's wheel
 * listener is passive and cannot cancel the event.
 *
 * @return {Object} Ref to pass to the input.
 */
export function useIgnoreWheel() {
	const ref = useRef( null );

	useEffect( () => {
		const input = ref.current;
		if ( ! input ) {
			return undefined;
		}
		const onWheel = ( event ) => {
			if ( input.ownerDocument.activeElement === input ) {
				event.preventDefault();
			}
		};
		input.addEventListener( 'wheel', onWheel, { passive: false } );
		return () => input.removeEventListener( 'wheel', onWheel );
	}, [] );

	return ref;
}
