/**
 * Tags for the admin, loaded once and shared by the product list, editor and the Tags
 * screen. Call refreshTags() after changing them.
 */
import { useEffect, useState } from '@wordpress/element';
import { api } from '../../api';

let cache = null;
let pending = null;
const listeners = new Set();

export function loadTags( force = false ) {
	if ( cache && ! force ) {
		return Promise.resolve( cache );
	}
	if ( ! pending || force ) {
		pending = api( '/tags' ).then( ( list ) => {
			cache = list;
			pending = null;
			listeners.forEach( ( fn ) => fn( list ) );
			return list;
		} );
	}
	return pending;
}

export const refreshTags = () => loadTags( true );

/**
 * The tag list (null while loading), kept current across screens.
 */
export function useTags() {
	const [ list, setList ] = useState( cache );
	useEffect( () => {
		listeners.add( setList );
		loadTags().then( setList ).catch( () => setList( [] ) );
		return () => listeners.delete( setList );
	}, [] );
	return list;
}
