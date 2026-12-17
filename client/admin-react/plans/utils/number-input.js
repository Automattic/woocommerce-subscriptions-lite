/**
 * Number input helpers.
 */

/**
 * Wheel handler for a number input: drops focus so the wheel scrolls the
 * page instead of changing the value. Browsers step a focused number input
 * on wheel, and React's wheel listener is passive, so preventDefault() would
 * not stop it.
 *
 * @param {WheelEvent} event Wheel event on the input.
 */
export function blurOnWheel( event ) {
	const input = event.currentTarget;
	if ( input.ownerDocument.activeElement === input ) {
		input.blur();
	}
}
