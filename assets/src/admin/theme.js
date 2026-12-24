/**
 * Admin colour theme. A per-browser preference, so localStorage is fine here.
 */
const KEY = 'zestcart.theme';

export function applyTheme( theme ) {
	let value = theme;
	try {
		if ( value ) {
			window.localStorage.setItem( KEY, value );
		} else {
			value = window.localStorage.getItem( KEY ) || 'light';
		}
	} catch ( e ) {
		value = value || 'light';
	}
	document.body.dataset.zcTheme = value;
	window.dispatchEvent( new CustomEvent( 'zestcart:theme', { detail: value } ) );
	return value;
}
