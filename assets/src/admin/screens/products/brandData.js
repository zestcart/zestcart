/**
 * Brands for the admin, loaded once and shared by the product list, editor and the Brands
 * screen. Call refreshBrands() after changing them.
 */
import { useEffect, useState } from '@wordpress/element';
import { api } from '../../api';

let cache = null;
let pending = null;
const listeners = new Set();

export function loadBrands( force = false ) {
	if ( cache && ! force ) {
		return Promise.resolve( cache );
	}
	if ( ! pending || force ) {
		pending = api( '/brands' ).then( ( list ) => {
			cache = list;
			pending = null;
			listeners.forEach( ( fn ) => fn( list ) );
			return list;
		} );
	}
	return pending;
}

export const refreshBrands = () => loadBrands( true );

/**
 * The brand list (null while loading), kept current across screens.
 */
export function useBrands() {
	const [ list, setList ] = useState( cache );
	useEffect( () => {
		listeners.add( setList );
		loadBrands().then( setList ).catch( () => setList( [] ) );
		return () => listeners.delete( setList );
	}, [] );
	return list;
}
